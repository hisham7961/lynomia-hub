<?php

namespace App\Support\Insights\Duties\Filings;

use App\Models\Attachment;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\LawRuleVersion;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\Proof;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\Verdicts;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Filings/FilingRegister.php
 *
 * سجلُّ التقديمات: ماذا يُقدَّم، وعن أيِّ كيانٍ وفترة، ومتى، وبقول من. فوق سجلِّ الامتثال: موعدُه موعدُ السجلّ، وإيصالُه من أدلّته، ويقرؤه من
 * يقرأ السجلّ. واسمُ الكيان وقاعدتُه لمن يقرأ الملفَّ القانوني. ولا يُرسل النظامُ شيئاً إلى جهة: يقدّمه إنسانٌ خارجه ويسجّل إيصالَه.
 *
 * @phpstan-type Basis array{kind: string, says: string, stands: ?bool, why: ?string, version: ?string}
 * @phpstan-type Row array{id: string, item_id: string, company_id: string, title: string, authority: ?string, due: ?string, entity: ?string, from: string, to: string, no: int, amends: bool, state: string, done: bool, basis: Basis, summary: ?string, paper: ?array{id: string, name: string}, paper_note: ?string, by: array<string, ?string>, prepared_on: ?string, decided_on: ?string, returned: ?string, filed_on: ?string, reference: ?string, receipt: ?string, result: ?string, result_on: ?string, result_note: ?string, ended: ?string, needs: ?string}
 */
final class FilingBook
{
    public const FEATURE = 'law.filings';

    /** أنواعُ القواعد التي تُلزم بتقديم */
    public const KINDS = ['filing', 'duty', 'deadline', 'threshold'];

    private const MAX = 500;

    /** شركاتٌ يقرأ هذا الحسابُ تقديماتِها: ومعها «الالتزامُ بدليله»، فالإيصالُ دليلٌ هناك @param list<string>|null $only @return list<string> */
    public static function companies(?User $u, ?array $only = null): array
    {
        if ($u === null || ! hub_can($u, ComplianceItem::MODULE, 'v') || ! SchemaCache::hasTable('compliance_filings')) return [];
        $duties = DutyBook::companies($u, $only);

        return $duties === [] ? [] : CompanyFeatures::onlyEnabled(self::FEATURE, $duties);
    }

    /** سجلُّ الامتثال لمن يقرؤه، وفي شركةٍ مفعَّلة */
    public static function item(?User $u, string $id): ?ComplianceItem
    {
        if ($u === null || ! hub_can($u, ComplianceItem::MODULE, 'v')) return null;
        $i = hub_scope(ComplianceItem::query(), ComplianceItem::MODULE, $u)->whereKey($id)->get()->get(0);

        return $i !== null && filled($i->company_id) && self::companies($u, [(string) $i->company_id]) !== [] ? $i : null;
    }

    /** يُعدّ التقديمَ ويسجّل إيصالَه: من يعدّل السجلَّ بلا موافقة */
    public static function writes(User $u, ComplianceItem $i): bool
    {
        return hub_can($u, ComplianceItem::MODULE, 'e') && ! hub_needs_approval($u, ComplianceItem::MODULE, 'e') && self::item($u, (string) $i->id) !== null;
    }

    public static function decides(User $u, ComplianceItem $i): bool
    {
        return hub_can($u, ComplianceItem::MODULE, 'approve') && self::item($u, (string) $i->id) !== null;
    }

    /** @return list<Row> تقديماتُ الشركة كما يراها هذا القارئ: ما ينتظر عملاً أولاً، ثم الأحدثُ فترةً */
    public static function forReader(User $u, string $company): array
    {
        if (self::companies($u, [$company]) === []) return [];
        $items = hub_scope(ComplianceItem::query(), ComplianceItem::MODULE, $u)->where('company_id', $company)->orderBy('id')->get()->keyBy('id');

        return self::rows($u, $items);
    }

