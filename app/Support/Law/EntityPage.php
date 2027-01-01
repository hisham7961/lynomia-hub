<?php

namespace App\Support\Law;

use App\Models\Company;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\FactKey;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\Facts\FactSource;
use App\Support\Law\Facts\Ownership;
use Illuminate\Support\Collection;

/** ما يُقرأ في صفحة الكيان، وصفحةِ حقائق الشركة، وقائمةِ الكيانات. الشاشةُ والجوالُ يقرآن هنا */
final class EntityPage
{
    /** الكياناتُ التي يصلها، والشركاتُ المفعَّلةُ التي لم يُكتب لها كيانٌ بعد @return array<string, mixed> */
    public static function index(User $u): array
    {
        $rows = EntityScope::query($u)->with(['links' => fn ($q) => $q->whereIn('state', ['proposed', 'verified'])->orderBy('created_at')->orderBy('id')])->orderByRaw('coalesce(name_ar, name_en)')->orderBy('id')->get()->toBase();
        $names = self::companyNames($u, $rows->flatMap(fn (LegalEntity $e) => $e->links->pluck('company_id')));
        $mine = EntityScope::companyIds($u);
        $live = LegalEntityCompany::whereIn('live_key', $mine)->orderBy('id')->pluck('state', 'live_key');

        return ['entities' => $rows, 'companies' => $names, 'without' => array_intersect_key(self::companyNames($u, collect($mine)), array_flip(array_diff($mine, $live->keys()->all()))),
            'waiting' => count(array_filter($live->all(), fn (string $s) => $s === 'proposed')), 'mayCreate' => EntityScope::mayCreate($u)];
    }

    /** @return array<string, mixed> */
    public static function file(User $u, LegalEntity $e, string $day): array
    {
        $today = today()->toDateString();
        $private = EntityScope::seesPrivate($u, $e);
        $then = EntityDesk::on($e, $day);
        $facts = FactBook::on($e, $day, $private);
        $companies = EntityScope::companies($u, $e);
        $kept = LawDates::registrations($u, $companies['rows']);
        $cases = $day === $today ? CasePage::ofCompanies($u, $companies['rows']) : null;
        $letters = $day === $today ? LetterPage::ofCompanies($u, $companies['rows']) : null;
        $proposed = FactBook::proposed($e, $private);
        $licences = $kept === null || $day !== $today ? null : array_values(array_filter($kept, fn (array $d) => $d['kind'] === LawDates::LICENCE));
        // الأسوأُ حالاً أولاً، ثم الأقربُ موعداً
        $rank = array_flip(array_keys(DutyJudge::STATES));
        if ($kept !== null) usort($kept, fn (array $a, array $b) => [$rank[$a['state']], $a['deadline'] ?? '9999', $a['key']] <=> [$rank[$b['state']], $b['deadline'] ?? '9999', $b['key']]);

        return ['e' => $e, 'then' => $then, 'day' => $day, 'isPast' => $day !== $today, 'hidden' => EntityScope::hidden($u), 'private' => $private, 'rows' => self::rows($facts), 'proposed' => $proposed,
            'after' => $day === $today ? FactBook::after($e, $day, $private) : collect(), 'sources' => FactSource::said($u, [...$facts, ...$proposed]), 'companies' => $companies,
            'names' => self::companyNames($u, $companies['rows']->pluck('id')), 'links' => $e->verified()->orderBy('id')->pluck('id', 'company_id')->all(),
            'differences' => $day === $today ? array_filter($companies['rows']->mapWithKeys(fn (Company $c) => [(string) $c->id => EntityDesk::differences($u, $e, $c)])->all()) : [],
            'kept' => $kept, 'cases' => $cases, 'letters' => $letters, 'acts' => $day === $today ? ActPage::ofCompanies($u, $companies['rows']) : null,
            'near' => $day === $today ? LawDates::near($e, $private, $kept, [...$cases['dates'] ?? [], ...$letters['dates'] ?? []]) : [], 'ownership' => $private ? Ownership::of($facts->where('fact_key', 'shareholder')) : null, 'holders' => self::holders($u, $facts),
            'course' => self::course($e, $day, $private),
            'gaps' => Gaps::of($u, $then, $facts, $proposed, $private, $licences)];
    }

    /** الحقائقُ بنداً بنداً بترتيبٍ واحد، و«ليس له فرع» في بند الفروع @param Collection<int, LegalEntityFact> $facts @return array<string, Collection<int, LegalEntityFact>> */
    private static function rows(Collection $facts): array
    {
        return array_filter(array_merge(array_fill_keys([...FactKey::of('entity'), 'licence'], null), $facts->groupBy(fn (LegalEntityFact $f) => $f->subject())->all()));
    }

