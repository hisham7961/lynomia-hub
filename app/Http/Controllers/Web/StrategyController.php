<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\User;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Insights\Strategy\AnalysisDraft;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanDifference;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanReviewing;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\PointEvidence;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** الخطةُ الاستراتيجية: القراءةُ تبدأ بأين نحن منها اليوم، والكتابةُ في صفحةٍ وحدها. المنطقُ في `App\Support\Insights\Strategy` */
class StrategyController extends Controller
{
    /** رقمٌ موجبٌ نصّاً، بثلاث منازل كعموده */
    public const NUMBER = 'regex:/^\d{1,14}(\.\d{1,3})?$/';

    /** قواعدُ المراجعة، يقرؤها الجوال */
    public const REVIEW = ['why' => ['nullable', 'array'], 'why.*' => ['nullable', 'string', 'max:1000'], 'note' => ['nullable', 'string', 'max:3000'], 'next_on' => ['nullable', 'date_format:Y-m-d', 'after:today']];

    public const EVIDENCE = ['role' => ['required', 'in:supports,contradicts,context'], 'kind' => ['required', 'in:record,public,statement,estimate'], 'link' => ['nullable', 'string', 'max:500'], 'field' => ['nullable', 'string', 'max:60'],
        'statement' => ['nullable', 'string', 'max:2000'], 'url' => ['nullable', 'url:http,https', 'max:500'], 'seen_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'valid_until' => ['nullable', 'date_format:Y-m-d']];

    /** ما يُقال وأسماءُ الحقول، يقرؤها الجوال */
    public const WORDS = ['*.regex' => 'اكتب «:attribute» رقماً موجباً بلا فواصل آلاف، مثل 2500.000', '*.required' => 'اكتب «:attribute».', 'next_on.after' => 'اختر يوماً قادماً للمراجعة.',
        'ends_on.after' => 'اختر نهايةً بعد البداية.', 'due_on.after_or_equal' => 'اختر موعداً بعد البداية.', 'url.url' => 'اكتب رابطاً كاملاً يبدأ بـ https.'];

    public const NAMES = ['name' => 'الاسم', 'starts_on' => 'البداية', 'ends_on' => 'النهاية', 'due_on' => 'الموعد', 'text' => 'البند', 'target' => 'الهدف', 'budget' => 'الميزانية', 'metric' => 'المؤشر', 'objective_id' => 'الهدف',
        'project_id' => 'المشروع', 'title' => 'القرار', 'note' => 'الملاحظة', 'why' => 'السبب', 'company' => 'الشركة', 'person_id' => 'المسؤول', 'place' => 'الموضع', 'currency' => 'العملة', 'why.*' => 'سبب التأخر', 'next_on' => 'المراجعة التالية',
        'seen_on' => 'يوم رؤيتها', 'valid_until' => 'صالح حتى', 'url' => 'رابط الصفحة', 'link' => 'رابط السجل', 'statement' => 'ما الذي يقوله', 'role' => 'الموقف', 'kind' => 'النوع', 'aim' => 'إلى أين', 'because' => 'لماذا نغيّر الخطة',
        'trade_off' => 'ما نتركه لأجلها', 'what' => 'ما الذي نفعله', 'goals' => 'الأهداف', 'span' => 'المدة', 'owner_id' => 'صاحب الخطة', 'reason' => 'السبب', 'exec_id' => 'المسؤول', 'due' => 'الموعد'];

    public function index(Request $r)
    {
        $u = $this->reader($r);
        $companies = PlanAccess::companies($u);
        $company = SalesScreen::word($r->query(), 'company');
        $plans = PlanPage::plans($u, isset($companies[$company]) ? $company : null);
        if ($plans->count() === 1 && ! $r->has('all') && $company === '') return redirect()->route('strategy.show', $plans[0]->id);

        return view('strategy.index', ['companies' => $companies, 'company' => $company, 'plans' => $plans, 'now' => $plans->where('state', '!=', 'ended')->take(10)->mapWithKeys(fn (Plan $p) => [$p->id => ($n = PlanPage::now($u, $p)) + ['due' => PlanPage::due($p, $p->reviews()->limit(1)->get()->get(0)), 'late' => $p->state === 'in_force' ? array_values(PlanReviewing::asks($n['lines'])) : []]])->all(),
            'writable' => array_filter($companies, fn ($_, $id) => PlanAccess::mayWrite($u, (string) $id), ARRAY_FILTER_USE_BOTH)]);
    }

    public function store(Request $r)
    {
        $u = $this->reader($r);
        $in = $this->read($r, ['company' => ['required', 'string'], 'name' => ['required', 'string', 'max:200'], 'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['required', 'date_format:Y-m-d', 'after:starts_on']]);
        abort_unless(PlanAccess::mayRead($u, $in['company']), 404);

        return redirect()->route('strategy.edit', PlanDesk::start($u, $in['company'], $in['name'], $in['starts_on'], $in['ends_on'])->id)->with('ok', 'بدأت الخطة. اكتب إلى أين نريد أن نصل، ثم أين نحن الآن.');
    }

    public function show(Request $r, string $id)
    {
        [$u, $p] = $this->open($r, $id);
        if ($r->has('version')) return $this->version($r, $u, $p);
        $reviews = $p->reviews()->limit(12)->get();
        $now = PlanPage::now($u, $p, $reviews);
        $versions = $p->versions()->get();
        $latest = $versions->where('state', '!=', 'cancelled')->last() ?? $versions->last();
        // نموذجُ الاعتماد حيث تُعرض النسخةُ كاملة، وبصمتُه بصمةُ ما عُرض
        if ($latest->id === $now['version']->id) $latest = $now['version'];

        return view('strategy.show', ['whole' => $latest->state === 'waiting' && $latest === $now['version'] ? PlanDifference::whole($u, $latest) : null, 'versions' => $versions,'p' => $p, 'now' => $now, 'latest' => $latest, 'analysis' => PlanPage::analysis($u, $now['version']), 'projects' => PlanPage::projects($u, $p), 'budgets' => PlanPage::budgets($u, $now['version']),
            'reviews' => $reviews, 'due' => PlanPage::due($p, $reviews->get(0)), 'mayWrite' => hub_can($u, 'okrs', 'e'), 'mayDecide' => $latest->state === 'waiting' && PlanAccess::mayDecide($u, $p, $latest),
            'linkable' => $this->mine($u, $p, 'projects', 'name'), 'reviewed' => (bool) $reviews->get(0)?->on_day->isToday()]);
    }

    /** نسخةٌ واحدة كاملةً، بكلِّ حقولها: يقرؤها المعتمِدُ قبل أن يعتمد، ويقرؤها غيرُه بعد أن تُطوى */
    private function version(Request $r, User $u, Plan $p)
    {
        $v = PlanDesk::version($p, $r->integer('version')) ?? abort(404);

        return view('strategy.version', ['p' => $p, 'v' => $v, 'whole' => PlanDifference::whole($u, $v), 'analysis' => PlanPage::analysis($u, $v), 'mayDecide' => $v->state === 'waiting' && PlanDesk::latest($p)->id === $v->id && PlanAccess::mayDecide($u, $p, $v)]);
    }

    public function edit(Request $r, string $id)
    {
        [$u, $p] = $this->open($r, $id);
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'كتابةُ الخطة لمن يعدّل الأهداف في هذه الشركة');
        $v = PlanDesk::latest($p);
        if ($v->state !== 'draft' || $p->state === 'ended') return redirect()->route('strategy.show', $p->id);
        $names = $this->mine($u, $p, 'okrs', 'title');

        return view('strategy.edit', ['p' => $p, 'v' => $v, 'lacks' => PlanDesk::lacks($v), 'analysis' => PlanPage::analysis($u, $v), 'objectives' => $names, 'goals' => $v->goals()->get(), 'measures' => $v->measures()->get(),
            'initiatives' => $v->initiatives()->get(), 'metrics' => array_filter(PlanStanding::METRICS, fn ($m) => \App\Support\Insights\Strategy\PlanView::area($u, $m[1], (string) $p->company_id)), 'people' => hub_ref_options_scoped('users'),
            'ai' => AnalysisDraft::enabled(), 'money' => PlanAccess::seesMoney($u), 'mayCancel' => PlanAccess::wrote($u, $v) || hub_flag($u, 'approve')]);
    }

    public function difference(Request $r, string $id)
    {
        [$u, $p] = $this->open($r, $id);
        $of = PlanDifference::pair($p, $r->has('to') ? $r->integer('to') : null, $r->has('from') ? $r->integer('from') : null) ?? abort(404);

        return view('strategy.difference', ['p' => $p, 'd' => PlanDifference::between($u, $of['from'], $of['to'])] + $of);
    }

    public function review(Request $r, string $id, string $rid)
    {
        [$u, $p] = $this->open($r, $id);
        /** @var PlanReview $one */
        $one = $p->reviews()->whereKey($rid)->firstOrFail();

        return view('strategy.review', ['p' => $p, 'r' => $one, 'decision' => PlanPage::decision($u, $one), 'decisionGone' => PlanPage::decisionGone($u, $one), 'people' => hub_ref_options_scoped('users'), 'mayDecide' => $one->decision_id === null && hub_can($u, 'decisions', 'a') && ! hub_needs_approval($u, 'decisions', 'a')] + PlanPage::review($u, $p, $one));
    }

    public function act(Request $r, string $id)
    {
        [$u, $p] = $this->open($r, $id);
        $do = hub_str($r->input('do'));
        $key = hub_str($r->input('key')) ?: null;
        $uuid = ['required', 'uuid'];
        $company = (string) $p->company_id;
        // اعتمادُ الخطة واعتمادُ مشروعها يؤكّد صاحبُهما هويّتَه أوّلاً
        $formal = match ($do) {
            'approve' => PlanAccess::mayDecide($u, $p, $v = PlanDesk::latest($p)) && PlanAccess::whyNotApprove($u, $v) === null,
            'project_yes' => PlanDesk::mayAnswer($u, $p, (string) $key),
            default => false,
        };
        if ($formal && ($stop = hub_require_stepup())) return $stop;
        [$to, $said] = match ($do) {
            'frame' => ['edit', $this->frame($r, $u, $p)],
            'points', 'goals', 'measures', 'initiatives' => ['edit', $this->part($r, $u, $p, $do, $key)],
            'drop' => ['edit', $this->tell('حُذف من المسودة', fn () => PlanDesk::drop($u, $p, $this->read($r, ['part' => ['required', Rule::in(array_keys(PlanDesk::PARTS))], 'key' => $uuid])['part'], (string) $key))],
            'accept' => ['edit', $this->tell('دخل البندُ في التحليل', fn () => AnalysisDraft::accept($u, $p, (string) $key))],
            'evidence' => ['edit', $this->tell('أُسند الدليل', function () use ($r, $u, $p, $key, $company, $uuid) {
                $in = $this->read($r, self::EVIDENCE + ['key' => $uuid]);
                PlanDesk::draft($u, $p, fn ($v) => $v->points()->where('key', $key)->firstOrFail());
                Evidence::attach($u, PointEvidence::MODULE, PointEvidence::record((string) $key), $in, $company);
            })],
            'withdraw_evidence' => ['edit', $this->tell('سُحب الدليل', function () use ($r, $u, $p, $key) {
                PlanDesk::draft($u, $p, fn ($v) => $v->points()->where('key', $key)->firstOrFail());
                Evidence::withdraw($u, PointEvidence::MODULE, (string) $key, hub_str($r->input('evidence')));
            })],
            'suggest' => ['edit', $this->suggest($u, $p)],
            'submit' => ['show', $this->tell('أُرسلت الخطة، ويعتمدها شخصٌ لم يكتب فيها', fn () => PlanDesk::submit($u, $p))],
            'withdraw' => ['edit', $this->tell('عادت النسخةُ مسودة', fn () => PlanDesk::withdraw($u, $p))],
            'approve' => ['show', $this->tell('اعتُمدت الخطة، وصارت نافذة', fn () => PlanDesk::decide($u, $p, true, $this->read($r, ['note' => ['nullable', 'string', 'max:2000']])['note'] ?? null, hub_str($r->input('seen'))))],
            'return' => ['show', $this->tell('أُعيدت للتعديل', fn () => PlanDesk::decide($u, $p, false, $this->read($r, ['note' => ['required', 'string', 'max:2000']])['note']))],
            'next' => ['edit', $this->tell('فُتحت نسخةٌ جديدة. والنافذةُ تبقى حتى تُعتمد هذه.', fn () => PlanDesk::next($u, $p))],
            'end' => ['show', $this->tell('أُنهيت الخطة، وبقي ما فيها للقراءة', fn () => PlanDesk::end($u, $p, $this->read($r, ['why' => ['required', 'string', 'max:2000']])['why']))],
            'cancel' => ['show', $this->tell('أُلغيت المسودة', fn () => PlanDesk::cancel($u, $p, $this->read($r, ['why' => ['required', 'string', 'max:2000']])['why']))],
            'unlink' => ['show', $this->tell('فُكّ الربط، والمشروعُ باقٍ كما هو', fn () => PlanDesk::unlink($u, $p, (string) $key, $this->read($r, ['key' => $uuid, 'note' => ['required', 'string', 'max:1000']])['note']))],
            'link' => ['show', $this->tell('رُبطت المبادرةُ بمشروعها', fn () => PlanDesk::link($u, $p, (string) $key, $this->read($r, ['key' => $uuid, 'project_id' => $uuid])['project_id']))],
            'ask' => ['show', $this->tell('طُلب المشروع، ويُنشأ حين يعتمده آخر', fn () => PlanDesk::ask($u, $p, (string) $key))],
            'project_yes' => ['show', $this->tell('أُنشئ المشروعُ وارتبط بالمبادرة', fn () => PlanDesk::answer($u, $p, (string) $key, true))],
            'project_no' => ['show', $this->tell('رُفض المشروع', fn () => PlanDesk::answer($u, $p, (string) $key, false, $this->read($r, ['note' => ['required', 'string', 'max:1000']])['note']))],
            'review' => ['show', $this->tell('سُجّلت المراجعة، وأرقامُها تبقى كما هي اليوم', function () use ($r, $u, $p) {
                $in = $this->read($r, self::REVIEW);
                PlanReviewing::take($u, $p, $in['why'] ?? [], $in['note'] ?? null, $in['next_on'] ?? null);
            })],
            'decision' => ['show', $this->tell('سُجّل القرارُ في سجل القرارات', function () use ($r, $u, $p) {
                $in = $this->read($r, ['review' => ['required', 'uuid'], 'title' => ['required', 'string', 'max:300'], 'reason' => ['nullable', 'string', 'max:3000'], 'exec_id' => ['nullable', Rule::in(array_keys(hub_ref_options_scoped('users')))], 'due' => ['nullable', 'date_format:Y-m-d']]);
                PlanReviewing::decide($u, $p, $in['review'], $in['title'], $in['reason'] ?? null, $in['exec_id'] ?? null, $in['due'] ?? null);
            })],
            default => abort(422),
        };
        $url = $do === 'decision' ? route('strategy.review', [$p->id, hub_str($r->input('review'))]) : route('strategy.' . $to, $p->id);

        return redirect()->to($url . (in_array($do, ['points', 'goals', 'measures', 'initiatives', 'evidence', 'withdraw_evidence', 'accept'], true) ? '#' . (isset(PlanDesk::PARTS[$do]) ? $do : 'points') : ''))->with('ok', $said);
    }

    private function frame(Request $r, User $u, Plan $p): string
    {
        $in = $this->read($r, ['name' => ['sometimes', 'required', 'string', 'max:200'], 'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['required', 'date_format:Y-m-d', 'after:starts_on'], 'owner_id' => ['nullable', Rule::in(array_keys(hub_ref_options_scoped('users')))],
            'aim' => ['nullable', 'string', 'max:3000'], 'because' => ['nullable', 'string', 'max:3000'], 'trade_off' => ['nullable', 'string', 'max:3000']]);
        PlanDesk::draft($u, $p, function ($v) use ($in, $p) {
            // اسمُ الخطة يُغيَّر قبل اعتمادها وحدَه
            if (isset($in['name']) && $v->base_version === null) $p->update(['name' => $in['name']]);
            $v->update(array_diff_key($in, ['name' => 1]));
            PlanDesk::log($p, 'تعديل إطار الخطة');
        });

        return 'حُفظ';
    }

    /** @param 'points'|'goals'|'measures'|'initiatives' $part */
    private function part(Request $r, User $u, Plan $p, string $part, ?string $key): string
    {
        $in = $this->read($r, match ($part) {
            'points' => ['kind' => ['required', Rule::in(array_keys(PlanDesk::PLACES))], 'place' => ['required', Rule::in(array_keys(PlanDesk::PLACES[hub_str($r->input('kind'))] ?? []))], 'text' => ['required', 'string', 'max:1000']],
            'goals' => ($key === null ? ['objective_id' => ['required', 'uuid']] : []) + ['why' => ['nullable', 'string', 'max:1000']],
            'measures' => ['metric' => ['required', Rule::in(array_keys(PlanStanding::METRICS))], 'span' => ['required', Rule::in(array_keys(PlanStanding::SPANS))], 'target' => ['required', 'string', self::NUMBER, 'gt:0'], 'currency' => ['required', Rule::in(array_keys(PlanDesk::CURRENCIES))], 'why' => ['nullable', 'string', 'max:1000']],
            'initiatives' => ['name' => ['required', 'string', 'max:200'], 'what' => ['nullable', 'string', 'max:3000'], 'person_id' => ['nullable', Rule::in(array_keys(hub_ref_options_scoped('users')))], 'starts_on' => ['nullable', 'date_format:Y-m-d'],
                'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'], 'goals' => ['nullable', 'array'], 'goals.*' => ['uuid'], 'budget' => ['nullable', 'string', self::NUMBER], 'currency' => ['nullable', 'required_with:budget', Rule::in(array_keys(PlanDesk::CURRENCIES))]],
        });
        if ($part === 'initiatives') {
            $in['goals'] ??= [];
            if (! PlanAccess::seesMoney($u)) unset($in['budget'], $in['currency']);   // لا يكتب ما لا يراه ولا يمحوه
        }
        PlanDesk::save($u, $p, $part, $key, $in);

        return $key === null ? 'أُضيف إلى المسودة' : 'حُفظ التعديل';
    }

    private function suggest(User $u, Plan $p): string
    {
        $n = AnalysisDraft::write($u, $p);

        return $n['saved'] === 0 ? 'لم يخرج من سجلاتكم بندٌ يُسند إليها.' : "كُتبت مسودةٌ فيها {$n['saved']} من البنود. اقبل منها ما صحّ." . ($n['dropped'] ? " وأُسقط {$n['dropped']} لا يسنده سجل." : '');
    }

    /** ما يمكن اختيارُه من سجلّات شركة الخطة @return array<string, string> */
    private function mine(User $u, Plan $p, string $module, string $col): array
    {
        if (hub_field_mode($u, $module, $module === 'okrs' ? 'title' : 'name') === 'hide') return [];

        return hub_read($module, $u)?->where('company_id', $p->company_id)->orderBy($col)->orderBy('id')->limit(500)->pluck($col, 'id')->map('strval')->all() ?? [];
    }

    private function tell(string $said, callable $do): string
    {
        $do();

        return $said;
    }

    private function reader(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        $no = PlanAccess::denied($u);
        abort_if($no !== null, 403, (string) $no);

        return $u;
    }

    /** @return array{0: User, 1: Plan} */
    private function open(Request $r, string $id): array
    {
        $u = $this->reader($r);

        return [$u, PlanAccess::plan($u, $id)];
    }

    /** @param  array<string, mixed>  $rules */
    private function read(Request $r, array $rules): array
    {
        return $r->validate($rules, self::WORDS, self::NAMES);
    }
}
