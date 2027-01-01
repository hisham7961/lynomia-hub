<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\OutboxMessage;
use App\Support\Collaboration\QuietHours;
use App\Support\Platform\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * **مركز المراسلة** — كل طرق التواصل الخارجة من النظام في شاشة واحدة.
 *
 * كانت المراسلة مبعثرةً: توكن تلجرام في الإعدادات، والبريد في `.env` بلا
 * شاشةٍ تقول حالته، والطوابير في مركز التشغيل، والإعادة أمرَ طرفية،
 * وتفضيلاتُ المستخدم (`notify_prefs`) **حلقةً ميتة** تُقرأ ولا تُكتب من
 * أي واجهة. هنا تُجمع وتُدار وتُختبر — للمالك، كسائر مركز التكاملات.
 *
 * **وأخبثُ ما تكشفه هذه الشاشة**: `MAIL_MAILER=log` الافتراضي يعني أن كل
 * بريدٍ «يُرسل بنجاح» إلى ملف السجل ولا يصل أحداً — نجاحٌ كاذبٌ صامت.
 */
class MessagingController extends Controller
{
    protected function gate(): void
    {
        abort_unless(hub_is_owner(), 403, 'مركز المراسلة للمالكين فقط');
    }

    public function index()
    {
        $this->gate();

        // الطوابير حيّةً: قناة × حالة
        $grid = [];
        foreach (DB::table('outbox')->select('channel', 'state', DB::raw('COUNT(*) as c'))
            ->groupBy('channel', 'state')->get() as $r) {
            $grid[$r->channel][$r->state] = (int) $r->c;
        }

        // آخر الفاشلات بأخطائها — الخطأ نصُّ العلاج
        $failed = OutboxMessage::where('state', 'failed')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get();

        $mailer = (string) config('mail.default');

        return view('integrations.messaging', [
            'grid'       => $grid,
            'heldBack'   => \App\Support\Platform\Outward\OutwardRelease::waiting(),
            'outward'    => \App\Support\Platform\Outward\OutwardBook::last(),
            'queue'      => OutboxMessage::queue(),   // «بالانتظار» وما أُجّل منه إلى نهاية الهدوء
            'quiet'      => QuietHours::window(),
            'quietUntil' => QuietHours::until(),
            'failed'     => $failed,
            'tgReady'    => (string) setting('notify.tg_token', '') !== '',
            'tgChat'     => (string) setting('notify.tg_chat', ''),
            'mailer'     => $mailer,
            'mailReal'   => ! in_array($mailer, ['log', 'array'], true),
            'mailFromScreen' => \App\Support\Platform\MailSettings::fromScreen(),
            'inappCount' => (int) DB::table('notifications_hub')->count(),
            'inappWeek'  => (int) DB::table('notifications_hub')->where('created_at', '>=', now()->subDays(7))->count(),
            'prefsUsers' => (int) DB::table('users')->whereNull('deleted_at')
                ->whereNotNull('notify_prefs')->where('notify_prefs', 'NOT LIKE', '[]')
                ->where('notify_prefs', 'NOT LIKE', '{}')->count(),
            'heartbeat'  => (string) setting('heartbeat.outbox', ''),
        ]);
    }

