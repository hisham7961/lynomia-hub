<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Support\Insights\Commerce\CustomerFollowUp;
use App\Support\Insights\Commerce\CustomersScreen;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;

/** من عملاؤنا ومن نخسره: الشرائحُ ومن توقّف واشتراكاتُ أودو، وخلف كلِّ عددٍ قائمتُه. الحارسُ `MirrorScope` */
class CompanyCustomersController extends Controller
{
    public function index(Request $r)
    {
        [$companies, $company] = $this->pick($r);
        $u = $r->user();
        $next = $company === '' ? null : (new CustomerFollowUp())->state($u, $company);

        return view('companycustomers.index', ['companies' => $companies, 'company' => $company, 's' => $company === '' ? null : CustomersScreen::read($u, $company),
            'next' => $next, 'people' => $next['can_decide'] ?? false ? SalesFollowUp::assignable($company) : []]);
    }

    public function records(Request $r)
    {
        [$companies, $company] = $this->pick($r);
        try {
            $p = $company === '' ? null : CustomersScreen::page($r->user(), $company, SalesScreen::word($r->query(), 'list'), max(1, $r->integer('page', 1)));
        } catch (\InvalidArgumentException) {
            abort(404);
        }
        abort_if($p === null, 404);
        $p['rows']->withPath(route('companycustomers.records'))->appends($r->except('page'));

        return view('companycustomers.records', $p + ['company' => $company, 'companyName' => $companies[$company], 'list' => SalesScreen::word($r->query(), 'list')]);
    }

    public function followUp(Request $r)
    {
        $d = $r->validate(self::RULES);
        abort_unless(isset(SalesScreen::companies($r->user())[$d['company']]) && MirrorScope::seesCustomers($r->user()), 404);

        return self::opened((new CustomerFollowUp())->open($r->user(), $d['company'], $d));
    }

    public function rejectFollowUp(Request $r)
    {
        $d = $r->validate(self::REJECT, ['reason.required' => 'اكتب سببَ الرفض']);
        abort_unless(isset(SalesScreen::companies($r->user())[$d['company']]) && MirrorScope::seesCustomers($r->user()), 404);

        return self::rejected((new CustomerFollowUp())->reject($r->user(), $d['company'], $d['reason']));
    }

    public const RULES = ['company' => ['required', 'string'], 'title' => ['nullable', 'string', 'max:200'], 'assignee_id' => ['nullable', 'uuid'], 'due' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today']];

    public const REJECT = ['company' => ['required', 'string'], 'reason' => ['required', 'string', 'max:290']];

    /** @param array{ok: bool, why?: string, task?: Task, created?: bool} $res */
    public static function opened(array $res)
    {
        if (! $res['ok']) return back()->withInput()->with('err', 'لم تُنشأ المهمّة: ' . $res['why']);
        if (! hub_scope(Task::query(), 'tasks')->whereKey($res['task']->id)->exists()) return back()->with('ok', 'لهذا مهمّةٌ عند زميلٍ لك');

        return redirect()->route('m.show', ['tasks', $res['task']->id])->with('ok', $res['created'] ? 'أُنشئت مهمّةُ المتابعة' : 'لهذا مهمّةٌ مفتوحة، وهذه هي');
    }

    /** @param array{ok: bool, why?: string} $res */
    public static function rejected(array $res)
    {
        return back()->with($res['ok'] ? 'ok' : 'err', $res['ok'] ? 'رُفض الاقتراح، ولن يعود لهذه الحالات نفسِها' : 'لم يُرفض: ' . $res['why']);
    }

    /** @return array{0: array<string, string>, 1: string} الشركاتُ والمختارةُ منها، و`''` إن لا شركةَ مفعَّلة */
    private function pick(Request $r): array
    {
        abort_if(($why = MirrorScope::denied($r->user())) !== null, 403, (string) $why);

        return self::choose($r, SalesScreen::companies($r->user()));
    }

    /** @param array<string, string> $companies @return array{0: array<string, string>, 1: string} */
    public static function choose(Request $r, array $companies): array
    {
        $asked = SalesScreen::word($r->query(), 'company');
        abort_if($asked !== '' && ! isset($companies[$asked]), 404);
        $last = session('hub.company');

        return [$companies, $asked !== '' ? $asked : (is_string($last) && isset($companies[$last]) ? $last : (string) array_key_first($companies))];
    }
}
