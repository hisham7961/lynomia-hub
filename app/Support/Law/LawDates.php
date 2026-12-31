<?php

namespace App\Support\Law;

use App\Models\Company;
use App\Models\LegalCase;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * مواعيدُ الكيان بحكم محرك الالتزامات (`DutyJudge`)، بلا تقويمٍ ثانٍ: ما في سجل الامتثال لشركاته، وما في ملفِّه هو.
 * والسجلاتُ والرخصُ تبقى في سجل الامتثال، ويقرؤها هنا من يقرؤها هناك.
 */
final class LawDates
{
    /** قبل كم يوماً يُقال إنه يقترب */
    public const LEAD = ['director' => 60, 'step' => 14, 'hearing' => 14, 'reply' => 7];

    public const UNNAMED = 'قضيةٌ عنوانُها محجوبٌ عنك';

    public const UNTITLED = 'مراسلةٌ موضوعُها محجوبٌ عنك';

    /** موعدُ القضية ⇒ حقلُه وعمودُه، وما يُقال إن فات، والمطلوبُ قبله */
    private const CASE_DAYS = ['step' => ['stepBy', 'step_by', 'فاتت المهلةُ ولم يُكتب ما جرى', 'أتمّ المطلوبَ قبل يومه'], 'hearing' => ['nextHearing', 'next_hearing', 'مضى يومُ الجلسة ولم يُكتب ما بعدها', 'جهّز ما يلزم لها']];

    /** ولاياتُ المديرين: من الخاصّ، فليست وحدة */
    public const TERMS = 'terms';

    /** أقسامُ ما في الملفِّ من مواعيد */
    public const PARTS = [LegalCase::MODULE, LegalLetter::MODULE, self::TERMS];

    /** النوعُ في سجل الامتثال الذي تُعرف منه الرخصُ التجارية */
    public const LICENCE = 'ترخيص تجاري';

    /**
     * ما فات أو اقترب، والأقدمُ أولاً.
     *
     * @param  ?list<array<string, mixed>>  $kept  ما في سجل الامتثال لشركاته (`registrations`)
     * @param  list<array<string, mixed>>  $others  مواعيدُ قضاياها المفتوحة ومراسلاتِها (`ofCase` و`ofLetter`)
     * @return list<array<string, mixed>>
     */
    public static function near(LegalEntity $e, bool $private, ?array $kept, array $others = []): array
    {
        $out = array_values(array_filter([...self::terms($e, $private), ...$kept ?? [], ...$others], fn (array $d) => in_array($d['state'], [DutyJudge::LATE, DutyJudge::SOON], true) || ($d['near'] ?? false)));
        usort($out, fn (array $a, array $b) => [$a['deadline'] ?? '9999', $a['key']] <=> [$b['deadline'] ?? '9999', $b['key']]);

        return $out;
    }

    /** نهايةُ ولاية المديرين القائمين اليوم @return list<array<string, mixed>> */
    public static function terms(LegalEntity $e, bool $private): array
    {
        return $private ? self::termsOf([$e]) : [];
    }

    /** وما حُلَّ لا ولايةَ فيه تُجدَّد @param iterable<LegalEntity> $entities @return list<array<string, mixed>> */
    private static function termsOf(iterable $entities): array
    {
        $of = collect($entities)->reject(fn (LegalEntity $e) => $e->status === 'dissolved')->keyBy('id');
        $facts = $of->isEmpty() ? [] : LegalEntityFact::whereIn('legal_entity_id', $of->keys()->all())->where('fact_key', 'director')->stated()->onDay(today()->toDateString())->orderBy('id')->get();
        $out = [];
        foreach ($facts as $f) if (isset($f->said()['term_ends_on'])) $out[] = self::term($of[$f->legal_entity_id], $f);

        return $out;
    }

    /** @return array<string, mixed> */
    public static function term(LegalEntity $e, LegalEntityFact $f): array
    {
        $j = DutyJudge::date($f->said()['term_ends_on'], self::LEAD['director']);

        return ['key' => 'law:' . $f->id, 'title' => 'ولاية ' . ($f->said()['name'] ?? ''), 'kind' => 'نهاية ولاية', 'authority' => null, 'url' => route('law.entity', $e->id) . '#director',
            'why' => $j['state'] === DutyJudge::LATE ? 'انتهت الولاية ولم يُكتب ما بعدها' : '', 'act' => 'اكتب تجديدَها أو من بعده', 'module' => 'companies', 'id' => null, 'entity' => (string) $e->id, 'owner_id' => null] + $j;
    }

