<?php

namespace App\Support\Insights\Duties;

use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;

/**
 * **التزاماتُ شركةٍ محكومٌ فيها** — من سجلّيها القائمين: `compliance` (النظاميّ) و`obligations` (ما تعهّدت به في عقد).
 * الشاشةُ والجوالُ والرصدُ و«اسأل Hub» يقرؤون هنا، فلا رقمان لسؤالٍ واحد.
 */
final class DutyBook
{
    public const FEATURE = 'compliance.evidence';

    /** الوحدةُ ⇒ جدولُها وأعمدةُ ما يُقرأ منه */
    public const SOURCES = [
        'compliance' => ['table' => 'compliance_items', 'kind' => 'kind', 'authority' => 'authority', 'file' => 'att_id'],
        'obligations' => ['table' => 'contract_obligations', 'kind' => null, 'authority' => null, 'file' => null],
    ];

    /** @return list<string> شركاتٌ مفعَّلةٌ يقرأ هذا المستخدمُ التزاماتِها @param list<string>|null $only */
    public static function companies(?User $u, ?array $only = null): array
    {
        if ($u === null || hub_is_client($u) || array_filter(array_keys(self::SOURCES), fn (string $m) => hub_can($u, $m, 'v')) === []) return [];
        $mine = hub_company_ids($u);

        return CompanyFeatures::onlyEnabled(self::FEATURE, $only === null ? $mine : ($mine === null ? $only : array_values(array_intersect($only, $mine))));
    }

    /**
     * كلُّ التزامات الشركة بحكمها، بلا قارئ: للرصد ولمن يصفّيها بعده.
     *
     * @return list<array<string, mixed>>
     */
    public static function forCompany(string $companyId): array
    {
        $out = [];
        $cal = WorkDays::forCompany($companyId);
        foreach (self::SOURCES as $module => $s) {
            $rows = DB::table($s['table'])->whereNull('deleted_at')->where('company_id', $companyId)->orderBy('id')->get();
            $out = [...$out, ...self::judged($module, $rows, $cal)];
        }

        return self::sorted($out);
    }

    /** ما يراه هذا القارئُ منها، بلا الحقول المحجوبة عنه @return list<array<string, mixed>> */
    public static function forReader(User $u, string $companyId): array
    {
        if (self::companies($u, [$companyId]) === []) return [];
        $out = [];
        $cal = WorkDays::forCompany($companyId);
        foreach (self::SOURCES as $module => $s) {
            if (! hub_can($u, $module, 'v')) continue;
            $rows = hub_scope(DB::table($s['table'])->whereNull('deleted_at'), $module, $u)->where('company_id', $companyId)->orderBy('id')->get();
            $out = [...$out, ...array_map(fn (array $d) => self::masked($u, $d), self::judged($module, $rows, $cal))];
        }

        return self::sorted($out);
    }

    /** التزامٌ واحدٌ بحكمه، أو null إن لم تكن شركتُه مفعَّلة @return array<string, mixed>|null */
    public static function one(User $u, string $module, object $row): ?array
    {
        $company = (string) ($row->company_id ?? '');
        if (! isset(self::SOURCES[$module]) || $company === '' || self::companies($u, [$company]) === []) return null;

        return self::masked($u, self::judged($module, collect([$row]), WorkDays::forCompany($company))[0]);
    }

    /** @param \Illuminate\Support\Collection<int, object> $rows @return list<array<string, mixed>> */
    private static function judged(string $module, $rows, WorkDays $cal): array
    {
        $s = self::SOURCES[$module];
        $kinds = (array) config('hub_compliance', []);
        $proofs = Proof::of($module, $rows->pluck('id')->map('strval')->all());
        $day = fn ($v) => filled($v) ? substr((string) ($v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v), 0, 10) : null;
        $out = [];
        foreach ($rows as $r) {
            $kind = $s['kind'] ? (string) ($r->{$s['kind']} ?? '') : 'التزام في عقد';
            $mine = $proofs[(string) $r->id];
            $j = DutyJudge::judge(['due' => $day($r->due), 'every' => $r->every_months === null ? null : (int) $r->every_months, 'claim' => $r->status, 'lead' => (int) ($kinds[$kind]['lead'] ?? 30)], $mine, $cal);
            if ($s['file'] && filled($r->{$s['file']} ?? null) && $mine === []) $j['notes'][] = 'في السجلّ ملفٌّ بلا تاريخ سريان. أسنده دليلاً بتاريخه ليُعتدّ به';
            $out[] = ['key' => $module . ':' . $r->id, 'module' => $module, 'id' => (string) $r->id, 'title' => (string) $r->title, 'kind' => $kind ?: 'غير مصنّف',
                'authority' => $s['authority'] ? ($r->{$s['authority']} ?: null) : null, 'due' => $day($r->due), 'every' => $r->every_months === null ? null : (int) $r->every_months,
                'owner_id' => $r->owner_id ?: null, 'source' => $r->source ?: null, 'written' => $r->status ?: null, 'proofs' => count($mine), 'impact' => $kinds[$kind]['impact'] ?? null] + $j;
        }

        return $out;
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private static function masked(User $u, array $d): array
    {
        $hide = fn (string $f) => hub_field_mode($u, $d['module'], $f) === 'hide';
        if ($hide('due') || $hide('everyMonths')) $d = ['due' => null, 'every' => null, 'deadline' => null, 'days' => null, 'why' => 'موعدُه محجوبٌ عنك', 'notes' => []] + $d;
        if ($hide('status')) $d = ['written' => null, 'claim' => null] + $d;
        if ($hide('status') && $d['state'] === DutyJudge::CLOSED) $d['why'] = 'أخرجه صاحبُه من المتابعة';
        foreach (['ownerId' => 'owner_id', 'authority' => 'authority', 'source' => 'source', 'kind' => 'kind'] as $f => $k) if ($hide($f)) $d[$k] = null;
        if ($hide('kind')) $d['impact'] = null;
        if ($hide('title')) $d['title'] = 'التزامٌ عنوانُه محجوبٌ عنك';

        return $d;
    }

    /** المتأخّرُ أوّلاً ثم الأقربُ موعداً @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private static function sorted(array $rows): array
    {
        $rank = array_flip(array_keys(DutyJudge::STATES));
        usort($rows, fn (array $a, array $b) => [$rank[$a['state']], $a['deadline'] ?? '9999', $a['key']] <=> [$rank[$b['state']], $b['deadline'] ?? '9999', $b['key']]);

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows @return array<string, int> */
    public static function counts(array $rows): array
    {
        return array_merge(array_fill_keys(array_keys(DutyJudge::STATES), 0), array_count_values(array_column($rows, 'state')));
    }
}
