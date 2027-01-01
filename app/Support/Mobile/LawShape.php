<?php

namespace App\Support\Mobile;

use App\Models\Attachment;
use App\Models\Document;
use App\Models\GovernanceAct;
use App\Models\LegalCase;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityFact;
use App\Models\LegalEntityGrant;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Law\ActPage;
use App\Support\Law\CaseCosts;
use App\Support\Law\CasePage;
use App\Support\Law\Countries;
use App\Support\Law\Dividends;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityPage;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactKey;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\Facts\FactSource;
use App\Support\Law\Facts\Ownership;
use App\Support\Law\Gaps;
use App\Support\Law\LawDates;
use App\Support\Law\LetterPage;
use App\Support\Law\LetterReading;

/**
 * صفحاتُ الملف القانوني للجوال: ما تقرؤه الشاشةُ (`EntityPage` و`CasePage` و`ActPage` و`LetterPage` و`FactForm`) بلا روابطها، ومكانَ كلِّ
 * رابطٍ وحدتُه ومعرّفُه. لا يقرّر هنا أحدٌ ما يُرى: ما حُجب عن الشاشة لا يصل إلى هنا.
 */
final class LawShape
{
    // ── الكيانات ──

    /** @return array<string, mixed> */
    public static function index(User $u): array
    {
        $reads = EntityScope::denied($u) === null;
        $p = $reads ? EntityPage::index($u) : ['entities' => collect(), 'companies' => [], 'without' => [], 'waiting' => 0, 'mayCreate' => false];

        return ['reads' => $reads, 'may_create' => $p['mayCreate'], 'waiting' => $p['waiting'], 'near' => array_map(self::date(...), LawDates::due($u, null)),
            'entities' => $p['entities']->map(fn (LegalEntity $e) => self::head($u, $e) + ['companies' => $e->links->map(fn (LegalEntityCompany $l) => ['id' => isset($p['companies'][$l->company_id]) ? (string) $l->company_id : null, 'name' => $p['companies'][$l->company_id] ?? null, 'state' => $l->state, 'state_label' => LegalEntityCompany::STATES[$l->state]])->values()->all()])->values()->all(),
            'without' => array_map(fn ($id, $n) => ['id' => (string) $id, 'name' => $n, 'may_start' => $p['mayCreate'] && EntityScope::onCompany($u, (string) $id, EntityScope::WRITE)], array_keys($p['without']), $p['without'])];
    }

    /** @return array<string, mixed> */
    private static function head(User $u, LegalEntity $e): array
    {
        $see = array_diff_key(['country' => Countries::name($e->country), 'form' => $e->form, 'place' => $e->place], array_flip(EntityScope::hidden($u)));

        return ['id' => (string) $e->id, 'name' => EntityScope::name($u, $e), 'kind' => $e->kind, 'status' => $e->status, 'status_label' => $e->kind === 'planned' ? LegalEntity::KINDS['planned'] : LegalEntity::STATUSES[$e->status]]
            + array_merge(['country' => null, 'form' => null, 'place' => null], $see);
    }