    /**
     * إرسالٌ تجريبي فوري — الدليل الحيّ بدل التخمين: يصفّ رسالةً لمالكها
     * ثم يشغّل عامل التسليم نفسه، فالنتيجة نتيجةُ المسار الحقيقي كاملاً.
     */
    public function test(Request $r)
    {
        $this->gate();
        $d = $r->validate(['channel' => ['required', 'in:tg,mail']]);

        $msg = OutboxMessage::create([
            'user_id' => auth()->id(), 'kind' => 'test', 'channel' => $d['channel'],
            'text' => '🧪 رسالة تجريبية من مركز المراسلة — وصولُها يعني أن القناة تعمل ('
                . now()->format('H:i:s') . ')',
            'state' => 'queued', 'created_at' => now(),
        ]);

        // الرسالةُ التجريبية وحدَها (v2.399): كان الزرُّ يجرف الطابورَ كلَّه والويبهوك داخل طلب الويب
        Artisan::call('hub:outbox', ['--only' => $msg->id]);

        $msg->refresh();

        return $msg->state === 'sent'
            ? back()->with('ok', '✅ أُرسلت التجريبية عبر ' . ($d['channel'] === 'tg' ? 'تلجرام' : 'البريد')
                . ' — تفقد وصولها' . ($d['channel'] === 'mail' && in_array((string) config('mail.default'), ['log', 'array'], true)
                    ? '. ⚠️ لكن البريد على وضع «سجل»: كُتبت في ملف السجل ولم تغادر الخادم' : ''))
            : back()->with('err', 'فشلت التجريبية: ' . ($msg->error ?: 'ما تزال في الصف — راجع عامل التسليم'));
    }

    /**
     * **حقولُ البريد في النظام لا في ملف الخادم** — تُكتب في جدول الإعدادات
     * (كلمةُ المرور مشفَّرة) وتُطبَّق عند إقلاع كل طلبٍ فتغلب `.env`.
     */
    public function mail(Request $r)
    {
        $this->gate();
        $d = $r->validate([
            'host'         => ['required', 'string', 'max:200'],
            'port'         => ['required', 'integer', 'between:1,65535'],
            'encryption'   => ['required', 'in:tls,ssl,none'],
            'username'     => ['required', 'string', 'max:200'],
            'password'     => ['nullable', 'string', 'max:500'],
            'from_address' => ['required', 'email', 'max:200'],
            'from_name'    => ['nullable', 'string', 'max:120'],
        ], [], ['host' => 'خادم SMTP', 'port' => 'المنفذ', 'encryption' => 'التشفير',
                'username' => 'المستخدم', 'password' => 'كلمة المرور',
                'from_address' => 'عنوان المُرسِل', 'from_name' => 'اسم المُرسِل']);

        // «none» حرفيةً لا فراغاً: setting() يعامل '' كغيابٍ فيعيد الافتراضي tls —
        // فمن اختار «بلا تشفير» (خادم داخلي على 25) كان يُفرض عليه TLS فيفشل
        // (WP-9.2) دفعةٌ واحدةٌ على الكاتب الواحد: التشفيرُ للحسّاس، وإبطالُ
        // الخبيئة، وقيدُ التدقيق، وصفُّ تاريخٍ لكل مفتاح — من موضعٍ واحد.
        \App\Support\Platform\Settings::batch('messaging', function () use ($d) {
            foreach (['host' => $d['host'], 'port' => (string) $d['port'],
                      'encryption' => $d['encryption'],
                      'username' => $d['username'], 'from_address' => $d['from_address'],
                      'from_name' => (string) ($d['from_name'] ?? '')] as $k => $v) {
                \App\Support\Platform\Settings::put('mail.' . $k, $v, 'messaging');
            }
            // كلمةٌ فارغة تُبقي المخزون — والمكتوبة تُشفَّر عند الكاتب (وسمُ `sensitive`)
            if (filled($d['password'] ?? null)) {
                \App\Support\Platform\Settings::put('mail.password', $d['password'], 'messaging');
            }
        }, ['name' => 'mail.* — من مركز المراسلة']);

        \App\Support\Platform\MailSettings::apply();   // يسري في هذا الطلب نفسه — للتجربة الفورية

        return back()->with('ok', 'حُفظ ضبط البريد — جرّبه الآن بزر «أرسل تجريبية»');
    }

