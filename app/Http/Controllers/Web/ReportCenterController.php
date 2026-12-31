<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Dashboard;
use App\Models\ReportExport;
use App\Models\SavedView;
use App\Support\Documents\Sealing\KeptFile;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Money\Money;
use App\Support\Platform\SchemaCache;
use App\Support\Reports\MetricTile;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportExporter;
use App\Support\Reports\ReportRun;
use App\Support\Reports\SavedReports;
use App\Support\Reports\Schedule\Recurrence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** مركزُ التقارير: ابحث بالسؤال، افتح، احفظ باسم، وجدول، ونزّل. الحسابُ والحقُّ في `App\Support\Reports` */
class ReportCenterController extends Controller
{
    public const PER_PAGE = 50;

    public function index(Request $r)
    {
        abort_if(hub_is_client($r->user()), 404);
        $find = SalesScreen::word($r->query(), 'q');
        $saved = SavedReports::mine($r->user());
        $edit = SalesScreen::word($r->query(), 'plan');
        $plan = null;
        foreach ($saved as $s) if ($s['id'] === $edit && $s['open'] && ! $s['fixed']) $plan = $s;

        $may = ReportCatalogue::readable($r->user());
        $files = ! SchemaCache::hasTable('report_exports') ? collect() : ReportExport::query()->where('user_id', $r->user()->id)->where('expires_at', '>', now())->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get();

        return view('reportcenter.index', ['find' => $find, 'asks' => ReportCatalogue::asks($find), 'reports' => ReportCatalogue::search($r->user(), $find), 'saved' => $saved, 'received' => SavedReports::received($r->user()), 'plan' => $plan,
            'people' => $plan === null ? [] : SavedReports::eligible(ReportCatalogue::find($r->user(), $plan['report']), $plan['params']['company']),
            'files' => $files, 'opens' => $files->filter(fn ($e) => isset($may[$e->report_key][$e->company_id]))->pluck('id')->all()]);
    }

    public function show(Request $r, string $key)
    {
        $run = $this->run($r, $key, $r->query());
        $page = max(1, min(1_000_000, $r->integer('page', 1)));
        [$rows, $total] = $run->rows($page, self::PER_PAGE);

        return view('reportcenter.show', ['run' => $run, 'd' => $run->def, 'a' => $run->answer(), 'f' => $run->filters->f, 'keep' => $run->filters->link(),
            'rows' => (new LengthAwarePaginator($rows, $total, self::PER_PAGE, $page))->withPath($run->def->url())->appends($run->filters->link()),
            'boards' => $run->answer()['headline'] === null ? [] : MetricTile::boards($r->user()), 'export' => ReportExporter::allowed($r->user(), $run->def), 'money' => fn (?string $v, bool $sign = false) => $v === null ? '—' : Money::group($v, $sign)]);
    }

    public function store(Request $r, string $key): RedirectResponse
    {
        $run = $this->run($r, $key, $r->post());
        $d = $r->validate(['name' => ['required', 'string', 'max:60']]);
        $v = SavedReports::save($r->user(), $run, trim($d['name']));

        return redirect()->route('reportcenter.index', ($run->filters->f['period'] ?? '') === 'custom' ? [] : ['plan' => $v->id])->with('ok', "حُفظ «{$v->name}»");
    }

    /** رقمُه الأوّل على لوحةٍ من لوحاته */
    public function pin(Request $r, string $key): RedirectResponse
    {
        $run = $this->run($r, $key, $r->post());
        $board = Dashboard::query()->find($r->string('board')->toString());
        abort_unless($board !== null && $board->editableBy($r->user()), 404);
        $why = MetricTile::pin($board, $run);

        return $why === null ? redirect()->route('dashboard', ['d' => $board->id])->with('ok', "أُضيف «{$run->def->title}» إلى «{$board->name}»") : back()->with('err', $why);
    }

