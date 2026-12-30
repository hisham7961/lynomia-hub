<?php

namespace App\Support\Reports\Schedule;

use App\Models\HubNotification;
use App\Models\ReportDelivery;
use App\Models\ReportSchedule;
use App\Models\SavedView;
use App\Models\User;
use App\Support\Reports\ReportRun;
use App\Support\Reports\SavedReports;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **إرسالُ ما حان من التقارير المجدولة** — إشعارٌ داخل Hub ورابط، بلا رقمٍ في النصّ ولا مرفق.
 *
 *  - الحقُّ يُقرأ من القاعدة لكلِّ مستلمٍ عند كلِّ إرسال، والتقريرُ يُشغَّل بحقِّه هو، ثم يُفحص ثانيةً حين يفتح الرابط.
 *  - الفترةُ النسبيّةُ تُحسب من يوم الاستحقاق وتُثبَّت في الرابط.
 *  - مصدرٌ لم يكتمل يُقال، ولا يُرسل «جاهزٌ» برقمٍ ناقص.
 *  - صفُّ الإرسال والإشعارُ في معاملةٍ واحدة، والصفُّ فريدٌ للدور والمستلم: تشغيلُه مرّتين أو من خادمَين إرسالٌ واحد.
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
    public const OWNER_LOST = 'owner_lost';

    /** الحالُ كما تُقال لصاحب الجدولة */
    public const SAYS = [self::SENT => 'وصل', self::INCOMPLETE => 'قيل له إن المصدرَ لم يكتمل', self::NO_ACCESS => 'لم يصله: لا يفتح هذا التقرير', self::FAILED => 'تعذّر الإرسال',
        self::OWNER_LOST => 'توقّفت: لم يعد حسابُك يفتح هذا التقرير'];

    private const TRIES = 3;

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
            self::deliver($s, $turn['slot'], $turn['due'], $until, $n);
        }

        return $n;
    }

    /** @param array{sent: int, incomplete: int, withheld: int, failed: int, stopped: int} $n */
    private static function deliver(ReportSchedule $s, string $slot, CarbonImmutable $due, float $until, array &$n): void
    {
        $v = $s->report;
        if ($v === null) {
            $s->delete();

            return;
        }
        [$key, $q] = SavedReports::ask($v);
        $owner = User::query()->with('role')->find($s->owner_id);
        if ($owner === null || ! $owner->isActive() || ReportRun::open($owner, $key, $q, null, $due) === null) {
            // تُوقف ولا تُرسل باسم من فقد الحقّ. والتحديثُ المشروطُ يجعل الإشعارَ واحداً
            if (ReportSchedule::query()->whereKey($s->id)->where('active', true)->update(['active' => false, 'last_status' => self::OWNER_LOST, 'last_run_at' => now()]) === 1) {
                $n['stopped']++;
                if ($owner?->isActive()) self::tell($owner, "توقّفت جدولةُ «{$v->name}»: لم يعد حسابُك يفتح هذا التقرير.", route('reportcenter.index', [], false));
            }

            return;
        }

        $done = ReportDelivery::query()->where('schedule_id', $s->id)->where('slot', $slot)->pluck('user_id')->map('strval')->all();
        $lost = [];
        $failed = 0;
        foreach ($s->people()->orderBy('created_at')->orderBy('id')->pluck('user_id')->map('strval')->all() as $id) {
            if (in_array($id, $done, true)) continue;
            if (microtime(true) > $until) return;   // الدورُ لم يُغلق: تُكمله الدقيقةُ التالية
            try {
                $status = self::one($s, $v, $key, $q, $slot, $due, $id);
            } catch (\Throwable $e) {
                report($e);
                $failed++;
                $n['failed']++;
                continue;
            }
            if ($status === null) continue;
            $n[[self::SENT => 'sent', self::INCOMPLETE => 'incomplete', self::NO_ACCESS => 'withheld'][$status]]++;
            if ($status === self::NO_ACCESS && self::before($s, $slot, $id) !== self::NO_ACCESS) $lost[] = $id;
        }
        if ($failed > 0 && $s->failures + 1 < self::TRIES) {
            $s->update(['failures' => $s->failures + 1, 'last_run_at' => now(), 'last_status' => self::FAILED]);

            return;
        }
        // مرّةً حين يتغيّر الحال، لا كلَّ صباح
        if ($lost !== []) {
            $names = User::query()->whereIn('id', $lost)->orderBy('name')->orderBy('id')->pluck('name')->implode('، ');
            self::tell($owner, "تقريرُ «{$v->name}» لم يصل إلى {$names}: لا يفتحه بحقوقه الآن.", route('reportcenter.index', [], false));
        }
        $s->update(['last_slot' => $slot, 'failures' => 0, 'last_run_at' => now(), 'last_status' => $failed > 0 ? self::FAILED : self::SENT]);
    }

    /** @param array<string, string> $q @return string|null الحالُ، أو null إن سبق إليه تشغيلٌ آخر */
    private static function one(ReportSchedule $s, SavedView $v, string $key, array $q, string $slot, CarbonImmutable $due, string $userId): ?string
    {
        return DB::transaction(function () use ($s, $v, $key, $q, $slot, $due, $userId) {
            $row = ['id' => (string) \Illuminate\Support\Str::uuid(), 'schedule_id' => $s->id, 'slot' => $slot, 'user_id' => $userId, 'status' => self::NO_ACCESS, 'created_at' => now(), 'updated_at' => now()];
            if (DB::table('report_deliveries')->insertOrIgnore($row) === 0) return null;

            $u = User::query()->with('role')->find($userId);
            $run = $u === null || ! $u->isActive() ? null : ReportRun::open($u, $key, $q, null, $due);
            if ($run === null || $run->denied()) return self::NO_ACCESS;

            $whole = $run->ok() && $run->answer()['complete'];
            $link = $run->def->url($run->filters->link(), false);
            self::tell($u, $whole ? "تقرير «{$v->name}» جاهز: {$run->def->title}، {$run->when()}."
                : "تقرير «{$v->name}» لم يكتمل: مصدرُه لم يصل كاملاً لهذه الفترة، فلا يُعتمد رقمُه بعد.", $link);
            $status = $whole ? self::SENT : self::INCOMPLETE;
            DB::table('report_deliveries')->where('id', $row['id'])->update(['status' => $status, 'updated_at' => now()]);

            return $status;
        });
    }

    private static function before(ReportSchedule $s, string $slot, string $userId): ?string
    {
        return ReportDelivery::query()->where('schedule_id', $s->id)->where('user_id', $userId)->where('slot', '!=', $slot)->orderByDesc('created_at')->orderByDesc('slot')->orderByDesc('id')->value('status');
    }

    private static function tell(User $u, string $text, string $link): void
    {
        HubNotification::create(['user_id' => $u->id, 'kind' => self::KIND, 'text' => $text, 'link' => $link, 'read' => false, 'created_at' => now()]);
    }
}