    /** ملفُّ الكيان اليومَ أو كما كان في يومٍ مضى @return array<string, mixed> */
    public static function entity(User $u, LegalEntity $e, string $day): array
    {
        $p = EntityPage::file($u, $e, $day);
        $write = EntityScope::mayWrite($u, $e);
        $may = $write && ! $p['isPast'];
        $names = $p['names'];
        $identity = array_filter(array_diff_key(EntityDesk::said($p['then']), array_flip($p['hidden'])), fn (?string $x) => $x !== null);
        $holders = fn (LegalEntityFact $f) => ['name' => $f->said()['name'] ?? '•••', 'percentage' => $f->said()['percentage'] ?? null, 'entity' => isset($p['holders'][$h = $f->said()['holder_entity_id'] ?? '']) ? ['id' => $h, 'name' => $p['holders'][$h]] : null];
        $later = FactSource::said($u, $p['after']);
        $listed = fn (?array $x) => $x === null ? null : ['open' => $x['open'], 'closed' => $x['closed'], 'items' => self::rows($x['rows'])];

        return self::head($u, $e) + ['day' => $p['day'], 'past' => $p['isPast'], 'private' => $p['private'], 'may' => ['write' => $may, 'grant' => EntityScope::mayGrant($u, $e), 'discard' => $may && $e->isDisposable()],
            'identity' => array_map(fn ($f, $x) => ['key' => $f, 'label' => EntityDesk::SAYS[$f], 'value' => $x, 'text' => EntityDesk::say($f, $x)], array_keys($identity), $identity), 'notes' => $p['isPast'] ? null : $e->notes,
            // الربطُ والمواعيدُ والقضايا حالُ اليوم، فلا تُقال عن يومٍ مضى
            'companies' => $p['isPast'] ? null : $p['companies']['rows']->map(fn ($c) => ['id' => (string) $c->id, 'name' => $names[$c->id] ?? 'شركة', 'link' => $may ? $p['links'][$c->id] ?? null : null])->values()->all(), 'companies_hidden' => $p['isPast'] ? 0 : $p['companies']['hidden'],
            'differences' => self::differences($p['differences']), 'waiting' => $p['isPast'] ? [] : array_map(fn (array $w) => self::waiting($w, $identity, $write), EntityPage::waiting($u, $e)), 'linkable' => $may ? self::pairs(EntityPage::linkable($u, $e), 'id', 'name') : [],
            'near' => array_map(self::date(...), $p['near']), 'near_without' => $p['isPast'] ? [] : array_keys(array_filter(['compliance' => $p['kept'] === null, 'cases' => $p['cases'] === null, 'letters' => $p['letters'] === null])),
            'registrations' => $p['isPast'] || $p['kept'] === null ? null : array_map(fn (array $d) => ['module' => $d['module'], 'id' => (string) $d['id'], 'title' => $d['title'], 'kind' => $d['kind'], 'authority' => $d['authority'], 'state' => $d['state'], 'state_label' => DutyJudge::STATES[$d['state']], 'day' => $d['deadline'], 'days' => $d['days']], $p['kept']),
            'cases' => $listed($p['cases']), 'letters' => $listed($p['letters']), 'acts' => $p['acts'] === null ? null : ['count' => $p['acts']['count'], 'items' => self::rows($p['acts']['rows'])],
            'ownership' => $p['ownership'] === null ? null : ['state' => $p['ownership']['state'], 'state_label' => Ownership::STATES[$p['ownership']['state']], 'classes' => array_map(fn (array $c) => ['class' => $c['class'] === '' ? null : $c['class'], 'total' => $c['total'], 'left' => $c['left'], 'state' => $c['state'],
                'holders' => array_map(fn (LegalEntityFact $f) => $holders($f) + ['fact' => self::fact($f, $p['sources'][$f->id])], $c['holders'])], $p['ownership']['classes'])],
            'facts' => self::facts(array_diff_key($p['rows'], ['shareholder' => 1]), $p['sources'], $p['private'], 'entity'), 'later' => $p['after']->map(fn (LegalEntityFact $f) => self::fact($f, $later[$f->id]))->values()->all(),
            'course' => $p['course'],
            'gaps' => array_map(fn (array $g) => ['key' => $g['key'], 'label' => $g['label'], 'state' => $g['state'], 'state_label' => Gaps::STATES[$g['state']], 'why' => $g['why'], 'none' => $may && $g['state'] === 'unknown' ? FactKey::noneOf($g['key']) : null], $p['gaps']),
            'adds' => $may ? self::adds('entity', $p['private'], $p['rows']) : []];
    }