    /**
     * ما تعاقب عليه حتى ذلك اليوم: المناصبُ ومن شغلها، ومراحلُ حياته. وما لم يسبقه شيءٌ يُقرأ في بنده.
     *
     * @return list<array{key: string, title: string, steps: list<array{text: string, from: string, to: ?string, grade: string}>}>
     */
    private static function course(LegalEntity $e, string $day, bool $private): array
    {
        $by = [];
        foreach (FactBook::course($e, $day, $private) as $f) {
            $v = $f->said();
            $office = $f->fact_key === 'office';
            $title = $office ? rtrim(FactShape::headline('office', array_diff_key($v, ['name' => 1])), ': ') : FactKey::many($f->fact_key);
            $by[$f->fact_key . '|' . $title][] = ['text' => $office ? $v['name'] ?? '•••' : (FactShape::headline($f->fact_key, $v) ?: '•••'), 'from' => $f->from(), 'to' => $f->to(), 'grade' => LegalEntityFact::GRADES[$f->provenance]];
        }
        $out = [];
        foreach ($by as $k => $steps) if (count($steps) > 1) $out[] = ['key' => explode('|', $k)[0], 'title' => explode('|', $k, 2)[1], 'steps' => $steps];

        return $out;
    }

    /** الاقتراحاتُ التي تنتظر من يتحقّق، بما يُقابَل فيها @return list<array<string, mixed>> */
    public static function waiting(User $u, LegalEntity $e): array
    {
        $out = [];
        $rows = LegalEntityCompany::where('legal_entity_id', $e->id)->where('state', 'proposed')->with('company')->orderBy('created_at')->orderBy('id')->get();
        $names = self::companyNames($u, $rows->pluck('company_id'));
        $who = self::people($rows->pluck('created_by'));
        foreach ($rows as $l) {
            $sees = isset($names[$l->company_id]) && $l->company !== null;
            $out[] = ['link' => $l, 'company' => $names[$l->company_id] ?? null, 'theirs' => $sees ? EntityDesk::fromCompany($u, $l->company) : [], 'differences' => $sees ? EntityDesk::differences($u, $e, $l->company) : [],
                'by' => $who[$l->created_by] ?? null, 'why' => LinkDesk::unverifiable($u, $l), 'unknown' => Hands::unknown($l), 'seen' => LinkDesk::seen($l)];
        }

        return $out;
    }

    /** من يصل إليه: بمنحةٍ باسمه أو من شركته، ومن يُعطى @return array<string, mixed> */
    public static function access(User $u, LegalEntity $e): array
    {
        $g = $e->grants()->with('user')->orderByDesc('created_at')->orderByDesc('id')->get();

        return ['grants' => $g, 'who' => self::people([...$g->pluck('granted_by'), ...$g->pluck('revoked_by')]), 'through' => GrantDesk::throughCompanies($e), 'receivers' => GrantDesk::receivers($u, $e), 'mayPrivate' => EntityScope::seesPrivate($u, $e)];
    }

    /** @return array<string, string> شركاتٌ يكتب ملفَّها ولا كيانَ لها بعد */
    public static function linkable(User $u, LegalEntity $e): array
    {
        if ($e->status === 'dissolved' || ! EntityScope::mayWrite($u, $e) || ! hub_can($u, 'companies', EntityScope::WRITE)) return [];
        $mine = EntityScope::companyIds($u);

        return self::companyNames($u, collect(array_diff($mine, LegalEntityCompany::whereIn('live_key', $mine)->orderBy('id')->pluck('live_key')->all())));
    }

    /** ما كُتب في الملفّ ومن كتبه، والأحدثُ أولاً @return list<array<string, mixed>> */
    public static function log(User $u, LegalEntity|Company $of, bool $private): array
    {
        $rows = FactBook::history($of, $private);
        $links = $of instanceof LegalEntity ? $of->links()->orderByDesc('created_at')->orderByDesc('id')->get() : collect();
        $who = self::people([...$rows->pluck('created_by'), ...$rows->pluck('verified_by'), ...$rows->pluck('closed_by'), ...$links->pluck('created_by'), ...$links->pluck('verified_by'), ...$links->pluck('ended_by')]);
        $names = self::companyNames($u, $links->pluck('company_id'));
        $hidden = array_flip(EntityScope::hidden($u));
        $out = [];
        foreach ($rows as $f) {
            $was = $f->fact_key === FactKey::WAS;
            $said = $was ? array_diff_key($f->said(), $hidden) : $f->said();
            $out[] = ['at' => $f->created_at, 'by' => $who[$f->created_by] ?? null, 'what' => $was ? 'الاسم والأرقام قبل التغيير' : FactKey::label($f->fact_key),
                'text' => $was ? implode('، ', array_map(fn ($x, $k) => EntityDesk::SAYS[$k] . ': ' . EntityDesk::say($k, $x), $said, array_keys($said))) : FactShape::headline($f->fact_key, $said),
                'from' => $f->from(), 'to' => $f->to(), 'state' => match (true) {
                    $f->withdrawn_at !== null => $f->superseded_by_id !== null ? 'صُحِّحت' : 'سُحبت',
                    $f->provenance === LegalEntityFact::PROPOSED => LegalEntityFact::GRADES['proposed'],
                    default => LegalEntityFact::GRADES[$f->provenance],
                }, 'note' => $f->closing_note, 'closed_by' => $f->closing_note !== null ? $who[$f->closed_by] ?? null : null, 'verified_by' => $who[$f->verified_by] ?? null];
        }
        foreach ($links as $l) $out[] = ['at' => $l->ended_at ?? $l->verified_at ?? $l->created_at, 'by' => $who[$l->ended_by ?? $l->verified_by ?? $l->created_by] ?? null, 'what' => 'الربط بشركة', 'text' => $names[$l->company_id] ?? 'شركةٌ لا تظهر لحسابك',
            'from' => null, 'to' => null, 'state' => LegalEntityCompany::STATES[$l->state], 'note' => $l->end_reason, 'closed_by' => null, 'verified_by' => null];
        usort($out, fn (array $a, array $b) => (string) $b['at'] <=> (string) $a['at']);

        return $out;
    }