    /** @return list<Row> */
    public static function ofItem(User $u, ComplianceItem $i): array
    {
        return self::item($u, (string) $i->id) === null ? [] : self::rows($u, $i->newCollection([$i])->keyBy('id'));
    }

    /** ما لم يُسجَّل تقديمُه بإيصالٍ قائم، وما أُنجز @param list<Row> $rows @return array{open: int, done: int} */
    public static function counts(array $rows): array
    {
        $live = array_filter($rows, fn (array $r) => $r['state'] !== 'dropped');
        $done = count(array_filter($live, fn (array $r) => $r['done']));

        return ['open' => count($live) - $done, 'done' => $done];
    }

    /** @param Collection<string, ComplianceItem> $items @return list<Row> */
    private static function rows(User $u, Collection $items): array
    {
        $all = collect();
        foreach ($items->keys()->chunk(self::MAX) as $some) $all = $all->concat(ComplianceFiling::whereIn('item_id', $some->values())->orderByDesc('period_to')->orderByDesc('no')->orderBy('id')->get());
        // سجلٌّ نُقل إلى شركةٍ أخرى لا يحمل إليها ما قُدّم عن الأولى
        $all = $all->filter(fn (ComplianceFiling $f) => $f->company_id === (string) $items[$f->item_id]->company_id)->values();
        if ($all->isEmpty()) return [];
        $hide = array_values(array_filter(['title', 'authority', 'due'], fn (string $f) => hub_field_mode($u, ComplianceItem::MODULE, $f) === 'hide'));
        $entities = EntityScope::denied($u) !== null ? [] : EntityScope::query($u)->whereIn('id', $all->pluck('legal_entity_id')->unique()->values())->orderBy('id')->get()->mapWithKeys(fn (LegalEntity $e) => [(string) $e->id => EntityScope::name($u, $e)])->all();
        $proofs = [];
        foreach (Proof::of(ComplianceItem::MODULE, $all->where('state', 'filed')->pluck('item_id')->unique()->values()->all()) as $of) foreach ($of as $p) $proofs[$p['id']] = $p['stands'];
        $papers = DocumentPolicy::filterListable($u, Attachment::query()->whereIn('id', $all->pluck('paper_id')->filter()->unique()->values())->orderBy('id')->get())->keyBy('id');
        $rules = self::rules($all);
        $names = User::withTrashed()->whereIn('id', $all->flatMap(fn (ComplianceFiling $f) => [$f->prepared_by ?? $f->created_by, $f->decided_by, $f->filed_by])->filter()->unique()->values())->orderBy('id')->pluck('name', 'id');
        $out = [];
        foreach ($all as $f) {
            $i = $items[$f->item_id];
            $paper = $f->paper_id === null ? null : $papers->get($f->paper_id);
            $stands = $f->receipt_id !== null && ($proofs[$f->receipt_id] ?? false);
            $basis = self::basis($f, $rules, isset($entities[$f->legal_entity_id]) && RuleScope::reads($u));
            $name = fn (?string $id) => $id === null ? null : (string) ($names[$id] ?? '—');
            $out[] = ['id' => $f->id, 'item_id' => $f->item_id, 'company_id' => $f->company_id, 'title' => in_array('title', $hide, true) ? 'التزامٌ عنوانُه محجوبٌ عنك' : (string) $i->title,
                'authority' => in_array('authority', $hide, true) ? null : ($i->authority ?: null), 'due' => in_array('due', $hide, true) || $f->amends_id !== null ? null : ($f->state === 'filed' ? $f->due_was : $i->due)?->toDateString(),
                'entity' => $entities[$f->legal_entity_id] ?? null, 'from' => $f->period_from->toDateString(), 'to' => $f->period_to->toDateString(), 'no' => $f->no, 'amends' => $f->amends_id !== null,
                'state' => $f->state, 'done' => $f->state === 'filed' && $stands, 'basis' => $basis, 'summary' => $f->summary, 'paper' => $paper === null ? null : ['id' => (string) $paper->id, 'name' => (string) $paper->original_name],
                'paper_note' => $f->paper_id === null ? 'لم تُرفع' : ($paper === null ? 'لا تظهر لحسابك، أو حُذفت' : null),
                'by' => ['prepared' => $name($f->prepared_by ?? $f->created_by), 'decided' => $name($f->decided_by), 'filed' => $name($f->filed_by)], 'prepared_on' => $f->prepared_at?->toDateString(), 'decided_on' => $f->decided_at?->toDateString(),
                'returned' => $f->returned_why, 'filed_on' => $f->filed_on?->toDateString(), 'reference' => $f->reference, 'receipt' => $f->state !== 'filed' ? null : ($stands ? 'الإيصالُ محفوظ' : 'سقط إيصالُه: سُحب أو لم يعد ملفُّه موجوداً'),
                'result' => $f->result, 'result_on' => $f->result_on?->toDateString(), 'result_note' => $f->result_note, 'ended' => $f->end_reason,
                'needs' => match (true) {
                    in_array($f->state, ['draft', 'waiting', 'approved'], true) && $basis['stands'] === false => 'سقط ما بُني عليه. اكتب سندَه من جديد.',
                    $f->state === 'draft' => 'أكمله وأرسله للقرار',
                    $f->state === 'waiting' => 'يقرؤه من لم يكتب فيه، ويعتمده أو يعيده',
                    $f->state === 'approved' => 'قدّمه عند الجهة، ثم سجّل يومَه وإيصالَه',
                    $f->state === 'filed' && ! $stands => 'ارفع إيصالاً بديلاً',
                    default => null,
                }];
        }
        return self::sorted($out);
    }

