<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Policy;
use App\Models\WorkCalendar;
use App\Models\WorkDayOff;
use App\Models\WorkYear;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Compliance;
use App\Support\Insights\Duties\ContractDuties;
use App\Support\Insights\Duties\DutyFollowUp;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Duties\DutyScreen;
use App\Support\Insights\Duties\Filings\FilingActions;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Insights\Duties\PlanBook;
use App\Support\Insights\Duties\PlanFollowUp;
use App\Support\Insights\Duties\Proof;
use App\Support\Insights\Duties\WorkDays;
use App\Support\Insights\Duties\Written;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * لوحةُ الامتثال: ما يحتاج قراراً هذا الأسبوع أوّلاً، للشركات المفعَّل لها «الالتزامُ بدليله»، والرادارُ القائم لغيرها.
 * الحكمُ والمنعُ في `App\Support\Insights\Duties`، وهنا أبوابُها.
 */
class ComplianceController extends Controller
{
    private const DAY = ['nullable', 'date_format:Y-m-d'];

    /** حقولُ الملفّ الدليل، للويب والجوال */
    public const PROOF = ['issued_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'valid_until' => self::DAY, 'note' => ['nullable', 'string', 'max:300'], 'next_due' => ['nullable', 'date_format:Y-m-d', 'after:today']];

    /** وحقولُ السجلّ الدليل، و`link` رابطُ صفحته أو `m/{module}/{id}` */
    public const LINK = ['link' => ['required', 'string', 'max:500'], 'seen_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'valid_until' => self::DAY];

    public const SAYS = ['issued_at.before_or_equal' => 'تاريخُ الوثيقة لا يكون قادماً.', 'seen_on.before_or_equal' => 'تاريخُ السجلّ لا يكون قادماً.', 'link.required' => 'ألصق رابطَ السجلّ.', 'reason.required' => 'اكتب سببَ الرفض'];

    public const EXERCISE = ['day' => ['required', 'date_format:Y-m-d'], 'kind' => ['required', 'in:tabletop,restore,full'], 'outcome' => ['required', 'in:passed,partly,failed'], 'took_minutes' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        'found' => ['nullable', 'string', 'max:5000'], 'open_task' => ['nullable', 'boolean'], 'assignee_id' => ['nullable', 'uuid'], 'task_due' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today']];

    public const NAMES = ['issued_at' => 'تاريخ الوثيقة', 'valid_until' => 'سارٍ حتى', 'next_due' => 'الموعد القادم', 'note' => 'الملاحظة', 'file' => 'الملف', 'link' => 'رابط السجلّ', 'seen_on' => 'تاريخ السجلّ', 'day' => 'اليوم', 'kind' => 'النوع', 'outcome' => 'النتيجة', 'took_minutes' => 'الزمن',
        'found' => 'ما كُشف', 'open_task' => 'فتح مهمّة', 'assignee_id' => 'المسؤول', 'task_due' => 'موعد المهمّة', 'name' => 'اسم العطلة', 'from' => 'من يوم', 'to' => 'إلى يوم', 'year' => 'السنة', 'source' => 'المرجع', 'body' => 'النص', 'why' => 'السبب', 'covers' => 'ما تغطّيه', 'rto_hours' => 'زمن التعافي', 'rpo_hours' => 'أقصى فقدٍ للبيانات', 'every_days' => 'مدّة التمرين'];

    public function index(Request $r)
    {
        $u = $r->user();
        $companies = DutyScreen::companies($u);
        $old = hub_can($u, 'compliance', 'v');
        abort_unless($old || $companies !== [], 403, 'لا تملك عرض سجل الامتثال');

        $base = $old ? ['pulse' => Compliance::pulse(), 'radar' => Compliance::radar(), 'missing' => Compliance::missing(), 'gaps' => Compliance::gaps()] : ['pulse' => [], 'radar' => [], 'missing' => [], 'gaps' => []];
        if ($companies === []) return view('compliance', $base + ['s' => null, 'old' => true]);

        [, $company] = CompanyCustomersController::choose($r, $companies);
        $tabs = DutyScreen::tabs($u, $company);
        $tab = SalesScreen::word($r->query(), 'tab');
        $tab = isset($tabs[$tab]) ? $tab : 'week';
        $state = SalesScreen::word($r->query(), 'state');
        $next = array_filter([isset($tabs['duties']) ? $this->next(new DutyFollowUp(), 'duties', $u, $company) : null, isset($tabs['plans']) ? $this->next(new PlanFollowUp(), 'plans', $u, $company) : null]);

        $s = DutyScreen::read($u, $company);
        $state = isset(DutyJudge::STATES[$state]) ? $state : '';
        $list = match ($tab) {
            'duties' => DutyScreen::page($state === '' ? $s['duties'] : array_values(array_filter($s['duties'], fn (array $d) => $d['state'] === $state))),
            'risks' => DutyScreen::page($s['risks']),
            'filings' => DutyScreen::page($s['filings']),
            default => null,
        };

        return view('compliance', $base + ['s' => $s, 'list' => $list, 'old' => $old, 'companies' => $companies, 'company' => $company, 'tabs' => $tabs, 'tab' => $tab, 'state' => $state,
            'next' => $next, 'people' => $next === [] ? [] : SalesFollowUp::assignable($company), 'cal' => $tab === 'calendar' ? $this->calendars($company) : null]);
    }

    /** @return array<string, mixed>|null */
    private function next(CaseFollowUp $f, string $what, $u, string $company): ?array
    {
        $s = $f->state($u, $company);

        return $s['task'] || $s['draft'] || $s['taken'] ? ['what' => $what, 'state' => $s] : null;
    }

    /** @return array{country: string, days: WorkDays, own: ?WorkCalendar, wide: ?WorkCalendar} */
    private function calendars(string $company): array
    {
        // دولةُ الشركة حقلٌ يُحجب: وتقويمُ الدولة يقولها
        $country = FieldMask::hidden('companies', 'country') ? '' : trim((string) Company::query()->whereKey($company)->value('country'));

        return ['country' => $country, 'days' => WorkDays::forCompany($company), 'own' => WorkDays::load(WorkDays::scope('company', $company)), 'wide' => $country === '' ? null : WorkDays::load(WorkDays::scope('country', $country))];
    }

    public function followUp(Request $r)
    {
        $d = $r->validate(CompanyCustomersController::RULES + ['what' => ['required', 'in:duties,plans']]);

        return CompanyCustomersController::opened($this->follower($r, $d)->open($r->user(), $d['company'], $d));
    }

    public function rejectFollowUp(Request $r)
    {
        $d = $r->validate(CompanyCustomersController::REJECT + ['what' => ['required', 'in:duties,plans']], self::SAYS);

        return CompanyCustomersController::rejected($this->follower($r, $d)->reject($r->user(), $d['company'], $d['reason']));
    }

    /** @param array<string, string> $d */
    private function follower(Request $r, array $d): CaseFollowUp
    {
        abort_unless(isset(DutyScreen::companies($r->user())[$d['company']]), 404);

        return $d['what'] === 'plans' ? new PlanFollowUp() : new DutyFollowUp();
    }

    /** تقويمُ العمل: المالكُ وحدَه يكتبه، لشركةٍ أو لبلدها كلِّه */
    public function calendar(Request $r)
    {
        abort_unless(hub_is_owner($r->user()), 403, 'تقويمُ العمل يكتبه المالك');
        $d = $r->validate(['company' => ['required', 'uuid'], 'for' => ['required', 'in:company,country'], 'do' => ['required', 'in:week,add,drop,year,unyear']]);
        abort_unless(isset(DutyScreen::companies($r->user())[$d['company']]), 404);
        $country = trim((string) Company::query()->whereKey($d['company'])->value('country'));
        abort_if($d['for'] === 'country' && $country === '', 422, 'لا بلدَ مكتوباً لهذه الشركة');
        $scope = WorkDays::scope($d['for'], $d['for'] === 'country' ? $country : $d['company']);

        [$said, $after] = DB::transaction(function () use ($r, $d, $scope) {
            $c = WorkCalendar::query()->createOrFirst(['scope' => $scope], ['set_by' => $r->user()->id]);

            return match ($d['do']) {
                'week' => $this->week($r, $c),
                'add' => $this->addDays($r, $c),
                'drop' => $this->dropDay($r, $c),
                'year' => $this->declare($r, $c),
                default => $this->undeclare($r, $c),
            };
        });
        hub_audit(WorkDays::AUDIT_ACTION, 'companies', $d['company'], $said, ['after' => ['for' => $scope] + $after]);

        return redirect()->route('compliance.board', ['company' => $d['company'], 'tab' => 'calendar'])->with('ok', $said);
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function week(Request $r, WorkCalendar $c): array
    {
        $in = $r->validate(['weekend' => ['nullable', 'array', 'max:6'], 'weekend.*' => ['integer', 'between:1,7', 'distinct'], 'move_rule' => ['nullable', Rule::in(array_keys(WorkDays::RULES))]]);
        $days = array_values(array_unique(array_map('intval', $in['weekend'] ?? [])));
        sort($days);
        $c->update(['weekend' => $days === [] ? null : $days, 'move_rule' => $in['move_rule'] ?? null, 'set_by' => $r->user()->id]);

        return ['حُفظت أيّامُ نهاية الأسبوع وقاعدةُ الانتقال', ['weekend' => $days, 'rule' => $c->move_rule]];
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function addDays(Request $r, WorkCalendar $c): array
    {
        $in = $r->validate(['name' => ['required', 'string', 'max:160'], 'from' => ['required', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']], [], self::NAMES);
        $from = CarbonImmutable::parse($in['from']);
        $to = CarbonImmutable::parse($in['to'] ?? $in['from']);
        if ($from->diffInDays($to) > 30) throw ValidationException::withMessages(['to' => 'العطلةُ الواحدةُ ثلاثون يوماً على الأكثر.']);
        for ($d = $from; $d->lte($to); $d = $d->addDay()) WorkDayOff::query()->updateOrCreate(['calendar_id' => $c->id, 'day' => $d->toDateString()], ['name' => trim($in['name']), 'added_by' => $r->user()->id]);

        return ['أُضيفت «' . trim($in['name']) . '»', ['from' => $from->toDateString(), 'to' => $to->toDateString()]];
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function dropDay(Request $r, WorkCalendar $c): array
    {
        $day = $c->daysOff()->findOrFail(hub_str($r->input('day')));
        $day->delete();

        return ['حُذفت «' . $day->name . '»', ['day' => $day->day->toDateString()]];
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function declare(Request $r, WorkCalendar $c): array
    {
        $in = $r->validate(['year' => ['required', 'integer', 'between:2020,2100'], 'source' => ['required', 'string', 'max:300']], ['source.required' => 'اكتب المرجعَ الذي نقلتَ منه القائمة.'], self::NAMES);
        if ($c->daysOff()->whereBetween('day', ["{$in['year']}-01-01", "{$in['year']}-12-31"])->doesntExist()) throw ValidationException::withMessages(['year' => 'لا عطلةَ مكتوبةٌ لهذه السنة. قائمةٌ فارغةٌ لا تُعلن مكتملة.']);
        WorkYear::query()->updateOrCreate(['calendar_id' => $c->id, 'year' => $in['year']], ['source' => trim($in['source']), 'declared_by' => $r->user()->id]);

        return ["أُعلنت عطلُ {$in['year']} مكتملة", ['year' => (int) $in['year'], 'source' => trim($in['source'])]];
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function undeclare(Request $r, WorkCalendar $c): array
    {
        $y = $c->years()->where('year', $r->integer('year'))->firstOrFail();
        $y->delete();

        return ["لم تعد عطلُ {$y->year} معلَنةً مكتملة", ['year' => (int) $y->year]];
    }

    /** دليلُ التزامٍ أو خطر: ملفٌّ يُرفع، أو سجلٌّ في النظام، أو سحب */
    public function proof(Request $r, string $module, string $id)
    {
        $u = $r->user();
        $def = hub_mod($module);
        abort_unless(hub_can($u, $module, 'v'), 403);
        $row = hub_scope(('\\App\\Models\\' . $def['model'])::query(), $module)->findOrFail($id);
        abort_unless(Proof::mayAttach($u, $module, $row), 403, 'إسنادُ الدليل يحتاج تعديلَ السجلّ أو صلاحيةَ «إرفاق الملفات»');

        $said = match (hub_str($r->input('do'))) {
            'file' => $this->proofFile($r, $module, $row),
            'link' => $this->proofLink($r, $module, $row),
            'withdraw' => (function () use ($r, $u, $module, $row) {
                Proof::withdraw($u, $module, $row, hub_str($r->input('evidence')));

                return 'سُحب الدليل';
            })(),
            default => abort(422),
        };

        return redirect()->to(route('m.show', [$module, $id]) . '#proof')->with('ok', $said);
    }

    private function proofFile(Request $r, string $module, $row): string
    {
        $in = $r->validate(['file' => ['required', 'file', 'max:' . hub_upload_cap()['kb']]] + self::PROOF, self::SAYS, self::NAMES);
        Proof::upload($r->user(), $module, $row, $r->file('file'), $in);

        if ($module !== 'issues' && blank($in['issued_at'] ?? null) && blank($in['valid_until'] ?? null)) return 'حُفظ الملفّ، ولا يُعدّ دليلاً حتى يُسند بتاريخ الوثيقة أو تاريخ سريانها. اسحبه ثم ارفعه بتاريخه.';

        return 'أُسند الملفُّ دليلاً' . (filled($in['next_due'] ?? null) ? '، وصار الموعدُ القادم ' . $in['next_due'] : '');
    }

    private function proofLink(Request $r, string $module, $row): string
    {
        Proof::link($r->user(), $module, $row, $r->validate(self::LINK, self::SAYS, self::NAMES));

        return 'أُسند السجلُّ دليلاً';
    }

    public const FILING = ['do' => ['required', 'string', 'max:20'], 'filing' => ['nullable', 'uuid'], 'file' => ['nullable', 'file']];

    /** تقديمٌ لجهةٍ على سجلِّ امتثال: القواعدُ والحقوقُ في `FilingDesk` */
    public function filing(Request $r, string $id)
    {
        $r->validate(['file' => ['nullable', 'file', 'max:' . hub_upload_cap()['kb']]] + self::FILING, [], self::NAMES);

        $said = FilingActions::run($r->user(), $id, hub_str($r->input('do')), $r->all(), $r->file('file'));
        // سجلٌّ نُقل إلى شركةٍ أخرى قد لا يُفتح لمن ترك تقديمَه، واللوحُ قد يكون موقوفاً
        $to = match (true) {
            FilingBook::record($r->user(), $id) !== null => route('m.show', ['compliance', $id]) . '#filings',
            FilingBook::companies($r->user()) !== [] => route('compliance.board', ['tab' => 'filings']),
            default => route('m.index', 'compliance'),
        };

        return redirect()->to($to)->with('ok', $said);
    }

    /** نسخُ إجراءِ العمل وخطّةِ الاستمرارية، وتمارينُها */
    public function written(Request $r, string $id)
    {
        $u = $r->user();
        abort_unless(hub_can($u, 'policies', 'v'), 403);
        $p = hub_scope(Policy::query(), 'policies')->findOrFail($id);
        abort_unless(Written::governed($p), 404);

        $do = hub_str($r->input('do'));
        if ($do === 'approve' && ($v = Written::versions($p)->firstWhere('state', 'waiting')) && Written::mayApprove($u, $p, $v) && Written::whyNotApprove($u, $v) === null && ($stop = hub_require_stepup())) return $stop;

        $said = match ($do) {
            'write' => $this->write($r, $p),
            'send' => 'أُرسلت النسخة ' . Written::send($u, $p)->number . ' للاعتماد. يعتمدها غيرُ كاتبها.',
            'approve' => 'صارت النسخةُ ' . Written::approve($u, $p, hub_str($r->input('seen')))->number . ' نافذة',
            'return' => 'أُعيدت النسخةُ ' . Written::giveBack($u, $p, $r->validate(['why' => ['required', 'string', 'max:500']], [], self::NAMES)['why'])->number . ' إلى كاتبها',
            'exercise' => PlanBook::record($u, $p, $r->validate(self::EXERCISE, [], self::NAMES))['task'] ? 'سُجّل التمرين وفُتحت مهمّةٌ لما كشفه' : 'سُجّل التمرين',
            default => abort(422),
        };

        return redirect()->to(route('m.show', ['policies', $p->id]) . '#written')->with('ok', $said);
    }

    private function write(Request $r, Policy $p): string
    {
        $plan = $p->cat === Written::PLAN;
        $in = $r->validate(['body' => ['required', 'string', 'max:60000'], 'changed' => ['nullable', 'string', 'max:500'], 'seen' => ['nullable', 'string', 'max:64']] + (! $plan ? [] : ['covers' => ['required', 'string', 'max:300'],
            'rto_hours' => ['nullable', 'integer', 'between:1,8760'], 'rpo_hours' => ['nullable', 'integer', 'between:0,8760'], 'every_days' => ['nullable', 'integer', 'between:1,1825'], 'deps' => ['nullable', 'array', 'max:50'], 'deps.*' => ['uuid', 'distinct']]), [], self::NAMES);
        if ($plan) {
            $asked = $in['deps'] ?? [];
            // ما تعتمد عليه خطّةُ شركةٍ من سجلّ شركتها، ممّا يراه كاتبُها. وما أضافه غيرُه ولا يراه يبقى
            $kept = array_values(array_diff((array) (Written::newest($p)?->facts['deps'] ?? []), self::depsOf($r->user(), $p)->keys()->all()));
            if (array_diff($asked, self::depsOf($r->user(), $p)->keys()->all()) !== []) throw ValidationException::withMessages(['deps' => 'اختر اعتماديّاتٍ من سجلّ هذه الشركة.']);
            $num = fn (string $k) => filled($in[$k] ?? null) ? (int) $in[$k] : null;
            $in['facts'] = ['covers' => trim($in['covers']), 'rto_hours' => $num('rto_hours'), 'rpo_hours' => $num('rpo_hours'), 'every_days' => $num('every_days'), 'deps' => array_values(array_unique([...$kept, ...$asked]))];
        }

        return 'حُفظت مسودةُ النسخة ' . Written::write($r->user(), $p, $in)->number;
    }

    /** اعتماديّاتٌ يختار منها كاتبُ الخطّة: من مشاريع شركتها وممّا يراه @return \Illuminate\Support\Collection<string, string> */
    public static function depsOf($u, Policy $p)
    {
        if (! hub_can($u, 'deps', 'v') || hub_field_mode($u, 'deps', 'title') === 'hide') return collect();

        return hub_scope(DB::table('dependencies')->whereNull('deleted_at'), 'deps', $u)->whereIn('project_id', DB::table('projects')->select('id')->whereNull('deleted_at')->where('company_id', $p->company_id))
            ->orderBy('title')->orderBy('id')->limit(200)->pluck('title', 'id');
    }

    /** التزاماتٌ من ملفّ العقد: مسودةٌ تُطلب، ثم بنودٌ تُختار */
    public function contract(Request $r, string $id)
    {
        $u = $r->user();
        abort_unless(hub_can($u, 'contracts', 'v'), 403);
        $c = hub_scope(Contract::query(), 'contracts')->findOrFail($id);
        $do = hub_str($r->input('do'));
        if ($do === 'draft') {
            $res = ContractDuties::draft($u, $c, hub_str($r->input('attachment')));

            return $this->toContract($c)->with($res['ok'] ? 'ok' : 'err', $res['message']);
        }
        $p = ContractDuties::openFor($u, $c) ?? abort(404);
        if ($do === 'reject') {
            $res = ProposalService::reject($u, $p, $r->validate(['reason' => ['required', 'string', 'max:290']])['reason']);

            return $this->toContract($c)->with($res['ok'] ? 'ok' : 'err', $res['ok'] ? 'رُفضت المسودة' : (string) ($res['why'] ?? ''));
        }
        abort_unless($do === 'apply', 422);
        $in = $r->validate(['items' => ['nullable', 'array'], 'items.*' => ['integer', 'between:0,40'], 'title' => ['nullable', 'array'], 'title.*' => ['nullable', 'string', 'max:200'], 'due' => ['nullable', 'array'], 'due.*' => ['nullable', 'date_format:Y-m-d']]);
        $res = ProposalService::apply($u, $p, null, $in);

        return $this->toContract($c)->with($res['ok'] ? 'ok' : 'err', $res['ok'] ? 'أُضيفت البنودُ المختارةُ إلى التزامات العقد' : (string) ($res['why'] ?? ''));
    }

    private function toContract(Contract $c): \Illuminate\Http\RedirectResponse
    {
        return redirect()->to(route('m.show', ['contracts', $c->id]) . '#followup');
    }
}
