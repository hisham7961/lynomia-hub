<?php

namespace Tests\Feature\AiHub;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiRun;
use App\Models\AiRunStep;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ErrorEvent;
use App\Models\KpiDef;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Assist\DraftAssistant;
use App\Support\Ai\Auditor\Auditor;
use App\Support\Ai\Auditor\Detectors\MeetingCommitments;
use App\Support\Ai\Auditor\Detectors\ReportQuality;
use App\Support\Ai\Auditor\Detectors\SemanticBlocker;
use App\Support\Ai\Brain\Brain;
use App\Support\Ai\Brief\ExecBrief;
use App\Support\Ai\Brief\RequestEstimator;
use App\Support\Ai\Dev\ErrorTriage;
use App\Support\Ai\FollowUp\CommitmentExtractor;
use App\Support\Ai\FollowUp\CommitmentResolver;
use App\Support\Ai\FollowUp\CommitmentsElsewhere;
use App\Support\Ai\FollowUp\FollowUp;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Kpi\KpiInsights;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Reports\EmployeePerformance;
use App\Support\Ai\Reports\ProjectReportDigest;
use App\Support\Ai\Research\Law\LawDrafting;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Ai\Understanding\ProjectUnderstanding;
use App\Support\Ai\Voice\VoiceQuestion;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Mind;
use App\Support\Ai\Workforce\Plans;
use App\Support\Ai\Workforce\Staff;
use App\Support\Assets\CustodyInsights;
use App\Support\Collaboration\AttachmentService;
use App\Support\Insights\Duties\ContractDuties;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Strategy\AnalysisDraft;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\AskHub\LiteLlmFixtures;

/**
 * (C-013) كلُّ صنفٍ في `app/` يرسل إلى نموذجٍ يعلن درجةَ ما قرأه، ومن نسي عُدّ نداؤه «مقيداً». والأصنافُ تُعدّ هنا من الشيفرة:
 * صنفٌ جديدٌ بلا مشهدٍ يسقط باسمه. ولكلِّ مشهدٍ وجهان: نصٌّ عاديٌّ يبلغ مزوّداً سقفُه درجةُ الصنف، والنصُّ نفسُه وفيه هاتفٌ وهويةٌ لا يبلغانه.
 */
class EveryCallDeclaresTest extends AiGuardCase
{
    private const PHONE = '0551234567';

    private const CIVIL = '288010112345';

    /** صنفٌ ⇒ [مشهدُه، أدنى سقفٍ يحمل نصَّه العاديّ، أيُرسَل وفيه رقمُ شخصٍ (مخفيّاً) لأن أحداً لا ينتظره؟] */
    private const SCENES = [
        LiteLlmAskGenerator::class => ['ask', C::CONFIDENTIAL, false],
        DraftAssistant::class => ['drafting', C::CONFIDENTIAL, false],
        SemanticBlocker::class => ['blocker', C::CONFIDENTIAL, true],
        ReportQuality::class => ['quality', C::CONFIDENTIAL, true],
        MeetingCommitments::class => ['minutes', C::CONFIDENTIAL, true],
        Brain::class => ['indexing', C::CONFIDENTIAL, true],
        ExecBrief::class => ['brief', C::CONFIDENTIAL, true],
        RequestEstimator::class => ['estimate', C::CONFIDENTIAL, true],
        ErrorTriage::class => ['triage', C::CONFIDENTIAL, false],
        CommitmentExtractor::class => ['promises', C::CONFIDENTIAL, true],
        CommitmentsElsewhere::class => ['minuted', C::CONFIDENTIAL, true],
        CommitmentResolver::class => ['kept', C::CONFIDENTIAL, true],
        KpiInsights::class => ['kpis', C::INTERNAL, true],
        EmployeePerformance::class => ['performance', C::RESTRICTED, false],
        ProjectReportDigest::class => ['digest', C::CONFIDENTIAL, true],
        ProjectUnderstanding::class => ['understanding', C::CONFIDENTIAL, true],
        Mind::class => ['worker', C::CONFIDENTIAL, false],
        Plans::class => ['playbook', C::CONFIDENTIAL, false],
        CustodyInsights::class => ['custody', C::CONFIDENTIAL, true],
        ContractDuties::class => ['duties', C::CONFIDENTIAL, false],
        AnalysisDraft::class => ['strategy', C::CONFIDENTIAL, false],
        LawDrafting::class => ['rules', C::CONFIDENTIAL, false],
    ];