    /** ما في ملفِّ الشركة: كيانُها، وكيف تربح وأين تبيع @param array<string, mixed> $panel من `EntityPage::panel` @return array<string, mixed> */
    public static function company(User $u, array $panel, string $day): array
    {
        $e = $panel['e'];
        $id = (string) $panel['company'];
        $p = $panel['reads'] ? EntityPage::company($u, EntityScope::company($u, $id), $day) : null;
        $may = $p !== null && $p['mayWrite'] && ! $p['isPast'];
        $later = $p === null ? [] : FactSource::said($u, $p['after']);

        return ['id' => $id, 'name' => $p['name'] ?? EntityPage::companyNames($u, collect([$id]))[$id] ?? 'الشركة', 'reads' => $panel['reads'], 'day' => $p['day'] ?? today()->toDateString(), 'past' => $p['isPast'] ?? false, 'may' => ['write' => $may, 'start' => $panel['mayStart'] && $e === null && $panel['waiting'] === null],
            'entity' => $e === null ? null : self::head($u, $e) + ['near' => array_map(self::date(...), $panel['near']), 'unknown' => $panel['counts']['unknown'] + $panel['counts']['short'], 'differences' => self::differences([$id => $panel['differences']])],
            // الاقتراحُ لا يفتح الملفَّ: يُقال إنه ينتظر، ولا يُسمّى الكيانُ لمن لا يصله
            'waiting' => $panel['waiting'] === null ? null : ['entity_id' => $panel['waiting']['reaches'] ? $panel['waiting']['id'] : null],
            'facts' => $p === null ? [] : self::facts($p['facts']->all(), $p['sources'], $p['private'], 'company'), 'later' => $p === null ? [] : $p['after']->map(fn (LegalEntityFact $f) => self::fact($f, $later[$f->id]))->values()->all(),
            'adds' => $may ? self::adds('company', $p['private'], $p['facts']->all()) : []];
    }

    /** @return array<string, mixed> */
    public static function access(User $u, LegalEntity $e): array
    {
        $p = EntityPage::access($u, $e);
        $today = today();

        return ['id' => (string) $e->id, 'name' => EntityScope::name($u, $e), 'grants' => $p['grants']->map(fn (LegalEntityGrant $g) => ['id' => (string) $g->id, 'person' => (string) $g->user?->name, 'kind' => $g->kind, 'kind_label' => LegalEntityGrant::KINDS[$g->kind] ?? $g->kind, 'areas' => array_map(fn (string $a) => LegalEntityGrant::AREAS[$a] ?? $a, array_values((array) $g->areas)),
            'purpose' => $g->purpose, 'from' => $g->starts_on?->toDateString(), 'until' => $g->ends_on?->toDateString(), 'by' => $p['who'][$g->granted_by] ?? null,
            'state' => match (true) { $g->revoked_at !== null => 'withdrawn', $g->ends_on?->lt($today) ?? false => 'ended', $g->stands() => 'standing', default => 'later' },
            'withdrawn' => $g->revoked_at === null ? null : ['on' => $g->revoked_at->toDateString(), 'by' => $p['who'][$g->revoked_by] ?? null, 'why' => (string) $g->revoked_reason]])->values()->all(),
            'through' => $p['through']->map(fn (User $x) => ['name' => (string) $x->name, 'role' => $x->role?->name])->values()->all(), 'receivers' => $p['receivers']->map(fn (User $x) => ['id' => (string) $x->id, 'name' => (string) $x->name])->values()->all(),
            // لا يُعرض عليه أن يعطي ما ليس عنده
            'areas' => self::pairs(array_intersect_key(LegalEntityGrant::AREAS, array_filter(['private' => $p['mayPrivate'], 'write' => EntityScope::mayWrite($u, $e)])))];
    }

    /** @param list<array<string, mixed>> $log من `EntityPage::log` @return list<array<string, mixed>> */
    public static function log(array $log): array
    {
        return array_map(fn (array $x) => ['on' => $x['at']?->format('Y-m-d')] + array_intersect_key($x, array_flip(['by', 'what', 'text', 'from', 'to', 'state', 'note', 'closed_by', 'verified_by'])), $log);
    }

    // ── النماذج ──

    /** @param array<string, mixed> $p من `EntityForm` @return array<string, mixed> */
    public static function form(array $p): array
    {
        $e = $p['e'];
        $open = $e === null || $e->status === 'draft';
        $type = ['kind' => 'choice', 'status' => 'choice', 'country' => 'choice', 'formed_on' => 'date', 'dissolved_on' => 'date'];
        $of = ['kind' => LegalEntity::KINDS, 'status' => array_diff_key(LegalEntity::STATUSES, ['draft' => 1]), 'country' => $p['countries']];
        $out = [];
        foreach (array_diff_key(EntityDesk::SAYS, array_flip($p['hidden']), $open ? ['status' => 1, 'dissolved_on' => 1] : []) as $f => $label) {
            $out[] = ['key' => $f, 'label' => $label, 'type' => $type[$f] ?? 'text', 'required' => $f === 'country', 'value' => $p['now'][$f] ?? ($f === 'kind' ? 'registered' : null), 'options' => isset($of[$f]) ? self::pairs($of[$f]) : null, 'suggestions' => $f === 'form' ? $p['forms'] : []];
        }

        return ['id' => $e === null ? null : (string) $e->id, 'company' => $p['for'] === null ? null : ['id' => (string) $p['for']->id, 'name' => (string) $p['forName']],
            'fields' => [...$out, ['key' => 'notes', 'label' => 'ملاحظات', 'type' => 'text', 'required' => false, 'value' => $p['now']['notes'] ?? null, 'options' => null, 'suggestions' => []]], 'asks_how' => ! $open];
    }

