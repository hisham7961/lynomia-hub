<?php

namespace Tests\Feature\HiddenFields;

use App\Http\Controllers\Web\RoleController;
use App\Models\AiFinding;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\HiddenFields\Doors;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/**
 * **حقلٌ واحدٌ محجوبٌ وما حوله ظاهر.** الحارسُ الدائم (`SweepGuardTest`) يحجب الحقولَ معاً فتختفي معها قوائمُ وأعدادٌ
 * كاملة؛ وهنا يبقى ما عدا الحقلِ ظاهراً، فيتسرّب من رابطٍ ضاقت به قائمة، أو حالةٍ أسقطت سجلّاً، أو مبلغٍ رُتِّبت به.
 *
 * كلُّ سطر: [الشاشة، الحقلُ المحجوبُ وحدَه، ما يتبدّل في القاعدة، ما يُقال لمن حُجب عنه]. تبقى الصفحةُ له حرفاً بحرف،
 * وتتغيّر لمن يراه — فالسطرُ ليس أعمى.
 */
class OneHiddenFieldTest extends TestCase
{
    use Doors, InteractsWithMobileAuth, MasksReader;

    /** @var array<string, array{0: string, 1: string}> الاسمُ في المشهد ⇒ [جدولُه، معرّفُه] */
    private array $at = [];

    private const LENS = 'ربطُ هذه الأجزاء بالمشروع محجوب عن دورك';
    private const MUTED = 'تنبيهات لا تظهر لك لأن أصلها محجوب عن دورك: ';

    private const CASES = [
        'المواعيدُ القريبة تُسقط ما أُغلق وما سُدِّد' => [
            ['/alerts', 'apis.status', 'api.status=منتهي', 'مواعيد لا تظهر لك هنا لأن تاريخها أو حالتها محجوبة عن دورك: التكاملات و APIs'],
            ['/alerts', 'fin.paid', 'invoice.paid=648231', ''],
            ['/morning', 'apis.status', 'api.status=منتهي', 'بعض المواعيد القريبة'],
            ['/recommendations', 'apis.status', 'api.status=منتهي', 'بعض المواعيد القريبة'],
        ],
        'عدسةُ المشروع لا تضيق برابطٍ محجوب' => [
            ['/legal?p={a}', 'contracts.projectId', 'contract.project_id={b}', self::LENS],
            ['/legal?p={a}', 'obligations.contractId', 'obligation.contract_id={contract2}', self::LENS],
            ['/innovation?p={a}', 'ideas.projectId', 'idea.project_id={b}', self::LENS],
            ['/impact?p={a}', 'deps.projectId', 'dep.project_id={b}', self::LENS],
            ['/app-quality?p={a}', 'apps.projectId', 'app.project_id={b}', self::LENS],
            ['/capacity?p={a}', 'tasks.projectId', 'task.project_id={b}', self::LENS],
            ['/recommendations?p={a}', 'fin.projectId', 'late.project_id={b}', self::MUTED],
            ['/recommendations?p={a}', 'decisions.projectId', 'decision.project_id={b}', self::MUTED . 'ملاحظات المدقّق.'],
        ],
        'حالةٌ محجوبةٌ لا تقولها قائمةٌ ولا عدد' => [
            ['/legal', 'contracts.status', 'contract.status=ملغى', 'حالات العقود محجوبة عن دورك'],
            ['/legal', 'contracts.doc_no', 'renewal.doc_no=ZK-882015', ''],
            ['/recommendations', 'projects.status', 'a.status=مكتمل', self::MUTED],
            ['/app/{app}', 'issues.status', 'issue.status=مغلقة', 'محجوب عن دورك: الأعطال المفتوحة.'],
            ['/app/{app}', 'tickets.status', 'ticket.status=مغلقة', 'محجوب عن دورك: التذاكر المفتوحة.'],
            ['/app/{app}', 'feats.status', 'feat.status=ملغاة', 'محجوب عن دورك: بنود الخطة.'],
            ['/m/projects/{paused}', 'issues.severity', 'risk.severity=منخفضة', 'وبعضُ ما تراكم أثناءه محجوب عن دورك'],
            ['/social', 'posts.status', 'post.status=مجدول', 'حالة المنشورات محجوبة عن دورك.'],
            ['/', 'tickets.status', 'ticket.status=مغلقة', ''],
        ],
        'المالُ من روابطه وحالاته لا من مبلغه وحدَه' => [
            ['/costs?p={a}', 'fin.kind', 'invoice.kind=مصروف', 'محجوب عن دورك'],
            ['/costs?p={a}', 'fin.state', 'invoice.state=ملغاة', 'محجوب عن دورك'],
            ['/costs?p={a}', 'tasks.projectId', 'task.project_id={b}', 'ساعات العمل محجوب عن دورك'],
            ['/costs?p={a}', 'servers.projectId', 'server.project_id={b}', 'محجوب عن دورك'],
            ['/costs?p={a}', 'subs.status', 'sub.status=ملغي', 'محجوب عن دورك'],
            ['/m/projects/{a}', 'subs.status', 'sub.status=ملغي', 'محجوب عن دورك'],
            ['/m/engagements/{engagement}', 'fin.total', 'dollar.total=5000', 'محجوب عن دورك'],
            ['/reports/finance', 'fin.total', 'late.total=900000', 'المجاميع المالية محجوبة عن دورك'],
            ['/service-costs', 'subs.status', 'sub.status=ملغي', 'محجوب عن دورك'],
            ['/sales', 'quotes.items', 'quote.mrr=771000', 'محجوب عن دورك'],
        ],
        'ما يُنسب إلى الموظّف من حسابه وإجازته' => [
            ['/capacity', 'hr.userId', 'employee.user_id=', 'محجوب عن دورك'],
            ['/workforce/overview', 'hr.userId', 'employee.user_id=', '<span class="sub">محجوب</span>'],
            ['/workforce/overview', 'projects.status', 'b.status=مكتمل', 'محجوب عن دورك: مشروع راكد'],
            ['/employee/{employee}?tab=profile', 'payroll.total', 'entry.name=مسيّر — 884,226.000', ''],
            ['/reports/review', 'hr.userId', 'employee.user_id=', ''],
            ['/reports/monthly/employee?emp={employee}&month={month}', 'leaves.status', 'leave.status=مرفوض', 'محجوب عن دورك'],
        ],
    ];

