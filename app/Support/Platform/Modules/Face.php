<?php

namespace App\Support\Platform\Modules;

use Illuminate\Support\Carbon;

/**
 * شكلُ القائمة بحسب ما تحمله الوحدة: الموظفُ ملفٌّ بصريّ، والعقدُ ورقة، والسيرفرُ وحدةٌ في خزانة…
 * الأدوارُ (`who`, `amt`, `to`…) تربط الشكلَ الواحد بحقول وحداتٍ عدّة. وكلُّ قراءةٍ تمرّ بـ`hub_visible_fields`:
 * حقلٌ محجوبٌ عن القارئ غائبٌ عن الشكل كما هو غائبٌ عن الجدول، وما في أعمدة الجدول ولم يرسمه الشكل
 * يُعاد في `rest()` فلا تضيع معلومة.
 */
class Face
{
    /** الوحدة => [الشكل، الأدوار] */
    public const MAP = [
        'hr' => ['people', ['sub' => 'title', 'grp' => 'dept', 'boss' => 'managerId', 'since' => 'hired', 'to' => 'iqamaExp']],
        'users' => ['people', ['sub' => 'title', 'grp' => 'roleId', 'mail' => 'email', 'to' => 'expiry']],
        'hcps' => ['people', ['sub' => 'specialty', 'grp' => 'class', 'boss' => 'territoryId', 'place' => 'city']],
        'clients' => ['lane', ['who' => 'ownerId', 'amt' => 'value', 'next' => 'nextDate', 'last' => 'lastTouch', 'star' => 'vip']],
        'recruit' => ['lane', ['sub' => 'job', 'mark' => 'rating', 'next' => 'nextDate', 'who' => 'interviewer']],
        'companies' => ['sign', ['logo' => 'logo', 'sub' => 'nameEn', 'kind' => 'type', 'place' => 'country', 'tel' => 'phone']],
        'suppliers' => ['sign', ['kind' => 'cat', 'mark' => 'rating', 'tel' => 'phone', 'place' => 'country', 'sub' => 'contact']],
        'carriers' => ['sign', ['tel' => 'supportPhone', 'kind' => 'accountNo', 'sub' => 'companyId']],
        'brands' => ['sign', ['logo' => 'logo', 'sub' => 'slogan', 'kind' => 'tmStatus', 'to' => 'tmExpiry', 'place' => 'companyId']],
        'competitors' => ['sign', ['sub' => 'market', 'kind' => 'serviceId', 'mark' => 'threat', 'to' => 'nextReview']],
        'facilities' => ['sign', ['kind' => 'type', 'place' => 'city', 'sub' => 'territoryId', 'tel' => 'phone']],
        'contracts' => ['paper', ['no' => 'doc_no', 'kind' => 'type', 'by' => 'party', 'amt' => 'value', 'from' => 'start', 'to' => 'end']],
        'files' => ['paper', ['kind' => 'cat', 'by' => 'projectId', 'from' => 'issueDate', 'to' => 'expiry', 'no' => 'docNo', 'seal' => 'secrecy']],
        'quotes' => ['paper', ['no' => 'no', 'title' => 'title', 'kind' => 'qtype', 'by' => 'clientId', 'amt' => 'total', 'from' => 'date', 'to' => 'valid']],
        'changeorders' => ['paper', ['no' => 'no', 'title' => 'title', 'by' => 'projectId', 'amt' => 'valueDelta', 'kind' => 'clientId']],
        'kb' => ['book', ['kind' => 'cat', 'ver' => 'ver', 'seal' => 'mustRead']],
        'policies' => ['book', ['kind' => 'cat', 'ver' => 'ver', 'from' => 'effDate', 'to' => 'reviewDate', 'seal' => 'ackRequired']],
        'fin' => ['ledger', ['at' => 'due', 'kind' => 'kind', 'by' => 'partner', 'amt' => 'total', 'paid' => 'paid', 'ref' => 'projectId']],
        'entries' => ['ledger', ['at' => 'date', 'by' => 'desc', 'ref' => 'projectId']],
        'purchases' => ['ledger', ['at' => 'due', 'by' => 'supplierId', 'amt' => 'amount', 'kind' => 'payState']],
        'recur' => ['ledger', ['at' => 'next', 'kind' => 'cycle', 'by' => 'partner', 'amt' => 'amount']],
        'payroll' => ['ledger', ['at' => 'payDate', 'kind' => 'month', 'amt' => 'total', 'by' => 'companyId']],
        'banks' => ['bank', ['kind' => 'kind', 'by' => 'bank', 'amt' => 'balance', 'min' => 'minBal']],
        'accounts2' => ['tree', ['code' => 'code', 'grp' => 'type', 'sub' => 'sub', 'ref' => 'projectId']],
        'costc' => ['tree', ['code' => 'code', 'grp' => 'kind', 'who' => 'managerId']],
        'territories' => ['tree', ['code' => 'code', 'grp' => 'kind', 'up' => 'parentId', 'who' => 'managerId']],
        'budgets' => ['dial', ['amt' => 'amount', 'kind' => 'cat', 'sub' => 'scope', 'from' => 'from', 'to' => 'to']],
        'okrs' => ['dial', ['pct' => 'progress', 'kind' => 'level', 'who' => 'ownerId', 'sub' => 'period', 'from' => 'start', 'to' => 'due']],
        'krs' => ['dial', ['cur' => 'currentValue', 'goal' => 'targetValue', 'base' => 'startValue', 'sub' => 'objectiveId', 'unit' => 'unit']],
        'social' => ['dial', ['cur' => 'followers', 'goal' => 'goal', 'kind' => 'platform', 'sub' => 'projectId']],
        'servers' => ['rack', ['host' => 'ip', 'by' => 'provider', 'ref' => 'projectId', 'to' => 'expiry', 'a' => 'cores', 'b' => 'ramGb', 'c' => 'diskGb']],
        'dbs' => ['rack', ['host' => 'engine', 'by' => 'env', 'ref' => 'projectId', 'last' => 'lastBk']],
        'websites' => ['rack', ['host' => 'url', 'by' => 'type', 'ref' => 'projectId', 'to' => 'sslExpiry']],
        'apis' => ['rack', ['host' => 'provider', 'by' => 'env', 'ref' => 'projectId', 'to' => 'expiry']],
        'endpoints' => ['rack', ['host' => 'os', 'by' => 'employeeId', 'ref' => 'companyId', 'last' => 'lastHeartbeatAt']],
        'domains' => ['runway', ['to' => 'expiry', 'from' => 'regDate', 'by' => 'registrar', 'ref' => 'projectId', 'auto' => 'autoRenew']],
        'subs' => ['runway', ['to' => 'renew', 'from' => 'start', 'amt' => 'amount', 'by' => 'cycle', 'ref' => 'projectId', 'auto' => 'autoRenew']],
        'obligations' => ['runway', ['to' => 'due', 'amt' => 'amount', 'by' => 'contractId', 'who' => 'ownerId']],
        'compliance' => ['runway', ['to' => 'due', 'from' => 'renewedAt', 'by' => 'authority', 'ref' => 'kind', 'who' => 'ownerId']],
        'ip' => ['runway', ['to' => 'expiry', 'from' => 'regDate', 'by' => 'type', 'ref' => 'companyId', 'auto' => 'autoRenew']],
        'skills' => ['ladder', ['who' => 'empId', 'lvl' => 'level', 'req' => 'reqLevel', 'to' => 'certExp', 'kind' => 'gap']],
        'meetings' => ['agenda', ['at' => 'dt', 'ref' => 'projectId', 'text' => 'agenda']],
        'cases' => ['agenda', ['at' => 'nextHearing', 'kind' => 'kind', 'ref' => 'opponent', 'who' => 'ownerId', 'amt' => 'claimed', 'text' => 'summary']],
        'letters' => ['agenda', ['at' => 'replyBy', 'kind' => 'kind', 'ref' => 'authority', 'who' => 'ownerId', 'text' => 'asks']],
        'acts' => ['paper', ['no' => 'minuteNo', 'kind' => 'kind', 'by' => 'body', 'amt' => 'amount']],
        'visits' => ['agenda', ['at' => 'plannedDate', 'ref' => 'hcpId', 'who' => 'empId', 'kind' => 'kind', 'text' => 'objective']],
        'posts' => ['agenda', ['at' => 'pubAt', 'ref' => 'socialId', 'kind' => 'type', 'n' => 'views']],
        'deploys' => ['agenda', ['at' => 'deployedAt', 'ref' => 'appId', 'kind' => 'env', 'who' => 'byId', 'text' => 'changesLog']],
        'code' => ['agenda', ['at' => 'date', 'ref' => 'appId', 'kind' => 'type', 'text' => 'notes']],
        'updates' => ['agenda', ['at' => 'workDate', 'ref' => 'projectId', 'pct' => 'progress', 'n' => 'hours', 'text' => 'doing']],
        'decisions' => ['agenda', ['at' => 'date', 'ref' => 'projectId', 'who' => 'ownerId', 'text' => 'reason']],
        'hrlog' => ['agenda', ['at' => 'date', 'ref' => 'empId', 'kind' => 'kind', 'to' => 'expiry']],
        'assetlog' => ['agenda', ['at' => 'date', 'ref' => 'assetId', 'kind' => 'kind', 'amt' => 'cost']],
        'restores' => ['agenda', ['at' => 'testDate', 'ref' => 'backupName', 'n' => 'durationMin', 'kind' => 'offsite']],
        'incidents' => ['agenda', ['at' => 'startedAt', 'kind' => 'severity', 'who' => 'leadId', 'n' => 'downtimeMin', 'text' => 'affected']],
        'changes' => ['agenda', ['at' => 'window', 'kind' => 'risk', 'ref' => 'target', 'who' => 'ownerId', 'text' => 'plan']],
        'media' => ['agenda', ['at' => 'date', 'kind' => 'type', 'ref' => 'outlet', 'text' => 'summary']],
        'policyacks' => ['agenda', ['at' => 'ackAt', 'ref' => 'policyId', 'who' => 'userId', 'kind' => 'ver']],
        'leaves' => ['swim', ['who' => 'empId', 'from' => 'from', 'to' => 'to', 'kind' => 'type', 'n' => 'days']],
        'events' => ['swim', ['from' => 'dateStart', 'to' => 'dateEnd', 'kind' => 'type', 'ref' => 'venue', 'who' => 'ownerId']],
        'cycles' => ['swim', ['from' => 'dateStart', 'to' => 'dateEnd', 'kind' => 'type', 'ref' => 'territoryId']],
        'terrassigns' => ['swim', ['from' => 'dateStart', 'to' => 'dateEnd', 'kind' => 'role', 'ref' => 'territoryId', 'who' => 'empId']],
        'engagements' => ['swim', ['from' => 'start', 'to' => 'end', 'kind' => 'type', 'ref' => 'clientId', 'who' => 'amId']],
        'attend' => ['clock', ['who' => 'empId', 'at' => 'date', 'in' => 'in', 'out' => 'out', 'n' => 'hours']],
        'tasks' => ['work', ['to' => 'due', 'who' => 'assigneeId', 'ref' => 'projectId', 'pri' => 'priority', 'pct' => 'progress']],
        'feats' => ['work', ['to' => 'due', 'who' => 'assigneeId', 'ref' => 'projectId', 'pri' => 'type', 'pct' => 'progress', 'kind' => 'test']],
        'issues' => ['matrix', ['y' => 'likelihood', 'x' => 'severity', 'ref' => 'projectId', 'kind' => 'kind', 'who' => 'assigneeId']],
        'ideas' => ['matrix', ['y' => 'impact', 'x' => 'ease', 'kind' => 'cat', 'n' => 'confidence', 'who' => 'byId']],
        'deps' => ['flow', ['a' => 'srcType', 'b' => 'depName', 'kind' => 'depType', 'mark' => 'criticality']],
        'stockmv' => ['flow', ['a' => 'fromWh', 'b' => 'toWh', 'item' => 'itemId', 'n' => 'qty', 'kind' => 'kind', 'at' => 'date']],
        'tickets' => ['queue', ['by' => 'customer', 'via' => 'channel', 'pri' => 'priority', 'kind' => 'cat', 'ref' => 'projectId', 'who' => 'assigneeId', 'text' => 'body']],
        'requests' => ['queue', ['by' => 'requesterId', 'kind' => 'reqType', 'pri' => 'prioFinal', 'to' => 'needBy', 'text' => 'description', 'who' => 'reviewerId']],
        'approvals' => ['queue', ['by' => 'approverId', 'kind' => 'type', 'amt' => 'amount', 'to' => 'due', 'text' => 'reason']],
        'assets' => ['tag', ['code' => 'code', 'kind' => 'type', 'who' => 'holderId', 'from' => 'buyDate', 'to' => 'warranty']],
        'products' => ['tag', ['code' => 'code', 'kind' => 'type', 'sub' => 'brand', 'ref' => 'model']],
        'stock' => ['shelf', ['code' => 'sku', 'grp' => 'wh', 'n' => 'qty', 'min' => 'reorder', 'box' => 'cartonQty', 'unit' => 'unit', 'to' => 'expiry']],
        'phones' => ['sim', ['kind' => 'lineType', 'place' => 'country', 'by' => 'carrierId', 'sub' => 'usage', 'who' => 'employeeId', 'wa' => 'wa']],
        'accounts' => ['key', ['sub' => 'email', 'ref' => 'projectId', 'two' => 'twoFA', 'to' => 'subExp']],
        'emails' => ['key', ['kind' => 'type', 'ref' => 'projectId', 'two' => 'twoFA', 'sub' => 'provider']],
        'vault' => ['key', ['kind' => 'type', 'ref' => 'projectId', 'sub' => 'username']],
        'stations' => ['floor', ['grp' => 'facility', 'zone' => 'zone', 'desk' => 'desk', 'kind' => 'type', 'who' => 'currentEmployeeId', 'sub' => 'dept']],
        'designs' => ['art', ['pic' => 'art', 'kind' => 'type', 'who' => 'assigneeId', 'ref' => 'projectId', 'to' => 'due']],
        'apps' => ['art', ['pic' => 'logo', 'kind' => 'platform', 'ref' => 'projectId', 'ver' => 'ver', 'n' => 'downloads', 'mark' => 'rating']],
        'rules' => ['rule', ['mod' => 'mod', 'field' => 'field', 'op' => 'op', 'val' => 'val', 'then' => 'toId', 'mark' => 'severity']],
        'autos' => ['rule', ['trigger' => 'trigger', 'then' => 'act1', 'then2' => 'act2', 'then3' => 'act3']],
        'plans' => ['price', ['amt' => 'price', 'was' => 'prevPrice', 'cycle' => 'cycle', 'ref' => 'serviceId', 'text' => 'features', 'at' => 'effectiveFrom']],
        'services' => ['price', ['amt' => 'price', 'cycle' => 'cycle', 'ref' => 'kind', 'who' => 'ownerId', 'text' => 'features', 'kind' => 'stage']],
        'projects' => ['route', ['logo' => 'logo', 'ref' => 'companyId', 'who' => 'managerId', 'pri' => 'priority', 'pct' => 'progress', 'from' => 'startDate', 'to' => 'launchExp']],
    ];

