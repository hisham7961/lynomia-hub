<?php

namespace App\Http\Controllers\Api;

use App\Support\Platform\Api;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportDefinition;
use App\Support\Reports\ReportRun;
use App\Support\Reports\SavedReports;
use App\Support\Insights\Sales\SalesScreen;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** مركزُ التقارير على الجوال: الكتالوجُ والمحفوظُ والتقريرُ بصفوفه وبيانات رسمه — بقارئ شاشة الويب وبابها */
class MobileReportCenterController extends MobileWorkflowController
{
    private const PER_PAGE = 50;

    /** `GET ops/reports` — ما يفتح لهذا الحساب، و`q` سؤالُه */
    public function catalogue(Request $r): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $found = ReportCatalogue::search($r->user(), SalesScreen::word($r->query(), 'q'));

        return $this->ok(['groups' => array_map(fn ($k, $n) => ['key' => $k, 'label' => $n], array_keys(ReportCatalogue::GROUPS), array_values(ReportCatalogue::GROUPS)),
            'reports' => array_map(fn (ReportDefinition $d) => ['key' => $d->key, 'title' => $d->title, 'question' => $d->question, 'source' => $d->source, 'group' => $d->group, 'runs' => $d->runs(), 'filters' => $d->filters, 'url' => $d->url()], $found)]);
    }

    /** `GET ops/reports/saved` — محفوظاتُه بمواعيدها، وما يصله من زملائه */
    public function saved(Request $r): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;

        return $this->ok(['saved' => array_map(fn (array $s) => ['params' => (object) $s['params']] + array_diff_key($s, ['url' => 1]), SavedReports::mine($r->user())), 'received' => SavedReports::received($r->user())]);
    }

    /** `GET ops/reports/run/{key}` — الأرقامُ والأعمدةُ والصفوفُ (٥٠ للصفحة) وبياناتُ الرسم */
    public function run(Request $r, string $key): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $run = ReportRun::open($r->user(), $key, $r->query());
        if ($run === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا تقريرَ بهذه الاختيارات يفتح لحسابك');
        $page = max(1, min(1_000_000, $r->integer('page', 1)));
        [$rows, $total] = $run->rows($page, self::PER_PAGE);

        return $this->ok(['report' => $run->answer(), 'when' => $run->when(), 'items' => array_map(fn (array $x) => ['level' => $x['level'], 'cells' => (object) $x['cells']], $rows),
            'count' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::PER_PAGE)), 'filters' => (object) $run->filters->link(), 'filter_error' => $run->filters->bad]);
    }
}