    /**
     * ما فات أو اقترب في الملف القانوني لهذه الشركات: جلساتُ قضاياها ومهلُها، وردودُ مراسلاتها، ونهاياتُ ولاية مديري كياناتها. بحكم
     * `DutyJudge`، كما يقرؤها هذا الحساب. وبلا حسابٍ للرصد وحدَه (`LawWatch`): مع كلٍّ منها حقولُه (`fields`) فلا يُكتب إلا لمن يقرؤها.
     *
     * @param  ?list<string>  $companies  null: كلُّ ما يصله هذا الحساب
     * @param  list<string>  $parts
     * @return list<array<string, mixed>> `may`: أيكتب هذا الحسابُ ما جرى؟
     */
    public static function due(?User $u, ?array $companies, array $parts = self::PARTS): array
    {
        if ($u === null) $companies ??= [];
        $rows = function (string $m) use ($u, $companies, $parts) {
            $q = ! in_array($m, $parts, true) ? null : ($u === null ? DB::table(hub_mod($m)['table'])->whereNull('deleted_at') : hub_read($m, $u));

            return $companies === null ? $q : $q?->whereIn('company_id', $companies);
        };
        $by = fn (string $what) => today()->addDays(self::LEAD[$what])->toDateString();
        $out = [];
        foreach ($rows(LegalCase::MODULE)?->where(fn ($w) => $w->whereDate('step_by', '<=', $by('step'))->orWhereDate('next_hearing', '<=', $by('hearing')))->orderBy('id')->get() ?? [] as $c) array_push($out, ...self::ofCase($u, $c));
        $letters = $rows(LegalLetter::MODULE)?->whereDate('reply_by', '<=', $by('reply'))->orderBy('id')->get() ?? collect();
        $done = LegalLetter::answered($letters->pluck('id')->map('strval')->all());
        foreach ($letters as $l) array_push($out, ...self::ofLetter($u, $l, isset($done[$l->id])));
        foreach ($out as $i => $d) $out[$i]['may'] = $u !== null && hub_can($u, $d['module'], 'e');
        if (in_array(self::TERMS, $parts, true)) {
            $on = $companies === null ? null : CompanyFeatures::onlyEnabled(EntityScope::FEATURE, $companies);
            $of = LegalEntity::when($on !== null, fn ($q) => $q->whereHas('verified', fn ($l) => $l->whereIn('company_id', $on)))->when($u !== null, fn ($q) => $q->whereIn('id', EntityScope::privateIds($u)))->orderBy('id')->get();
            $write = $u === null ? [] : EntityScope::writableIds($u);
            foreach (self::termsOf($of) as $d) $out[] = $d + ['may' => in_array($d['entity'], $write, true)];
        }
        $out = array_values(array_filter($out, fn (array $d) => $d['near']));
        usort($out, fn (array $a, array $b) => [$a['deadline'], $a['key']] <=> [$b['deadline'], $b['key']]);

        return $out;
    }

    /**
     * مواعيدُ قضيةٍ مفتوحةٍ كما كُتبت، والأقدمُ أولاً. والمهلةُ ممّا بلّغته الجهة، لا من حسابٍ هنا.
     *
     * @param  ?User  $u  null: للرصد وحدَه، بلا قارئٍ يُحجب عنه شيء
     * @param  object  $c  سجلُّها أو صفُّها
     * @return list<array<string, mixed>>
     */
    public static function ofCase(?User $u, object $c): array
    {
        $hide = self::hides($u, LegalCase::MODULE);
        // من حُجبت عنه الحالُ يعرفها من موعدٍ يظهر أو يغيب
        if ($hide('status') || in_array((string) $c->status, LegalCase::ENDED, true)) return [];
        $out = [];
        foreach (self::CASE_DAYS as $what => [$field, $col, $late, $before]) {
            if ($hide($field) || blank($c->{$col})) continue;
            $j = DutyJudge::date(substr((string) $c->{$col}, 0, 10), self::LEAD[$what]);
            $out[] = ['key' => "case:{$c->id}:{$what}", 'title' => $hide('title') ? self::UNNAMED : (string) $c->title, 'kind' => (string) (collect(hub_mod('cases')['fields'])->firstWhere('key', $field)['label'] ?? ''),
                'authority' => $hide('authority') ? null : $c->authority, 'url' => route('m.show', ['cases', $c->id]), 'why' => $j['state'] === DutyJudge::LATE ? $late : '', 'act' => $j['state'] === DutyJudge::LATE ? 'اكتب ما جرى وموعدَ ما بعدها' : $before,
                'module' => LegalCase::MODULE, 'id' => (string) $c->id, 'owner_id' => $hide('ownerId') ? null : $c->owner_id, 'fields' => ['title', 'status', $field]] + $j;
        }
        usort($out, fn (array $a, array $b) => [$a['deadline'], $a['key']] <=> [$b['deadline'], $b['key']]);

        return $out;
    }