    /** @param array<string, mixed> $p من `FactForm` @return array<string, mixed> */
    public static function factForm(array $p): array
    {
        $options = ['country' => $p['countries'], 'entity' => $p['entities'], 'month' => FactShape::MONTHS];
        $fields = [];
        foreach ($p['writes'] ? $p['kind']['fields'] : [] as $f => $spec) {
            // لا يُسأل عن كيانٍ حيث لا كيانَ يُختار
            if ($spec[0] === 'entity' && $p['entities'] === []) continue;
            $of = $spec[0] === 'choice' ? $spec[3] ?? [] : $options[$spec[0]] ?? null;
            $fields[] = ['key' => $f, 'label' => $spec[1], 'type' => $of === null ? $spec[0] : 'choice', 'required' => $spec[2] ?? false, 'value' => $p['said'][$f] ?? null, 'options' => $of === null ? null : self::pairs($of)];
        }
        $sources = [];
        foreach ($p['sources'] as $module => $rows) foreach ($rows as $ref => $title) $sources[] = ['ref' => (string) $ref, 'title' => $title, 'module_label' => (string) $module];

        return ['of' => $p['of'], 'id' => (string) $p['x']->getKey(), 'name' => $p['name'], 'key' => $p['key'], 'label' => $p['kind']['label'], 'fact' => $p['row'] === null ? null : self::fact($p['row'], $p['src']), 'by' => $p['by'],
            'do' => $p['do'], 'does' => array_map(fn (string $k, array $x) => ['key' => $k, 'label' => $x[0], 'about' => $x[1]], array_keys($p['does']), $p['does']), 'writes' => $p['writes'], 'why_not' => $p['why'], 'fields' => $fields,
            'from' => $p['from'], 'to' => $p['until'], 'source' => $p['ref'] ?: null, 'note' => $p['note'], 'sources' => $sources, 'wants_paper' => $p['kind']['by'] === FactKey::PAPER];
    }

    // ── القضية والمحضر والمراسلة والورقة ──

    /** @return array<string, mixed> */
    public static function lawsuit(User $u, LegalCase $c): array
    {
        $p = CasePage::of($u, $c);
        $k = $p['costs'];

        return ['id' => (string) $c->id, 'open' => $p['open'], 'near' => array_map(self::date(...), $p['dates']), 'near_hidden' => ! $p['reads'], 'about' => self::pairs($p['about'], 'id', 'title'), 'contested' => self::pairs($p['contested'], 'id', 'title'), 'about_unknown' => $p['loose'],
            'costs' => $k === null ? null : ['lines' => array_map(fn (array $l) => ['id' => $l['id'], 'kind' => $l['kind'], 'note' => $l['note'], 'by' => $l['by']] + self::spend($l), $k['lines']),
                'totals' => array_map(fn ($cur, array $t) => ['currency' => (string) $cur, 'paid' => $t['paid'], 'owed' => $t['owed']], array_keys($k['totals']), $k['totals']), 'unseen' => $k['unseen'], 'void' => $k['void']],
            'may_write' => $p['mayWrite'], 'documents' => self::pairs($p['documents'], 'id', 'title'), 'kinds' => $p['mayWrite'] ? CaseCosts::KINDS : [], 'currencies' => $p['mayWrite'] ? array_values((array) (collect(hub_mod('cases')['fields'])->firstWhere('key', 'currency')['options'] ?? [])) : []];
    }

