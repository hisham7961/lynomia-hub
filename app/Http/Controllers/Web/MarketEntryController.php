<?php

namespace App\Http\Controllers\Web;

use App\Models\Strategy\Market;
use App\Support\Insights\Strategy\Entry\EntryBook;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Entry\Gaps;
use App\Support\Insights\Strategy\Entry\Partners;
use App\Support\Insights\Strategy\Entry\Places;
use App\Support\Insights\Strategy\Entry\Questions;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Research\Statistics\OfficialNumbers;
use App\Support\Security\StepUp;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** الأسواقُ وأوراقُ دخولها. المنطقُ في `App\Support\Insights\Strategy\Entry` */
class MarketEntryController extends StrategySectionController
{
    protected const SECTION = SectionAccess::MARKET;

    protected const NAMES = ['name' => 'اسم السوق', 'country' => 'البلد', 'about' => 'ما يدخل فيه', 'buyers' => 'لمن', 'why' => 'السبب', 'question' => 'السؤال', 'kind' => 'من أين الجواب', 'body' => 'الجواب', 'number' => 'الرقم', 'number_to' => 'إلى', 'currency' => 'العملة',
        'counts' => 'ماذا يعدّ الرقم', 'year' => 'العام', 'source' => 'المصدر', 'url' => 'الرابط', 'seen_on' => 'يوم الاطلاع', 'offer' => 'بماذا ندخل', 'stops' => 'متى نتوقف', 'note' => 'الملاحظة', 'verdict' => 'القرار', 'due' => 'الموعد', 'asks.*.note' => 'كيف حُسم',
        'said' => 'الفجوة', 'role' => 'دوره', 'state' => 'الحال', 'checks.*.paper' => 'ما يُثبته', 'checks.*.until' => 'آخرُ يومٍ لورقته'];

