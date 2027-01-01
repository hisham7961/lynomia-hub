<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Comment;
use App\Models\Company;
use App\Models\ComplianceItem;
use App\Models\Contract;
use App\Models\ContractApprovalStep;
use App\Models\Decision;
use App\Models\Document;
use App\Models\Employee;
use App\Models\Fabric\ReconciliationCase;
use App\Models\GovernanceAct;
use App\Models\Idea;
use App\Models\LeaveRequest;
use App\Models\LegalCase;
use App\Models\LegalEntity;
use App\Models\LegalEntityGrant;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\Policy;
use App\Models\SignRequest;
use App\Models\WorkUpdate;
use App\Support\Fabric\FactScope;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\PlanBook;
use App\Support\Insights\Duties\Written;
use App\Support\Insights\Strategy\ChanceScore;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * الموجة السابعة — **مسحٌ شاملٌ لتغطية الصلاحية على كل فعلٍ كاتب.**
 *
 * ستُّ موجاتٍ صُلّبت أبواباً بعينها، وهذا الحارسُ يسأل السؤالَ **الشامل**:
 * هل يوجد في المشروع مسارٌ كاتب (‏POST/PUT/PATCH/DELETE) يقبل من حسابٍ
 * «عرضٌ فقط» أن يكتب به؟
 *
 * والمنهج **إثباتٌ لا استنتاج**: لا تُقرأ الشيفرةُ بحثاً عن `hub_can` (فحارسٌ
 * في دالةٍ مساعدة لا يراه القارئ، وحارسٌ مكتوبٌ قد لا يُنفَّذ) — بل يُطلَب
 * المسارُ فعلاً بحساب المشاهد، ويُطالَب بالرفض.
 *
 * والمسارات المستثناة **مُعلَّلةٌ واحداً واحداً** في `SELF_SCOPED`: أفعالٌ
 * يملكها كلُّ حسابٍ على بياناته هو (تفضيلاته، كلمته، إشعاراته) فلا معنى
 * لصلاحيةٍ فوقها. وكلُّ ما عداها يجب أن يُردّ.
 */
class WritingRoutesAuthzRound7Test extends TestCase
{
    /**
     * أفعالٌ يملكها كلُّ حسابٍ على نفسه — لا صلاحيةَ فوق «أن تكون أنت».
     * كلُّ مدخلٍ هنا قرارٌ صريح، لا سهوٌ ولا تهرّب.
     */
    protected const SELF_SCOPED = [
        'profile.update', 'profile.password', 'profile.notify',        // ملفُّه هو
        'profile.token.store', 'profile.token.revoke', 'profile.token.rotate',
        'profile.2fa.start', 'profile.2fa.enable', 'profile.2fa.disable',
        'prefs.reset', 'prefs.pin', 'prefs.theme', 'prefs.nav',        // تفضيلاتُ العرض
        'views.default', 'views.destroy', 'views.store',               // عروضُه المحفوظة
        'notifications.read', 'notifications.readAll', 'notifications.read-all',
        'dm.start', 'dm.send', 'dm.read',                              // مراسلاتُه
        'logout', 'jslog',                                             // خروجُه وبلاغُ خطأ متصفّحه
        'acks.ack',                                                    // إقرارُه بسياسة
        'search.recent',
        'prefs.update',                                                // تخصيصُ شاشته هو
        // أمنُه الذاتي: جلساتُه وأجهزتُه هو — يبطلها على صفوفه حصراً (mysec
        // يفحص user_id === auth في كل فعل)، فلا صلاحيةَ فوق «أن تكون أنت»
        'mysec.session.revoke', 'mysec.session.others',
        'mysec.device.trust', 'mysec.device.revoke',
        // تصعيدُ مصادقته هو على نفسه — يُعيد تحقّقَ هويته، لا فعلَ بياناتٍ فوقه إذن
        'stepup.verify',
        // مفاتيحُ مروره هو: التسجيلُ والتصعيدُ والحذفُ على صفوفه حصراً (كلُّ فعلٍ
        // يقيّد المفتاحَ بـuser_id === auth). هويّةٌ ذاتيةٌ لا كتابةَ بياناتٍ فوقه.
        'passkey.register.options', 'passkey.register.verify', 'passkey.destroy',
        'passkey.stepup.options', 'passkey.stepup.verify',
        // تبديلُ الشركة النشطة **تصفيةُ عرضٍ** لا كتابةَ بيانات: يُخزَّن في جلسته،
        // والتبديلُ إلى شركةٍ بعينها محروسٌ بـ`companies.v` + وجودِها + كونِها
        // داخل نطاقه (routes/web.php:129) — والقراءةُ تبقى منطَّقةً بعدها.
        'company.switch',
        // ومبدّلُ مساحة العميل نظيرُه حرفياً: جلسةُ تركيزٍ محروسة بـ`clients.v`
        // والعزلِ الصارم — والفارغُ (العودةُ للداخلية) لا يحتاج إذناً كالشركة
        'client.switch',
        // معاينةُ نصّ وثيقةٍ عرضٌ لا كتابة: محروسةٌ بـ`contracts.v` ولا تُنشئ صفّاً
        'esign.preview',
        // «أصلِح النواقص» يمرّ بـ`gate()` ثم يفحص `hub_can(…, 'e')` لكلِّ سجل،
        // ويُبلّغ المرفوضَ بـ`err` لا بـ`ok` (v2.336). وعلى قاعدةٍ فارغة يردّ
        // «لا شيءَ ناقص» بصدق — وهي حصيلةٌ لا كتابة. حراستُه مُثبَتةٌ حيّاً في
        // `HonestOutcomeRound7Test::test_a_permission_refusal_is_not_painted_green`.
        'appsprojects.fix',
    ];

