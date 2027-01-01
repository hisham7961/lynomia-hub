<?php

namespace App\Console\Commands;

use App\Models\OutboxMessage;
use App\Models\User;
use App\Support\Collaboration\HeldMessage;
use App\Support\Collaboration\QuietHours;
use App\Support\Platform\Outward\OutwardBatch;
use App\Support\Platform\Outward\OutwardRelease;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * عامل تسليم الرسائل الصادرة — يُفرغ صف outbox فعلياً:
 *  tg   → تلجرام عبر Bot API (التوكن من الإعداد notify.tg_token)
 *  mail → بريد عبر إعدادات Laravel (MAIL_* في .env)
 *
 *  push → دفعٌ أُجّل إلى نهاية الهدوء (`QuietHours`) يُفرَج عنه عبر PushService
 *
 * الوجهة: target في الرسالة، وإلا تُستنتج من تفضيلات المستخدم
 * (notify_prefs.tg / بريده)، وإلا قناة الشركة العامة notify.tg_chat.
 */
class HubOutbox extends Command
{
    protected $signature = 'hub:outbox {--retry : إعادة صف الرسائل الفاشلة} {--limit=50} {--only= : رسالةٌ واحدة بمعرّفها (زرّ الاختبار) — بلا ويبهوك ولا نبضة}';
    protected $description = 'إرسال رسائل outbox المصفوفة (تلجرام + بريد)';

    public function handle(): int
    {
        $t0 = microtime(true);
        $only = trim((string) $this->option('only'));
        $retryCols = hub_has_col('outbox', 'attempts');   // قبل هجرة v2.399: يعمل بلا إعادةٍ آلية
        if ($this->option('retry')) {
            $n = OutboxMessage::where('state', 'failed')
                ->update(['state' => 'queued', 'error' => null] + ($retryCols ? ['attempts' => 0, 'next_at' => null] : []));
            $this->info("أُعيد صف {$n} رسالة فاشلة");
        }

        // رسائل علقت في sending (انقطاع سابق) لأكثر من ١٠ دقائق تعود للصف
        // من لحظة الحجز لا الإنشاء — وإلا خطف تشغيلٌ رسالةً يرسلها تشغيلٌ آخر الآن فتُرسل مرتين
        OutboxMessage::where('state', 'sending')
            ->where(fn ($q) => $q->whereNull('claimed_at')->orWhere('claimed_at', '<', now()->subMinutes(10)))
            ->update(['state' => 'queued', 'claimed_at' => null]);

        // **الحسّاسُ زمنياً أولاً** (v2.399): رمزُ التوقيع صالحٌ عشرَ دقائق وكان يقف خلف
        // ستّين تقريراً في طابور FIFO يُصرَف كل خمس دقائق بخمسين. ثم الأقدمُ فالأقدم.
        // والمؤجَّلُ للإعادة (next_at) لا يُلتقط قبل موعده.
        // وساعاتُ الهدوء تؤجّل ما يرسله النظامُ من نفسه إلى نهايتها: يبقى في الصفّ مختوماً بموعده
        $holds = $only === '' && hub_has_col('outbox', 'held_until') ? QuietHours::until() : null;
        if ($holds !== null) {
            OutboxMessage::query()->waiting()->where('state', 'queued')->where(fn ($q) => $q->whereNull('held_until')->orWhere('held_until', '!=', $holds))->update(['held_until' => $holds]);
        }

        $batch = OutboxMessage::where('state', 'queued')
            ->whereIn('channel', ['tg', 'mail', 'push'])
            ->when($only !== '', fn ($q) => $q->where('id', $only))
            ->when($holds !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('held_until')->orWhere('held_until', '<=', now())))
            ->when($retryCols, fn ($q) => $q->where(fn ($w) => $w->whereNull('next_at')->orWhere('next_at', '<=', now())))
            ->orderByRaw("CASE WHEN kind IN ('sign_otp', 'otp', 'password_reset', 'account_recovery', 'test') THEN 0 ELSE 1 END")
            // والحرجُ قبل ما تراكم في الهدوء: سقفُ الدفعة لا يؤخّره خلف ليلةٍ كاملة
            ->when(hub_has_col('outbox', 'urgent'), fn ($q) => $q->orderByDesc('urgent'))
            ->orderBy('created_at')->orderBy('id')
            ->limit($only !== '' ? 1 : (int) $this->option('limit'))
            ->get();

        if ($batch->isEmpty()) {
            $this->info('لا رسائل بانتظار الإرسال');
            if ($only !== '') return self::SUCCESS;
            $this->webhooks();
            \App\Support\Ops\Health::beat('outbox', (int) round((microtime(true) - $t0) * 1000));
            return self::SUCCESS;
        }