    /** ملفُّ الشركة المؤرَّخ @return array<string, mixed> */
    public static function company(User $u, Company $c, string $day): array
    {
        $private = EntityScope::seesPrivateOf($u, $c);
        $facts = FactBook::on($c, $day, $private);

        return ['c' => $c, 'day' => $day, 'isPast' => $day !== today()->toDateString(), 'private' => $private, 'facts' => $facts->groupBy('fact_key'), 'sources' => FactSource::said($u, $facts), 'after' => FactBook::after($c, $day, $private),
            'mayWrite' => EntityScope::writesOf($u, $c), 'name' => self::companyNames($u, collect([(string) $c->id]))[(string) $c->id] ?? 'الشركة'];
    }

    /** اللوحُ في صفحة الشركة، أو null حيث لا يُعرض شيء @return array<string, mixed>|null */
    public static function panel(?User $u, string $companyId): ?array
    {
        if ($u === null || hub_is_client($u) || ! \App\Support\Platform\CompanyFeatures::on(EntityScope::FEATURE, $companyId)) return null;
        $e = EntityScope::forCompany($u, $companyId);
        $reads = EntityScope::onCompany($u, $companyId);
        if ($e === null && ! $reads) return null;
        $out = ['company' => $companyId, 'e' => $e, 'reads' => $reads, 'mayStart' => ! EntityScope::isQueued($u) && EntityScope::onCompany($u, $companyId, EntityScope::WRITE), 'waiting' => null];
        if ($e === null) {
            // الاقتراحُ لا يفتح الملفَّ: يُقال إنه ينتظر، ولا يُسمّى الكيانُ لمن لا يصله
            $l = LegalEntityCompany::where('live_key', $companyId)->orderBy('id')->get()->get(0);

            return ['waiting' => $l === null ? null : ['id' => (string) $l->legal_entity_id, 'reaches' => EntityScope::reaches($u, (string) $l->legal_entity_id)]] + $out;
        }
        $p = self::file($u, $e, today()->toDateString());

        return $out + ['hidden' => $p['hidden'], 'near' => $p['near'], 'counts' => Gaps::counts($p['gaps']), 'differences' => $p['differences'][$companyId] ?? []];
    }

    /** الكيانُ المالكُ المسجَّلُ عندنا، باسمه لمن يصله @param Collection<int, LegalEntityFact> $facts @return array<string, string> */
    private static function holders(User $u, Collection $facts): array
    {
        $ids = $facts->map(fn (LegalEntityFact $f) => $f->said()['holder_entity_id'] ?? null)->filter()->unique()->values()->all();

        return $ids === [] ? [] : EntityScope::query($u)->whereIn('id', $ids)->orderBy('id')->get()->mapWithKeys(fn (LegalEntity $e) => [(string) $e->id => EntityScope::name($u, $e)])->all();
    }

    /** أسماءُ الشركات التي يقرؤها هذا الحساب @param Collection<int, mixed> $ids @return array<string, string> */
    public static function companyNames(User $u, Collection $ids): array
    {
        if (! hub_can($u, 'companies', 'v')) return [];
        $masked = hub_field_mode($u, 'companies', 'nameAr') === 'hide';

        return hub_scope(Company::whereIn('id', $ids->filter()->unique()->values()), 'companies', $u)->orderBy('name_ar')->orderBy('id')->get(['id', 'name_ar', 'name_en'])
            ->mapWithKeys(fn (Company $c) => [(string) $c->id => $masked ? 'شركةٌ اسمُها محجوبٌ عنك' : (string) ($c->getAttribute('name_ar') ?: $c->getAttribute('name_en'))])->all();
    }

    /** @param iterable<?string> $ids @return array<string, string> */
    public static function people(iterable $ids): array
    {
        return User::withTrashed()->whereIn('id', collect($ids)->filter()->unique()->values())->orderBy('id')->pluck('name', 'id')->map('strval')->all();
    }
}
