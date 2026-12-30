<?php

namespace App\Support\Reports\Schedule;

use App\Models\HubNotification;
use App\Models\ReportDelivery;
use App\Models\ReportSchedule;
use App\Models\ReportScheduleUser;
use App\Models\SavedView;
use App\Models\User;
use App\Support\Reports\ReportRun;
use App\Support\Reports\SavedReports;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **إرسالُ ما حان من التقارير المجدولة** — إشعارٌ داخل Hub ورابط، بلا رقمٍ في النصّ ولا مرفق، ولا جوابَ يُحفظ.
 *
 *  - الحقُّ يُقرأ من القاعدة لكلِّ مستلمٍ عند كلِّ إرسال، والتقريرُ يُشغَّل بحقِّه هو، ثم يُفحص ثانيةً حين يفتح الرابط.
 *  - الفترةُ النسبيّةُ تُحسب من يوم الاستحقاق وتُثبَّت في الرابط.
 *  - مصدرٌ يصل ولم يبلغ آخرَ الفترة يُنتظر `WAIT` ساعات: موعدُ منتصف الليل يسبق آخرَ استيرادٍ في يومه. ثم يُقال إنه لم يكتمل،
 *    ولا يُرسل «جاهزٌ» برقمٍ ناقص. ومصدرٌ متوقّفٌ منذ يومٍ لا يُنتظر.
 *  - صفُّ الإرسال والإشعارُ في معاملةٍ واحدة، والصفُّ فريدٌ للدور والمستلم: تشغيلُه مرّتين أو من خادمَين إرسالٌ واحد.
 *  - ما أُوقف أو أُخرج منه مستلمٌ والتشغيلُ جارٍ يُسأل عنه بعد حجز صفِّه، فلا يُرسل.
 *  - من لم يصله يُستخرج عند إغلاق الدور من صفوف الإرسال لا من ذاكرة هذا التشغيل: ما سبق من الدور قد جرى قبله.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Console/Commands/DeliverScheduledReports.php
 */
final class ReportDispatch
{
    public const KIND = 'report';
    public const SENT = 'sent';
    public const INCOMPLETE = 'incomplete';
    public const NO_ACCESS = 'no_access';
    public const FAILED = 'failed';
    public const WAITING = 'waiting';
    public const OWNER_LOST = 'owner_lost';

    /** الحالُ كما تُقال لصاحب الجدولة */
    public const SAYS = [self::SENT => 'وصل', self::INCOMPLETE => 'قيل له إن الرقمَ لم يكتمل', self::NO_ACCESS => 'لم يصله: لا يفتح هذا التقرير', self::FAILED => 'تعذّر الإرسال',
        self::WAITING => 'ينتظر آخرَ أيّام الفترة من المصدر، ويُرسل حين تصل', self::OWNER_LOST => 'توقّفت: لم يعد حسابُك يفتح هذا التقرير'];

    private const TRIES = 3;

    /** كم ساعةً بعد الموعد يُنتظر مصدرٌ يصل */
    private const WAIT = 3;

    /** أُوقفت الجدولةُ بين أن حُسب وأن يُرسل: لا يُسجَّل شيء */
    private const STOPPED = 'stopped';

    private const COUNTS = [self::SENT => 'sent', self::INCOMPLETE => 'incomplete', self::NO_ACCESS => 'withheld'];

    /** سجلُّ ما أُرسل يبقى سنةً وأكثر: يكفي لكلِّ تعويضٍ ولكلِّ سؤال */
    public static function prune(): void
    {
        ReportDelivery::query()->where('created_at', '<', now()->subDays(400))->delete();
    }

    /** @return array{sent: int, incomplete: int, withheld: int, failed: int, stopped: int} */
    public static function run(?CarbonImmutable $now = null, int $seconds = 40): array
    {
        $now ??= now()->toImmutable();
        $until = microtime(true) + $seconds;
        $n = ['sent' => 0, 'incomplete' => 0, 'withheld' => 0, 'failed' => 0, 'stopped' => 0];
        foreach (ReportSchedule::query()->where('active', true)->orderBy('id')->lazyById(100) as $s) {
            /** @var ReportSchedule $s */
            if (microtime(true) > $until) break;
            $turn = Recurrence::turn($s, $now);
            if ($turn === null || $turn['slot'] === $s->last_slot) continue;
            try {
                self::deliver($s, $turn['slot'], $turn['due'], $now, $until, $n);
            } catch (\Throwable $e) {
                report($e);   // جدولةٌ تعثّرت لا تحبس ما بعدها، ودورُها مفتوحٌ للدقيقة التالية
                $n['failed']++;
            }
        }

        return $n;
    }