    public const HUES = ['violet', 'teal', 'azure', 'amber', 'orchid', 'sky', 'petrol', 'aqua'];

    /** ما يمتدّ بعرض صفحة السجل؛ والباقي قطعةٌ بجانب بياناته */
    public const WIDE = ['lane', 'ledger', 'rack', 'runway', 'swim', 'clock', 'route', 'flow', 'rule', 'queue', 'agenda'];

    /** اسمُ الشكل كما يراه المستخدم في مبدّل العرض */
    public const NAMES = [
        'people' => 'ملفات', 'lane' => 'مضمار', 'sign' => 'لافتات', 'paper' => 'أوراق', 'book' => 'مكتبة', 'ledger' => 'كشف',
        'bank' => 'بطاقات', 'tree' => 'شجرة', 'dial' => 'أقراص', 'rack' => 'خزانة', 'runway' => 'مدى الانتهاء', 'ladder' => 'سُلّم',
        'agenda' => 'أجندة', 'swim' => 'خط زمني', 'clock' => 'ساعات اليوم', 'work' => 'مواعيد', 'matrix' => 'مصفوفة', 'flow' => 'وصلات',
        'queue' => 'وارد', 'tag' => 'بطاقات عهدة', 'shelf' => 'رفوف', 'sim' => 'شرائح', 'key' => 'مفاتيح', 'floor' => 'مخطط',
        'art' => 'معرض', 'rule' => 'جُمل', 'price' => 'أسعار', 'route' => 'مسارات',
    ];