        $sent = 0; $failed = 0; $dropped = 0;
        $door = new OutwardBatch($batch);
        foreach ($batch as $msg) {
            if ($holds !== null && $msg->waits()) continue;   // صُفّ بعد الختم: ينتظر كغيره
            // sending أولاً حتى لا تُرسَل مرتين لو تداخل تشغيلان
            if (! OutboxMessage::where('id', $msg->id)->where('state', 'queued')
                    ->update(['state' => 'sending', 'claimed_at' => now()])) continue;
            // مزامنةُ النموذج مع الحجز: بلا هذا يرى Eloquent «queued → queued» لا تغييراً فلا يكتب الإعادة (v2.399)
            $msg->forceFill(['state' => 'sending', 'claimed_at' => now()])->syncOriginal();

            try {
                // ما أُجّل قد يزول سببُه قبل نهاية الهدوء، وما طلبه صاحبُه لا يسقط إلى القناة العامة
                $moot = $msg->held_until !== null || $msg->isPersonal() ? HeldMessage::moot($msg) : null;
                if ($moot === null && $msg->channel === 'push') $moot = HeldMessage::push($msg);
                if ($moot !== null) {
                    $msg->forceFill(['state' => 'skipped', 'error' => $moot])->save();
                    $dropped++;
                    continue;
                }
                // لا يخرج ما أُوقف مرسلُه، ولا ما تغيّر بغير يدٍ معروفة: يُبلَّغ المالكُ ويُفرج عنه. والإعادةُ وحدَها لا تصلحه فلا تُجدوَل
                if (($why = $door->whyNot($msg)) !== null) {
                    $msg->forceFill(['state' => 'failed', 'error' => $why])->save();
                    OutwardRelease::message($msg, $why);
                    $failed++;
                    continue;
                }
                match ($msg->channel) {
                    'tg'   => $this->telegram($msg),
                    'mail' => $this->mail($msg),
                    'push' => null,
                };
                $msg->forceFill(['state' => 'sent', 'error' => null, 'delivered_at' => now()])->save();
                $sent++;
            } catch (\Throwable $e) {
                // تنظيفُ رمز البوت: فشلُ اتصالٍ (DNS/timeout/TLS) يُلحق العنوانَ
                // الفعّال برسالة الخطأ — أي «…/bot<TOKEN>/sendMessage» — فيتسرّب
                // الرمز إلى outbox.error المعروض وإلى اللوج. يُطمَس قبل التخزين.
                // (WP-1.3) تفويضٌ للمُطهِّر الواحد — قاعدةُ /bot… بحرفها وأخواتُها
                $emsg = \App\Support\Platform\Redactor::text($e->getMessage());
                // **إعادةٌ آليةٌ محدودة** (v2.399): كان الفشلُ الأولُ نهائياً (dead letter) ولو كان
                // انقطاعَ SMTP لحظةً. ثلاثُ محاولاتٍ بتباعدٍ (٥ → ٣٠ → ١٢٠ دقيقة) ثم failed حقّاً.
                $attempts = $retryCols ? (int) $msg->attempts + 1 : 1;
                // زرُّ الاختبار (--only) يريد الجوابَ الآن لا بعد خمس دقائق: فشلُه نهائيٌّ فوراً
                $again = $retryCols && $only === '' && $attempts < max(1, (int) setting('outbox.max_attempts', 3));
                $fill = ['state' => $again ? 'queued' : 'failed', 'error' => mb_substr($emsg, 0, 390)];
                if ($retryCols) {
                    $fill['attempts'] = $attempts;
                    $fill['next_at'] = $again ? now()->addMinutes([5, 30, 120][$attempts - 1] ?? 120) : null;
                }
                $msg->forceFill($fill)->save();
                $failed++;
                $this->error("✗ {$msg->channel}: " . mb_substr($emsg, 0, 120) . ($again ? ' — تُعاد لاحقاً' : ''));
            }
        }

        $this->info("أُرسل: {$sent} · فشل: {$failed}" . ($dropped ? " · زال سببُه فلم يُرسل: {$dropped}" : '') . ($failed ? ' — المؤقّتُ يُعاد آلياً، والنهائيُّ بـ --retry' : ''));

        if ($only !== '') return $failed ? self::FAILURE : self::SUCCESS;

        $this->webhooks();