    /** يرسل صوتاً لا نصّاً، فلا مشهدَ نصٍّ له: درجتُه «مقيد» دائماً، ويُثبتها `VoiceQuestionTest` */
    private const HEARD = [VoiceQuestion::class];

    /** تحمل نداءَ غيرها ولا تقرأ شيئاً بنفسها: الدرجةُ على من يناديها، ولذلك يُعدّ مناديها أعلاه */
    private const CARRIERS = ['App\Support\Ai\Auditor\AuditorAi::ask', 'App\Support\Ai\FollowUp\FollowUp::call'];

    private Company $co;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->co = Company::create(['name_ar' => 'ألِف']);
        foreach (['reports.project_digest_profile', 'auditor.profile', 'dev.profile', 'assist.profile', 'hr.performance_profile'] as $k) $this->hubSetting($k, 'general');
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('{"items":[],"commitments":[],"groups":[],"results":[],"points":[]}', LiteLlmFixtures::usage())));
    }

    /** @return array<string, array{0: class-string}> */
    public static function senders(): array
    {
        return array_combine(array_map('class_basename', array_keys(self::SCENES)), array_map(fn ($c) => [$c], array_keys(self::SCENES)));
    }

    public function test_كلُّ_صنفٍ_يرسل_له_مشهدٌ_هنا_وكلُّ_دالّةٍ_ترسل_تعلن(): void
    {
        $senders = $silent = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (! preg_match('/\bGovernedCompletion\b|FollowUp::call\(|AuditorAi::ask\(/', $code)) continue;
            $class = 'App\\' . strtr(substr($file->getPathname(), strlen(app_path()) + 1, -4), '/', '\\');
            if ($class === GovernedCompletion::class || ! class_exists($class)) continue;
            foreach ((new \ReflectionClass($class))->getMethods() as $m) {
                if ($m->class !== $class || $m->getFileName() !== $file->getRealPath()) continue;
                $body = implode('', array_slice((array) file((string) $m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
                if (! preg_match('/->(?:call|embed|transcribe)\(|\bFollowUp::call\(|\bAuditorAi::ask\(/', $body) || in_array($class . '::' . $m->getName(), self::CARRIERS, true)) continue;
                $senders[$class] = true;
                if (! str_contains($body, '->carrying(')) $silent[] = $class . '::' . $m->getName();
            }
        }
        $expected = [...array_keys(self::SCENES), ...self::HEARD];
        $found = array_keys($senders);
        sort($expected);
        sort($found);

        $this->assertSame($expected, $found, 'صنفٌ يرسل إلى نموذجٍ ولا مشهدَ له هنا يُثبت درجتَه');
        $this->assertSame([], $silent, 'ترسل ولا تعلن درجةَ ما قرأته');
    }

    /** @param class-string $class */
    #[DataProvider('senders')]
    public function test_نصُّه_العاديُّ_يبلغ_مزوّداً_سقفُه_درجتُه(string $class): void
    {
        [$scene, $level] = self::SCENES[$class];
        $this->limit($level);
        $this->{$scene}('راجعت شاشة الفواتير ورفعتها للمراجعة قبل نهاية اليوم');

        $this->assertNotSame([], $this->sent, 'لم يُرسَل شيء: ' . $this->refusals());
    }

    /** @param class-string $class */
    #[DataProvider('senders')]
    public function test_هاتفٌ_وهويةٌ_في_نصِّه_لا_يبلغان_مزوّداً_سقفُه_سري(string $class): void
    {
        [$scene, , $goes] = self::SCENES[$class];
        $this->limit(C::CONFIDENTIAL);
        $this->{$scene}('راجعت طلب صاحب الهاتف ' . self::PHONE . ' وهويته ' . self::CIVIL . ' قبل نهاية اليوم');

        $out = (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::PHONE, $out);
        $this->assertStringNotContainsString(self::CIVIL, $out);
        $goes ? $this->assertNotSame([], $this->sent, 'جولةٌ لا ينتظرها أحدٌ تُرسَل بلا الرقمين: ' . $this->refusals()) : $this->assertSame([], $this->sent, 'ومن ينتظره إنسانٌ يُردّ بسببه');
    }

    /** النسيان: نداءٌ بلا إعلانٍ «مقيد» ولو كان نصُّه عادياً، والإعلانُ لنداءٍ واحد */
    public function test_من_لم_يعلن_يُعدّ_ما_يرسله_مقيداً(): void
    {
        $this->limit(C::CONFIDENTIAL);
        $gc = $this->trip('audit', 9);
        $plain = ['messages' => [['role' => 'user', 'content' => 'نصٌّ عاديٌّ لا رقمَ فيه']]];

        $this->assertSame(AskFailures::ABOVE_CEILING, $gc->call($plain, 20)['code']);
        $this->assertSame([], $this->sent);
        $this->assertTrue($gc->carrying(C::CONFIDENTIAL)->call($plain, 20)['ok']);
        $this->assertSame(AskFailures::ABOVE_CEILING, $gc->call($plain, 20)['code'], 'إعلانُ النداء السابق لا يغطي ما بعده');
        $this->assertSame(AskFailures::ABOVE_CEILING, $gc->embed(['نص'], 3)['code']);
        $this->assertCount(1, $this->sent);
    }

    // ── المشاهد: كلٌّ يضع النصَّ حيث يقرؤه الصنفُ ثم يشغّله ──

    private function limit(string $level): void
    {
        $this->ceiling($this->first, $level);
        $this->ceiling($this->second, $level);
    }

    private function refusals(): string
    {
        return (string) json_encode(DB::table('audits')->orderByDesc('id')->limit(3)->pluck('after', 'action'), JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $cols */
    private function row(string $table, array $cols): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert($cols + ['id' => $id, 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);

        return $id;
    }

    /** @param array<string, mixed> $cols */
    private function report(array $cols, int $daysAgo = 1): string
    {
        return $this->row('work_updates', $cols + ['done' => 'x', 'work_date' => now()->subDays($daysAgo)->toDateString(), 'created_by' => $this->employee->id, 'company_id' => $this->co->id, 'hours' => 4]);
    }

    private function writer(): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1]])->all();
        $role = Role::create(['name' => 'كاتب', 'scope' => 'all', 'flags' => [AskPolicy::FLAG => 1], 'matrix' => $all]);

        return User::create(['name' => 'كاتب', 'email' => 'w@every.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$this->co->id]]);
    }

    private function ask(string $text): void
    {
        AskPipeline::ask($text, $this->writer(), new LiteLlmAskGenerator());
    }

    private function drafting(string $text): void
    {
        DraftAssistant::draft($this->writer(), 'task', 'tickets', $this->row('tickets', ['subject' => 'الفاتورة لا تُطبع', 'body' => $text, 'company_id' => $this->co->id]));
    }

    private function audited(): void
    {
        $this->hubSetting('auditor.ai', '1');
        Auditor::run();
    }

    private function blocker(string $text): void
    {
        foreach ([1, 2, 3, 4] as $d) $this->report(['done' => 'سلّمت الدفعة رقم ' . $d . ' من شاشات المتجر', 'problems' => $text . ' ' . str_repeat('تأخر المورد ', $d)], $d);
        $this->audited();
    }

    private function quality(string $text): void
    {
        $this->report(['done' => $text]);
        $this->audited();
    }

    private function minutes(string $text): void
    {
        $this->row('meetings', ['title' => 'اجتماع المتابعة', 'dt' => now()->subDay(), 'notes' => $text . '. اتفقنا أن يجهّز الفريق العرض ويرسله إلى الإدارة قبل يوم الخميس القادم.', 'company_id' => $this->co->id]);
        $this->audited();
    }

    private function indexing(string $text): void
    {
        $m = AiModel::create(['provider_id' => $this->first->id, 'litellm_model_name' => 'hub-embed', 'upstream_model' => 'fake/hub-embed', 'display_name' => 'hub-embed',
            'enabled' => true, 'health' => 'UNKNOWN', 'params' => [], 'limits' => [], 'capabilities' => ['embeddings' => ['v' => true, 'src' => 'litellm']],
            'pricing' => ['input_per_1k' => ['v' => 0.0001, 'src' => 'litellm'], 'output_per_1k' => ['v' => 0, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        AiProfiles::attach(AiProfile::query()->where('key', 'embedding')->firstOrFail(), $m);
        Settings::put('brain.enabled', '1', 'test');
        Settings::put('brain.scope', 'all', 'test');
        $this->answers(fn () => Http::response(['object' => 'list', 'model' => 'hub-embed', 'usage' => ['prompt_tokens' => 3, 'total_tokens' => 3],
            'data' => array_map(fn ($i) => ['index' => $i, 'embedding' => [1.0, 0.1 * $i]], array_keys((array) (end($this->sent)['input'] ?? [])))]));
        $this->row('tickets', ['subject' => 'الفاتورة لا تُطبع', 'body' => $text, 'company_id' => $this->co->id]);
        Brain::index();
    }

    private function brief(string $text): void
    {
        $this->hubSetting('ai.exec_brief', '1');
        $this->row('tasks', ['title' => $text, 'status' => 'قيد التنفيذ', 'priority' => 'عاجلة', 'due' => now()->subDays(9)->toDateString(), 'company_id' => $this->co->id]);
        ExecBrief::run(false, true);
    }

    private function estimate(string $text): void
    {
        $this->hubSetting('ai.request_estimates', '1');
        $this->row('internal_requests', ['title' => 'شراء أجهزة للفريق', 'req_type' => 'شراء', 'status' => 'منفَّذ', 'est_days' => 10, 'est_cost' => 2500]);
        $this->row('internal_requests', ['title' => 'شراء خوادم إضافية', 'req_type' => 'شراء', 'status' => 'جديد', 'description' => $text]);
        RequestEstimator::run();
    }

    private function triage(string $text): void
    {
        $e = ErrorEvent::create(['hash' => sha1($text), 'kind' => 'server', 'message' => 'Undefined array key "total": ' . $text, 'file' => base_path('app/Support/Ai/Ask/AskTools.php'), 'line' => 60, 'count' => 1, 'first_seen' => now(), 'last_seen' => now()]);
        ErrorTriage::explain($this->owner, $e);
    }

    private function promises(string $text): void
    {
        $this->hubSetting('followup.enabled', '1');
        $this->report(['next' => $text]);
        $gc = null;
        CommitmentExtractor::run($gc);
    }

    private function minuted(string $text): void
    {
        $this->hubSetting('followup.enabled', '1');
        $this->hubSetting('followup.minutes', '1');
        $this->row('meetings', ['title' => 'اجتماع', 'dt' => now()->subDay(), 'notes' => $text, 'created_by' => $this->employee->id, 'updated_at' => now()->subHour()]);
        $gc = null;
        CommitmentsElsewhere::run($gc);
    }

    private function kept(string $text): void
    {
        $this->hubSetting('followup.enabled', '1');
        $said = $this->report(['next' => 'سأسلّم التصميم'], 5);
        $this->row('ai_commitments', ['user_id' => $this->employee->id, 'source_module' => 'updates', 'source_id' => $said, 'what' => 'تسليم التصميم', 'said_on' => now()->subDays(5)->toDateString(), 'due_on' => now()->subDays(2)->toDateString(),
            'status' => 'open', 'dedupe' => sha1('k'), 'quote' => 'سأسلّم التصميم']);
        $this->report(['done' => $text]);
        $gc = null;
        CommitmentResolver::run($gc);
        $this->assertNotNull($gc, 'لا وعدَ مستحقٌّ في المشهد');
    }

    private function kpis(string $text): void
    {
        $this->hubSetting('ai.kpi_insights', '1');
        $this->report(['done' => 'x']);
        KpiDef::create(['name' => $text, 'unit' => 'تقرير', 'target' => 1000, 'good' => 'up', 'sort' => 0, 'formula' => ['a' => ['agg' => 'count', 'module' => 'updates', 'col' => null, 'st' => null], 'combine' => 'none']]);
        KpiInsights::run();
    }

    private function performance(string $text): void
    {
        $this->hubSetting('hr.performance_ai', '1');
        $this->row('employees', ['name' => 'سلمى', 'user_id' => $this->employee->id, 'company_id' => $this->co->id, 'status' => 'نشط']);
        for ($d = 1; $d <= 40; $d++) $this->report(['done' => $text . ' ' . $d], $d);
        EmployeePerformance::run();
    }

    private function digest(string $text): void
    {
        $this->hubSetting('reports.project_digest', '1');
        $p = $this->row('projects', ['name' => 'بوابة الدفع', 'company_id' => $this->co->id, 'status' => 'قيد التنفيذ']);
        $this->report(['done' => $text, 'project_id' => $p]);
        ProjectReportDigest::run(false, $p);
    }

    private function understanding(string $text): void
    {
        $this->hubSetting('ai.understanding', '1');
        $this->row('projects', ['name' => 'بوابة الدفع', 'company_id' => $this->co->id, 'status' => 'قيد التنفيذ', 'description' => $text]);
        ProjectUnderstanding::run();
    }

    /** موظفٌ رقميٌّ معتمدٌ في شركته: الحكمُ يُسأل قبل كلِّ محاولة، فمن لا صفَّ له لا يُنادى باسمه نموذج */
    private function employed(User $u): AiDeployment
    {
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, (string) $this->co->id, true, 'تجربة');
        CompanyFeatures::set($this->owner, Judge::FEATURE, (string) $this->co->id, true, 'تجربة');
        $u->role->forceFill(['flags' => ['aiAdmin' => 1] + (array) $u->role->flags])->save();
        $r = Staff::create($u->fresh(), ['company' => (string) $this->co->id, 'name' => 'سعد', 'role' => 'license_monitor', 'responsible' => (string) $u->id, 'skills' => ['hub_duties_late'], 'level' => 1, 'run_cap' => '9', 'month_cap' => '9']);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));
        $d = $r['deployment']->fresh();
        $ok = Staff::approve($this->owner, $d, $d->versions()->firstOrFail());
        $this->assertTrue($ok['ok'], (string) ($ok['why'] ?? ''));

        return $d->fresh(['version', 'company']);
    }

    private function worker(string $text): void
    {
        $u = $this->writer();
        $d = $this->employed($u);
        $v = $d->version;
        $this->assertInstanceOf(AiDeploymentVersion::class, $v);
        $run = AiRun::create(['task_id' => (string) Str::uuid(), 'deployment_id' => $d->id, 'version_id' => $v->id, 'company_id' => $d->company_id, 'number' => 1, 'came_from' => 'person', 'state' => 'working']);
        Mind::think((new AiRunStep())->forceFill(['id' => (string) Str::uuid()]), $run, (new Task())->forceFill(['title' => 'جهّز ردّاً', 'description' => $text]), $d, $v, $u->fresh(), collect(), false);
    }

    private function playbook(string $text): void
    {
        $u = $this->writer();
        $this->employed($u);
        $p = Plans::propose($u->fresh(), (string) $this->co->id, $text);
        $this->assertTrue($p['ok'], (string) ($p['why'] ?? ''));
        Plans::askModel($u->fresh(), $p['plan']);
    }

    private function custody(string $text): void
    {
        $this->hubSetting('custody.ai_insights', '1');
        $this->row('assets', ['code' => 'S0001', 'name' => mb_substr($text, 0, 78), 'type' => 'سيرفر', 'company_id' => $this->co->id]);
        CustodyInsights::run();
    }

    private function duties(string $text): void
    {
        Storage::fake('local');
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, true, 'تجربة');
        $u = $this->writer();
        $c = Contract::create(['title' => 'عقد توريد', 'type' => 'عقد مورد', 'company_id' => $this->co->id, 'status' => 'ساري']);
        $this->actingAs($u);
        [$a] = AttachmentService::attach('contracts', (string) $c->id, [UploadedFile::fake()->createWithContent('العقد.txt', $text . "\nيلتزم الطرف الثاني بتقديم شهادة الصيانة قبل 15 مايو 2027.\n")]);
        ContractDuties::draft($u, $c, (string) $a->id);
    }

    private function rules(string $text): void
    {
        foreach ([EntityScope::FEATURE, RuleScope::FEATURE, LawDrafting::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $this->co->id, true, 'تجربة');
        LawDrafting::ask($this->owner, 'اكتب بنداً.', ['request' => $text], 500, 'clause');
    }

    private function strategy(string $text): void
    {
        $this->hubSetting('ai.strategy_draft', '1');
        CompanyFeatures::set($this->owner, PlanAccess::FEATURE, (string) $this->co->id, true, 'تجربة');
        $u = $this->writer();
        foreach (['تأخر التوصيل', 'نقص المخزون', $text] as $t) $this->row('issues', ['title' => $t, 'kind' => 'مشكلة', 'status' => 'مفتوحة', 'company_id' => $this->co->id]);
        $p = PlanDesk::start($u, (string) $this->co->id, 'خطة', '2026-01-01', '2026-12-31');
        try {
            AnalysisDraft::write($u, $p);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString(AskFailures::ABOVE_CEILING, $e->getMessage());
        }
    }
}