    /** @return array<string, mixed> */
    public static function minute(User $u, GovernanceAct $a): array
    {
        $p = ActPage::of($u, $a);
        if ($p === null) return ['id' => (string) $a->id, 'hidden' => true, 'draft' => null, 'blind' => true, 'lacks' => [], 'paper' => null, 'paper_moved' => null, 'approved' => null, 'cancelled' => null, 'refused' => null, 'rests' => [], 'waits' => null,
            'may' => array_fill_keys(['ask', 'cancel', 'pay', 'unpay', 'whose'], false), 'writes' => null, 'dividend' => null, 'dividend_hidden' => true, 'documents' => []];
        $w = $p['waits'];
        $d = $p['dividend'];
        // ما الذي ينقصه لا يُقال لمن حُجب عنه منه شيء
        $lacks = $p['blind'] ? [] : $p['lacks'];

        return ['id' => (string) $a->id, 'hidden' => false, 'draft' => $p['draft'], 'blind' => $p['blind'], 'lacks' => array_map(fn ($k, $x) => ['field' => (string) $k, 'text' => $x], array_keys($lacks), $lacks), 'paper' => $p['paper'] === null ? null : ['id' => $p['paper']['id'], 'name' => $p['paper']['label']], 'paper_moved' => $p['moved'],
            'approved' => $p['approved'], 'cancelled' => $p['cancelled'], 'refused' => $p['refused'], 'rests' => $p['rests'],
            'waits' => $w === null ? null : ['for' => $w['cancels'] ? 'cancel' : 'approve', 'by' => $w['by'], 'on' => $w['on'], 'why' => $w['why'], 'stale' => $w['stale'], 'why_not_approve' => $w['noApprove'], 'why_not_reject' => $w['noReject'], 'seen' => $w['stale'] || $w['noApprove'] !== null ? null : $w['seen'], 'asked' => $w['asked']],
            'may' => ['ask' => $p['mayAsk'] && $p['draft'] && $p['lacks'] === [] && ($w === null || $w['stale']), 'cancel' => $p['mayAsk'] && $a->status === GovernanceAct::APPROVED && $p['rests'] === [] && ($w === null || $w['stale']),
                'pay' => $p['mayPay'] && ($d['payable'] ?? false), 'unpay' => $p['mayWrite'], 'whose' => $p['mayWrite'] && ($d['mayTell'] ?? false)],
            'writes' => $p['writes'] === null ? null : ['label' => $p['writes']['label'], 'entity_id' => $p['writes']['entity'], 'key' => $p['writes']['key'], 'source' => GovernanceAct::MODULE . ':' . $a->id],
            'dividend' => $d === null || isset($d['hidden']) ? null : self::dividend($d), 'dividend_hidden' => isset($d['hidden']), 'documents' => self::pairs($p['documents'], 'id', 'title')];
    }

    /** @param array<string, mixed> $d من `Dividends::of` @return array<string, mixed> */
    private static function dividend(array $d): array
    {
        return ['why_not' => $d['because'] === null ? null : Dividends::WHY[$d['because']], 'currency' => $d['currency'], 'total' => $d['total'], 'left' => $d['left'], 'over' => $d['over'], 'unseen' => $d['unseen'], 'unattached' => $d['astray'], 'entity_id' => $d['entity'] === null ? null : (string) $d['entity']->id,
            'owners' => array_map(fn (array $o) => array_intersect_key($o, array_flip(['id', 'name', 'mark', 'share', 'due', 'paid', 'owed', 'left', 'over'])), $d['owners']),
            'payments' => array_map(fn (array $l) => ['id' => $l['id'], 'owner_id' => $l['owner'], 'unattached' => $l['loose'], 'not_an_owner' => $l['none'], 'by_name_only' => $l['weak'], 'may_say_whose' => $l['tell'], 'said' => $l['said'], 'name' => $l['name'], 'reference' => $l['reference'], 'by' => $l['by']] + self::spend($l), $d['lines'])];
    }

