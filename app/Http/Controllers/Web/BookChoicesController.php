<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Insights\Books\Choices\ChoiceDesk;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Choices\AccountRoles;
use App\Support\Metrics\Books\Choices\Confirmed;
use App\Support\Metrics\Books\Choices\TaxKinds;
use App\Support\Metrics\Books\Tax\TaxAgainstRate;
use App\Support\Metrics\DateRange;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Figure;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** أنواعُ الضرائب وحساباتُ المالك والقروض: يقترح شخصٌ ويعتمد ثانٍ. الحكمُ كلُّه في `ChoiceDesk` */
class BookChoicesController extends Controller
{
    public function index(Request $r)
    {
        $open = $this->open($r);
        $asked = SalesScreen::word($r->query(), 'of');
        abort_if($asked !== '' && ! isset(ChoiceDesk::SUBJECTS[$asked]), 404);
        $of = $asked !== '' ? $asked : ($open[0] ?? 'role');
        $companies = ChoiceDesk::companies($r->user(), $of);
        if ($companies === []) return view('companybooks.choices', ['companies' => [], 'pick' => '', 'of' => $of, 'tabs' => $open]);
        [, $pick] = CompanyCustomersController::choose($r, $companies);
        $b = Books::for($r->user(), $pick);

        return view('companybooks.choices', ['companies' => $companies, 'pick' => $pick, 'of' => $of, 'tabs' => $open, 's' => ChoiceDesk::state($r->user(), $b, $of), 'means' => $of === 'role' ? AccountRoles::meanings() : [], 'cur' => $b->stop === null ? CurrencyCode::label($b->currency) : '',
            'fig' => fn (string $v) => CurrencyCode::iso($b->currency) === null ? '—' : Figure::of(Money::of($v, $b->currency))] + self::recorded($b, $of));
    }

    public function act(Request $r)
    {
        $this->open($r);
        $in = $r->validate(self::rules(), ['do.*' => 'اختر ما تريد', 'choice.*' => 'اختر من القائمة', 'text.max' => 'الملاحظةُ أطولُ من ' . ChoiceDesk::NOTE_MAX . ' حرف']);
        $no = ChoiceDesk::refusal($r->user(), $in['company'], $in['of'], $in['do']);
        abort_if(($no['code'] ?? '') === 'missing', 404);
        abort_if($no !== null, 403, (string) ($no['why'] ?? ''));
        if (ChoiceDesk::DOES[$in['do']] && ($stop = hub_require_stepup(keepForm: true))) return $stop;
        $res = ChoiceDesk::act($r->user(), $in['company'], $in['of'], $in['do'], $in);
        abort_if($res['code'] === 'missing', 404);
        abort_if($res['code'] === 'forbidden', 403, (string) $res['why']);
        $to = redirect()->route('companybooks.choices', ['of' => $in['of'], 'company' => $in['company']]);

        return $res['ok'] ? $to->with('ok', ['asked' => 'أُرسل، وينتظر شخصاً ثانياً', 'confirmed' => 'اعتُمد', 'refused' => 'رُفض', 'withdrawn' => 'سُحب'][$res['code']]) : $to->withInput()->with('err', $res['why']);
    }

    /** المسجَّلُ في سنةٍ حتى أمس. للويب والجوال @return array{period: ?array{from: string, to: string}, recorded: array<string, array<string, mixed>>, kinds: array<string, string>} */
    public static function recorded(Books $b, string $of): array
    {
        $to = now()->subDay();
        $range = DateRange::of($to->copy()->subYear()->addDay()->toDateString(), $to->toDateString(), 'days');
        $of = $of === 'tax' ? TaxAgainstRate::of($b, $range) : null;
        if ($of === null) return ['period' => null, 'recorded' => [], 'kinds' => []];
        $w = $b->during('books', $range);
        $kinds = [];
        foreach (TaxAgainstRate::byKind($b, $of) as $k => $v) $kinds[$k === Confirmed::NONE ? 'لم يُصنَّف' : (TaxKinds::names()[$k] ?? $k)] = $v;

        return ['period' => ['from' => $w->range->from(), 'to' => $w->range->to()], 'recorded' => $of, 'kinds' => $kinds];
    }

    /** للويب والجوال @return array<string, mixed> */
    public static function rules(): array
    {
        return ['company' => ['required', 'string', 'max:36'], 'of' => ['required', 'string', Rule::in(array_keys(ChoiceDesk::SUBJECTS))], 'do' => ['required', 'string', Rule::in(array_keys(ChoiceDesk::DOES))],
            'key' => ['nullable', 'string', 'max:64'], 'choice' => ['nullable', 'string', 'max:40'], 'id' => ['nullable', 'string', 'max:36'], 'text' => ['nullable', 'string', 'max:' . ChoiceDesk::NOTE_MAX]];
    }

    /** @return list<string> */
    private function open(Request $r): array
    {
        $why = MirrorScope::deniedArea(Books::AREA, $r->user());
        abort_if($why !== null, 403, (string) $why);
        $u = $r->user();
        if (! $u instanceof User) abort(403);

        return ChoiceDesk::open($u);
    }
}
