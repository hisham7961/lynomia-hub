<?php

namespace Tests\Feature\Review3;

use App\Models\Client;
use App\Models\Company;
use App\Models\FinDocument;
use App\Models\KeyResult;
use App\Models\Objective;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use Tests\TestCase;

/**
 * المراجعة المستقلّة لـv2.635.3 — **النتيجةُ الرئيسية ما زالت تقول لكاتبها ما ليس في نطاقه.**
 *
 * `KrSource::readable` يسأل عن الوحدة والحقل ولا يسأل عن **النطاق** (كما يسأل `seesOrg` في المؤشّر)، و`company_id`
 * ليس من `PICKED` وهو الذي يختار أيَّ سجلّاتٍ تُجمع، ومقياسُ الهامش يُقرأ بصلاحية المشروع وحدها.
 */
class MoneyKrScopeTest extends TestCase
{
    private function person(array $matrix, array $extra = [], string $scope = 'all', array $rules = []): User
    {
        $role = Role::create(['name' => 'كاتب', 'scope' => $scope, 'flags' => [], 'field_rules' => $rules,
            'matrix' => $matrix + ['okrs' => ['v' => 1], 'krs' => ['v' => 1, 'a' => 1, 'e' => 1]]]);

        return User::create($extra + ['name' => 'كاتب', 'email' => 'mr' . uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function invoice(float $total, array $extra = []): void
    {
        FinDocument::create($extra + ['doc_no' => 'MR-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'فاتورة مبيعات',
            'date' => now()->toDateString(), 'total' => $total, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'د.ك']);
    }

    private function objective(array $extra = []): Objective
    {
        return Objective::create($extra + ['title' => 'نموّ', 'status' => 'جارٍ', 'due' => now()->addMonths(2)->toDateString()]);
    }

    private const SUM = ['source' => 'sum', 'srcModule' => 'fin', 'srcCol' => 'total'];

    private function make(User $u, Objective $o, array $source): ?KeyResult
    {
        $this->actingAs($u)->post('/m/krs', $source + ['title' => 'نتيجتي', 'objectiveId' => $o->id, 'startValue' => 0, 'targetValue' => 900000]);
        $kr = KeyResult::where('title', 'نتيجتي')->first();
        auth()->logout();
        $this->artisan('hub:automation')->run();

        return $kr?->fresh();
    }

    private function assertPageHides(User $u, ?KeyResult $kr, array $texts): void
    {
        if (! $kr) { $this->assertTrue(true); return; }      // رُفض الحفظ — وهو المطلوب
        $html = (string) $this->actingAs($u)->get('/m/krs/' . $kr->id)->getContent();
        $said = array_values(array_filter($texts, fn ($t) => str_contains($html, $t)));
        $this->assertSame([], $said, 'صفحةُ النتيجة قالت لكاتبها ما ليس في نطاقه (المخزَّن ' . $kr->current_value . ')');
    }

    public function test_كاتبٌ_نطاقُه_مشاريعُه_لا_يقرأ_مجموعَ_المنشأة_بنتيجةٍ_يكتبها(): void
    {
        $this->seedCore();
        $u = $this->person(['fin' => ['v' => 1], 'projects' => ['v' => 1]], [], 'proj');
        $p = Project::create(['name' => 'مشروعي', 'manager_id' => $u->id, 'status' => 'قيد التنفيذ']);
        $this->invoice(1000, ['project_id' => $p->id]);
        $this->invoice(755789);                                // ليست لمشروعه
        $this->actingAs($u);
        $this->assertSame(1000.0, (float) hub_kpi_metric(['agg' => 'sum', 'module' => 'fin', 'col' => 'total', 'st' => ''], $u), 'ما يراه من الفواتير');

        $kr = $this->make($u, $this->objective(), self::SUM + ['projectId' => $p->id]);
        $this->assertPageHides($u, $kr, ['756,789', '756789']);
    }

    public function test_كاتبٌ_محصورٌ_بعميلٍ_لا_يقرأ_مجموعَ_المنشأة(): void
    {
        $this->seedCore();
        [$x, $y] = [Client::create(['name' => 'س']), Client::create(['name' => 'ص'])];
        $u = $this->person(['fin' => ['v' => 1]], ['clients' => [$x->id]]);
        $this->invoice(1000, ['client_id' => $x->id]);
        $this->invoice(755789, ['client_id' => $y->id]);
        $this->actingAs($u);
        $this->assertSame(1000.0, (float) hub_kpi_metric(['agg' => 'sum', 'module' => 'fin', 'col' => 'total', 'st' => ''], $u));

        $this->assertPageHides($u, $this->make($u, $this->objective(), self::SUM), ['756,789', '756789']);
    }

    public function test_تبديلُ_شركة_النتيجة_اختيارٌ_لمصدرها(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->invoice(111000, ['company_id' => $a->id]);
        $this->invoice(645789, ['company_id' => $b->id]);
        $o = $this->objective();
        $kr = KeyResult::create(['title' => 'إيراد ألف', 'objective_id' => $o->id, 'source' => 'sum', 'src_module' => 'fin', 'src_col' => 'total',
            'start_value' => 0, 'target_value' => 900000, 'company_id' => $a->id]);
        $this->artisan('hub:automation')->run();
        $this->assertSame(111000.0, (float) $kr->fresh()->current_value);

        $u = $this->person(['companies' => ['v' => 1]]);       // لا يرى الماليّة
        $body = ['title' => 'إيراد ألف', 'objectiveId' => $o->id] + self::SUM + ['startValue' => 0, 'targetValue' => 900000];
        $said = [];
        foreach (['باء' => [$b->id, '645,789'], 'بلا شركة' => ['', '756,789']] as $case => [$company, $secret]) {
            $this->actingAs($u)->put('/m/krs/' . $kr->id, $body + ['companyId' => $company]);
            auth()->logout();
            $this->artisan('hub:automation')->run();
            $html = (string) $this->actingAs($u)->get('/m/krs/' . $kr->id)->getContent();
            if (str_contains($html, $secret)) $said[] = $case . ' ⟵ ' . $secret;
        }
        $this->assertSame([], $said, 'من لا يرى الماليّةَ بدّل شركةَ النتيجة فقرأ مجموعَ غيرها');
    }

    public function test_هامشُ_المشروع_لا_يُقرأ_بلا_صلاحية_الماليّة(): void
    {
        $this->seedCore();
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        hub_metric_put('projects', (string) $p->id, 'pl_margin', 37.77, now()->startOfDay(), 'auto');
        $u = $this->person(['projects' => ['v' => 1]]);
        $this->assertFalse(hub_can($u, 'fin', 'v'));

        $kr = $this->make($u, $this->objective(), ['source' => 'metric', 'srcModule' => 'projects', 'srcRecord' => $p->id, 'srcMetric' => 'pl_margin']);
        $this->assertPageHides($u, $kr, ['37.77']);
    }

    /** المالكُ يضيف نتيجةً تحت هدفِ «ألف» ولا يملأ خانةَ الشركة: لا تُورَث من الهدف، فتقيس المنشأةَ كلَّها */
    public function test_نتيجةٌ_تحت_هدفِ_شركةٍ_لا_تقول_للمعزول_عليها_مجموعَ_الشركات(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->invoice(111000, ['company_id' => $a->id]);
        $this->invoice(645789, ['company_id' => $b->id]);
        $o = $this->objective(['company_id' => $a->id]);
        $kr = $this->make($this->owner, $o, self::SUM);
        $this->assertNotNull($kr);

        $u = $this->person([], ['companies' => [$a->id]]);       // معزولٌ على ألف، بلا الماليّة
        $said = [];
        foreach (['/m/okrs/' . $o->id, '/okrs'] as $url) {
            if (str_contains((string) $this->actingAs($u)->get($url)->assertOk()->getContent(), '756,789')) $said[] = $url;
        }
        $this->assertSame([], $said, 'صفحةُ الهدف قالت للمعزول مجموعَ الشركتين (شركةُ النتيجة: ' . json_encode($kr->company_id) . ')');
    }

    /** ما خُزِّن مخلوطاً قبل الترقية يبقى معروضاً «مقيساً» بعد أن صار المصدرُ «لا يُحسب» */
    public function test_الرقمُ_المخلوطُ_المخزَّنُ_لا_يبقى_قيمةً_حيّة(): void
    {
        $this->seedCore();
        $this->invoice(1000);
        $this->invoice(1000, ['currency' => 'دولار']);
        $o = $this->objective();
        $kr = KeyResult::create(['title' => 'إيراد', 'objective_id' => $o->id, 'source' => 'sum', 'src_module' => 'fin', 'src_col' => 'total',
            'start_value' => 0, 'target_value' => 4000, 'current_value' => 2000]);   // ما كتبه المجدولُ في v2.635.2
        $this->artisan('hub:automation')->run();

        $this->assertNull(hub_kr_read($kr->fresh()), 'المصدرُ صار «لا يُحسب»');
        $html = (string) $this->actingAs($this->owner)->get('/m/okrs/' . $o->id)->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/2,000\s*<span>50٪/u', $html, 'ألفُ دينارٍ وألفُ دولارٍ ما زالت «٢٬٠٠٠ · ٥٠٪»');
    }

    /**
     * نتيجةٌ كتبها من لا يرى الماليّةَ قبل النسخة: المجدولُ يواصل تحديثَها كلَّ ليلة، ولا شيءَ يقول للمالك إنّها موجودة.
     *
     * كان المراجِعُ يطلب أن يتوقّف تحديثُها. والقرارُ أن تُعرض على المالك ولا تتوقّف وحدَها: التوقّفُ بنقص حقِّ الكاتب
     * يُجمّد هدفَ المنشأة يومَ يغادر موظّفٌ أو يضيق دورُه، وقد يكون المالكُ هو من أراد إعلانَ الرقم.
     */
    public function test_ما_رُبط_قبل_النسخة_بمصدرٍ_لا_يراه_كاتبُه_يُعرض_على_المالك(): void
    {
        $this->seedCore();
        $u = $this->person([]);
        $this->invoice(756789);
        $o = $this->objective();
        $kr = KeyResult::withoutEvents(function () use ($o, $u) {
            $k = new KeyResult(['title' => 'قديمة', 'objective_id' => $o->id, 'source' => 'sum', 'src_module' => 'fin', 'src_col' => 'total', 'start_value' => 0, 'target_value' => 900000]);
            $k->id = (string) \Illuminate\Support\Str::uuid();
            $k->forceFill(['created_by' => $u->id])->save();

            return $k;
        });
        $check = fn () => collect(\App\Support\Security\SecurityPosture::checks())->firstWhere('key', 'kr_source');
        $this->actingAs($this->owner);
        $this->assertSame(['wn', 1], [$check()['tone'], $check()['n']]);
        $this->assertStringContainsString('«قديمة»', $check()['fix']);
        $this->get(route('security.index'))->assertOk()->assertSee('نتائج رئيسية تقيس ما لا يراه كاتبها');

        // من يرى مركزَ الأمن ولا يرى النتائج يقرأ العددَ لا الاسم
        $sec = $this->person(['krs' => []]);
        $this->actingAs($sec);
        $this->assertSame(1, $check()['n']);
        $this->assertStringNotContainsString('قديمة', $check()['fix']);

        // وكاتبُها وقد صار يراه لا يُعَدّ
        $kr->forceFill(['created_by' => $this->owner->id])->saveQuietly();
        $this->assertSame(['ok', 0], [$check()['tone'], $check()['n']]);
    }
}
