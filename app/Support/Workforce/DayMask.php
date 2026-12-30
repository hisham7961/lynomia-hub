<?php

namespace App\Support\Workforce;

use App\Models\Employee;
use App\Models\User;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\Modules\FieldMask;

/**
 * **يومُ الموظّف كما يراه قارئُه** — الحضورُ والإجازةُ والتقرير بعد حجب الحقول عن الدور.
 *
 * المُحلِّل (`DailyWorkCompliance`) يحسب اليومَ كاملاً ويبقى كذلك: تقرؤه الرواتبُ والمهامُّ المجدولة وصاحبُ
 * اليوم. والشاشةُ والواجهةُ والتصديرُ تمرّ بعده من هنا: يُفرَّغ المحجوبُ ومعه ما يُشتقّ منه. فالحالةُ
 * المحتسَبة («حاضر»، «إجازة»، «غياب لعدم التقرير») تُجمع من الثلاثة، فإن حُجب واحدٌ منها حُجبت.
 *
 * وما فُرِّغ يُسمّى في `hid` من الصفّ، كي تكتب الشاشةُ «محجوب» لا «لم يسجّل» ولا صفراً.
 * **ويومُ القارئ نفسِه لا يُحجب عنه.**
 */
final class DayMask
{
    /** جزءُ اليوم ⇒ ما يُحسب منه من حقول */
    private const PARTS = [
        'in' => ['attend' => ['in']],
        'out' => ['attend' => ['out']],
        'hours' => ['attend' => ['hours']],
        'status' => ['attend' => ['status']],
        'leave' => ['leaves' => ['empId', 'from', 'to', 'status']],
        'excuse' => ['leaves' => ['type']],
        'report' => ['updates' => ['workDate']],
        'work' => ['updates' => ['hours']],
        'projects' => ['updates' => ['projectId']],
    ];

    /** عدّادُ الشهر ⇒ الجزءُ الذي يُحجب به */
    private const TOTALS = [
        'present' => 'came', 'workdays' => 'came', 'late' => 'late', 'field' => 'status', 'leave' => 'leave',
        'absent' => 'away', 'unexcused' => 'away', 'off' => 'away', 'scheduled' => 'away', 'missing' => 'verdict', 'absence_report' => 'verdict',
        'missing_out' => 'out', 'invalid_span' => 'span', 'attendance_hours' => 'hours', 'reported' => 'report', 'reported_hours' => 'work',
    ];

    /** @var array<string, true> الأجزاءُ المحجوبة */
    private array $hid = [];
    private string $me;

    public function __construct(?User $user = null)
    {
        $user ??= auth()->user();
        $this->me = (string) ($user?->id ?? '');
        foreach (self::PARTS as $part => $from) foreach ($from as $module => $keys) {
            if (FieldMask::hidden($module, $keys, $user)) $this->hid[$part] = true;
        }
        // صفُّ الحضور نفسُه يقول «في هذا اليوم لهذا الموظّف»: فإن حُجب اليومُ أو الموظّفُ حُجب الحضورُ كلُّه
        if (FieldMask::hidden('attend', ['empId', 'date'], $user)) $this->hid += ['row' => true, 'in' => true, 'out' => true, 'hours' => true, 'status' => true];
        if ($this->hides('report')) $this->hid += ['work' => true, 'projects' => true];
        $also = [
            'came' => $this->hides('in') && $this->hides('status'),       // أحضر؟ يقولها الوقتُ أو الحالة
            'late' => $this->hides('in') || $this->hides('status'),
            'span' => $this->hides('in') || $this->hides('out'),
        ];
        $also['away'] = $also['came'] || $this->hides('leave');           // أغائبٌ هو أم مُجاز؟
        $also['verdict'] = $also['away'] || $this->hides('out') || $this->hides('report');
        foreach ($also as $part => $yes) if ($yes) $this->hid[$part] = true;
    }

    /** أيُحجب هذا الجزءُ عن القارئ؟ والمجاميعُ محجوبةٌ به ولو كان يومُه هو ظاهراً له */
    public function hides(string $part): bool
    {
        return isset($this->hid[$part]);
    }

    /** ما يُكتب موضعَ القيمة: هي، أو «محجوب عن دورك» */
    public function text(string $part, mixed $shown): mixed
    {
        return $this->hides($part) ? FieldMask::TEXT : $shown;
    }

    private function untouched(?Employee $emp): bool
    {
        return ! $this->hid || ($emp !== null && $this->me !== '' && (string) $emp->user_id === $this->me);
    }

