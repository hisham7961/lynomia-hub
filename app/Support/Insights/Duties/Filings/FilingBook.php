<?php

namespace App\Support\Insights\Duties\Filings;

use App\Models\Attachment;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\EvidenceLink;
use App\Models\LawRuleVersion;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Documents\DocumentPolicy;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\Proof;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleInputs;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\Verdicts;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\ModuleGate;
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
 * @phpstan-type Row array{id: string, item_id: string, company_id: string, moved: bool, gone: bool, title: string, authority: ?string, due: ?string, entity: ?string, from: string, to: string, no: int, amends: bool, state: string, done: bool, basis: Basis, summary: ?string, paper: ?array{id: string, name: string}, paper_note: ?string, by: array<string, ?string>, prepared_on: ?string, decided_on: ?string, returned: ?string, filed_on: ?string, reference: ?string, receipt: ?string, receipt_file: ?array{id: string, name: string}, result: ?string, result_on: ?string, result_note: ?string, ended: ?string, needs: ?string}
 */
final class FilingBook
{
    public const FEATURE = 'law.filings';

    /** أنواعُ القواعد التي تُلزم بتقديم */
    public const KINDS = ['filing', 'duty', 'deadline', 'threshold'];

    private const MAX = 500;

    public const PRIVATE = 'لا يُقال هنا: يلزمه بيانٌ خاصٌّ لا يظهر';

    public const VEILED = 'كتبه من يرى البياناتِ الخاصّة، فلا يظهر إلا لمن يراها';

    public const FILE_IT = 'قدّمه عند الجهة، ثم سجّل يومَه وإيصالَه';

    private const MOVED = 'نُقل السجلُّ إلى شركةٍ أخرى، فلا يُقدَّم من هنا. اتركه، ويُفتح غيرُه في شركته الجديدة.';

    private const GONE = 'حُذف السجلُّ الذي هو عليه، فلا يُقدَّم من هنا. أعِد السجلَّ من المحذوفات أو اتركه بسببه.';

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
        $i = self::record($u, $id);