    /** @return array<string, array{0: list<array{0: string, 1: string, 2: string, 3: string}>}> */
    public static function cases(): array
    {
        return array_map(fn (array $rows) => [$rows], self::CASES);
    }

    #[DataProvider('cases')]
    public function test_a_page_says_nothing_of_the_one_field_it_hides(array $rows): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(10, 0));
        $this->seedCore();
        $this->scene();
        $flags = array_keys(RoleController::FLAGS);
        $sees = $this->reader([], $flags);
        $wrong = [];
        foreach ($rows as [$url, $hide, $change, $said]) {
            [$module, $key] = explode('.', $hide);
            $blind = $this->reader([$module => [$key]], $flags);
            $url = $this->named($url);
            [$name, $col, $to] = preg_split('/[.=]/', $change, 3);
            [$table, $id] = $this->at[$name];
            $was = DB::table($table)->where('id', $id)->value($col);
            $pages = [];
            foreach ([$was, $to === '' ? null : $this->named($to)] as $i => $value) {
                DB::table($table)->where('id', $id)->update([$col => $value]);
                foreach (['blind' => $blind, 'sees' => $sees] as $who => $u) $pages[$who][$i] = $this->look($u, $url);
            }
            DB::table($table)->where('id', $id)->update([$col => $was]);
            if ($pages['blind'][0] !== $pages['blind'][1]) $wrong[] = "$url — $hide محجوبٌ وتغيّرت الصفحةُ به: " . $this->first($pages['blind'][0], $pages['blind'][1]);
            if ($pages['sees'][0] === $pages['sees'][1]) $wrong[] = "$url — $hide ظاهرٌ ولم تتغيّر الصفحةُ به: السطرُ أعمى";
            if ($said !== '' && ! str_contains($pages['blind'][0], $said)) $wrong[] = "$url — $hide محجوبٌ ولم يُقل «{$said}»";
            if ($said !== '' && str_contains($pages['sees'][0], $said)) $wrong[] = "$url — $hide ظاهرٌ وقيل له «{$said}»";
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /** قسمٌ لم يبقَ فيه إلا موقوفٌ يغيب عن اللوح، فلمن حُجبت عنه الحالةُ كان غيابُه يقولها */
    public function test_a_department_is_not_dropped_by_a_status_its_reader_cannot_see(): void
    {
        $this->seedCore();
        $this->scene();
        $flags = array_keys(RoleController::FLAGS);
        $this->assertShows($this->seenBy($this->reader([], $flags), '/workforce/overview'), ['<b>دعم</b>'], ['<b>تطوير</b>']);
        $this->assertShows($this->seenBy($this->reader(['hr' => ['status']], $flags), '/workforce/overview'), [], ['<b>دعم</b>', '<b>تطوير</b>']);
    }

    /** ورادارُ الجوال هو رادارُ الصفحة: لا يُسرد فيه ما يقول غيابُه إنّه أُغلق */
    public function test_the_mobile_alerts_follow_the_same_radar(): void
    {
        $this->seedCore();
        $this->scene();
        foreach (['blind' => ['apis' => ['status']], 'sees' => []] as $who => $hide) {
            $on = $this->bearer($this->mobileLogin($this->reader($hide, array_keys(RoleController::FLAGS)))['access_token']);
            foreach (['نشط' => $who === 'sees', 'منتهي' => false] as $status => $listed) {
                DB::table('integrations_api')->update(['status' => $status]);
                Cache::flush();
                Auth::forgetGuards();
                $data = $this->getJson('/api/mobile/v1/alerts', $on)->assertOk()->json('data');
                $modules = array_column([...$data['late'], ...$data['week'], ...$data['month']], 'module');
                $this->assertSame($listed, in_array('apis', $modules, true), "{$who}: {$status}");
                $this->assertContains('contracts', $modules);
            }
        }
    }

    /** الصفحةُ بعين هذا القارئ، والقاعدةُ بعدها كما كانت قبلها: حضورٌ تُسجّله فتحةٌ أو إشعارُ طلبٍ بطيءٍ لا يدخل في التي تليها */
    private function look(User $u, string $url): string
    {
        DB::beginTransaction();
        try {
            return self::plain($this->seenBy($u, $url));
        } finally {
            DB::rollBack();
        }
    }

    private function first(string $a, string $b): string
    {
        $cut = fn (string $s) => array_values(array_filter(array_map('trim', (array) preg_split('/(?<=>)|\n/', $s))));
        [$x, $y] = [$cut($a), $cut($b)];
        foreach ($x as $i => $l) if ($l !== ($y[$i] ?? null)) return mb_substr(implode(' ', array_slice($x, max(0, $i - 4), 6)), 0, 300) . ' ⇒ ' . mb_substr(implode(' ', array_slice($y, $i, 2)), 0, 140);

        return 'زاد آخرُها';
    }

    /** `{a}` معرّفُ `a` في المشهد */
    private function named(string $s): string
    {
        return strtr($s, ['{month}' => now()->format('Y-m')] + collect($this->at)->mapWithKeys(fn ($v, $k) => ["{{$k}}" => $v[1]])->all());
    }

    private function row(string $name, string $table, array $row): string
    {
        DB::table($table)->insert($row + ['id' => $id = (string) Str::uuid(), 'version' => 1, 'created_at' => now()->subDays(40), 'updated_at' => now()->subDays(40)]);
        $this->at[$name] = [$table, $id];

        return $id;
    }

    private function scene(): void
    {
        $day = fn (int $n) => now()->addDays($n)->toDateString();
        $co = $this->row('company', 'companies', ['name_ar' => 'شركة', 'status' => 'نشطة']);
        $c = $this->row('client', 'clients', ['name' => 'عميل', 'company_id' => $co, 'stage' => 'عميل فعلي']);
        $eng = $this->row('engagement', 'engagements', ['name' => 'ارتباط', 'client_id' => $c, 'status' => 'نشط', 'currency' => 'د.ك', 'revenue' => 700000]);
        $mate = User::create(['name' => 'زميل', 'email' => 'mate@t.local', 'password' => 'Secret!2026x', 'role_id' => $this->owner->role_id, 'status' => 'نشط', 'password_changed_at' => now()])->id;
        foreach (['a' => 'مشروع الواحة', 'b' => 'مشروع النخيل'] as $k => $n) {
            $$k = $this->row($k, 'projects', ['name' => $n, 'client_id' => $c, 'company_id' => $co, 'engagement_id' => $k === 'a' ? $eng : null, 'status' => 'قيد التنفيذ', 'priority' => 'عالية',
                'start_date' => $day(-200), 'launch_exp' => $day(-120), 'cost' => 21000, 'budget' => 30000, 'currency' => 'د.ك']);
        }
        $paused = $this->row('paused', 'projects', ['name' => 'مشروع السدرة', 'company_id' => $co, 'status' => 'متوقف']);
        $this->row('risk', 'issues', ['title' => 'خطر قائم', 'project_id' => $paused, 'severity' => 'حرجة', 'status' => 'مفتوحة']);
        $fin = fn (string $name, array $v) => $this->row($name, 'fin_documents', $v + ['doc_no' => $name, 'kind' => 'فاتورة مبيعات', 'client_id' => $c, 'partner' => 'عميل', 'project_id' => $a, 'company_id' => $co,
            'paid' => 0, 'currency' => 'د.ك', 'date' => $day(-30), 'state' => 'مرسلة']);
        $fin('invoice', ['total' => 648231, 'due' => $day(5)]);
        $fin('late', ['total' => 213000, 'due' => $day(-25), 'state' => 'متأخرة']);
        $fin('dollar', ['total' => 0, 'currency' => 'USD', 'due' => null, 'state' => 'مدفوعة']);

        $contract = $this->row('contract', 'contracts', ['title' => 'عقد الواحة', 'type' => 'عقد عميل', 'status' => 'ساري', 'value' => 913427, 'currency' => 'د.ك', 'date_start' => $day(-300), 'date_end' => $day(20), 'project_id' => $a, 'company_id' => $co, 'client_id' => $c]);
        $this->row('contract2', 'contracts', ['title' => 'عقد النخيل', 'type' => 'عقد عميل', 'status' => 'ساري', 'date_start' => $day(-300), 'date_end' => $day(900), 'project_id' => $b, 'company_id' => $co, 'client_id' => $c]);
        $this->row('renewal', 'contracts', ['title' => 'عقد السدرة', 'doc_no' => 'ZK-771904', 'type' => 'إيجار', 'status' => 'قيد التجديد', 'date_end' => $day(400), 'company_id' => $co]);
        $this->row('obligation', 'contract_obligations', ['title' => 'تسليم التقرير', 'contract_id' => $contract, 'status' => 'قائم', 'due' => $day(-3)]);
        // ونتيجةُ مدقّقٍ على قرارٍ من قرارات المشروع
        $decision = $this->row('decision', 'decisions', ['title' => 'قرار التوسعة', 'project_id' => $a, 'company_id' => $co, 'status' => 'لم يبدأ', 'date' => $day(-20)]);
        AiFinding::create(['detector' => 'decision_without_task', 'dedup_key' => sha1('w'), 'subject_module' => 'decisions', 'subject_id' => $decision, 'company_id' => $co, 'summary' => 'قرارٌ بلا مهمة تنفّذه',
            'evidence' => [['module' => 'decisions', 'id' => $decision]], 'fields' => ['decisions' => ['title']], 'fingerprint' => str_repeat('0', 64), 'status' => 'open', 'severity' => 'medium', 'detected_at' => now()]);
        $this->row('api', 'integrations_api', ['name' => 'بوابة الدفع', 'status' => 'نشط', 'expiry' => $day(5)]);
        $this->row('idea', 'ideas', ['title' => 'فكرة الواحة', 'project_id' => $a, 'status' => 'جديدة', 'impact' => 7, 'confidence' => 6, 'ease' => 5]);
        $app = $this->row('app', 'applications', ['name' => 'تطبيق الواحة', 'project_id' => $a, 'status' => 'منشور', 'platform' => 'iOS']);
        $server = $this->row('server', 'servers', ['name' => 'خادم الواحة', 'project_id' => $a, 'status' => 'يعمل', 'cost' => 4700, 'cost_month' => 4700, 'cycle' => 'شهري', 'currency' => 'د.ك']);
        $this->row('dep', 'dependencies', ['title' => 'اعتماد الواحة', 'dep_name' => 'مزوّد', 'dep_type' => 'خدمة', 'project_id' => $a, 'criticality' => 'حرجة', 'status' => 'نشطة']);
        $this->row('sub', 'subscriptions', ['service' => 'خدمة الواحة', 'project_id' => $a, 'amount' => 3900, 'cycle' => 'شهري', 'currency' => 'د.ك', 'status' => 'نشط', 'renew' => $day(200)]);
        $this->row('service', 'services', ['name' => 'خدمة الواحة', 'status' => 'نشطة', 'price' => 52413, 'cost' => 1000, 'cycle' => 'شهري', 'currency' => 'د.ك', 'server_id' => $server, 'company_id' => $co]);
        $this->row('quote', 'quotes', ['doc_no' => 'Q-1', 'title' => 'عرض', 'client_id' => $c, 'status' => 'مقبول', 'total' => 913000, 'amount' => 913000, 'mrr' => 61000, 'arr' => 732000, 'currency' => 'د.ك', 'accepted_at' => now()->subDays(3)]);

        $this->row('issue', 'issues', ['title' => 'عطل الدخول', 'app_id' => $app, 'project_id' => $a, 'severity' => 'حرجة', 'priority' => 'عاجلة', 'status' => 'مفتوحة']);
        $this->row('ticket', 'tickets', ['subject' => 'تذكرة الدخول', 'app_id' => $app, 'project_id' => $a, 'client_id' => $c, 'priority' => 'عاجلة', 'status' => 'جديدة']);
        $this->row('feat', 'plan_items', ['title' => 'ميزة الدخول', 'project_id' => $a, 'status' => 'قيد التطوير', 'type' => 'ميزة', 'due' => $day(9)]);
        $acc = $this->row('account', 'social_accounts', ['platform' => 'Instagram', 'handle' => 'lynomia', 'followers' => 729317, 'goal' => 900000, 'status' => 'نشط']);
        $this->row('post', 'social_posts', ['title' => 'منشور الواحة', 'social_id' => $acc, 'type' => 'صورة', 'status' => 'منشور', 'pub_at' => now()->subDays(5), 'views' => 900000, 'reach' => 800000, 'likes' => 381917]);

        $emp = $this->row('employee', 'employees', ['name' => 'زميل', 'user_id' => $mate, 'company_id' => $co, 'dept' => 'تطوير', 'status' => 'نشط', 'salary' => 1200, 'hired' => $day(-400)]);
        $this->row('left', 'employees', ['name' => 'رائد', 'company_id' => $co, 'dept' => 'دعم', 'status' => 'موقوف']);
        $this->row('task', 'tasks', ['title' => 'مهمة الواحة', 'project_id' => $a, 'assignee_id' => $mate, 'status' => 'قيد التنفيذ', 'priority' => 'عالية', 'est_h' => 37, 'act_h' => 53, 'due' => $day(4)]);
        foreach (range(1, 6) as $i) $this->row("overdue$i", 'tasks', ['title' => "مهمة فائتة $i", 'project_id' => $a, 'assignee_id' => $mate, 'status' => 'جديدة', 'est_h' => 5, 'due' => $day(-10 - $i)]);
        $this->row('update', 'work_updates', ['done' => 'أنجزت الربط', 'project_id' => $a, 'created_by' => $mate, 'work_date' => $day(-2), 'hours' => 6, 'submitted_at' => now()->subDays(2), 'review_status' => 'pending_review']);
        // قيدٌ كتب الفعلُ في اسمه مبلغاً
        $this->at['entry'] = ['audits', DB::table('audits')->insertGetId(['action' => 'تعديل مسيّر', 'module' => 'payroll', 'name' => 'مسيّر — 205,118.000', 'user_id' => $mate, 'created_at' => now()->subDay()])];
        $this->row('leave', 'leave_requests', ['emp_id' => $emp, 'type' => 'إجازة سنوية', 'status' => 'معتمد', 'date_from' => $day(-4), 'date_to' => $day(-4)]);
        $this->row('stamp', 'attendance', ['emp_id' => $emp, 'date' => $day(-4), 'time_in' => '08:05', 'time_out' => '16:10', 'hours' => 8.1, 'status' => 'حاضر', 'company_id' => $co]);
    }
}