    /** يومٌ من `DailyWorkCompliance` بلا المحجوب */
    public function cell(array $c): array
    {
        $c += ['hid' => []];
        if ($this->untouched($c['employee'] ?? null)) return $c;
        $blank = array_filter([
            'row' => ['attendance'],
            'in' => ['time_in'],
            'out' => ['time_out', 'checked_out', 'deadline_at', 'grace_remaining_minutes', 'past_deadline', 'late'],
            'hours' => ['hours'],
            'status' => ['physical'],
            'late' => ['late_arrival'],
            'came' => ['checked_in', 'open_shift'],
            'leave' => ['on_leave', 'excused', 'excuse_type', 'report_required'],
            'excuse' => ['excuse_type'],
            'report' => ['report_submitted', 'report_count', 'submitted_at', 'late', 'needs_review'],
            'work' => ['reported_hours'],
            'projects' => ['has_non_project'],
            'verdict' => ['state', 'effective', 'compliance', 'finalized', 'finalized_at', 'finalized_by', 'finalized_note'],
        ], fn ($part) => $this->hides($part), ARRAY_FILTER_USE_KEY);
        foreach ($blank as $keys) foreach ($keys as $k) $c[$k] = null;

        if ($this->hides('row')) $c['attendances'] = collect();
        if ($this->hides('in') && ! empty($c['open_shift'])) $c['open_shift'] = ['date' => $c['open_shift']['date'], 'time_in' => null, 'since' => null];
        if ($this->hides('projects')) $c['projects'] = [];
        if ($this->hides('report')) $c['review'] = ['pending' => null, 'accepted' => null, 'needs_revision' => null];
        if ($this->hides('status')) [$c['labels']['physical'], $c['tones']['physical']] = [FieldMask::TEXT, ''];
        if ($this->hides('verdict')) {
            $c['reason'] = FieldMask::TEXT;
            $c['verdict_pending'] = false;
            foreach (['compliance', 'effective'] as $k) [$c['labels'][$k], $c['tones'][$k]] = [FieldMask::TEXT, ''];
            // حُجب الحكمُ والتقريرُ ظاهر: يُقال قُدِّم أو لم يُقدَّم، بلا «متأخّر» ولا «غير مطلوب»
            if (! $this->hides('report')) $c['labels']['compliance'] = $c['report_submitted'] ? 'مقدَّم' : 'غيرُ مقدَّم';
        }
        $c['hid'] = $this->hid;

        return $c;
    }

    /** @param array<string, array> $cells @return array<string, array> */
    public function cells(array $cells): array
    {
        return array_map(fn (array $c) => $this->cell($c), $cells);
    }

    /** يومٌ من كشف الشهر (`MonthlyAttendance::sheet`) بلا المحجوب */
    public function day(array $d, Employee $emp): array
    {
        $d += ['hid' => []];
        if ($this->untouched($emp)) return $d;
        // ختمُ يومِ إجازةٍ محجوبةٍ عنه حضورٌ كغيره: لا يقول «محجوب» في يوم الإجازة وحدَه فيفضحها
        if ($d['kind'] === 'leave' && $d['time_in'] && $this->hides('leave')) [$d['kind'], $d['tone'], $d['label']] = ['present', 'ok', $d['physical'] ?? Workday::PRESENT];
        foreach (['in' => 'time_in', 'out' => 'time_out', 'hours' => 'hours', 'row' => 'att_id'] as $part => $k) if ($this->hides($part)) $d[$k] = null;
        foreach (['out' => 'missing_out', 'span' => 'invalid_span', 'late' => 'late'] as $part => $k) if ($this->hides($part)) $d[$k] = false;
        if ($this->hides('verdict')) {
            $d['effective'] = $d['report'] = FieldMask::TEXT;
            $d['effective_key'] = $d['compliance_key'] = $d['state'] = null;
        }
        $came = $d['kind'] === 'present' && ! $this->hides('came');
        if ($came && $this->hides('status')) $d['label'] = Workday::PRESENT;
        if (! $came && $this->hides('away')) {
            // العطلةُ والقادمُ من التقويم لا من السجلّ، وما عداهما يقول «غائب» أو «إجازة»
            $kind = $d['date'] > BusinessDate::today() ? 'future' : (MonthlyAttendance::isWeekend($d['date']) ? 'holiday' : 'hid');
            [$d['kind'], $d['tone'], $d['label']] = [$kind, '', ['future' => '—', 'holiday' => 'عطلة', 'hid' => FieldMask::TEXT][$kind]];
        }
        $d['hid'] = $this->hid;

        return $d;
    }

    /** عدّاداتُ الشهر بلا المحجوب: `null` موضعَ العدد لا صفر */
    public function totals(array $t, ?Employee $emp = null): array
    {
        if ($this->untouched($emp)) return $t;
        // من حضر في يوم إجازةٍ محجوبةٍ عنه يُعدّ حاضراً: عدُّ أيام الختم لا يستثني الإجازة فلا يفضحها
        if ($this->hides('leave')) $t['present'] = $t['workdays'] ?? 0;
        foreach (self::TOTALS as $k => $part) if ($this->hides($part)) $t[$k] = null;

        return $t;
    }

    /**
     * نداءُ اليوم (`DailyWorkCompliance::rollCall`) بلا المحجوب. إن حُجب الحضورُ فلا نداء، وإن حُجبت
     * الإجازاتُ فمن لم يختم يُقال إنّه لم يختم، بلا سببٍ ولا وصفه غائباً.
     */
    public function roll(?array $roll): ?array
    {
        if ($roll === null || ! $this->hid) return $roll;
        if ($this->hides('came')) return null;
        $merge = function (string $to, array $from) use (&$roll): void {
            $all = array_merge(...array_map(fn ($k) => $roll['buckets'][$k] ?? [], $from));
            foreach ($from as $k) unset($roll['buckets'][$k], $roll['n'][$k]);
            usort($all, fn ($x, $y) => strcmp($x['name'], $y['name']));
            [$roll['buckets'][$to], $roll['n'][$to]] = [$all, count($all)];
        };
        if ($this->hides('late')) $merge('present', ['present', 'late']);
        if ($this->hides('leave')) $merge('away', ['leave', 'excused', 'pending', 'not_yet', 'absent']);
        if ($this->hides('verdict')) unset($roll['buckets']['noreport'], $roll['n']['noreport']);

        return $roll;
    }
}
