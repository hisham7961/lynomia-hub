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

    /** ما يُحكم به محجوبٌ عن القارئ: لا يُقال له الحكم */
    public const WITHHELD = 'موعدُه أو حالتُه محجوبٌ عنك';

    /** الوحدةُ ⇒ جدولُها وأعمدةُ ما يُقرأ منه */
    public const SOURCES = [
        'compliance' => ['table' => 'compliance_items', 'kind' => 'kind', 'authority' => 'authority', 'file' => 'att_id'],
        'obligations' => ['table' => 'contract_obligations', 'kind' => null, 'authority' => null, 'file' => null],
    ];

    /** ما يغيّر الحكمَ غيرُ جدوليه: لختم الشاشات المخبوءة التي تقرأ منه */
    public const TABLES = ['evidence_links', 'attachments', 'documents', 'contracts', 'ip_assets', 'fin_documents', 'company_features', 'work_calendars', 'work_days_off', 'work_years', 'projects', 'roles', 'document_access_rules'];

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
            $out = [...$out, ...self::judged($module, $rows, $cal)];
        }

        return self::sorted(self::shown($u, $out));
    }

    /** التزامٌ واحدٌ بحكمه، أو null إن لم تكن شركتُه مفعَّلة @return array<string, mixed>|null */
    public static function one(User $u, string $module, object $row): ?array
    {
        $company = (string) ($row->company_id ?? '');
        if (! isset(self::SOURCES[$module]) || $company === '' || self::companies($u, [$company]) === []) return null;

        return self::shown($u, self::judged($module, collect([$row]), WorkDays::forCompany($company)))[0];
    }

    /**
     * أحكامُ هذه الصفوف لقائمةٍ أو لوحةٍ غيرِ شاشة الامتثال: المفعَّلةُ شركتُها وحدَها، وما عداها يبقى على ما كُتب فيه.
     * وبلا قارئٍ لما لا قارئَ له (الأتمتةُ والرادار).
     *
     * @param  iterable<object>  $rows  صفوفٌ كاملةٌ من جدول الوحدة، منطَّقةٌ من قبل
     * @return array<string, array<string, mixed>> المعرّفُ ⇒ حكمُه
     */
    public static function verdicts(string $module, iterable $rows, ?User $u = null): array
    {
        $by = [];
        foreach ($rows as $r) if (filled($r->company_id ?? null)) $by[(string) $r->company_id][] = $r;
        $on = $by === [] ? [] : ($u === null ? CompanyFeatures::onlyEnabled(self::FEATURE, array_keys($by)) : self::companies($u, array_keys($by)));
        $all = [];
        foreach ($on as $c) $all = [...$all, ...self::judged($module, collect($by[$c]), WorkDays::forCompany($c))];

        return array_column($u === null ? $all : self::shown($u, $all), null, 'id');
    }

    /** حكمُ كلِّ التزامات الشركات المفعَّلة ممّا يراه هذا القارئ، وبلا قارئٍ كلُّها @return list<array<string, mixed>> */
    public static function everywhere(string $module, ?User $u, ?string $owner = null): array
    {
        return self::sorted(array_values(self::verdicts($module, self::within($module, $u, $owner), $u)));
    }

    /**
     * ما ثبت بدليله أو خرج من المتابعة ممّا يقع في نطاق هذا القارئ، ليُحذف ممّا بقي مستحقّاً على موعده المكتوب. معرّفاتٌ بلا
     * حكمٍ يُقال: من حُجبت عنه الدوريّةُ يراه `WITHHELD`، ولا يعود له مستحقّاً ما أُنجز.
     *
     * @return list<string>
     */
    public static function settled(string $module, ?User $u, ?string $owner = null): array
    {
        return array_keys(array_filter(self::verdicts($module, self::within($module, $u, $owner)), fn (array $d) => in_array($d['state'], [DutyJudge::OK, DutyJudge::CLOSED], true)));
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private static function within(string $module, ?User $u, ?string $owner = null)
    {
        $on = self::on($module, $u);
        if ($on === []) return collect();
        $q = DB::table(self::SOURCES[$module]['table'])->whereNull('deleted_at')->whereIn('company_id', $on)->when($owner !== null, fn ($w) => $w->where('owner_id', $owner))->orderBy('id');

        return ($u === null ? $q : hub_scope($q, $module, $u))->get();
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

    /** @return list<string> */
    private static function on(string $module, ?User $u): array
    {
        return $u === null ? CompanyFeatures::onlyEnabled(self::FEATURE) : (hub_can($u, $module, 'v') ? self::companies($u) : []);
    }

    /**
     * ما بقي على موعده المكتوب: الاستعلامُ القائمُ نفسُه بلا الشركات المفعَّلة، فتلك من `everywhere`.
     *
     * @template Q of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     * @param  Q  $q
     * @return Q
     */
    public static function unjudged($q, string $module, ?User $u)
    {
        $on = self::on($module, $u);
        if ($on !== []) $q->where(fn ($w) => $w->whereNull('company_id')->orWhereNotIn('company_id', $on));

        return $q;
    }

    /** بلا ما حُجب من حقول السجلّ، ولا تاريخِ دليلٍ لا يراه القارئ @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private static function shown(User $u, array $rows): array
    {
        $dark = Proof::hiddenFrom($u, array_values(array_filter(array_column($rows, 'by'))));

        return array_map(function (array $d) use ($u, $dark) {
            if (isset($dark[(string) $d['by']])) {
                if ($d['deadline'] !== $d['due']) $d = ['deadline' => null, 'days' => null] + $d;
                $d['why'] = match ($d['state']) {
                    DutyJudge::OK, DutyJudge::SOON => 'له دليلٌ سارٍ لا يظهر لحسابك',
                    DutyJudge::LATE => 'انتهى دليلُه ولم يُجدَّد',
                    default => 'له دليلٌ لا يظهر لحسابك ولم يعد قائماً',
                };
            }

            return array_diff_key(self::masked($u, $d), ['by' => 1]);
        }, $rows);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private static function masked(User $u, array $d): array
    {
        $hide = fn (string $f) => hub_field_mode($u, $d['module'], $f) === 'hide';
        // والحكمُ من الموعد وممّا كُتب في حالته: «ملتزم» لمن لا يراهما يُطمئنه بلا سببٍ يُقال، و«متأخر» و«خارج المتابعة» يكشفان ما حُجب
        $gone = ['state' => DutyJudge::WITHHELD, 'near' => false, 'claim' => null];
        if ($hide('due') || $hide('everyMonths')) {
            $d = ['due' => null, 'every' => null, 'deadline' => null, 'days' => null, 'near' => false, 'notes' => []] + $d;
            if ($d['state'] !== DutyJudge::CLOSED) $d = $gone + ['why' => 'موعدُه محجوبٌ عنك'] + $d;   // وما أخرجه صاحبُه لا موعدَ في حكمه
        }
        if ($hide('status')) $d = $gone + ['why' => self::WITHHELD, 'written' => null] + $d;
        foreach (['ownerId' => 'owner_id', 'authority' => 'authority', 'source' => 'source', 'kind' => 'kind'] as $f => $k) if ($hide($f)) $d[$k] = null;
        $d['owner_hidden'] = $hide('ownerId');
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