    /** ما ينتظر عملاً أولاً @param list<Row> $rows @return list<Row> */
    private static function sorted(array $rows): array
    {
        $rank = ['waiting' => 0, 'approved' => 1, 'draft' => 2, 'filed' => 3, 'dropped' => 4];
        usort($rows, fn (array $a, array $b) => [$a['state'] === 'filed' && ! $a['done'] ? 0 : $rank[$a['state']], $a['due'] ?? '9999', $b['to'], $b['no'], $a['id']] <=> [$b['state'] === 'filed' && ! $b['done'] ? 0 : $rank[$b['state']], $b['due'] ?? '9999', $a['to'], $a['no'], $b['id']]);

        return $rows;
    }

    // ── بقول من ──

    /** نسخُ القواعد المبنيِّ عليها، وأيُّها ما زالت تسري في يومها @param Collection<int, ComplianceFiling> $all @return array{of: array<string, LawRuleVersion>, live: array<string, bool>} */
    private static function rules(Collection $all): array
    {
        $based = $all->where('basis', 'rule');
        $of = $based->isEmpty() ? [] : LawRuleVersion::with('rule.pack')->whereIn('id', $based->pluck('rule_version_id')->filter()->unique()->values())->orderBy('id')->get()->keyBy('id')->all();
        $on = RuleScope::isOn();
        $live = $then = [];
        foreach ($based as $f) {
            $v = $of[(string) $f->rule_version_id] ?? null;
            $country = $v === null ? '' : (string) $v->rule?->pack?->country;
            $then[$k = $country . $f->day()] ??= $country === '' || ! $on ? [] : Verdicts::inForce($country, $f->day())->map(fn (LawRuleVersion $x) => (string) $x->id)->all();
            $live[$f->id] = in_array((string) $f->rule_version_id, $then[$k], true);
        }

        return ['of' => $of, 'live' => $live];
    }