    /**
     * موعدُ الردِّ كما ذكره الكتاب: علينا في الواردة، وعلى الجهة فيما أرسلناه. ولا موعدَ لما رُدَّ عليه أو أُغلق أو لم يُرسل.
     *
     * @param  ?User  $u  null: للرصد وحدَه
     * @param  object  $l  سجلُّها أو صفُّها
     * @return list<array<string, mixed>>
     */
    public static function ofLetter(?User $u, object $l, bool $answered): array
    {
        $hide = self::hides($u, LegalLetter::MODULE);
        // من لا يرى الحالَ أو الاتجاهَ أو الردَّ لا يعرف على من الموعدُ ولا إن بقي
        if ($answered || blank($l->reply_by) || ! in_array($l->status, [LegalLetter::RECEIVED, LegalLetter::SENT], true) || $hide('status') || $hide('replyBy') || $hide('direction') || $hide('answersId')) return [];
        $in = $l->direction === LegalLetter::IN;
        $j = DutyJudge::date(substr((string) $l->reply_by, 0, 10), self::LEAD['reply']);

        return [['key' => "letter:{$l->id}", 'title' => $hide('title') ? self::UNTITLED : (string) $l->title, 'kind' => $in ? 'ردُّنا عليها' : 'ردُّ الجهة علينا', 'authority' => $hide('authority') ? null : $l->authority,
            'url' => route('m.show', [LegalLetter::MODULE, $l->id]), 'why' => $j['state'] === DutyJudge::LATE ? ($in ? 'فات الموعدُ ولم يُسجَّل ردٌّ أُرسل' : 'فات الموعدُ ولم يُسجَّل ردٌّ منها') : '', 'act' => $in ? 'أرسل الردَّ وسجّله' : 'تابِع الجهةَ وسجّل ردَّها',
            'module' => LegalLetter::MODULE, 'id' => (string) $l->id, 'owner_id' => $hide('ownerId') ? null : $l->owner_id, 'fields' => ['title', 'status', 'direction', 'replyBy', 'answersId']] + $j];
    }

    /** أيُحجب هذا الحقلُ عن القارئ؟ @return \Closure(string): bool */
    private static function hides(?User $u, string $module): \Closure
    {
        return fn (string $f): bool => $u !== null && hub_field_mode($u, $module, $f) === 'hide';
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
            $out[] = ['key' => 'compliance:' . $r->id, 'module' => 'compliance', 'id' => (string) $r->id, 'title' => $hide('title') ? 'التزامٌ عنوانُه محجوبٌ عنك' : (string) $r->title, 'kind' => $hide('kind') ? null : $r->kind, 'authority' => $hide('authority') ? null : $r->authority,
                'url' => route('m.show', ['compliance', $r->id])] + match (true) {
                    ! $hide('status') && in_array($r->status, DutyJudge::OUT, true) => ['state' => DutyJudge::CLOSED, 'deadline' => null, 'days' => null, 'near' => false, 'why' => "كُتب «{$r->status}»"],
                    $day === null => ['state' => DutyJudge::UNKNOWN, 'deadline' => null, 'days' => null, 'near' => false, 'why' => $hide('due') ? 'موعدُه محجوبٌ عنك' : 'لا موعدَ مكتوباً له'],
                    default => ($j = DutyJudge::date($day, (int) (config('hub_compliance')[$r->kind]['lead'] ?? 30))) + ['why' => $j['state'] === DutyJudge::LATE ? 'فات موعدُه المكتوب' : ''],
                };
        }

        return $out;
    }
}
