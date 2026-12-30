<?php

namespace Tests\Support\HiddenFields;

use App\Support\Assets\Custody;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Workspaces;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * كلُّ أبواب القراءة (GET) كما هي مسجَّلةٌ في التطبيق، بروابطَ حقيقيّةٍ على العالَم المزروع.
 *
 * البابُ ذو `{module}` يُفتح لكلِّ وحدة. وذو `{id}` يُسأل مرّةً بمعرّفٍ لا وجودَ له: أيَّ جدولٍ بحث عنه؟
 * فلا يُفتح إلا بمعرّفات وحدته، ولا يُسكَت عن بابٍ لم يُعرَف جدولُه (`$this->unopened`).
 */
trait Doors
{
    /** @var array<string, string> بابٌ لم يُفتح ⇒ ما سأل عنه */
    public array $unopened = [];
    /** @var array<string, string>|null */
    private ?array $mobileHeaders = null;
    /** @var array<string, string>|null */
    private ?array $apiHeaders = null;

    /** أبوابُ المحرّك العامّ: بابٌ واحدٌ لكلِّ الوحدات */
    public static function isGeneric(string $uri): bool
    {
        return str_contains($uri, '{module}');
    }

    /** @return array<string, list<string>> اسمُ الباب ⇒ روابطُه */
    protected function doors(callable $want): array
    {
        $given = $this->given();
        $out = $this->unopened = [];
        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) continue;
            $uri = $route->uri();
            $name = (string) ($route->getName() ?: $uri);
            if (! $want($name, $uri)) continue;
            if (isset($given[$name])) { $out[$name] = $given[$name]; continue; }
            if (self::isGeneric($uri)) {
                foreach (array_keys(hub_modules()) as $m) {
                    // صفحةُ السجلّ ذاتُ الشاشة الخاصّة تُفتح بصفوفها كلِّها، وغيرُها بصفٍّ واحد
                    $rows = $name === 'm.show' && view()->exists("modules.custom.$m") ? [0, 1, 2, 3] : [0];
                    foreach (str_contains($uri, 'd}') ? $rows : [0] as $r) {
                        $out[$name][] = '/' . strtr($uri, ['{module}' => $m, '{id}' => $this->ids[$m][$r], '{recordId}' => $this->ids[$m][$r]]);
                    }
                }
                $out[$name] = array_values(array_unique($out[$name]));
                continue;
            }
            if (! str_contains($uri, '{')) { $out[$name] = ['/' . ltrim($uri, '/')]; continue; }
            if (! preg_match('/^[^{]*(\{(?:id|projectId)\})[^{]*$/', $uri, $p)) { $this->unopened[$name] = $uri; continue; }
            $tables = $this->tablesAskedBy('/' . str_replace($p[1], $ghost = (string) Str::uuid(), $uri), $ghost);
            foreach (hub_modules() as $m => $def) {
                if (in_array($def['table'], $tables, true)) foreach ($this->ids[$m] as $id) $out[$name][] = '/' . str_replace($p[1], $id, $uri);
            }
            if (empty($out[$name])) foreach ($tables as $t) if (isset($this->extra[$t])) $out[$name][] = '/' . str_replace($p[1], $this->extra[$t], $uri);
            if (empty($out[$name])) $this->unopened[$name] = implode('، ', $tables);
        }

        return $out;
    }

    /** @return list<string> الجداولُ التي بحث فيها البابُ عن هذا المعرّف */
    private function tablesAskedBy(string $url, string $ghost): array
    {
        $hit = [];
        $on = true;
        DB::listen(function ($q) use (&$hit, &$on, $ghost) {
            if (! $on || ! in_array($ghost, array_filter($q->bindings, 'is_string'), true)) return;
            if (preg_match('/(?:from|update|into)\s+["`]?(\w+)["`]?/i', $q->sql, $m)) $hit[$m[1]] = 1;
        });
        $this->open($url);
        $on = false;

        return array_keys($hit);
    }

    /** يفتح البابَ بالقارئ، ويردّ القاعدةَ كما كانت @return array{0: int|string, 1: string} الرمزُ والمتن */
    protected function open(string $url): array
    {
        DB::beginTransaction();
        try {
            \Illuminate\Support\Facades\Cache::flush();
            if (preg_match('~^/(quote|changeorder)/([^/]+)/pdf$~', $url, $m)) {
                // متنُ الـPDF قبل ترميزه: محرّكُه يكتب النصَّ أشكالاً لا حروفاً
                $this->actingAs($this->reader);
                $body = $m[1] === 'quote' ? \App\Support\Documents\Proposal::html(\App\Models\Quote::findOrFail($m[2]), masked: true) : \App\Support\Documents\ChangeOrderDoc::html(\App\Models\ChangeOrder::findOrFail($m[2]));

                return [200, $body];
            }
            $api = str_starts_with($url, '/api/mobile/') ? $this->mobileHeaders : (str_starts_with($url, '/api/v1/') ? $this->apiHeaders : null);
            if ($api === null) $r = $this->actingAs($this->reader)->get($url);
            else { Auth::forgetGuards(); $r = $this->getJson($url, $api); }
            $code = $r->getStatusCode();
            $body = $r->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $r->streamedContent() : (string) $r->getContent();
            if ($code >= 500) $body = $r->exception?->getMessage() . ' @ ' . $r->exception?->getFile() . ':' . $r->exception?->getLine();

            return [$code, $body];
        } catch (\Throwable $e) {
            return ['استثناء', Str::limit($e->getMessage(), 300) . ' @ ' . $e->getFile() . ':' . $e->getLine()];
        } finally {
            while (DB::transactionLevel() > 1) DB::rollBack();
        }
    }

    /** ما في الصفحة دون بصماتها التي تتبدّل كلَّ طلب */
    public static function plain(string $body): string
    {
        $s = \Tests\TestCase::withoutOpaqueIds($body);
        $s = (string) preg_replace('/\bnonce="[^"]*"|\bnonce-[\w+\/=-]+/', 'nonce', $s);
        // مبدّلُ مساحة العميل في رأس كلِّ صفحة: قائمتُه عملاءُ الارتباطات النشطة، لا بيانَ سجلّ
        $s = (string) preg_replace('~<select class="inp" id="klsw".*?</select>~s', '', $s);

        return (string) preg_replace('/"(?:request_id|requestId|server_time|serverTime|generated_at|etag)"\s*:\s*"[^"]*"/', '""', $s);
    }

    private function cell(string $module, string $col, int $r = 0): string
    {
        return (string) DB::table(hub_mod($module)['table'])->where('id', $this->ids[$module][$r])->value($col);
    }

    /** أبوابٌ لا يُعرف رابطُها من اسمها: بحثٌ وأكوادٌ وفتراتٌ وحسابات @return array<string, list<string>> */
    private function given(): array
    {
        [$mate, $me] = [$this->mate->id, $this->reader->id];
        $code = fn (string $m, string $c, int $r = 0) => rawurlencode($this->cell($m, $c, $r));
        $day = fn (string $m, string $c, int $r) => substr($this->cell($m, $c, $r), 0, 10);
        [$from, $to] = [now()->subDays(40)->toDateString(), now()->addDays(40)->toDateString()];
        $role = $this->reader->role_id;
        $all = array_keys(hub_modules());
        $tabs = fn (string $u, array $keys) => array_map(fn ($t) => "$u?tab=$t", $keys);
        $each = fn (string $u) => array_map(fn ($m) => strtr($u, ['{m}' => $m, '{id}' => $this->ids[$m][0]]), $all);

        return [
            'graph.explore' => $each('/graph/explore?m={m}&id={id}'),
            'graph.expand' => $each('/graph/expand?m={m}&id={id}'),
            'mobile.comments.index' => $each('/api/mobile/v1/comments?module={m}&record_id={id}'),
            'mobile.files.index' => $each('/api/mobile/v1/attachments?module={m}&record_id={id}'),
            'search' => ['/search?q=' . rawurlencode('نص')],
            'search.mini' => ['/search/mini?q=' . rawurlencode('نص')],
            'mobile.search' => ['/api/mobile/v1/search?q=' . rawurlencode('نص')],
            'search.messages' => ['/search/messages?q=' . rawurlencode('تعليق')],
            'mobile.search.messages' => ['/api/mobile/v1/search/messages?q=' . rawurlencode('تعليق')],
            'identity.resolve' => array_map(fn ($q) => "/identity/resolve?q=$q", [$code('assets', 'code'), $code('products', 'code'), $code('stock', 'sku')]),
            'mobile.identity.resolve' => array_map(fn ($q) => "/api/mobile/v1/identity/resolve/$q", [$code('assets', 'code'), $code('products', 'code'), $code('stock', 'sku')]),
            'api/v1/identity/resolve/{q}' => array_map(fn ($q) => "/api/v1/identity/resolve/$q", [$code('assets', 'code'), $code('products', 'code'), $code('stock', 'sku')]),
            'identity.labels' => ['/identity/labels?all=1', '/identity/labels?ids=' . implode(',', $this->ids['assets'])],
            'custody.code' => ['/c/' . $code('assets', 'code')],
            'products.code' => ['/p/' . $code('products', 'code')],
            'stations.code' => ['/s/' . $code('stations', 'code')],
            'custody.category' => array_values(array_unique(array_map(fn ($r) => '/custody/cat/' . rawurlencode(Custody::catCode($this->cell('assets', 'type', $r))), [0, 1, 2]))),
            'calendar' => ['/calendar?m=' . now()->addMonthNoOverflow()->format('Y-m'), '/calendar?m=' . now()->format('Y-m'), '/calendar?m=' . now()->subMonthNoOverflow()->format('Y-m'), '/calendar?v=week&d=' . $day('tasks', 'due', 0)],
            'mobile.calendar' => ["/api/mobile/v1/calendar?from=$from&to=$to"],
            'reports.index' => ['/reports/daily', "/reports/daily?from=$from&to=$to", '/reports/daily?date=' . $day('updates', 'work_date', 1)],
            'reports.day' => array_map(fn ($r) => '/reports/daily/day?emp=' . $this->ids['hr'][$r] . '&date=' . $day('updates', 'work_date', $r), [0, 1]),
            'reports.review' => ['/reports/review', '/reports/review?status=needs_revision', '/reports/review?status=accepted'],
            'reports.monthly' => ['/reports/monthly', '/reports/monthly?month=' . substr($day('attend', 'date', 1), 0, 7)],
            'reports.monthly.employee' => array_map(fn ($r) => '/reports/monthly/employee?emp=' . $this->ids['hr'][$r] . '&month=' . substr($day('attend', 'date', $r), 0, 7), [0, 1]),
            'reports.monthly.export' => ['/reports/monthly/export?month=' . substr($day('attend', 'date', 1), 0, 7), '/reports/monthly/export?mode=payroll&month=' . substr($day('attend', 'date', 1), 0, 7)],
            'portal.employee' => [...$tabs('/employee/' . $this->ids['hr'][0], ['profile', 'reports', 'assets', 'station', 'telecom', 'systems', 'endpoint', 'performance']),
                ...$tabs('/employee/' . $this->ids['hr'][1], ['profile', 'reports', 'assets', 'station', 'telecom', 'systems', 'endpoint'])],
            'quality.index' => $tabs('/admin/quality', array_keys((new \ReflectionClass(\App\Http\Controllers\Web\QualityController::class))->getConstant('TABS'))),
            'tech.workspace' => $tabs('/w/digital/tech', array_keys((new \ReflectionClass(\App\Http\Controllers\Web\TechWorkspaceController::class))->getConstant('TABS'))),
            'costs.index' => ['/costs', ...array_map(fn ($p) => "/costs?p=$p", $this->ids['projects'])],
            'recs' => ['/recommendations', '/recommendations?p=' . $this->ids['projects'][0]],
            'capacity' => ['/capacity', "/capacity?from=$from&to=$to"],
            'mobile.reports.daily' => ["/api/mobile/v1/reports/daily?from=$from&to=$to", '/api/mobile/v1/reports/daily?date=' . $day('updates', 'work_date', 1)],
            'api.v1.reports.daily' => ['/api/v1/reports/daily?date=' . $day('updates', 'work_date', 1), "/api/v1/reports/daily?from=$from&to=$to"],
            'access.role' => ["/admin/access/role/$role"],
            'roles.edit' => ["/admin/roles/$role/edit"],
            'users.edit' => ["/admin/users/$mate/edit"],
            'dm.thread' => ["/dm/$mate"], 'dm.since' => ["/dm/$mate/since"],
            'mobile.dm.messages' => ["/api/mobile/v1/dm/threads/$mate/messages"], 'mobile.dm.since' => ["/api/mobile/v1/dm/threads/$mate/since"],
            'features.show' => ['/admin/features/' . FeatureRegistry::keys()[0]],
            'workspace' => array_map(fn ($k) => "/w/$k", array_keys(Workspaces::for($this->reader))),
            'security.event' => ['/admin/security/event/audit/' . DB::table('audits')->min('id')],
            'security.ip' => ['/admin/security/ips/127.0.0.1'],
            'system.trace' => ['/system/trace/trace-0'],
            'audit.index' => ['/admin/audit', '/admin/audit?module=fin', '/admin/audit?module=hr'],
            'audit.show' => array_map(fn ($i) => "/admin/audit/$i", DB::table('audits')->where('user_id', $mate)->orderBy('id')->pluck('id')->all()),
            'mobile.clients.members.index' => ['/api/mobile/v1/clients/' . $this->ids['clients'][0] . '/members'],
            'mobile.ops.options' => array_map(fn ($ref) => "/api/mobile/v1/ops/options/$ref", ['clients', 'suppliers', 'projects', 'hr', 'banks', 'assets', 'users', 'companies']),
            'reports.projects.show' => array_map(fn ($id) => "/reports/projects/$id", $this->ids['projects']),
        ];
    }

    /** جلستا الجوال وواجهةِ التكامل للقارئ نفسِه */
    protected function openApiSessions(): void
    {
        $this->mobileHeaders = $this->bearer($this->mobileLogin($this->reader)['access_token']);
        $this->apiHeaders = ['Authorization' => 'Bearer ' . $this->apiToken($this->reader)];
    }
}