    /** @param array{sent: int, incomplete: int, withheld: int, failed: int, stopped: int} $n */
    private static function deliver(ReportSchedule $s, string $slot, CarbonImmutable $due, CarbonImmutable $now, float $until, array &$n): void
    {
        $v = $s->report;
        if ($v === null) {
            $s->delete();

            return;
        }
        [$key, $q] = SavedReports::ask($v);
        $owner = User::query()->with('role')->find($s->owner_id);
        if ($owner === null || ! $owner->isActive() || ReportRun::open($owner, $key, $q, null, $due) === null) {
            // تُوقف ولا تُرسل باسم من فقد الحقّ، ولا يُسمّى له ما لم يعد يفتحه. والتحديثُ المشروطُ يجعل الإشعارَ واحداً
            if (ReportSchedule::query()->whereKey($s->id)->where('active', true)->update(['active' => false, 'last_status' => self::OWNER_LOST, 'last_run_at' => now()]) === 1) {
                $n['stopped']++;
                if ($owner?->isActive()) self::tell($owner, 'توقّف إرسالُ ' . SavedReports::unnamed($v) . ': لم يعد حسابُك يفتحه.', route('reportcenter.index', [], false));
            }

            return;
        }

        $done = ReportDelivery::query()->where('schedule_id', $s->id)->where('slot', $slot)->pluck('user_id')->map('strval')->all();
        $failed = [];
        $waiting = false;
        foreach ($s->people()->orderBy('created_at')->orderBy('id')->pluck('user_id')->map('strval')->all() as $id) {
            if (in_array($id, $done, true)) continue;
            if (microtime(true) > $until) return;   // الدورُ لم يُغلق: تُكمله الدقيقةُ التالية
            try {
                $status = self::one($s, $v, $slot, $due, $now, $id);
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $id;
                $n['failed']++;
                continue;
            }
            if ($status === self::STOPPED) return;
            if ($status === self::WAITING) $waiting = true;
            if (isset(self::COUNTS[$status])) $n[self::COUNTS[$status]]++;
        }
        if ($failed !== [] && $s->failures + 1 < self::TRIES) {
            $s->update(['failures' => $s->failures + 1, 'last_run_at' => now(), 'last_status' => self::FAILED]);

            return;
        }
        // انتهت محاولاتُه فيُسجَّل الآن: لا تُعاد كلَّ دقيقةٍ ما دام غيرُه ينتظر المصدر
        foreach ($failed as $id) self::record($s, $slot, $id, self::FAILED);
        if ($waiting) {   // ولمن ينتظر محاولاتُه كاملةً حين يصل مصدرُه
            $s->fill(['last_status' => self::WAITING, 'failures' => 0]);
            if ($s->isDirty()) $s->save();

            return;
        }
        self::close($s, $v, $owner, $slot);
    }

    /** @return string|null الحالُ، أو null: سبق إليه تشغيلٌ آخر، أو أُخرج من القائمة */
    private static function one(ReportSchedule $s, SavedView $v, string $slot, CarbonImmutable $due, CarbonImmutable $now, string $userId): ?string
    {
        [$key, $q] = SavedReports::ask($v);
        $u = User::query()->with('role')->find($userId);
        $run = $u === null || ! $u->isActive() ? null : ReportRun::open($u, $key, $q, null, $due);
        if ($run !== null && self::waits($run->awaits(), $due, $now)) return self::WAITING;
        $status = match (true) {
            $run === null || $run->denied() => self::NO_ACCESS,
            $run->ok() && $run->answer()['complete'] => self::SENT,
            default => self::INCOMPLETE,
        };

        return DB::transaction(function () use ($s, $v, $slot, $userId, $u, $run, $status) {
            if (! ReportSchedule::query()->whereKey($s->id)->lockForUpdate()->value('active')) return self::STOPPED;
            if (ReportScheduleUser::query()->where('schedule_id', $s->id)->where('user_id', $userId)->lockForUpdate()->value('id') === null) return null;
            if (! self::record($s, $slot, $userId, $status)) return null;
            if ($status !== self::NO_ACCESS && $u !== null && $run !== null) {
                self::tell($u, "تقرير «{$v->name}» " . match (true) {
                    $status === self::SENT => "جاهز: {$run->def->title}، {$run->when()}.",
                    $run->ok() => 'لم يكتمل: مصدرُه لم يصل كاملاً لهذه الفترة، فلا يُعتمد رقمُه بعد.',
                    default => "لم يكتمل: {$run->answer()['reason']}.",
                }, $run->def->url($run->filters->link(), false));
            }

            return $status;
        });
    }