    /** @return array<string, mixed> */
    public static function letter(User $u, LegalLetter $l, string $paper = ''): array
    {
        $read = LetterReading::of($u, $l, $paper);
        $p = LetterPage::of($u, $l);
        $rows = fn (array $some) => array_map(fn (array $x) => ['id' => $x['id'], 'title' => $x['title'], 'on' => $x['on']], $some);

        return ['id' => (string) $l->id, 'hidden' => $p === null, 'incoming' => $p['in'] ?? null, 'waits' => $p['waits'] ?? false, 'near' => array_map(self::date(...), $p['dates'] ?? []), 'near_hidden' => ! ($p['reads'] ?? false),
            'answer' => isset($p['answer']) ? $rows([$p['answer']])[0] + ['late_days' => $p['late']] : null, 'more' => $rows($p['more'] ?? []), 'drafts' => $rows($p['drafts'] ?? []), 'about' => $rows($p['about'] ?? []),
            // ما يُملأ به نموذجُ الردِّ في وحدته
            'reply' => ($p['drafts'] ?? []) === [] && isset($p['reply']) ? (object) $p['reply'] : null,
            'papers' => array_map(fn (Attachment $a) => ['id' => (string) $a->id, 'name' => (string) $a->original_name], LetterReading::papers($u, $l)),
            'read' => $read === null ? null : ['fill' => (object) $read['fill']] + $read];
    }

    /** @return array<string, mixed> */
    public static function paper(User $u, Document|Attachment $paper): array
    {
        [$module, $record] = Privilege::on($paper);
        $p = Privilege::panel($u, $module, $record, [$paper]);
        $n = $p['notes'][(string) $paper->getKey()] ?? null;
        // ملفُّ وثيقةٍ موسومة: سريتُه منها، فتُرفع عنها لا عنه
        $with = $n === null && $paper instanceof Attachment && DocumentPolicy::privileged($paper);
        $marks = $n === null && ! $with && $p['mark'];

        return ['id' => (string) $paper->getKey(), 'name' => (string) ($paper instanceof Document ? $paper->name : $paper->original_name), 'module' => $module, 'record_id' => $record, 'privileged' => $n !== null || $with, 'with_document' => $with, 'may' => ['mark' => $marks, 'lift' => $n !== null && $p['lift']],
            'cases' => $marks ? self::pairs($p['cases'], 'id', 'title') : [], 'note' => $n === null ? null : ['by' => $n['by'], 'on' => $n['on'], 'why' => $n['why'], 'case' => $n['case'] === null ? null : ['id' => (string) $paper->getAttribute('privileged_for_case_id'), 'title' => $n['case']],
                'same' => array_map(fn (array $x) => ['module' => $x['module'], 'id' => $x['id'], 'name' => $x['name']], $n['same']['at']), 'same_unseen' => $n['same']['unseen']]];
    }

    // ── القطع ──

    /** @param array<string, mixed> $d من `LawDates` @return array<string, mixed> */
    public static function date(array $d): array
    {
        return ['title' => $d['title'], 'kind' => $d['kind'], 'authority' => $d['authority'], 'day' => $d['deadline'], 'days' => $d['days'], 'late' => $d['state'] === DutyJudge::LATE, 'near' => (bool) ($d['near'] ?? false), 'why' => $d['why'] === '' ? null : $d['why'],
            'act' => ($d['may'] ?? false) ? $d['act'] : null, 'module' => ($d['id'] ?? null) === null ? null : $d['module'], 'id' => $d['id'] ?? null, 'entity_id' => $d['entity'] ?? null];
    }

    /** @param array{label: ?string, url: ?string, note: ?string, hidden: bool} $src @return array<string, mixed> */
    public static function fact(LegalEntityFact $f, array $src): array
    {
        $v = $f->said();
        $more = FactShape::details($f->fact_key, $v);

        return ['id' => (string) $f->id, 'key' => $f->fact_key, 'label' => FactKey::label($f->fact_key), 'text' => $f->isReadable() ? FactShape::headline($f->fact_key, $v) : 'لا تُقرأ قيمتُه بمفتاح التطبيق القائم', 'details' => self::pairs($more, 'label', 'text'),
            'grade' => $f->provenance, 'grade_label' => LegalEntityFact::GRADES[$f->provenance], 'from' => $f->from(), 'to' => $f->to(), 'source' => $src['label'] === null ? null : ['module' => (string) $f->source_module, 'id' => (string) $f->source_id, 'title' => $src['label']],
            'source_hidden' => $src['hidden'], 'note' => $src['note'], 'unsourced' => $src['label'] === null && ! $src['hidden'] && blank($src['note']) && (FactKey::KEYS[$f->fact_key]['by'] ?? '') !== FactKey::WORD];
    }