    /** @param array{of: array<string, LawRuleVersion>, live: array<string, bool>} $rules @return Basis */
    private static function basis(ComplianceFiling $f, array $rules, bool $reads): array
    {
        if ($f->basis !== 'rule') return ['kind' => 'person', 'says' => implode('، ', array_filter([$f->said_by, $f->said_where])), 'stands' => null, 'why' => 'قولُ شخصٍ مسمّى، لا قاعدةٌ معتمدة', 'version' => null];
        $v = $rules['of'][(string) $f->rule_version_id] ?? null;
        $stands = $rules['live'][$f->id] ?? false;
        // ما قُدّم قُدّم، ولو سقطت قاعدتُه بعده: يُقال ولا يُطلب له شيء
        return ['kind' => 'rule', 'says' => ! $reads || $v === null ? 'قاعدةٌ قانونيةٌ لا تظهر لحسابك' : $v->title . ' (' . $v->rule?->ref() . ' نسخة ' . $v->no . ')', 'stands' => $stands, 'why' => $stands ? ($reads && $v?->review_at !== null ? 'القاعدةُ تحتاج نظراً: ' . $v->review_why : null) : 'سُحبت القاعدةُ أو لم تعد تسري في هذه الفترة', 'version' => $reads && $v !== null ? (string) $v->id : null];
    }

    /** القواعدُ التي تنطبق على كيان الشركة وتُلزم بتقديم، لمن يكتب @return array<string, string> معرّفُ النسخة ⇒ ما يُقرأ */
    public static function applying(User $u, string $company, string $day): array
    {
        $e = EntityScope::forCompany($u, $company);
        if ($e === null || ! RuleScope::judges($u, $e)) return [];
        $out = [];
        foreach (Verdicts::of($u, $e, $day)['verdicts'] as $x) {
            $v = $x['version'];
            $r = $v->rule;
            if ($r !== null && $x['answer'] === 'yes' && in_array($r->kind, self::KINDS, true)) $out[(string) $v->id] = $v->title . ' (' . $r->ref() . ' نسخة ' . $v->no . ')';
        }

        return $out;
    }

    /** لماذا لا يقوم سندُه لهذا القارئ؟ يُحسب الحكمُ من جديدٍ بما يراه هو */
    public static function unfounded(User $u, ComplianceFiling $f): ?string
    {
        $e = EntityScope::forCompany($u, $f->company_id);

        return match (true) {
            $e === null || (string) $e->id !== $f->legal_entity_id => 'الكيانُ القانونيُّ لهذا التقديم لا يظهر لحسابك، أو لم يعد مربوطاً بالشركة.',
            $f->basis === 'person' => blank($f->said_by) || blank($f->said_where) ? 'لم يُكتب من قال به وأين.' : null,
            ! isset(self::applying($u, $f->company_id, $f->day())[(string) $f->rule_version_id]) => 'القاعدةُ التي بُني عليها سُحبت أو انتهت، أو لا تقول الآن إنها تنطبق على الكيان.',
            default => null,
        };
    }

    // ── البصمات ──

    /** بصمةُ ما يُعتمد: يُقارَن بها يومَ يُسجَّل تقديمُه */
    public static function digest(ComplianceFiling $f): string
    {
        $a = $f->paper_id === null ? null : DB::table('attachments')->where('id', $f->paper_id)->whereNull('deleted_at')->value('checksum');
        $v = $f->rule_version_id === null ? null : LawRuleVersion::find($f->rule_version_id);

        return hash('sha256', (string) json_encode([$f->id, $f->item_id, $f->company_id, $f->legal_entity_id, $f->period_from->toDateString(), $f->period_to->toDateString(), $f->no, $f->basis, $f->rule_version_id, $v?->digest,
            $f->said_by, $f->said_where, $f->summary, $f->paper_id, $f->paper_print, $a]));
    }

    /** وما عُرض على من يقرّر: ومعه ما في السجلّ */
    public static function seen(ComplianceFiling $f, ComplianceItem $i): string
    {
        $review = $f->rule_version_id === null ? null : LawRuleVersion::where('id', $f->rule_version_id)->value('review_why');

        return hash('sha256', self::digest($f) . '|' . $f->state . '|' . json_encode([$i->title, $i->authority, $i->due?->toDateString(), $review]));
    }
}
