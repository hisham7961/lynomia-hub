<?php

namespace App\Http\Controllers\Api;

use App\Models\Flow;
use App\Models\FlowRun;
use App\Support\Ai\Workforce\Voices;
use App\Support\Collaboration\Inbox;
use App\Support\Insights\ActivityFeed;
use App\Support\Insights\KpiCentre;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesEvidence;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Money\CurrencyCode;
use App\Support\Ops\Integrations;
use App\Support\Platform\Api;
use App\Support\Platform\FlowMonitor;
use App\Support\Platform\HubEvents;
use App\Support\Platform\Redactor;
use App\Support\Platform\WidgetRegistry;
use App\Support\Security\SecurityActions;
use App\Support\Security\SecurityPosture;
use App\Support\Security\Sessions;
use App\Support\Sources\MirrorScope;
use App\Support\Workforce\TeamDirectory;
use App\Models\User;
use App\Support\Metrics\SalesDays;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * **مراكزُ التشغيل على الجوال** — نظيرُ شاشاتٍ ويبيّةٍ لم يكن لها عقد: المسارات · المؤشّرات ·
 * التكاملات · الأمان · النشاط · دليل الفريق. كلُّ معالجٍ يقرأ **بقارئِ الشاشة نفسِه وبوّابتِها نفسِها**،
 * ولا يعيد سرّاً ولا رابطاً داخليّاً؛ وما لا يملكه الدورُ يُقال ٤٠٣ ولا يُعلَن في `overview.access`.
 */
class MobileOperationsController extends MobileWorkflowController
{
    /** بوّاباتُ الأقسام — مكانٌ واحدٌ يقرؤه `overview` والمعالجات */
    private static function access($u): array
    {
        $owner = hub_is_owner($u);

        return [
            'flows'        => $owner,
            'integrations' => $owner,
            'security'     => $owner,
            'kpis'         => hub_monitor_group('opsAnalytics', $u),
            'team'         => TeamDirectory::mode($u) !== null,
            'activity'     => true,
            'sales'        => MirrorScope::hubCompanies($u) !== [],
            'reports'      => ! hub_is_client($u) && \App\Support\Reports\ReportCatalogue::any($u),
            'books'        => MirrorScope::areaCompanies('books', $u) !== [],
            'outlook'      => \App\Support\Insights\Planning\Outlook::companies($u) !== [],
            'workforce'    => \App\Support\Ai\Workforce\Door::open($u),
            'voices_decisions' => Voices::opens($u, 'decisions'),
            'voices_meetings' => Voices::opens($u, 'meetings'),
        ] + MobileCommerceController::access($u) + MobileStrategyController::access($u) + MobileDutiesController::access($u) + MobileFinanceController::access($u) + MobileBriefController::access($u) + MobileConnectController::access($u) + MobileSourcesController::access($u) + MobileSectionController::access($u) + MobileLawController::access($u) + MobileDecisionsController::access($u) + MobileContractTermsController::access($u) + MobileMarketingController::access($u) + MobileGroupController::access($u);
    }

    private function gate(Request $r, string $section): ?Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;