        // النبضةُ بمدّتها ونتيجتها: فشلٌ في الدفعة يُقال في مركز التشغيل لا في سطر طرفيةٍ لا يقرؤه أحد
        \App\Support\Ops\Health::beat('outbox', (int) round((microtime(true) - $t0) * 1000),
            $failed ? 'partial' : 'ok', $failed ? "فشل {$failed} من " . ($sent + $failed) : null);
        return self::SUCCESS;
    }

    /** تسليم Webhooks المستحقة (المصفوفة الآن أو التي حان موعد إعادتها) */
    protected function webhooks(): void
    {
        if ($this->option('retry')) {
            $n = \App\Models\WebhookDelivery::where('state', 'failed')
                ->update(['state' => 'queued', 'next_at' => null, 'tries' => 0, 'error' => null]);
            if ($n) $this->info("أُعيد صف {$n} تسليم webhook فاشل");
        }

        // تسليمات علقت في sending (انقطاع سابق) تعود للصف — بالقياس من لحظة الحجز
        \App\Models\WebhookDelivery::where('state', 'sending')
            ->where(fn ($q) => $q->whereNull('claimed_at')->orWhere('claimed_at', '<', now()->subMinutes(10)))
            ->update(['state' => 'queued', 'claimed_at' => null]);

        // التصفية على مستوى الاستعلام لا بعده: كانت الدفعة تُقتطع أولاً ثم تُصفّى في PHP،
        // فاشتراكٌ معطَّل بمتراكمات قديمة يملأ الدفعة كلها ويُصفّى بالكامل — فيشلّ كل
        // الاشتراكات الحيّة إلى الأبد. الآن لا يدخل الدفعةَ إلا تسليمٌ اشتراكه جاهز فعلاً.
        $due = \App\Models\WebhookDelivery::with('webhook')
            ->where('state', 'queued')
            ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
            ->whereExists(fn ($q) => $q->from('webhooks')
                ->whereColumn('webhooks.id', 'webhook_deliveries.webhook_id')
                ->where('webhooks.active', true)
                ->where(fn ($w) => $w->whereNull('webhooks.paused_until')
                                     ->orWhere('webhooks.paused_until', '<=', now())))
            ->orderBy('created_at')
            ->limit((int) $this->option('limit'))
            ->get();

        // تقليم: التسليمات المسلَّمة أقدم من ٣٠ يوماً لا قيمة لها والجدول بلا سقف
        \App\Models\WebhookDelivery::where('state', 'sent')
            ->where('created_at', '<', now()->subDays(30))->limit(500)->delete();

        if ($due->isEmpty()) return;

        $ok = 0; $fail = 0;
        foreach ($due as $d) {
            // منع الإرسال المزدوج لو تداخل تشغيلان — نفس نمط outbox
            if (! \App\Models\WebhookDelivery::where('id', $d->id)->where('state', 'queued')
                    ->update(['state' => 'sending', 'claimed_at' => now()])) continue;
            \App\Support\Ops\WebhookDispatcher::send($d) ? $ok++ : $fail++;
        }
        $this->info("Webhooks — نجح: {$ok} · فشل/أُعيد جدولته: {$fail}");
    }

    protected function telegram(OutboxMessage $msg): void
    {
        $token = (string) setting('notify.tg_token', '');
        if ($token === '') throw new \RuntimeException('إعداد notify.tg_token فارغ — ضع توكن البوت من شاشة الإعدادات');

        $pref = $this->userPref($msg->user_id, 'tg');
        $chat = $msg->target ?: $pref ?: (string) setting('notify.tg_chat', '');
        if ($chat === '') throw new \RuntimeException('لا وجهة تلجرام: لا target ولا tg في تفضيلات المستخدم ولا notify.tg_chat');

        // Permissions 360 · 18.4 — رسالةٌ **شخصيّةُ الوجهة** (user_id بلا target ولا
        // تفضيلِ tg خاصّ) تسقط للقناةِ المشتركة notify.tg_chat: يصل التنبيهُ لكن
        // **متنُها يُحجب** — نصُّها منطَّقٌ لمستلمِها وحدَه (اسمُ سجلٍّ قد لا يراه
        // قرّاءُ القناة). الوجهةُ الشخصيّةُ والمستهدَفةُ صراحةً تستلمان النصَّ كاملاً.
        $text = $msg->text;
        if ($msg->user_id && ! $msg->target && ! $pref) {
            $text = '🔔 إشعارٌ شخصيٌّ لمستلمٍ بلا وجهةِ تلجرام خاصّة — التفاصيلُ في إشعاراتِ النظام';
        }

        $resp = Http::timeout(10)->asForm()->post("https://api.telegram.org/bot{$token}/sendMessage", [
            'chat_id' => $chat,
            'text'    => $text,
        ]);
        if (! $resp->successful() || ! $resp->json('ok')) {
            throw new \RuntimeException('تلجرام رفض الإرسال: ' . mb_substr((string) $resp->body(), 0, 200));
        }
    }

    protected function mail(OutboxMessage $msg): void
    {
        $to = $msg->target ?: $this->userPref($msg->user_id, 'email') ?: User::find($msg->user_id)?->email;
        if (! $to) throw new \RuntimeException('لا بريد وجهة للرسالة');

        Mail::raw($msg->text, function ($m) use ($to) {
            $m->to($to)->subject(setting('app.name', config('app.name')) . ' — تنبيه');
        });
    }

    /** قيمة من تفضيلات إشعارات المستخدم (عمود notify_prefs JSON) */
    protected function userPref(?string $userId, string $key): ?string
    {
        if (! $userId) return null;
        $u = User::find($userId);
        if (! $u) return null;
        $prefs = is_array($u->notify_prefs) ? $u->notify_prefs : (json_decode($u->notify_prefs ?? '[]', true) ?: []);
        $v = trim((string) ($prefs[$key] ?? ''));

        return $v !== '' ? $v : null;
    }
}
