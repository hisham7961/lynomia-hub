<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Fabric\Authority\Authorities;
use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Authority\Policy;
use App\Support\Fabric\Authority\Speaks;
use App\Support\Fabric\Authority\WhatItWouldChange;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Figures\StoreSales;
use App\Support\Fabric\Identity\DecisionRefused;
use App\Support\Fabric\Intake\Persons;
use App\Support\Fabric\Keep\Forget;
use App\Support\Fabric\Keep\Limit;
use App\Support\Fabric\Keep\Retention;
use App\Support\Fabric\Lineage\Together;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Platform\BusinessDate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * قواعدُ المصادر، للمالك وحده: من يُعتمد قولُه في كلِّ نوع، وكم تُحفظ حقائقُه، ونسيانُ شخص.
 * الاعتمادُ يُعرض أثرُه قبل أن يُقرَّر. والحذفُ والنسيانُ لا رجعةَ فيهما فيُسألان عن الهويّة.
 */
class SourceRulesController extends Controller
{
    private const OWNER_ONLY = 'قواعدُ المصادر يضعها المالكُ وحده';

    public function index(Request $r, Authorities $authorities, WhatItWouldChange $change, Retention $keep)
    {
        $companies = $this->companies($r->user());
        $company = SalesScreen::word($r->query(), 'company');
        abort_if($company !== '' && ! isset($companies[$company]), 404);
        if ($company === '') $company = is_string($c = session('hub.company')) && isset($companies[$c]) ? $c : (string) array_key_first($companies);
        if ($company === '') return view('sourcerules.index', ['companies' => [], 'company' => '']);

        $facts = [];
        foreach (FactScope::isOn($company) ? Facts::ALL : [] as $fact => $its) {
            $telling = Authorities::telling($company, $fact);
            $isNew = $authorities->history($company, $fact) === [];
            // بلا قرارٍ بعد: من أوّل يومٍ قاله مصدر، فتُجمع الأيّامُ كلُّها. وبعده من اليوم فلا يتغيّر ما مضى سهواً
            $first = $isNew ? substr((string) FactScope::forCompany($its['dataset'], $company)->min("fabric_{$its['dataset']}.on_day"), 0, 10) : '';
            $facts[$fact] = ['from' => $first === '' ? BusinessDate::today() : $first, 'label' => $its['label'], 'means' => $its['means'], 'telling' => $telling, 'suggested' => $isNew ? Facts::suggested($telling) : [], 'parts' => array_map(static fn (Speaks $one): array => self::said($one, $telling), array_reverse($authorities->over($company, $fact)))];
        }

        return view('sourcerules.index', [
            'companies' => $companies, 'company' => $company, 'isOn' => FactScope::isOn($company), 'facts' => $facts, 'policy' => Policy::of($company), 'invoiced' => Policy::invoiced($company), 'draft' => $this->draft($r, $company, $change, $facts),
            'limits' => array_values(array_filter($keep->limits($company), static fn (Limit $one): bool => ! Datasets::get($one->dataset)->isStanding())), 'least' => Retention::LEAST_DAYS, 'people' => Forget::KINDS,
        ]);
    }