    /**
     * **ضبطُ تلجرام من مركز التكامل** — كان توكن البوت والقناة مبعثرَين وسط عشرات
     * مفاتيح الإعدادات العامة. هنا يُداران حيث تُختبر القناة وتُقرأ حالتها، بجوار
     * البريد تماماً. التوكن يُخزَّن مشفَّراً (`enc:`) كنمط `mail.password`.
     */
    public function telegram(Request $r)
    {
        $this->gate();
        $d = $r->validate([
            'tg_token' => ['nullable', 'string', 'max:200'],
            'tg_chat'  => ['nullable', 'string', 'max:120'],
        ], [], ['tg_token' => 'توكن البوت', 'tg_chat' => 'القناة الافتراضية']);

        \App\Support\Platform\Settings::batch('messaging', function () use ($d) {
            // القناة الافتراضية نصّاً (‎@channel أو معرّفٌ رقميّ) — فارغةٌ تُلغي الوجهة الاحتياطية
            \App\Support\Platform\Settings::put('notify.tg_chat', (string) ($d['tg_chat'] ?? ''), 'messaging');
            // التوكن: فارغٌ يُبقي المخزون؛ والمكتوب يُشفَّر عند الكاتب — يفكّه setting() للـBot API
            if (filled($d['tg_token'] ?? null)) {
                \App\Support\Platform\Settings::put('notify.tg_token', $d['tg_token'], 'messaging');
            }
        }, ['name' => 'notify.tg_* — من مركز التكامل']);

        return back()->with('ok', 'حُفظ ضبط تلجرام — جرّبه الآن بزر «🧪 أرسل تجريبية»');
    }

    /** ساعاتُ الهدوء: الدفعُ وتلجرام والبريد ينتظر نهايتَها، والجرسُ والحرجُ لا ينتظران */
    public function quiet(Request $r)
    {
        $this->gate();
        $d = $r->validate(['on' => 'nullable|boolean', 'from' => 'required|integer|between:0,23', 'to' => 'required|integer|between:0,23'],
            [], ['from' => 'البداية', 'to' => 'النهاية']);
        $on = (bool) ($d['on'] ?? false);
        if ($on && (int) $d['from'] === (int) $d['to']) {
            return back()->withInput()->withErrors(['to' => 'البداية والنهاية في الساعة نفسها، فلا مدّةَ بينهما']);
        }
        Settings::put('notify.quiet', ['on' => $on, 'from' => (int) $d['from'], 'to' => (int) $d['to']], 'messaging');

        return back()->with('ok', $on ? 'حُفظت ساعاتُ الهدوء' : 'أُطفئت ساعاتُ الهدوء، وما كان مؤجَّلاً يُرسل في الدورة التالية');
    }

    /** إعادةُ الفاشل من الشاشة — كان أمرَ طرفيةٍ لا يعرفه إلا من قرأ التوثيق */
    public function retry()
    {
        $this->gate();
        $n = OutboxMessage::where('state', 'failed')->update(['state' => 'queued', 'error' => null]);
        if ($n) Artisan::call('hub:outbox', ['--limit' => 50]);

        $left = OutboxMessage::where('state', 'failed')->count();

        return back()->with($left ? 'err' : 'ok',
            $n === 0 ? 'لا رسائل فاشلة تُعاد'
                : ($left ? "أُعيدت {$n} — بقيت {$left} فاشلة: أسبابُها في الجدول أدناه"
                    : "أُعيدت {$n} رسالة وسُلّمت كلُّها ✅"));
    }

    /** يفرج المالكُ عمّا أُوقف لأنه تغيّر بغير يدٍ معروفة، بعد أن قرأ ما سيخرج وإلى أين */
    public function release(Request $r)
    {
        $this->gate();
        if ($resp = hub_require_ops_stepup()) return $resp;
        $d = $r->validate(['kind' => ['required', 'in:webhooks,flows,sign_requests,outbox'], 'id' => ['required', 'string', 'max:40'], 'seen' => ['required', 'string', 'size:64']]);
        if (! \App\Support\Platform\Outward\OutwardRelease::release($r->user(), $d['kind'], $d['id'], $d['seen'])) {
            return redirect()->to(route('integrations.messaging') . '#held')->with('err', 'تغيّر منذ قرأتَه، أو لم يعد موقوفاً. اقرأه كما هو الآن ثم قرّر.');
        }

        return redirect()->to(route('integrations.messaging') . '#held')->with('ok', 'أُفرج عنه بقرارك، ويُرسل ما انتظر في الدورة التالية.');
    }
}