    /** مساراتٌ تُستثنى لسببٍ تقنيّ لا أمنيّ (تحتاج توقيعاً أو رمزاً خارج الجلسة) */
    protected const OUT_OF_SESSION = [
        'sign.', 'dataroom.', 'quoteflow.', 'hook.', 'api.', 'portal.',
    ];

    /**
     * سجلٌّ قائمٌ وطلبٌ صالحٌ لأبوابٍ يردّ غيابُ سجلّها 404: بهما يُسأل حارسُ الصلاحية نفسُه لا حارسُ الوجود.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    private function real(): array
    {
        $co = Company::create(['name_ar' => 'شركةُ الواحة', 'country' => 'الكويت', 'status' => 'نشطة'])->id;
        foreach ([DutyBook::FEATURE, PlanBook::FEATURE, PlanAccess::FEATURE, FactScope::FEATURE, MirrorScope::FEATURE, EntityScope::FEATURE, RuleScope::FEATURE, \App\Support\Law\Advisers\AdviserScope::FEATURE, \App\Support\Law\Terms\TermScope::FEATURE, MirrorScope::AREAS[\App\Support\Metrics\Books\Books::AREA]['feature']] as $f) CompanyFeatures::set($this->owner, $f, $co, true, 'تجربة');
        $at = fn (string $model, array $a) => $model::create($a + ['company_id' => $co]);
        $plan = PlanDesk::start($this->owner, $co, 'خطةُ النمو', '2026-01-01', '2026-12-31');
        $said = Comment::create(['module' => 'clients', 'record_id' => $c = Client::create(['name' => 'عميلُ الواحة'])->id, 'user_id' => $this->owner->id, 'body' => 'قولُ المالك', 'created_at' => now()]);
        $paper = SignRequest::create(['contract_id' => $at(Contract::class, ['title' => 'عقدُ الواحة', 'type' => 'خدمات', 'status' => 'ساري'])->id, 'title' => 'عقدُ الواحة', 'body' => 'نصّ', 'token' => Str::random(48), 'pass' => 'x', 'verify_code' => 'LYN-OASIS-001', 'status' => 'بانتظار الموافقة', 'created_by' => $this->owner->id]);
        ContractApprovalStep::create(['request_id' => $paper->id, 'stage' => 1, 'status' => 'بانتظار', 'approver_id' => $this->owner->id]);
        $staff = Employee::create(['name' => 'موظّفُ الواحة', 'status' => 'نشط', 'company_id' => $co]);
        $leave = LeaveRequest::create(['emp_id' => $staff->id, 'type' => 'إجازة سنوية', 'status' => 'مقدّم', 'date_from' => '2026-06-01', 'date_to' => '2026-06-03']);
        // كيانٌ يقرؤه المشاهدُ بمنحةٍ باسمه: فيُسأل حارسُ الكتابة لا حارسُ الوصول
        $entity = LegalEntity::query()->create(['kind' => 'registered', 'status' => 'active', 'name_ar' => 'كيانُ الواحة', 'country' => 'KW']);
        LegalEntityGrant::query()->create(['legal_entity_id' => $entity->id, 'user_id' => $this->viewer->id, 'purpose' => 'قراءةٌ وحدَها', 'areas' => [], 'starts_on' => today()->toDateString(), 'granted_by' => $this->owner->id]);
        // طلبٌ ينقص مستندُه في الدفاتر ديناراً، يراه كلُّ من يرى المستنداتِ الماليّة
        $books = OdooConnection::create(['name' => 'دفاترُ الواحة', 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
        OdooCompany::create(['connection_id' => $books->id, 'odoo_id' => 1, 'name' => 'الواحة', 'currency_code' => 'KWD', 'company_id' => $co]);
        $case = DB::table('reconciliation_cases')->insertGetId(['company_id' => $co, 'kind' => ReconciliationCase::ORDER_BOOKS, 'about' => 'orders', 'connect_source_id' => (string) Str::uuid(), 'about_key' => 'so-1', 'currency' => 'KWD', 'state' => 'open', 'reason' => 'discrepancy',
            'expected' => '10', 'observed' => '9', 'difference' => '1', 'parts' => '[]', 'evidence' => '[]', 'on_day' => '2026-05-01', 'mark' => md5('so-1'), 'opened_at' => now(), 'moved_at' => now()]);

        return [
            'law.store' => [route('law.store'), ['name_ar' => 'كيانٌ آخر', 'country' => 'KW', 'kind' => 'registered']],
            'law.advisers.store' => [route('law.advisers.store'), ['of' => 'cases', 'id' => $held = $at(LegalCase::class, ['title' => 'دعوى المستشار', 'kind' => 'دعوى', 'status' => 'قيد النظر'])->id]],
            'law.advisers.act' => [route('law.advisers.act', \App\Models\AdviserEngagement::create(['company_id' => $co, 'name' => 'مستشار', 'email' => 'a@firm.test', 'discipline' => 'lawyer', 'subject_type' => 'cases', 'subject_id' => $held, 'title' => 'عمل', 'purpose' => 'للاختبار', 'starts_on' => today()->toDateString(), 'ends_on' => today()->toDateString(), 'state' => 'standing'])->id), ['do' => 'end', 'reason' => 'انتهى العمل']],
            'law.act' => [route('law.act', $entity->id), ['do' => 'save', 'name_ar' => 'غيرُ اسمه', 'country' => 'KW']],
            'law.case.cost' => [route('law.case.cost', $at(LegalCase::class, ['title' => 'دعوى', 'kind' => 'دعوى', 'status' => 'قيد النظر'])->id), ['do' => 'add', 'kind' => 'ترجمة', 'amount' => '5', 'currency' => 'د.ك', 'spent_on' => today()->toDateString()]],
            'law.minute' => [route('law.minute', $at(GovernanceAct::class, ['title' => 'محضر', 'kind' => 'أخرى'])->id), ['do' => 'ask']],
            'law.rules.act' => [route('law.rules.act'), ['do' => 'pack', 'country' => 'KW']],
            'law.rules.ask' => [route('law.rules.ask', $entity->id), []],
            'law.paper' => [route('law.paper', ['document', $at(Document::class, ['name' => 'مذكرةُ المكتب', 'doc_status' => 'فعال'])->id]), ['do' => 'mark', 'reason' => 'رأيُ المحامي في النزاع']],
            'law.fact.save' => [route('law.fact.save', ['entity', $entity->id]), ['do' => 'new', 'key' => 'branch', 'value' => ['label' => 'فرعُ حولي'], 'from' => '2026-01-01']],
            'terms.act' => [route('terms.act', $at(Contract::class, ['title' => 'عقدُ بنوده', 'type' => 'خدمات', 'status' => 'ساري'])->id), ['do' => 'drop']],
            'companybooks.hold' => [route('companybooks.hold'), ['company' => $co, 'amount' => '5', 'reason' => array_key_first(\App\Support\Metrics\Books\HeldCash::REASONS), 'note' => 'لا يحقّ له', 'from' => '2026-01-01']],
            'compliance.proof' => [route('compliance.proof', ['compliance', $at(ComplianceItem::class, ['title' => 'رخصة', 'kind' => 'ضريبة', 'status' => 'مطلوب إجراء'])->id]), ['do' => 'link', 'link' => route('m.show', ['clients', $c])]],
            'compliance.written' => [route('compliance.written', $at(Policy::class, ['title' => 'خطّةُ المتجر', 'cat' => Written::PLAN, 'status' => 'مسودة'])->id), ['do' => 'write', 'body' => 'نصّ', 'covers' => 'المتجر']],
            'strategy.act' => [route('strategy.act', $plan->id), ['do' => 'cancel', 'why' => 'لا يحقّ له']],
            'opportunities.act' => [route('opportunities.act', $at(Idea::class, ['title' => 'فكرة', 'status' => 'جديدة'])->id), ['do' => 'paper', 'company_id' => $co]],
            'opportunities.weights' => [route('opportunities.weights'), ['weights' => ChanceScore::WEIGHTS, 'why' => 'سبب']],
            'decisions.case' => [route('decisions.case', $at(Decision::class, ['title' => 'قرار', 'status' => 'مقترح'])->id), ['do' => 'reopen', 'why' => 'سبب']],
            'ai.workforce.voices.ask' => [route('ai.workforce.voices.ask', ['decisions', $at(Decision::class, ['title' => 'قرارٌ يُسأل عنه', 'status' => 'مقترح'])->id]), ['cap' => '1']],
            'comments.edit' => [route('comments.edit', $said->id), ['body' => 'غيرُ ما قاله']],
            'comments.destroy' => [route('comments.destroy', $said->id), []],
            'comments.pin' => [route('comments.pin', $said->id), []],
            'comments.resolve' => [route('comments.resolve', $said->id), []],
            'acks.remind' => [route('acks.remind', ['decisions', $at(Decision::class, ['title' => 'قرارٌ يُقرّ', 'status' => 'مقترح'])->id]), []],
            'approvals.withdraw' => [route('approvals.withdraw', \App\Models\Approval::create(['title' => 'طلبُ المالك', 'type' => 'مصروف', 'status' => 'معلّق', 'requested_by' => $this->owner->id])->id), []],
            'users.grants.store' => [route('users.grants.store', $this->owner->id), []],
            'users.grants.lift' => [route('users.grants.lift', $this->owner->id), []],
            'users.grants.allow' => [route('users.grants.allow', $this->owner->id), []],
            'users.wide.confirm' => [route('users.wide.confirm', $this->owner->id), []],
            'users.recovery.open' => [route('users.recovery.open', $this->owner->id), []],
            'users.recovery.approve' => [route('users.recovery.approve', [$this->owner->id, $back = \App\Models\AccountRecovery::create(['user_id' => $this->owner->id, 'state' => 'stopped', 'email' => 'x@example.test', 'reason' => 'سبب', 'checked' => 'سبب'])->id]), []],
            'users.recovery.end' => [route('users.recovery.end', [$this->owner->id, $back]), []],
            'users.unlock' => [route('users.unlock', $this->owner->id), []],
            'users.destroy' => [route('users.destroy', $this->owner->id), []],
            'leaves.decide' => [route('leaves.decide', $leave->id), ['decision' => 'approve']],
            'esign.approve' => [route('esign.approve', $paper->id), []],
            'esign.reject' => [route('esign.reject', $paper->id), ['note' => 'لا يحقّ له']],
            'sourcereview.accept' => [route('sourcereview.accept', $case), ['why' => 'لا يحقّ له', 'seen' => str_repeat('0', 32)]],
            'sourcereview.reopen' => [route('sourcereview.reopen', $case), ['why' => 'لا يحقّ له', 'seen' => str_repeat('0', 32)]],
            'sourcereview.join.save' => [route('sourcereview.join.save'), ['company' => $co, 'order' => 'x|1', 'partner' => 'x|1', 'why' => 'لا يحقّ له', 'seen' => str_repeat('0', 32)]],
            'reports.review.act' => [route('reports.review.act', $at(WorkUpdate::class, ['done' => 'أُنجز', 'hours' => 2])->id), ['action' => 'approve']],
        ];
    }

    public function test_no_writing_route_accepts_a_view_only_account(): void
    {
        $this->seedCore();
        $real = $this->real();

        $allowed = [];     // قُبل — عيبٌ محتمل
        $unproven = [];    // لم يُثبت (404 لعدم وجود سجل) — يُعرض للشفافية
        $seen = [];        // أبوابٌ سُئلت بسجلٍّ قائم

        foreach (Route::getRoutes() as $r) {
            $methods = array_intersect($r->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']);
            if (! $methods) continue;

            $name = (string) $r->getName();
            if ($name === '' || in_array($name, self::SELF_SCOPED, true)) continue;
            foreach (self::OUT_OF_SESSION as $p) if (str_starts_with($name, $p)) continue 2;

            // مسارٌ خارج حزام الجلسة (بلا auth) ليس محلَّ هذا الحارس
            $mw = array_map('strval', $r->gatherMiddleware());
            if (! in_array('auth', $mw, true)) continue;

            $uri = '/' . preg_replace_callback('/\{([^}?]+)\??\}/', function ($m) {
                return match (trim($m[1], '?')) {
                    'module' => 'clients',
                    'version' => '1',
                    default => (string) Str::uuid(),
                };
            }, $r->uri());

            $verb = strtolower(reset($methods));
            [$uri, $in] = $real[$name] ?? [$uri, []];
            // ما سُئل بسجلٍّ قائمٍ يُسأل عن الصلاحية، لا عن حدِّ العدد الذي استنفده ما قبله
            if (isset($real[$name])) $this->withoutMiddleware(ThrottleRequests::class);
            $res = $this->actingAs($this->viewer)->{$verb}($uri, $in);
            $this->withMiddleware(ThrottleRequests::class);
            $code = $res->getStatusCode();
            if (isset($real[$name])) $seen[$name] = $code;

            if (in_array($code, [403, 419, 429], true)) continue;                 // رُفض صراحةً
            if ($code === 404) { $unproven[] = $name . ' (' . $uri . ')'; continue; }
            if ($code === 422 || $code === 400) continue;                          // مدخلاتٌ ناقصة — لم يكتب
            if ($code === 302) {
                // إعادةُ توجيهٍ برسالة خطأ = رفضٌ مقبول؛ وبرسالة نجاح = كتابةٌ وقعت
                $ok = session('ok');
                if ($ok) { $allowed[] = $name . '  → 302 «' . Str::limit((string) $ok, 60) . '»'; }
                session()->forget(['ok', 'err', 'warn']);
                continue;
            }
            if ($code >= 500) { $allowed[] = $name . '  → ' . $code . ' (عطلٌ لا رفض)'; continue; }

            $allowed[] = $name . '  → ' . $code;
        }

        $this->assertSame([], $allowed,
            'مساراتٌ كاتبةٌ قبلت من حسابٍ «عرضٌ فقط»: ' . implode(' · ', $allowed));

        // ما سُئل بسجلٍّ قائمٍ وطلبٍ صالحٍ يُردّ بالصلاحية نفسِها، لا بغياب السجلّ ولا بنقص المدخلات
        $this->assertEquals(array_fill_keys(array_keys($real), 403), $seen);

        // الشفافيةُ شرط: ما لم يُثبَت لا يُدّعى أنه محروس
        $this->assertLessThan(60, count($unproven),
            'أكثرُ ممّا ينبغي من المسارات لم يُثبَت حراسُه (رُدّ 404 لغياب السجل): '
            . implode(' · ', array_slice($unproven, 0, 20)));
    }
}