    /** @param array<string, iterable<int, LegalEntityFact>> $rows @param array<string, array<string, mixed>> $sources @return list<array<string, mixed>> */
    private static function facts(array $rows, array $sources, bool $private, string $of): array
    {
        $out = [];
        foreach (array_intersect_key(array_replace(array_flip(FactKey::of($of)), $rows), $rows) as $k => $some) {
            $in = FactKey::KEYS[$k]['in'] ?? 'activity';
            $out[] = ['key' => (string) $k, 'label' => FactKey::many((string) $k), 'section' => $in, 'section_label' => FactKey::SECTIONS[$in], 'items' => collect($some)->map(fn (LegalEntityFact $f) => self::fact($f, $sources[$f->id]))->values()->all()];
        }

        return $out;
    }

    /** ما يُكتب الآن. وما له حالٌ واحدةٌ وقد كُتب يُغيَّر من صفِّه @param array<string, mixed> $rows @return list<array{key: string, label: string, section: string}> */
    private static function adds(string $of, bool $private, array $rows): array
    {
        $keys = array_filter(FactKey::of($of), fn (string $k) => ($private || ! FactKey::isPrivate($k)) && (! isset($rows[$k]) || (FactKey::KEYS[$k]['one'] ?? null) !== []));

        return array_map(fn (string $k) => ['key' => $k, 'label' => FactKey::label($k), 'section' => FactKey::KEYS[$k]['in']], array_values($keys));
    }

    /** @param array<string, mixed> $w @param array<string, string> $here ما في الملفّ @return array<string, mixed> */
    private static function waiting(array $w, array $here, bool $write): array
    {
        $rows = [];
        foreach (array_keys(array_diff_key(EntityDesk::SAYS, ['place' => 1, 'dissolved_on' => 1, 'kind' => 1, 'status' => 1])) as $f) {
            if ($w['theirs'] === [] || (($here[$f] ?? null) === null && ($w['theirs'][$f] ?? null) === null)) continue;
            $rows[] = ['key' => $f, 'label' => EntityDesk::SAYS[$f], 'here' => EntityDesk::say($f, $here[$f] ?? null) ?: null, 'there' => EntityDesk::say($f, $w['theirs'][$f] ?? null) ?: null, 'differs' => isset($w['differences'][$f])];
        }

        return ['link' => (string) $w['link']->id, 'company' => $w['company'], 'by' => $w['by'], 'basis' => $w['link']->basis, 'compared' => $rows, 'why_not' => $w['why'], 'unknown' => $w['unknown'], 'seen' => $w['why'] === null ? $w['seen'] : null, 'may_refuse' => $write];
    }

    /** @param array<string, array<string, array{0: string, 1: string}>> $by الشركةُ ⇒ الحقلُ ⇒ في الملفّ، وفي صفحة الشركة @return list<array<string, string>> */
    private static function differences(array $by): array
    {
        $out = [];
        foreach ($by as $company => $some) foreach ($some as $f => [$here, $there]) $out[] = ['company_id' => (string) $company, 'key' => $f, 'label' => EntityDesk::SAYS[$f], 'here' => $here, 'there' => $there];

        return $out;
    }

    /** سطرُ مالٍ من `SpendPaper`. ومستندٌ حُذف يُسمّى ولا يُفتح @param array<string, mixed> $l @return array<string, mixed> */
    private static function spend(array $l): array
    {
        return ['state' => $l['state'], 'why' => $l['why'], 'day' => $l['day'], 'currency' => $l['currency'], 'paid' => $l['paid'], 'owed' => $l['owed'], 'document' => $l['doc'] === null ? null : ['id' => $l['doc']['url'] === null ? null : $l['doc']['id'], 'number' => $l['doc']['label']]];
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private static function rows(array $rows): array
    {
        return array_map(fn (array $x) => ['id' => $x['id'], 'title' => $x['title'], 'status' => $x['status'], 'about' => $x['about'], 'on' => $x['on'] ?? null], $rows);
    }

    /** @param array<int|string, mixed> $of @return list<array<string, string>> */
    private static function pairs(array $of, string $key = 'key', string $label = 'label'): array
    {
        return array_map(fn ($k, $n) => [$key => (string) $k, $label => (string) $n], array_keys($of), $of);
    }
}