    /** ما يُعرض للقارئ الآن: `?shape=` ثم تفضيلُه المحفوظ. ومن خصّص أعمدتَه يبقى على جدوله حتى يختار */
    public static function current(string $module, $asked = null): ?string
    {
        $face = self::MAP[$module][0] ?? null;
        if (! $face) return null;
        $want = in_array($asked, ['table', 'face'], true) ? $asked
            : hub_pref("shape.$module", hub_pref("cols.$module") ? 'table' : 'face');

        return $want === 'table' ? null : $face;
    }

    /** @return array{0: FaceRow[], 1: array} صفوفٌ جاهزةٌ للرسم وأسماءُ مراجعها */
    public static function rows(string $module, array $def, iterable $rows, array $columns): array
    {
        $def['key'] = $module;
        $fields = collect(hub_visible_fields(auth()->user(), $module, $def))->keyBy('key')->all();
        $roles = array_filter(self::MAP[$module][1] ?? [], fn ($k) => isset($fields[$k]));
        $need = array_flip(array_merge(array_values($roles), array_column($columns, 'key')));
        [, $labels] = ModuleExport::columnsAndLabels(['fields' => array_values(array_intersect_key($fields, $need))] + $def,
            is_array($rows) ? $rows : iterator_to_array($rows), all: true);
        $status = hub_status_field($module)['key'] ?? null;
        $st = $status && isset($fields[$status]) ? $fields[$status] : null;

        $out = [];
        foreach ($rows as $row) $out[] = new FaceRow($module, $def, $row, $fields, $roles, $labels, $st, $columns);

        return [$out, $labels];
    }

