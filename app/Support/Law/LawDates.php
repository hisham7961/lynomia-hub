<?php

namespace App\Support\Law;

use App\Models\Company;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Law\Facts\FactBook;
use Illuminate\Support\Collection;

/**
 * مواعيدُ الكيان بحكم محرك الالتزامات (`DutyJudge`)، بلا تقويمٍ ثانٍ: ما في سجل الامتثال لشركاته، وما في ملفِّه هو.
 * والسجلاتُ والرخصُ تبقى في سجل الامتثال، ويقرؤها هنا من يقرؤها هناك.
 */
final class LawDates
{
    /** قبل كم يوماً يُقال إنه يقترب */
    public const LEAD = ['director' => 60];

    /** النوعُ في سجل الامتثال الذي تُعرف منه الرخصُ التجارية */
    public const LICENCE = 'ترخيص تجاري';

    /**
     * ما فات أو اقترب، والأقدمُ أولاً.
     *
     * @param  ?list<array<string, mixed>>  $kept  ما في سجل الامتثال لشركاته (`registrations`)
     * @return list<array<string, mixed>>
     */
    public static function near(LegalEntity $e, bool $private, ?array $kept): array
    {
        $out = array_values(array_filter([...self::terms($e, $private), ...$kept ?? []], fn (array $d) => in_array($d['state'], [DutyJudge::LATE, DutyJudge::SOON], true) || ($d['near'] ?? false)));
        usort($out, fn (array $a, array $b) => [$a['deadline'] ?? '9999', $a['key']] <=> [$b['deadline'] ?? '9999', $b['key']]);

        return $out;
    }

    /** نهايةُ ولاية المديرين القائمين اليوم @return list<array<string, mixed>> */
    public static function terms(LegalEntity $e, bool $private): array
    {
        if (! $private) return [];

        return FactBook::on($e, today()->toDateString(), true)->where('fact_key', 'director')->filter(fn (LegalEntityFact $f) => isset($f->said()['term_ends_on']))
            ->map(fn (LegalEntityFact $f) => self::term($e, $f))->values()->all();
    }

    /** @return array<string, mixed> */
    public static function term(LegalEntity $e, LegalEntityFact $f): array
    {
        $j = DutyJudge::date($f->said()['term_ends_on'], self::LEAD['director']);

        return ['key' => 'law:' . $f->id, 'title' => 'ولاية ' . ($f->said()['name'] ?? ''), 'kind' => 'نهاية ولاية', 'authority' => null, 'url' => route('law.entity', $e->id) . '#director',
            'why' => $j['state'] === DutyJudge::LATE ? 'انتهت الولاية ولم يُكتب ما بعدها' : ''] + $j;
    }

    /**
     * ما في سجل الامتثال لهذه الشركات كما يقرؤه هذا الحساب، بحكم الدليل حيث فُعِّل وبالموعد المكتوب حيث لم يُفعَّل.
     *
     * @param  Collection<int, Company>  $companies
     * @return ?list<array<string, mixed>> null لمن لا يقرأ السجل
     */
    public static function registrations(User $u, Collection $companies): ?array
    {
        if (! hub_can($u, 'compliance', 'v')) return null;
        $ids = $companies->pluck('id')->map('strval')->all();
        $judged = DutyBook::companies($u, $ids);
        $out = [];
        foreach ($judged as $id) foreach (DutyBook::forReader($u, $id) as $d) if ($d['module'] === 'compliance') $out[] = $d + ['url' => route('m.show', ['compliance', $d['id']])];
        $hide = fn (string $f) => hub_field_mode($u, 'compliance', $f) === 'hide';
        foreach (hub_read('compliance', $u)?->whereIn('company_id', array_diff($ids, $judged))->orderBy('id')->get() ?? [] as $r) {
            $day = $hide('due') || blank($r->due) ? null : substr((string) $r->due, 0, 10);
            $out[] = ['key' => 'compliance:' . $r->id, 'title' => $hide('title') ? 'التزامٌ عنوانُه محجوبٌ عنك' : (string) $r->title, 'kind' => $hide('kind') ? null : $r->kind, 'authority' => $hide('authority') ? null : $r->authority,
                'url' => route('m.show', ['compliance', $r->id])] + match (true) {
                    ! $hide('status') && in_array($r->status, DutyJudge::OUT, true) => ['state' => DutyJudge::CLOSED, 'deadline' => null, 'days' => null, 'near' => false, 'why' => "كُتب «{$r->status}»"],
                    $day === null => ['state' => DutyJudge::UNKNOWN, 'deadline' => null, 'days' => null, 'near' => false, 'why' => $hide('due') ? 'موعدُه محجوبٌ عنك' : 'لا موعدَ مكتوباً له'],
                    default => ($j = DutyJudge::date($day, (int) (config('hub_compliance')[$r->kind]['lead'] ?? 30))) + ['why' => $j['state'] === DutyJudge::LATE ? 'فات موعدُه المكتوب' : ''],
                };
        }

        return $out;
    }
}