    public function schedule(Request $r, string $id): RedirectResponse
    {
        $d = $r->validate(['frequency' => ['required', Rule::in(array_keys(Recurrence::ALL))], 'weekday' => ['nullable', 'integer', 'between:1,7'], 'monthday' => ['nullable', 'integer', 'between:1,' . Recurrence::LAST_SAFE_DAY],
            'hour' => ['required', 'integer', 'between:0,23'], 'people' => ['required', 'array', 'max:' . SavedReports::MAX_PEOPLE], 'people.*' => ['string', 'uuid']], ['people.required' => 'اختر مستلماً واحداً على الأقلّ', 'people.max' => 'الحدُّ ' . SavedReports::MAX_PEOPLE . ' مستلماً']);
        $v = $this->mine($r, $id);
        $s = SavedReports::schedule($r->user(), $v, ['day' => $d['frequency'] === Recurrence::WEEKLY ? ($d['weekday'] ?? null) : ($d['monthday'] ?? null)] + $d);

        return redirect()->route('reportcenter.index')->with('ok', "يُرسل «{$v->name}» " . Recurrence::words($s) . '، والموعدُ القادم ' . Recurrence::next($s, now()->toImmutable())->format('Y-m-d H:i'));
    }

    public function stop(Request $r, string $id): RedirectResponse
    {
        SavedReports::stop($v = $this->mine($r, $id));

        return redirect()->route('reportcenter.index')->with('ok', 'أُوقف إرسالُ ' . SavedReports::called($r->user(), $v));
    }

    public function destroy(Request $r, string $id): RedirectResponse
    {
        SavedReports::remove($v = $this->mine($r, $id));

        return redirect()->route('reportcenter.index')->with('ok', 'حُذف ' . SavedReports::called($r->user(), $v) . ' وموعدُه');
    }

    public function leave(Request $r, string $id): RedirectResponse
    {
        abort_unless(SavedReports::leave($r->user(), $id), 404);

        return redirect()->route('reportcenter.index')->with('ok', 'لن يصلك هذا التقرير بعد الآن');
    }

    public function export(Request $r, string $key): Response
    {
        $run = $this->run($r, $key, $r->post());
        $e = ReportExporter::start($r->user(), $run);
        if ($e instanceof Response) return $e;
        if ($e === null) return back()->with('err', 'لا أرقامَ متاحةً لتصديرها في هذه الاختيارات');
        try {
            if ($e->total <= ReportExporter::AT_ONCE) ReportExporter::advance($e, 8);
        } catch (\Throwable $x) {
            report($x);   // وسببُه بلغته في صفِّ الملفّ
        }
        $e->refresh();

        return match ($e->status) {
            ReportExport::READY => redirect()->route('reportcenter.file', $e->id),
            ReportExport::STOPPED => back()->with('err', (string) $e->reason),
            default => redirect()->route('reportcenter.index')->with('ok', 'التقريرُ طويل، ويُجهَّز الآن. تجده في «ملفّاتي» حين يكتمل'),
        };
    }

    /** لصاحبه وحده، والحقُّ يُقرأ الآن لا يومَ طُلب */
    public function download(Request $r, string $id): Response
    {
        $e = ReportExport::query()->where('user_id', $r->user()->id)->findOrFail($id);
        [$path, $why] = ReportExporter::deliver($e);
        if ($path === null) return redirect()->route('reportcenter.index')->with('err', (string) $why);
        KeptFile::toServe(ReportExporter::disk()->path($path));   // قبل القيد: ما لا يُفتح لم يُنزَّل
        hub_audit(ReportExporter::AUDIT_DOWNLOAD, ReportCatalogue::definition((string) $e->report_key)?->module, null, (string) $e->title, ['company_id' => $e->company_id, 'after' => ['file' => (string) $e->id, 'rows' => $e->rows]]);

        return ReportExporter::disk()->download($path, ReportExporter::name($e), ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** @param array<string, mixed> $in */
    private function run(Request $r, string $key, array $in): ReportRun
    {
        $run = ReportRun::open($r->user(), $key, $in, is_string($c = session('hub.company')) ? $c : null);
        abort_if($run === null, 404);

        return $run;
    }

    private function mine(Request $r, string $id): SavedView
    {
        return SavedReports::find($r->user(), $id) ?? abort(404);
    }
}