    /** نافذةُ الزمن التي تسع كلَّ الفترات المعروضة، بأشهرها: للخطوط الزمنية */
    public static function window(array $xs, string $a = 'from', string $b = 'to'): ?array
    {
        $ds = [];
        foreach ($xs as $x) foreach ([$x->date($a, false), $x->date($b, false)] as $d) if ($d) $ds[] = $d;
        if (! $ds) return null;
        $lo = min($ds)->copy()->startOfMonth(); $hi = max($ds)->copy()->endOfMonth();
        if ($lo->diffInMonths($hi) > 23) { $lo = Carbon::now()->subMonths(6)->startOfMonth(); $hi = $lo->copy()->addMonths(23)->endOfMonth(); }
        $span = max(1, $lo->diffInDays($hi)); $step = max(1, (int) ceil(($lo->diffInMonths($hi) + 1) / 8));
        $ticks = [];
        for ($m = $lo->copy(); $m <= $hi; $m->addMonths($step)) $ticks[] = [$m->copy(), round($lo->diffInDays($m) / $span * 100, 2)];
        $pos = fn ($d) => round(max(0, min(100, $lo->diffInDays($d, false) / $span * 100)), 2);

        return ['pos' => $pos, 'ticks' => $ticks, 'now' => now()->between($lo, $hi) ? $pos(now()) : null];
    }

    /** لونٌ ثابتٌ لاسم مجموعة (قسمٌ، نوع): الاسمُ نفسُه لونُه نفسُه في كل صفحة */
    public static function hue(?string $s): string
    {
        return $s === null || $s === '' ? 'graphite' : self::HUES[crc32($s) % count(self::HUES)];
    }

    public static function month(Carbon $d): string
    {
        return ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'][$d->month - 1];
    }

    public static function weekday(Carbon $d): string
    {
        return ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'][$d->dayOfWeek];
    }
}