    /** اعتمادُ من يتكلم، على ما عُرض */
    public function speak(Request $r, Authorities $authorities, WhatItWouldChange $change): RedirectResponse
    {
        $d = $r->validate(['company' => ['required', 'string'], 'fact' => ['required', 'string'], 'from' => ['required', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'sources' => ['nullable', 'array', 'max:50'], 'sources.*' => ['string'],
            'why' => ['required', 'string', 'max:500'], 'seen' => ['required', 'string', 'size:32']], ['why.required' => 'اكتب السبب: يبقى مع القرار', 'why.max' => 'السببُ أطولُ من ٥٠٠ حرف']);
        abort_unless(isset($this->companies($r->user())[$d['company']]), 404);
        $sources = array_values($d['sources'] ?? []);
        try {
            $its = $change->of($r->user(), $d['company'], $d['fact'], $d['from'], $d['to'] ?? null, $sources);
            $authorities->decide($r->user(), $d['company'], $d['fact'], $d['from'], $d['to'] ?? null, $sources, $d['why'], $d['seen'], $its['compared']);
        } catch (DecisionRefused $no) {
            abort_if(in_array($no->status, [403, 404], true), $no->status, $no->getMessage());

            return back()->withInput()->with('err', 'لم يُعتمد: ' . $no->getMessage());
        }

        return redirect()->route('sourcerules.index', ['company' => $d['company']])->with('ok', $sources === [] ? 'سُجّل: لا متكلم في هذه الأيام، فلا يُجمع فيها شيء' : 'اعتُمد. يُجمع من الآن بقول من اخترته');
    }

    /** كم يبقى نوعٌ. وما مضى أجلُه يُحذف في الليلة التالية */
    public function keep(Request $r, Retention $keep): RedirectResponse
    {
        $d = $r->validate(['company' => ['required', 'string'], 'dataset' => ['required', 'string'], 'days' => ['nullable', 'integer', 'min:' . Retention::LEAST_DAYS, 'max:36500'], 'why' => ['required', 'string', 'max:300']],
            ['days.min' => 'أقلُّ مدّةٍ ' . Retention::LEAST_DAYS . ' يوماً', 'days.integer' => 'اكتب عددَ الأيام، أو اتركه فارغاً ليبقى بلا نهاية', 'days.max' => 'اكتب عددَ أيامٍ أقلّ، أو اتركه فارغاً ليبقى بلا نهاية', 'why.required' => 'اكتب السبب: يبقى مع الاختيار', 'why.max' => 'السببُ أطولُ من ٣٠٠ حرف']);
        abort_unless(isset($this->companies($r->user())[$d['company']]) && isset(Datasets::all()[$d['dataset']]) && ! Datasets::get($d['dataset'])->isStanding(), 404);
        if ($stop = hub_require_stepup(route('sourcerules.index', ['company' => $d['company']], false))) return $stop;
        $days = isset($d['days']) ? (int) $d['days'] : null;
        $keep->choose($d['company'], $d['dataset'], $days, $d['why'], $r->user());

        return back()->with('ok', Words::dataset($d['dataset']) . ($days === null ? ': تبقى بلا نهاية' : ": يُحذف ما مضى عليه أكثرُ من {$days} يوماً ابتداءً من الليلة"));
    }

    /** ما كُتب هنا لا يُحفظ ولا يعود إلى الصفحة */
    public function forget(Request $r, Forget $forget): RedirectResponse
    {
        $its = Validator::make($r->only('company', 'kind', 'value'), ['company' => ['required', 'string'], 'kind' => ['required', 'in:' . implode(',', array_keys(Forget::KINDS))], 'value' => ['required', 'string', 'max:200']], ['value.required' => 'اكتب ما يُعرف به', 'value.max' => 'ما كتبتَه أطولُ من ٢٠٠ حرف']);
        $isAnybody = ! $its->fails() && Persons::canBe((string) $r->input('kind'), (string) $r->input('value'));
        if (! $isAnybody) return back()->withInput($r->only('company', 'kind'))->withErrors($its->fails() ? $its : ['value' => Words::nobody()]);
        abort_unless(isset($this->companies($r->user())[$company = (string) $r->input('company')]), 404);
        if ($stop = hub_require_stepup(route('sourcerules.index', ['company' => $company], false))) return $stop;
        $met = $forget->person($company, (string) $r->input('kind'), (string) $r->input('value'), $r->user());

        return back()->with($met === 0 ? 'err' : 'ok', $met === 0 ? 'لا أحدَ يُعرف بهذا في مصادر هذه الشركة. لم يتغيّر شيء' : 'نُسي: أُزيل من ' . \App\Support\Platform\Counted::of($met, 'row') . '، وبقيت المبالغ');
    }

    /**
     * ما كُتب في النموذج وأثرُه، قبل أن يُقرَّر.
     *
     * @param  array<string, array<string, mixed>>  $facts
     * @return ?array<string, mixed>
     */
    private function draft(Request $r, string $company, WhatItWouldChange $change, array $facts): ?array
    {
        $in = $r->query();
        $fact = SalesScreen::word($in, 'fact');
        if (! isset($facts[$fact])) return null;
        [$from, $to] = [SalesScreen::word($in, 'from'), SalesScreen::word($in, 'to')];
        $places = array_filter(is_array($in['place'] ?? null) ? $in['place'] : [], static fn (mixed $one): bool => is_string($one) && ctype_digit($one));
        $its = ['fact' => $fact, 'from' => $from, 'to' => $to, 'places' => $places, 'refused' => null, 'seen' => null];
        if (count(array_unique($places)) !== count($places)) return ['refused' => 'اثنان في المكان نفسِه. اختر لكلِّ مصدرٍ مكاناً غير مكان الآخر'] + $its;
        asort($places);
        $sources = array_map('strval', array_keys($places));
        try {
            $told = $change->of($r->user(), $company, $fact, $from, $to === '' ? null : $to, $sources);
        } catch (DecisionRefused $no) {
            return ['refused' => $no->getMessage()] + $its;
        }

        return ['seen' => $told['seen'], 'sources' => $sources, 'names' => array_map(static fn (string $id): string => $facts[$fact]['telling'][$id]['name'], $sources),
            'days' => $told['days'] === null ? null : ['from' => $told['days']->from->toDateString(), 'to' => $told['days']->to->toDateString()], 'before' => self::plain($told['before']), 'after' => self::plain($told['after'])] + $its;
    }

    /** @return ?array{why: ?string, orders: int, amounts: list<array<string, string>>} */
    private static function plain(?Together $one): ?array
    {
        return $one === null ? null : ['why' => $one->why(), 'orders' => $one->facts, 'amounts' => array_map(StoreSales::amount(...), $one->amounts)];
    }

    /**
     * @param  array<string, array<string, mixed>>  $telling
     * @return array<string, mixed>
     */
    private static function said(Speaks $one, array $telling): array
    {
        return ['from' => $one->from, 'to' => $one->to, 'names' => array_map(static fn (string $id): string => $telling[$id]['name'] ?? 'مصدر محذوف', $one->sources), 'because' => $one->because, 'by' => $one->by, 'at' => $one->at, 'is_over' => $one->isOver, 'is_decided' => $one->version !== null];
    }

    /** ما فيها مصدرٌ أو فُعّلت لها: النسيانُ والحفظُ يلزمان والقدرةُ مطفأة @return array<string, string> */
    private function companies(?User $u): array
    {
        abort_unless($u !== null && hub_is_owner($u), 403, self::OWNER_ONLY);
        if (! FactScope::isReady()) return [];

        return StoreSales::named(array_values(array_unique([...FactScope::companies('selling', $u), ...DB::table('connect_sources')->whereNotNull('company_id')->distinct()->pluck('company_id')->map('strval')->all()])));
    }
}