    /** ما زال يصل (آخرُه في يومٍ مضى أو أقلّ)، ولم يمضِ على الموعد ما لا يُنتظر بعده */
    private static function waits(?string $through, CarbonImmutable $due, CarbonImmutable $now): bool
    {
        return $through !== null && $now->lessThan($due->addHours(self::WAIT)) && CarbonImmutable::parse($through)->greaterThan($now->subDay());
    }

    /** يُغلق الدورُ مرّةً: حالُ كلِّ مستلمٍ في صفِّه، ومن تغيّرت حالُه إلى «لم يصله» يُقال لصاحبها، مرّةً لا كلَّ صباح */
    private static function close(ReportSchedule $s, SavedView $v, User $owner, string $slot): void
    {
        DB::transaction(function () use ($s, $v, $owner, $slot) {
            $got = ReportDelivery::query()->where('schedule_id', $s->id)->where('slot', $slot)->pluck('status', 'user_id')->all();
            $won = ReportSchedule::query()->whereKey($s->id)->where(fn ($q) => $q->whereNull('last_slot')->orWhere('last_slot', '!=', $slot))
                ->update(['last_slot' => $slot, 'failures' => 0, 'last_run_at' => now(), 'last_status' => in_array(self::FAILED, $got, true) ? self::FAILED : self::SENT]);
            if ($won !== 1) return;
            $new = [self::NO_ACCESS => [], self::FAILED => []];
            foreach ($s->people()->orderBy('created_at')->orderBy('id')->get() as $p) {
                /** @var ReportScheduleUser $p */
                $status = $got[$p->user_id] ?? null;
                if ($status === null || $status === $p->last_status) continue;
                if (isset($new[$status])) $new[$status][] = (string) $p->user_id;
                $p->update(['last_status' => $status]);
            }
            foreach ([self::NO_ACCESS => 'لم يصل إلى %s: لا يفتحه بحقوقه الآن.', self::FAILED => 'تعذّر إرسالُه إلى %s بعد ' . self::TRIES . ' محاولات. والموعدُ القادم كما هو.'] as $status => $text) {
                if ($new[$status] === []) continue;
                $names = User::withTrashed()->whereIn('id', $new[$status])->orderBy('name')->orderBy('id')->pluck('name')->implode('، ');
                self::tell($owner, "تقريرُ «{$v->name}» " . sprintf($text, $names), self::plan($v));
            }
        });
    }

    /** @return bool false = له صفٌّ في هذا الدور من قبل */
    private static function record(ReportSchedule $s, string $slot, string $userId, string $status): bool
    {
        return DB::table('report_deliveries')->insertOrIgnore(['id' => (string) Str::uuid(), 'schedule_id' => $s->id, 'slot' => $slot, 'user_id' => $userId, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]) > 0;
    }

    /** موعدُه في مركز التقارير. ويحمل الرابطُ أيَّ تقريرٍ هو ولأيِّ شركة، فيُطوى نصُّ الإشعار إن سُحبا (`NotificationLink`) */
    private static function plan(SavedView $v): string
    {
        [$key, $q] = SavedReports::ask($v);

        return route('reportcenter.index', ['plan' => $v->id, 'report' => $key, 'company' => $q['company'] ?? ''], false);
    }

    private static function tell(User $u, string $text, string $link): void
    {
        HubNotification::create(['user_id' => $u->id, 'kind' => self::KIND, 'text' => $text, 'link' => $link, 'read' => false, 'created_at' => now()]);
    }
}