        return $i !== null && filled($i->company_id) && self::companies($u, [(string) $i->company_id]) !== [] ? $i : null;
    }

    /** السجلُّ لمن يقرؤه، ولو أُوقفت التقديماتُ لشركته */
    public static function record(?User $u, string $id): ?ComplianceItem
    {
        return $u === null || ! hub_can($u, ComplianceItem::MODULE, 'v') ? null : hub_scope(ComplianceItem::query(), ComplianceItem::MODULE, $u)->whereKey($id)->get()->get(0);
    }

    /** يكتب في هذه الشركة بلا موافقة: بدوره، أو بمنحةٍ فيها وحدَها */
    public static function writesIn(User $u, string $company): bool
    {
        return CompanyAuthority::in($u, ComplianceItem::MODULE, 'e', $company) && ! hub_needs_approval($u, ComplianceItem::MODULE, 'e');
    }

    public static function decidesIn(User $u, string $company): bool
    {
        return CompanyAuthority::in($u, ComplianceItem::MODULE, 'approve', $company);
    }

    /** يُعدّ التقديمَ ويسجّل إيصالَه: من يعدّل السجلَّ بلا موافقة */
    public static function writes(User $u, ComplianceItem $i): bool
    {
        return self::writesIn($u, (string) $i->company_id) && self::item($u, (string) $i->id) !== null;
    }

    public static function decides(User $u, ComplianceItem $i): bool
    {
        return self::decidesIn($u, (string) $i->company_id) && self::item($u, (string) $i->id) !== null;
    }

    /**
     * تقديماتُ الشركة كما يراها هذا القارئ: ما ينتظر عملاً أولاً، ثم الأحدثُ فترةً. وما قُدّم عنها يبقى لها ولو نُقل سجلُّه إلى غيرها أو حُذف.
     *
     * @param  bool  $model  يذهب إلى نموذج: لا يُقال له ما قام على بيانٍ خاصٍّ ولا كلامٌ كتبه شخص، ولو لمن يراهما
     * @return list<Row>
     */
    public static function forReader(User $u, string $company, bool $model = false): array
    {
        if (self::companies($u, [$company]) === []) return [];
        $items = hub_scope(ComplianceItem::query(), ComplianceItem::MODULE, $u)->where('company_id', $company)->orderBy('id')->get()->keyBy('id');
        $filed = ComplianceFiling::where('company_id', $company)->select('item_id');
        $items = $items->union(hub_scope(ComplianceItem::withTrashed(), ComplianceItem::MODULE, $u)->where('company_id', $company)->whereNotNull('deleted_at')->whereIn('id', clone $filed)->orderBy('id')->get()->keyBy('id'));
        // من قُيِّد بمشاريع أو عملاء لا يُعرف أكان السجلُّ المنقولُ أو الذي لم يبقَ منه شيءٌ له
        if (ModuleGate::isWhole($u)) {
            $items = $items->union(ComplianceItem::withTrashed()->whereIn('id', clone $filed)->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', '!=', $company))->orderBy('id')->get()->keyBy('id'));
            foreach ((clone $filed)->whereNotIn('item_id', ComplianceItem::withTrashed()->select('id'))->distinct()->orderBy('item_id')->pluck('item_id') as $id) $items->put((string) $id, (new ComplianceItem)->forceFill(['id' => (string) $id, 'company_id' => $company, 'deleted_at' => now()]));
        }

        return self::rows($u, $company, $items, $model);
    }

    /** @return list<Row> */
    public static function ofItem(User $u, ComplianceItem $i): array
    {
        return self::item($u, (string) $i->id) === null ? [] : self::rows($u, (string) $i->company_id, $i->newCollection([$i])->keyBy('id'), false);
    }

    /**
     * تقديمٌ مفتوحٌ لا لوحَ له، فلا يبقى له إلا أن يُترك: نُقل سجلُّه إلى شركةٍ أخرى أو حُذف، أو اعتُمد ثم أُوقفت التقديماتُ لشركته. يتركه من يكتب
     * تقديماتِها، وإلا بقي السجلُّ لا يُحذف ولا يُنهى ما عليه.
     */
    public static function leaves(User $u, ComplianceFiling $f): bool
    {
        $mine = hub_company_ids($u);
        if (! $f->isOpen() || ! hub_can($u, ComplianceItem::MODULE, 'v') || $mine !== null && ! in_array($f->company_id, $mine, true) || ! self::writesIn($u, $f->company_id)) return false;
        if (ComplianceItem::whereKey($f->item_id)->where('company_id', $f->company_id)->doesntExist()) return ModuleGate::isWhole($u);

        return $f->state === 'approved' && self::companies($u, [$f->company_id]) === [] && self::record($u, $f->item_id) !== null;
    }

    /** ما لم يُسجَّل تقديمُه بإيصالٍ قائم، وما أُنجز @param list<Row> $rows @return array{open: int, done: int} */
    public static function counts(array $rows): array
    {
        $live = array_filter($rows, fn (array $r) => $r['state'] !== 'dropped');
        $done = count(array_filter($live, fn (array $r) => $r['done']));

        return ['open' => count($live) - $done, 'done' => $done];
    }

    /** @param Collection<string, ComplianceItem> $items @return list<Row> */
    private static function rows(User $u, string $company, Collection $items, bool $model): array
    {
        $all = collect();
        foreach ($items->keys()->chunk(self::MAX) as $some) $all = $all->concat(ComplianceFiling::whereIn('item_id', $some->values())->where('company_id', $company)->orderByDesc('period_to')->orderByDesc('no')->orderBy('id')->get());
        if ($all->isEmpty()) return [];
        $hide = array_values(array_filter(['title', 'authority', 'due'], fn (string $f) => hub_field_mode($u, ComplianceItem::MODULE, $f) === 'hide'));
        $entities = EntityScope::denied($u) !== null ? [] : EntityScope::query($u)->whereIn('id', $all->pluck('legal_entity_id')->unique()->values())->orderBy('id')->get()->mapWithKeys(fn (LegalEntity $e) => [(string) $e->id => EntityScope::name($u, $e)])->all();
        $private = $model ? [] : EntityScope::privateOfFiled($u);
        $linked = LegalEntityCompany::where('company_id', $company)->where('state', 'verified')->orderBy('id')->pluck('legal_entity_id')->map('strval')->all();
        $proofs = [];
        // الإيصالُ يُسأل عنه لشركته، ولو صار السجلُّ لغيرها أو حُذف
        foreach (Proof::of(ComplianceItem::MODULE, $all->where('state', 'filed')->pluck('item_id')->unique()->values()->all(), $company) as $of) foreach ($of as $p) $proofs[$p['id']] = $p['stands'];
        $receipts = EvidenceLink::whereIn('id', $all->pluck('receipt_id')->filter()->unique()->values())->orderBy('id')->pluck('source_id', 'id');
        $papers = DocumentPolicy::filterListable($u, Attachment::query()->whereIn('id', $all->pluck('paper_id')->concat($receipts->values())->filter()->unique()->values())->orderBy('id')->get())->keyBy('id');
        $rules = self::rules($u, $all);
        $prints = self::digests($all->where('state', 'approved')->values(), $items);
        $names = User::withTrashed()->whereIn('id', $all->flatMap(fn (ComplianceFiling $f) => [$f->prepared_by ?? $f->created_by, $f->decided_by, $f->filed_by])->filter()->unique()->values())->orderBy('id')->pluck('name', 'id');
        $out = [];
        foreach ($all as $f) {
            $i = $items[$f->item_id];
            [$moved, $gone] = [(string) $i->company_id !== $company, $i->trashed()];
            $file = fn (?Attachment $a) => $a === null ? null : ['id' => (string) $a->id, 'name' => (string) $a->original_name];
            // ما قُدّم أو تُرك يُقال كما كان، وما نُقل سجلُّه لا يُقال عنه ما صار إليه
            $kept = $moved || $gone || ! $f->isOpen();
            $paper = $f->paper_id === null ? null : $papers->get($f->paper_id);
            $stands = $f->receipt_id !== null && ($proofs[$f->receipt_id] ?? false);
            $sees = in_array($f->legal_entity_id, $private, true);
            $basis = self::basis($f, $rules, isset($entities[$f->legal_entity_id]) && self::readsRules($u), $sees, $model);
            $name = fn (?string $id) => $id === null ? null : (string) ($names[$id] ?? '—');
            $out[] = ['id' => $f->id, 'item_id' => $f->item_id, 'company_id' => $f->company_id, 'moved' => $moved, 'gone' => $gone, 'title' => in_array('title', $hide, true) ? 'التزامٌ عنوانُه محجوبٌ عنك' : (string) ($kept ? $f->title_was : $i->title),
                'authority' => in_array('authority', $hide, true) ? null : (($kept ? $f->authority_was : $i->authority) ?: null), 'due' => in_array('due', $hide, true) || $f->amends_id !== null ? null : ($kept ? $f->due_was : $i->due)?->toDateString(),
                'entity' => $entities[$f->legal_entity_id] ?? null, 'from' => $f->period_from->toDateString(), 'to' => $f->period_to->toDateString(), 'no' => $f->no, 'amends' => $f->amends_id !== null,
                'state' => $f->state, 'done' => $f->state === 'filed' && $stands, 'basis' => $basis, 'summary' => $f->summary !== null && self::veiled($f, $sees) ? self::VEILED : $f->summary, 'paper' => $file($paper),
                'paper_note' => $f->paper_id === null ? 'لم تُرفع' : ($paper === null ? 'لا تظهر لحسابك، أو حُذفت' : null),
                'by' => ['prepared' => $name($f->prepared_by ?? $f->created_by), 'decided' => $name($f->decided_by), 'filed' => $name($f->filed_by)], 'prepared_on' => $f->prepared_at?->toDateString(), 'decided_on' => $f->decided_at?->toDateString(),
                'returned' => $f->returned_why, 'filed_on' => $f->filed_on?->toDateString(), 'reference' => $f->reference, 'receipt' => $f->state !== 'filed' ? null : ($stands ? 'الإيصالُ محفوظ' . ($f->shared_why === null ? '' : '، وهو لالتزامٍ آخرَ أيضاً: ' . $f->shared_why) : 'سقط إيصالُه: سُحب أو لم يعد ملفُّه موجوداً'),
                'receipt_file' => $stands ? $file($papers->get((string) ($receipts[$f->receipt_id] ?? ''))) : null, 'result' => $f->result, 'result_on' => $f->result_on?->toDateString(), 'result_note' => $f->result_note, 'ended' => $f->end_reason,
                'needs' => match (true) {
                    $f->isOpen() && $moved => self::MOVED,
                    $f->isOpen() && $gone => self::GONE,
                    $f->isOpen() && ! in_array($f->legal_entity_id, $linked, true) => 'لم يعد كيانُه مربوطاً بالشركة. اتركه وافتح غيرَه.',
                    // جملةٌ واحدةٌ قامت القاعدةُ أو سقطت: ما بينهما يقول البيان
                    $f->isOpen() && $basis['says'] === self::PRIVATE => 'يكمله من يرى البيانَ الخاصَّ الذي يقوم عليه',
                    $f->isOpen() && $basis['stands'] === false || $f->isOpen() && $f->basis === 'rule' && ! ($rules['live'][$f->id] ?? false) => 'سقط ما بُني عليه. ' . ($f->state === 'draft' ? 'اكتب سندَه من جديد.' : 'أعده إلى الإعداد واكتب سندَه من جديد.'),
                    $f->state === 'approved' && $prints[$f->id] !== $f->digest => 'تغيّر بعد اعتماده ما اعتُمد. أعده إلى الإعداد ليُقرَّر كما صار.',
                    $f->state === 'draft' => 'أكمله وأرسله للقرار',
                    $f->state === 'waiting' => 'يقرؤه من لم يكتب فيه، ويعتمده أو يعيده',
                    $f->state === 'approved' => self::FILE_IT,
                    $f->state === 'filed' && ! $stands && ! $moved && ! $gone => 'ارفع إيصالاً بديلاً',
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

    /** أيقرأ القواعدَ بأسمائها؟ رمزُ القاعدة يحمل رمزَ دولتها، فمن حُجبت عنه الدولةُ لا يقرؤه */
    private static function readsRules(User $u): bool
    {
        return RuleScope::reads($u) && ! in_array('country', EntityScope::hidden($u), true);
    }

    /**
     * نسخُ القواعد المبنيِّ عليها، وأيُّها ما زالت تسري في يومها، وأيُّها تقول لهذا القارئ إنّها تنطبق.
     *
     * @param  Collection<int, ComplianceFiling>  $all
     * @return array{of: array<string, LawRuleVersion>, live: array<string, bool>, applies: array<string, bool>}
     */
    private static function rules(User $u, Collection $all): array
    {
        $based = $all->where('basis', 'rule');
        $of = $based->isEmpty() ? [] : LawRuleVersion::whereIn('id', $based->pluck('rule_version_id')->filter()->unique()->values())->with('rule.pack')->orderBy('id')->get()->keyBy('id')->all();
        $on = RuleScope::isOn();
        $live = $then = $applies = $said = [];
        foreach ($based as $f) {
            $v = $of[(string) $f->rule_version_id] ?? null;
            $country = $v === null ? '' : (string) $v->rule?->pack?->country;
            $then[$k = $country . $f->day()] ??= $country === '' || ! $on ? [] : Verdicts::inForce($country, $f->day())->map(fn (LawRuleVersion $x) => (string) $x->id)->all();
            $live[$f->id] = in_array((string) $f->rule_version_id, $then[$k], true);
            if ($f->isOpen()) $applies[$f->id] = isset(($said[$f->company_id . $f->day()] ??= self::applying($u, $f->company_id, $f->day()))[(string) $f->rule_version_id]);
        }

        return ['of' => $of, 'live' => $live, 'applies' => $applies];
    }

    /** أيُحجب عنه كلامُ من كتبه؟ */
    public static function veiled(ComplianceFiling $f, bool $sees): bool
    {
        return $f->said_private && ! $sees;
    }

    /**
     * من لا يرى البيانَ الخاصَّ الذي تقوم عليه القاعدةُ لا يُقال له أيُّها ولا أما زالت قائمة: كلاهما يقول البيان.
     *
     * @param  array{of: array<string, LawRuleVersion>, live: array<string, bool>, applies: array<string, bool>}  $rules
     * @return Basis
     */
    private static function basis(ComplianceFiling $f, array $rules, bool $reads, bool $sees, bool $model): array
    {
        $say = fn (string $kind, string $says, ?bool $stands = null, ?string $why = null, ?string $version = null) => ['kind' => $kind, 'says' => $says, 'stands' => $stands, 'why' => $why, 'version' => $version];
        if ($f->basis !== 'rule') return $say('person', match (true) {
            $model => 'قولُ شخصٍ سمّاه الفريق، ونصُّه في السجلّ',
            self::veiled($f, $sees) => self::VEILED,
            default => implode('، ', array_filter([$f->said_by, $f->said_where])),
        }, null, 'قولُ شخصٍ مسمّى، لا قاعدةٌ معتمدة');
        $v = $rules['of'][(string) $f->rule_version_id] ?? null;
        if ($v === null) return $say('rule', 'قاعدةٌ لم تعد في السجلّ', false);
        if (! $sees && RuleInputs::restsOnPrivate($v)) return $say('rule', self::PRIVATE);
        if (! $reads) return $say('rule', 'قاعدةٌ قانونيةٌ لا تظهر لحسابك');
        // ما قُدّم قُدّم، ولو سقطت قاعدتُه بعده: يُقال ولا يُطلب له شيء
        $live = $rules['live'][$f->id] ?? false;
        $stands = $live && ($rules['applies'][$f->id] ?? true);

        return $say('rule', $v->title . ' (' . $v->rule?->ref() . ' نسخة ' . $v->no . ')', $stands, match (true) {
            ! $live => 'سُحبت القاعدةُ أو لم تعد تسري في هذه الفترة',
            ! $stands => 'لا تقول القاعدةُ الآن إنها تنطبق على الكيان',
            $v->review_at !== null => 'القاعدةُ تحتاج نظراً: ' . $v->review_why,
            default => null,
        }, (string) $v->id);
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
            ($v = LawRuleVersion::find($f->rule_version_id)) !== null && RuleInputs::restsOnPrivate($v) && ! EntityScope::seesPrivate($u, $e) => 'لا يُقال أيقوم سندُه: يلزمه بيانٌ خاصٌّ لا يظهر لحسابك. يفعله من يراه.',
            ! isset(self::applying($u, $f->company_id, $f->day())[(string) $f->rule_version_id]) => 'القاعدةُ التي بُني عليها سُحبت أو انتهت، أو لا تقول الآن إنها تنطبق على الكيان.',
            default => null,
        };
    }

    // ── البصمات ──

    /** بصمةُ ما يُعتمد: يُقارَن بها يومَ يُسجَّل تقديمُه */
    public static function digest(ComplianceFiling $f, ComplianceItem $i): string
    {
        return self::digests(collect([$f]), collect([$f->item_id => $i]))[$f->id];
    }

    /**
     * كلُّ ما يقرؤه من يقرّر: ما كُتب في التقديم وورقتُه، وما في السجلّ، وهويّةُ الكيان، ونصُّ القاعدة وما قيل إنّها تحتاجه من نظر. أيُّها
     * تغيّر احتاج قراراً جديداً. وقيامُ القاعدة وحكمُها يُسألان ساعتَها (`unfounded`).
     *
     * @param  Collection<int, ComplianceFiling>  $all
     * @param  Collection<string, ComplianceItem>  $items
     * @return array<string, string>
     */
    private static function digests(Collection $all, Collection $items): array
    {
        if ($all->isEmpty()) return [];
        $papers = DB::table('attachments')->whereIn('id', $all->pluck('paper_id')->filter()->unique()->values())->whereNull('deleted_at')->orderBy('id')->pluck('checksum', 'id');
        $rules = LawRuleVersion::whereIn('id', $all->pluck('rule_version_id')->filter()->unique()->values())->orderBy('id')->get()->keyBy('id');
        $entities = LegalEntity::whereIn('id', $all->pluck('legal_entity_id')->unique()->values())->orderBy('id')->get()->keyBy('id');
        $out = [];
        foreach ($all as $f) {
            [$i, $v, $e] = [$items[$f->item_id], $rules->get((string) $f->rule_version_id), $entities->get($f->legal_entity_id)];
            $out[$f->id] = hash('sha256', (string) json_encode([$f->id, $f->item_id, $f->company_id, $f->legal_entity_id, $f->period_from->toDateString(), $f->period_to->toDateString(), $f->no, $f->amends_id, $f->basis, $f->rule_version_id, $v?->digest, $v?->review_at?->toIso8601String(), $v?->review_why,
                $f->said_by, $f->said_where, $f->summary, $f->paper_id, $f->paper_print, $papers[$f->paper_id] ?? null, $e === null ? null : EntityDesk::said($e),
                (string) $i->company_id, $i->title, $i->kind, $i->authority, $i->ref_no, $i->source, $i->req, (string) $i->fee, $f->amends_id === null ? $i->due?->toDateString() : null]));
        }

        return $out;
    }

    /** وما عُرض على من يقرّر، بحاله */
    public static function seen(ComplianceFiling $f, ComplianceItem $i): string
    {
        return hash('sha256', self::digest($f, $i) . '|' . $f->state);
    }
}