    /** قواعدُ الكتابة، يقرؤها الجوال @return array<string, list<mixed>> */
    public static function rules(string $of): array
    {
        $number = ['nullable', 'string', 'regex:/^-?\d{1,15}(\.\d{1,6})?$/'];

        return match ($of) {
            'market' => ['name' => ['required', 'string', 'max:120'], 'country' => ['nullable', 'string', 'max:60'], 'about' => ['nullable', 'string', 'max:500'], 'buyers' => ['nullable', Rule::in(array_keys(Questions::BUYERS))]],
            'fact' => ['question' => ['required', Rule::in(array_keys(Questions::ALL))], 'kind' => ['required', Rule::in(array_keys(Questions::KINDS))], 'body' => ['nullable', 'string', 'max:2000'], 'number' => $number, 'number_to' => $number, 'currency' => ['nullable', Rule::in(RivalDesk::CURRENCIES)],
                'counts' => ['nullable', 'string', 'max:200'], 'year' => ['nullable', 'integer', 'between:1990,2100'], 'source' => ['nullable', 'string', 'max:200'], 'url' => ['nullable', 'url:http,https', 'max:500'], 'seen_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']],
            'paper' => ['on' => ['required', 'integer', 'min:0'], 'offer' => ['required', 'string', 'max:2000'], 'asks' => ['nullable', 'array:' . implode(',', array_keys(Questions::ASKS))], 'asks.*.state' => ['nullable', Rule::in(array_keys(Questions::ASK_STATES))], 'asks.*.note' => ['nullable', 'string', 'max:200'],
                'stops' => ['nullable', 'string', 'max:2000'], 'note' => ['nullable', 'string', 'max:2000']],
            'gap' => ['kind' => ['required', Rule::in(array_keys(Gaps::KINDS))], 'said' => ['required', 'string', 'max:1000'], 'offer' => ['nullable', 'string', 'max:500'], 'source' => ['required', 'string', 'max:200'], 'url' => ['nullable', 'url:http,https', 'max:500'], 'seen_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']],
            'partner' => ['role' => ['required', Rule::in(array_keys(Partners::ROLES))], 'source' => ['required', 'string', 'max:200'], 'url' => ['nullable', 'url:http,https', 'max:500'], 'seen_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'note' => ['nullable', 'string', 'max:1000']],
            'partner_change' => self::rules('partner') + ['partner' => ['required', 'uuid'], 'on' => ['required', 'integer', 'min:1'], 'state' => ['required', Rule::in(array_keys(Partners::STATES))], 'why' => ['nullable', 'string', 'max:500'], 'checks' => ['nullable', 'array:' . implode(',', array_keys(Partners::CHECKS))], 'checks.*.state' => ['nullable', Rule::in(array_keys(Partners::ANSWERS))],
                'checks.*.paper' => ['nullable', 'string', 'max:200'], 'checks.*.until' => ['nullable', 'date_format:Y-m-d']],
            'decision' => ['why' => ['required', 'string', 'max:2000'], 'due' => ['nullable', 'date_format:Y-m-d', 'after:today'], 'seen' => ['required', 'string', 'size:64']],
            default => throw new \InvalidArgumentException($of),
        };
    }

    public function index(Request $r)
    {
        $u = $this->reader($r);
        [$companies, $company] = $this->companies($r, $u);
        $all = $company === null ? ['rows' => [], 'more' => 0] : EntryBook::markets($u, $company);

        return view('markets.index', ['companies' => $companies, 'company' => $company, 'mayWrite' => $company !== null && SectionAccess::mayWrite(self::SECTION, $u, $company), 'places' => $company === null ? ['new' => [], 'refused' => []] : Places::of($u, $company)] + $all);
    }

    public function show(Request $r, string $id)
    {
        $u = $this->reader($r);
        $m = EntryBook::market($u, $id);
        $page = EntryBook::page($u, $m);
        $p = $page['paper'];
        $by = $p === null ? [] : EntryDesk::writers($m->id);

        return view('markets.show', $page + ['gaps' => Gaps::of($u, $m), 'partners' => Partners::of($m), 'extras' => Gaps::areReady() && Partners::areReady(), 'mayWrite' => SectionAccess::mayWrite(self::SECTION, $u, $m->company_id), 'mayTask' => hub_can($u, 'tasks', 'a'), 'confirmed' => StepUp::fresh(),
            'verdicts' => $p === null ? [] : array_filter(EntryBook::VERDICTS, fn ($v) => EntryDesk::decides($u, $by, $v), ARRAY_FILTER_USE_KEY)]);
    }

    public function act(Request $r)
    {
        $u = $this->reader($r);
        $do = hub_str($r->input('do'));
        if ($do === 'add') {
            [, $company] = $this->companies($r, $u);
            abort_if($company === null, 404);

            return $this->back(EntryDesk::add($u, $company, $this->read($r, self::rules('market'))), 'أُضيف السوق. ابدأ بما تعرف مصدرَه.');
        }
        if ($do === 'unfit') {
            [, $company] = $this->companies($r, $u);
            abort_if($company === null, 404);
            $in = $this->read($r, ['country_code' => ['required', 'string', 'size:2'], 'seen' => ['required', 'string', 'size:40'], 'why' => ['required', 'string', 'max:500']]);
            Places::refuseIt($u, $company, $in['country_code'], $in['seen'], $in['why']);

            return redirect()->to(route('markets.index', ['company' => $company]) . '#places')->with('ok', 'حُفظ. لا يُقترح من جديد إلا بسببٍ من نوعٍ آخر.');
        }
        $m = EntryBook::market($u, $this->read($r, ['market' => ['required', 'uuid']])['market']);
        switch ($do) {
            case 'edit':
                EntryDesk::edit($u, $m, $this->read($r, self::rules('market')));

                return $this->back($m, 'حُفظ تعريفُ السوق');
            case 'aside':
            case 'open':
                EntryDesk::state($u, $m, $do, $this->read($r, ['why' => [$do === 'aside' ? 'required' : 'nullable', 'string', 'max:300']])['why'] ?? null);

                return $this->back($m, $do === 'aside' ? 'تُرك السوق، ويبقى ما كُتب عنه' : 'عاد السوقُ إلى ما ندرسه');
            case 'fact':
                $f = EntryDesk::fact($u, $m, $this->read($r, self::rules('fact')));

                return $this->back($m, 'حُفظ الجواب', 'q-' . $f->question);
            case 'official':
                OfficialNumbers::ask($u, $m);

                return $this->back($m, 'طُلبت الأرقامُ الرسمية. تُقرأ خلال ساعة وتظهر هنا.', 'official');
            case 'withdraw':
                EntryDesk::withdraw($u, $m, (int) $this->read($r, ['fact' => ['required', 'integer', 'min:1']])['fact'], $this->read($r, ['why' => ['required', 'string', 'max:300']])['why']);

                return $this->back($m, 'سُحب الجواب، ويبقى في تاريخ السوق');
            case 'paper':
                $in = $this->read($r, self::rules('paper'));

                return $this->back($m, 'كُتبت النسخة ' . EntryDesk::write($u, $m, $in, (int) $in['on'])->version . '. تنتظر قراراً.', 'paper');
            case 'decide':
                $verdict = $this->read($r, ['verdict' => ['required', Rule::in(array_keys(EntryBook::VERDICTS))]])['verdict'];
                EntryDesk::demandDecide($u, $m, $verdict);
                if ($verdict === 'go' && ($stop = hub_require_stepup())) return $stop;
                $in = $this->read($r, self::rules('decision'));
                EntryDesk::decide($u, $m, $verdict, $in['why'], $in['due'] ?? null, $in['seen']);

                return $this->back($m, 'سُجّل القرارُ في سجل القرارات', 'paper');
            case 'gap':
                Gaps::write($u, $m, $this->read($r, self::rules('gap')));

                return $this->back($m, 'كُتبت الفجوة', 'gaps');
            case 'gap_say':
                $in = $this->read($r, ['found' => ['required', 'string', 'max:60'], 'seen' => ['required', 'string', 'size:40'], 'to' => ['required', 'in:kept,refused'], 'note' => ['nullable', 'string', 'max:500']]);
                Gaps::say($u, $m, $in['found'], $in['seen'], $in['to'], $in['note'] ?? null);

                return $this->back($m, 'حُفظ', 'gaps');
            case 'gap_over':
                $in = $this->read($r, ['gap' => ['required', 'uuid'], 'why' => ['required', 'string', 'max:500']]);
                Gaps::over($u, $m, $in['gap'], $in['why']);

                return $this->back($m, 'حُفظ', 'gaps');
            case 'partner':
                Partners::add($u, $m, $this->read($r, self::rules('partner') + ['name' => ['required', 'string', 'max:160']]));

                return $this->back($m, 'أُضيفت الجهة. لم يُراسلها أحد.', 'partners');
            case 'partner_change':
                $in = $this->read($r, self::rules('partner_change'));
                Partners::change($u, $m, $in['partner'], $in, (int) $in['on']);

                return $this->back($m, 'حُفظ', 'partners');
            case 'task':
                $q = $this->read($r, ['question' => ['required', Rule::in(array_keys(Questions::ALL))]])['question'];

                return $this->back($m, EntryDesk::task($u, $m, $q)['created'] ? 'فُتحت مهمةٌ لهذا السؤال' : 'له مهمةٌ مفتوحة من قبل', 'q-' . $q);
            default:
                abort(422);
        }
    }

    private function back(Market $m, string $said, string $at = '')
    {
        return redirect()->to(route('markets.show', $m->id) . ($at === '' ? '' : '#' . $at))->with('ok', $said);
    }
}