        return self::access($r->user())[$section] ? null
            : Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
    }

    /** `GET ops/overview` — عدّاداتُ اللوحة وتوزيعُ المهام ونبضُ الأتمتة وما يُتاح من المراكز */
    public function overview(Request $r): Response
    {
        if ($deny = $this->gate($r, 'activity')) return $deny;
        $u = $r->user();
        $inbox = Inbox::items($u);
        $access = self::access($u);

        return $this->ok([
            'counts' => array_map(fn ($c) => [
                'module' => $c['key'], 'label' => $c['label'], 'count' => (int) $c['count'],
                'new_this_week' => $c['fresh'], 'trend_pct' => $c['trend'],
            ], WidgetRegistry::resolve('counts', $u) ?? []),
            'tasks_by_status' => WidgetRegistry::resolve('donut', $u) ?? [],
            'inbox' => [
                'total' => count($inbox),
                'late' => count(array_filter($inbox, fn ($i) => $i['bucket'] === 0)),
                'items' => array_map(fn ($i) => [
                    'kind' => $i['kind'] ?? null, 'label' => $i['label'], 'title' => $i['title'], 'why' => $i['why'],
                    'due' => $i['due'], 'days' => $i['days'], 'target' => Inbox::target($i['url'] ?? null),
                ], array_slice($inbox, 0, 20)),
            ],
            'automation' => $access['flows'] ? FlowMonitor::daily(14) : null,
            'access' => $access,
        ]);
    }

    /** `GET ops/activity?before=&module=` — النشاطُ الذي يحقّ لي، صفحةً بمؤشّرٍ تنازليّ */
    public function activity(Request $r): Response
    {
        if ($deny = $this->gate($r, 'activity')) return $deny;
        $per = 30;
        $q = ActivityFeed::query($r->user());
        if (($b = (int) $r->query('before', '0')) > 0) $q->where('audits.id', '<', $b);
        if (($m = hub_str($r->query('module'))) !== '') $q->where('audits.module', $m);
        $rows = ActivityFeed::named($q->orderByDesc('audits.id')->limit($per + 1)->get(), $r->user());
        $page = $rows->take($per);

        return $this->ok([
            'items' => $page->map(fn ($a) => [
                'id' => (int) $a->id, 'action' => $a->action, 'user' => $a->user_name,
                'module' => $a->module, 'module_label' => hub_mod((string) $a->module)['label'] ?? null,
                'record_id' => $a->module && hub_mod((string) $a->module) ? $a->record_id : null,
                'name' => $a->name, 'created_at' => self::iso($a->created_at),
            ])->values()->all(),
            'next_before' => $rows->count() > $per ? (int) $page->last()->id : null,
        ]);
    }

    /** `GET ops/team` — دليلُ الفريق بوجهه المتاح لي (كاملٌ لـ`hr:v`، وأدنى للزميل) */
    public function team(Request $r): Response
    {
        if ($deny = $this->gate($r, 'team')) return $deny;
        $t = TeamDirectory::all();
        TeamDirectory::seen($t, true);
        $full = $t['mode'] === 'full';

        return $this->ok([
            'mode' => $t['mode'], 'total' => (int) $t['n'],
            'departments' => collect($t['depts'])->map(fn ($cards, $dept) => [
                'name' => (string) $dept,
                'members' => collect($cards)->map(fn ($c) => [
                    'id' => $c['id'], 'user_id' => $c['userId'] ?? null, 'name' => $c['name'], 'title' => $c['title'],
                    'status' => $c['status'], 'manager' => $c['manager'], 'company' => $c['company'],
                    'skills' => array_values($c['skills'] ?? []), 'needs_attention' => $full && (bool) ($c['alert'] ?? false),
                ])->values()->all(),
            ])->values()->all(),
            'alerts' => collect($t['alerts'])->map(fn ($a) => [
                'tone' => $a['tone'], 'title' => $a['title'], 'who' => $a['what'], 'why' => $a['why'], 'employee_id' => $a['id'],
            ])->values()->all(),
        ]);
    }

    /**
     * `GET ops/options/{ref}?q=` — خياراتُ حقلٍ مرجعيّ بمرشّحِ نموذج الويب نفسِه (`hub_ref_options_scoped`)،
     * ومنها `users`: سطحُ السجلات يستثنيها، فكان إسنادُ مهمّةٍ من الجوال مستحيلاً. البوّابة: حقلٌ مرئيٌّ
     * في وحدةٍ يكتب فيها القارئُ يشير إلى هذا المرجع — وإلا ٤٠٣ (لا دليلَ أسماءٍ مفتوحاً).
     */
    public function options(Request $r, string $ref): Response
    {
        if ($deny = $this->gate($r, 'activity')) return $deny;
        $u = $r->user();
        $needs = false;
        foreach (hub_modules() as $k => $def) {
            if (! hub_can($u, $k, 'a') && ! hub_can($u, $k, 'e')) continue;
            foreach ($def['fields'] as $f) {
                if (($f['ref'] ?? '') === $ref && hub_field_mode($u, $k, $f['key']) === '') { $needs = true; break 2; }
            }
        }
        if (! $needs) return Api::error(Api::FORBIDDEN, 403, 'لا حقلَ لك يشير إلى هذا المرجع');

        $q = mb_strtolower(trim(hub_str($r->query('q'))));
        $opts = collect(hub_ref_options_scoped($ref, null, $u))
            ->filter(fn ($name) => $q === '' || str_contains(mb_strtolower((string) $name), $q));

        return $this->ok([
            'ref' => $ref, 'total' => $opts->count(),
            'items' => $opts->take(50)->map(fn ($name, $id) => ['id' => (string) $id, 'name' => (string) $name])->values()->all(),
        ]);
    }

    /** `GET ops/kpis` — مؤشّراتُ المركز بقيمتها وهدفها وحكمِها واتّجاهِها */
    public function kpis(Request $r): Response
    {
        if ($deny = $this->gate($r, 'kpis')) return $deny;
        $rows = KpiCentre::rows($r->user(), false);

        return $this->ok([
            'summary' => KpiCentre::summary($rows),
            'items' => array_map(fn ($k) => [
                'id' => $k['id'], 'name' => $k['name'], 'value' => $k['value'], 'shown' => $k['shown'],
                'target' => $k['target'], 'target_shown' => $k['target_shown'], 'good' => $k['good'],
                'health' => $k['health'], 'health_label' => $k['health_label'] . ($k['why'] !== null && $k['health'] === 'nodata' ? ' — ' . $k['why'] : ''),
                'explain' => $k['explain'], 'owner' => $k['owner'], 'variance_pct' => $k['variance_pct'],
                'trend' => array_map(fn ($p) => ['at' => self::iso($p['at']), 'value' => (float) $p['value']], $k['trend']['series']),
                'rule' => ['version' => $k['rule']['version'], 'since' => self::iso($k['rule']['since']),
                    'sources' => array_map(fn ($x) => ['module' => $x['module'], 'label' => $x['label'], 'reads' => $x['reads'], 'visible' => $x['url'] !== null], $k['rule']['sources'])],
            ], $rows),
        ]);
    }

    /** `GET ops/flows?q=&enabled=` — المساراتُ بخريطتها ونبضِ آخر تشغيلاتها */
    public function flows(Request $r): Response
    {
        if ($deny = $this->gate($r, 'flows')) return $deny;
        $q = Flow::query();
        $q->orderByDesc('enabled')->orderByDesc('last_run_at')->orderBy('name')->orderBy('id');
        if (($t = trim(hub_str($r->query('q')))) !== '') $q->where('name', 'like', '%' . addcslashes($t, '%_\\') . '%');
        if (in_array($en = hub_str($r->query('enabled')), ['0', '1'], true)) $q->where('enabled', $en === '1');
        $flows = $q->get();
        $recent = FlowMonitor::recent($flows->pluck('id')->all(), 12);

        return $this->ok([
            'daily' => FlowMonitor::daily(14),
            'total' => $flows->count(), 'enabled' => $flows->where('enabled', true)->count(),
            'items' => $flows->map(fn (Flow $f) => self::flowCard($f)
                + ['recent' => ($recent[$f->id] ?? collect())->pluck('status')->values()->all()])->values()->all(),
        ]);
    }

    /** `GET ops/flows/{id}?before=` — المسارُ وسجلُّ تشغيله خطوةً خطوة */
    public function flow(Request $r, string $id): Response
    {
        if ($deny = $this->gate($r, 'flows')) return $deny;
        $f = Flow::find($id);
        if (! $f) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'المسار غير موجود');

        $per = 20; $rows = collect();
        if (FlowMonitor::ready()) {
            $q = FlowRun::where('flow_id', $f->id);
            if (($b = (int) $r->query('before', '0')) > 0) $q->where('id', '<', $b);
            $rows = $q->orderByDesc('id')->limit($per + 1)->get();
        }
        $page = $rows->take($per);

        return $this->ok([
            'flow' => self::flowCard($f),
            'runs' => $page->map(fn (FlowRun $x) => [
                'id' => (int) $x->id, 'status' => $x->status, 'status_label' => FlowMonitor::LABELS[$x->status] ?? $x->status,
                'ms' => $x->ms, 'module' => $x->module, 'record_id' => $x->record_id, 'created_at' => self::iso($x->created_at),
                'steps' => collect((array) $x->steps)->map(fn ($s) => [
                    'type' => $s['type'] ?? null, 'label' => self::ACTION_LABELS[$s['type'] ?? ''] ?? ($s['type'] ?? '—'),
                    'ok' => (bool) ($s['ok'] ?? false),
                    'error' => isset($s['error']) ? Redactor::text((string) $s['error']) : null,
                ])->values()->all(),
            ])->values()->all(),
            'next_before' => $rows->count() > $per ? (int) $page->last()->id : null,
        ]);
    }

    /** `PUT ops/flows/{id}` — `{enabled: bool}`: الحالةُ المطلوبةُ لا «اعكس»، فالإعادةُ على شبكةٍ ضعيفةٍ بلا أثر */
    public function flowEnabled(Request $r, string $id): Response
    {
        if ($deny = $this->gate($r, 'flows')) return $deny;
        $f = Flow::find($id);
        if (! $f) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'المسار غير موجود');
        if (! is_bool($on = $r->input('enabled'))) {
            return Api::error(Api::VALIDATION_FAILED, 422, 'حدّد الحالة المطلوبة', ['enabled' => ['قيمةٌ منطقيّةٌ مطلوبة']]);
        }
        if ($changed = (bool) $f->enabled !== $on) {
            $f->update(['enabled' => $on]);
            hub_audit($on ? 'تفعيل مسار' : 'تعطيل مسار', 'autos', $f->id, $f->name);
        }

        return $this->ok(['changed' => $changed, 'flow' => self::flowCard($f)]);
    }

    /** `GET ops/integrations` — صحّةُ كلِّ تكاملٍ وآخرُ نجاحٍ/فشل. قراءةٌ: الإعدادُ والأسرارُ على الويب */
    public function integrations(Request $r): Response
    {
        if ($deny = $this->gate($r, 'integrations')) return $deny;

        $items = [];
        foreach (Integrations::installed() as $k => $i) {
            $h = $i['health'] ?? Integrations::UNKNOWN;
            $stats = [];
            foreach ($i['stats'] as $label => $v) $stats[] = ['label' => (string) $label, 'value' => (string) $v];
            $items[] = [
                'key' => (string) $k, 'name' => $i['name'], 'direction' => $i['dir'], 'about' => $i['desc'],
                'health' => $h, 'health_label' => Integrations::HEALTH_LABELS[$h] ?? $h,
                'tone' => Integrations::HEALTH_TONE[$h] ?? 'g', 'state' => $i['state'],
                'last_ok_at' => self::iso($i['last_ok_at'] ?? null), 'last_fail_at' => self::iso($i['last_fail_at'] ?? null),
                'last_error' => ! empty($i['last_error']) ? Redactor::text((string) $i['last_error']) : null,
                'stats' => $stats,
            ];
        }

        return $this->ok(['items' => $items]);
    }

    /** `GET ops/security` — الوضعيّةُ وفحوصُها والفراملُ وأحدثُ جلسات الويب */
    public function security(Request $r): Response
    {
        if ($deny = $this->gate($r, 'security')) return $deny;
        $checks = SecurityPosture::checks();
        $live = now()->subMinutes(Sessions::LIVE_MIN);

        return $this->ok([
            'summary' => SecurityPosture::summary($checks),
            'checks' => collect($checks)->map(fn ($c) => [
                'key' => $c['key'], 'label' => $c['label'], 'tone' => $c['tone'], 'count' => (int) ($c['n'] ?? 0),
                'why' => $c['why'], 'fix' => $c['fix'],
            ])->values()->all(),
            'freezes' => collect(SecurityActions::FREEZES)->map(fn ($f, $k) => [
                'key' => $k, 'label' => $f[1], 'on' => (bool) setting($f[0], false),
            ])->values()->all(),
            'sessions' => DB::table('sessions_log')->leftJoin('users', 'users.id', '=', 'sessions_log.user_id')
                ->where('sessions_log.revoked', false)
                ->orderByDesc('sessions_log.last_seen_at')->orderByDesc('sessions_log.id')->limit(25)
                ->get(['sessions_log.id', 'users.name', 'sessions_log.ip', 'sessions_log.device', 'sessions_log.started_at', 'sessions_log.last_seen_at'])
                ->map(fn ($s) => [
                    'id' => (string) $s->id, 'user' => $s->name, 'ip' => $s->ip, 'device' => $s->device,
                    'started_at' => self::iso($s->started_at), 'last_seen_at' => self::iso($s->last_seen_at),
                    'live' => $s->last_seen_at && \Illuminate\Support\Carbon::parse($s->last_seen_at)->gt($live),
                ])->all(),
        ]);
    }

    /** `PUT ops/security/freeze/{key}` — `{on: bool}`. الشدُّ فوريّ، والرفعُ خلف تصعيد الهويّة */
    public function freeze(Request $r, string $key): Response
    {
        if ($deny = $this->gate($r, 'security')) return $deny;
        if (! isset(SecurityActions::FREEZES[$key])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');
        if (! is_bool($on = $r->input('on'))) {
            return Api::error(Api::VALIDATION_FAILED, 422, 'حدّد الحالة المطلوبة', ['on' => ['قيمةٌ منطقيّةٌ مطلوبة']]);
        }
        if (! $on && ($resp = $this->requireStepUp($r, 'action:security:unfreeze'))) return $resp;
        if ((bool) setting(SecurityActions::FREEZES[$key][0], false) !== $on) SecurityActions::freeze($key, $on);

        return $this->ok(['key' => $key, 'on' => $on]);
    }

    /** `DELETE ops/security/sessions/{id}` — إنهاءُ جلسةِ ويبٍ بعينها */
    public function revokeSession(Request $r, string $id): Response
    {
        if ($deny = $this->gate($r, 'security')) return $deny;

        return SecurityActions::revokeSession($id) ? $this->ok(['id' => $id, 'revoked' => true])
            : Api::error(Api::RESOURCE_NOT_FOUND, 404, 'الجلسة غير موجودة');
    }

    /** `GET ops/sales` — أرقامُ شاشة المبيعات نفسُها باختياراتها، وما يُتابَع منها */
    public function sales(Request $r): Response
    {
        if ($deny = $this->gate($r, 'sales')) return $deny;
        $u = $r->user();
        $companies = SalesScreen::companies($u);
        $pick = SalesScreen::filters($r->query(), $companies, null, $names = MirrorScope::seesCustomers($u));
        $a = $pick === null ? null : SalesScreen::answer($u, $pick['f']);
        if ($pick === null || $a === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك');
        $list = fn (array $of) => array_map(fn ($k, $n) => ['key' => (string) $k, 'label' => (string) $n], array_keys($of), $of);

        return $this->ok([
            'companies' => $list($companies),
            'metrics' => array_values(array_map(fn ($m) => ['key' => $m->key, 'label' => $m->label, 'definition' => $m->definition, 'by' => $m->dimensionsFor($names)], MetricRegistry::all())),
            'periods' => $list(SalesScreen::PERIODS), 'comparisons' => $list(DateRange::MODES), 'dimensions' => $list($names ? SalesQuestion::BY : array_diff_key(SalesQuestion::BY, ['customer' => 1])),
            'filters' => $pick['f'], 'filter_error' => $pick['bad'],
            'currency_label' => $a->currency === null ? null : CurrencyCode::label($a->currency),
            'answer' => array_diff_key($a->toArray(), ['source_link' => 1]),
            'followup' => self::followUpShape(SalesFollowUp::state($u, $a), $pick['f']['company']),
        ] + self::days($u, $a->current === null ? null : $pick['f']['company'], $pick['f']['metric']));
    }

    /** آخرُ ١٣ أسبوعاً يوماً يوماً بقارئ تقويم الويب وشرطِه: لا أيّامَ حيث لا رقمَ في الرأس. واليومُ الذي لم يصل `null` لا صفر */
    private static function days(User $u, ?string $company, string $metric): array
    {
        $d = $company === null ? null : SalesDays::for($u, $company, MetricRegistry::get($metric));
        if ($d === null) return ['days' => [], 'days_gap' => null];
        $out = [];
        for ($day = CarbonImmutable::parse($d['from'], 'UTC'); ($k = $day->toDateString()) <= $d['to']; $day = $day->addDay()) {
            $v = $d['days'][$k] ?? null;
            $out[] = ['day' => $k, 'value' => $v === null ? null : Money::of($v, $d['currency'])->toString(), 'open' => $v === null ? null : ['company' => $company, 'metric' => $metric, 'from' => $k, 'to' => $k]];
        }

        return ['days' => $out, 'days_gap' => $d['gap']];
    }

    /** `GET ops/sales/evidence` — المستنداتُ خلف الرقم، ٥٠ للصفحة */
    public function salesEvidence(Request $r): Response
    {
        if ($deny = $this->gate($r, 'sales')) return $deny;
        $w = fn (string $k) => SalesScreen::word($r->query(), $k);
        $gone = Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا مستنداتَ بهذه الاختيارات');
        if (! isset(SalesScreen::companies($r->user())[$w('company')]) || ! MetricRegistry::has($w('metric'))) return $gone;
        try {
            $e = SalesEvidence::page($r->user(), $w('metric'), $w('company'), DateRange::of($w('from'), $w('to')),
                $w('group') !== '' ? $w('by') : null, $w('group') !== '' ? $w('group') : null, max(1, $r->integer('page', 1)));
        } catch (\InvalidArgumentException) {
            return $gone;
        }
        if ($e === null) return $gone;

        return $this->ok(['label' => $e['label'], 'total' => $e['total'], 'currency_label' => $e['currency'], 'customers_visible' => $e['customers'],
            'items' => array_values($e['rows']->items()), 'count' => $e['rows']->total(), 'page' => $e['rows']->currentPage(), 'pages' => $e['rows']->lastPage()]);
    }

    /** `POST ops/sales/followup` — مهمّةٌ واحدةٌ بقرار إنسان؛ الإعادةُ تعيد المهمّةَ نفسَها */
    public function salesFollowUp(Request $r): Response
    {
        if ($deny = $this->gate($r, 'sales')) return $deny;

        return $this->idempotent($r, function () use ($r): Response {
            $d = $r->validate(SalesScreen::followUpRules());
            if (! isset(SalesScreen::companies($r->user())[$d['company']]) || ($q = SalesScreen::question($d)) === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك');
            $res = SalesFollowUp::open($r->user(), $q, $d);
            if (! $res['ok']) {
                return SalesFollowUp::mayDecide($r->user(), $d['company']) ? Api::error(Api::VALIDATION_FAILED, 422, 'لم تُنشأ المهمّة: ' . $res['why'])
                    : Api::error(Api::FORBIDDEN, 403, $res['why']);
            }

            return $this->ok(['created' => $res['created']] + self::followUpShape(SalesFollowUp::state($r->user(), SalesMetrics::compare($r->user(), $q)), $d['company']), $res['created'] ? 201 : 200);
        });
    }

    /** `POST ops/sales/followup/reject` — رفضٌ بسبب؛ لا يعود الاقتراحُ للانخفاض نفسِه */
    public function salesFollowUpReject(Request $r): Response
    {
        if ($deny = $this->gate($r, 'sales')) return $deny;

        return $this->idempotent($r, function () use ($r): Response {
            $d = $r->validate(['company' => ['required', 'string'], 'reason' => ['required', 'string', 'max:290']]);
            if (! isset(SalesScreen::companies($r->user())[$d['company']])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك');
            $res = SalesFollowUp::reject($r->user(), $d['company'], $d['reason']);

            return $res['ok'] ? $this->ok(['rejected' => true]) : Api::error(Api::VALIDATION_FAILED, 422, 'لم يُرفض: ' . $res['why']);
        });
    }

    public static function followUpShape(array $s, string $company): array
    {
        $people = $s['can_decide'] ? SalesFollowUp::assignable($company) : [];

        return ['task' => $s['task'], 'taken' => $s['taken'], 'proposed' => $s['proposal'] !== null, 'can_decide' => $s['can_decide'], 'draft' => $s['draft'],
            'assignees' => array_map(fn ($id, $n) => ['id' => (string) $id, 'name' => $n], array_keys($people), $people)];
    }

    private const ACTION_LABELS = ['notify' => 'إشعار', 'tg' => 'تلجرام', 'mail' => 'بريد', 'task' => 'إنشاء مهمة', 'set' => 'تعيين حقل', 'digital' => 'عمل لموظف رقمي'];

    private const OPS = ['eq' => '=', 'has' => 'يحوي', 'gt' => '>', 'lt' => '<'];

    private static function flowCard(Flow $f): array
    {
        $def = hub_mod((string) $f->module);

        return [
            'id' => $f->id, 'name' => $f->name, 'enabled' => (bool) $f->enabled,
            'module' => $f->module, 'module_label' => $def['label'] ?? $f->module,
            'trigger' => HubEvents::label((string) $f->event) . ($f->status_to ? " إلى «{$f->status_to}»" : ''),
            'condition' => $f->cond_field ? trim((collect($def['fields'] ?? [])->firstWhere('key', $f->cond_field)['label'] ?? $f->cond_field)
                . ' ' . (self::OPS[$f->cond_op] ?? '=') . ' ' . $f->cond_value) : null,
            'actions' => collect((array) $f->actions)->map(fn ($a) => [
                'type' => $a['type'] ?? null, 'label' => self::ACTION_LABELS[$a['type'] ?? ''] ?? ($a['type'] ?? '—'),
                'text' => \Illuminate\Support\Str::limit((string) ($a['text'] ?? $a['title'] ?? $a['value'] ?? ''), 120) ?: null,
            ])->values()->all(),
            'runs' => (int) $f->runs, 'last_run_at' => self::iso($f->last_run_at),
        ];
    }
}
