<?php

namespace Tests\Feature\Review3;

use App\Models\Approval;
use App\Models\Client;
use App\Models\FinDocument;
use App\Models\KeyResult;
use App\Models\KpiDef;
use App\Models\Objective;
use App\Models\Role;
use App\Models\User;
use App\Support\Platform\ApprovalService;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** المراجعة المستقلّة لـv2.635.3 — حارسُ مصدرِ النتيجة على كلِّ بابِ حفظ، لا نموذجِ الويب وحده */
class MoneyKrDoorsTest extends TestCase
{
    use InteractsWithMobileAuth;

    private function person(array $matrix, array $flags = [], array $extra = []): User
    {
        $role = Role::create(['name' => 'كاتب', 'scope' => 'all', 'flags' => $flags,
            'matrix' => $matrix + ['okrs' => ['v' => 1], 'krs' => ['v' => 1, 'a' => 1, 'e' => 1]]]);

        return User::create($extra + ['name' => 'كاتب', 'email' => 'md' . uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function objective(): Objective
    {
        return Objective::create(['title' => 'نموّ', 'status' => 'جارٍ', 'due' => now()->addMonths(2)->toDateString()]);
    }

    private function manual(Objective $o): KeyResult
    {
        return KeyResult::create(['title' => 'يدويّة', 'objective_id' => $o->id, 'source' => 'manual', 'start_value' => 0, 'target_value' => 10]);
    }

    private const SUM = ['source' => 'sum', 'srcModule' => 'fin', 'srcCol' => 'total'];

    private function body(Objective $o): array
    {
        return self::SUM + ['title' => 'نتيجة', 'objectiveId' => $o->id, 'startValue' => 0, 'targetValue' => 10];
    }

    public function test_واجهةُ_التكامل_والجوال_يردّان_المصدرَ_المحجوب(): void
    {
        $this->seedCore();
        $o = $this->objective();
        $kr = $this->manual($o);
        $u = $this->person([]);

        $h = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        $this->withHeaders($h)->postJson('/api/v1/krs', $this->body($o))->assertStatus(422);
        $this->withHeaders($h)->patchJson('/api/v1/krs/' . $kr->id, self::SUM)->assertStatus(422);
        $this->withHeaders($h)->putJson('/api/v1/krs/' . $kr->id, $this->body($o))->assertStatus(422);

        $m = $this->bearer($this->mobileLogin($u)['access_token']);
        $this->withHeaders($m)->postJson('/api/mobile/v1/krs', $this->body($o))->assertStatus(422);
        $this->withHeaders($m)->patchJson('/api/mobile/v1/krs/' . $kr->id, self::SUM)->assertStatus(422);

        $this->assertSame(1, KeyResult::count());
        $this->assertSame('manual', $kr->fresh()->source);
    }

    public function test_الاستيرادُ_يتخطّى_الصفَّ_ويقول_لماذا(): void
    {
        $this->seedCore();
        $o = $this->objective();
        $u = $this->person([]);
        $this->actingAs($u)->post('/m/krs/import', ['file' => UploadedFile::fake()->createWithContent('d.csv',
            "النتيجة,الهدف,المصدر,الوحدة,العمود\nسرّية,نموّ,sum,fin,total\nعاديّة,نموّ,manual,,\n")])->assertOk();
        $this->actingAs($u)->post('/m/krs/import/run', ['map' => [0 => 'title', 1 => 'objectiveId', 2 => 'source', 3 => 'srcModule', 4 => 'srcCol']])
            ->assertOk()->assertSee('مصدر القياس يقرأ');
        $this->assertSame(['عاديّة'], KeyResult::pluck('title')->all());
    }

    public function test_استرجاعُ_نسخةٍ_لا_يعيد_مصدراً_محجوباً(): void
    {
        $this->seedCore();
        $o = $this->objective();
        $kr = KeyResult::create(['title' => 'كانت آلية', 'objective_id' => $o->id, 'source' => 'sum', 'src_module' => 'fin', 'src_col' => 'total',
            'start_value' => 0, 'target_value' => 10]);
        $kr->update(['source' => 'manual', 'src_module' => null, 'src_col' => null]);
        $u = $this->person([]);
        $this->actingAs($u)->post('/m/krs/' . $kr->id . '/versions/1')->assertSessionHasErrors('srcModule');
        $this->assertSame('manual', $kr->fresh()->source);
    }

    public function test_الطلبُ_المؤجّل_يُحسم_بصلاحية_المعتمِد_ولا_يسقط(): void
    {
        $this->seedCore();
        $this->hubSetting('approval.rules', 'krs:e');
        $o = $this->objective();
        $kr = $this->manual($o);
        $req = $this->person(['fin' => ['v' => 1]]);                              // يرى المصدر
        $blind = $this->person([], ['approve' => 1]);                             // معتمِدٌ لا يراه، ولم يُنشئ حسابَه صاحبُ الطلب
        $this->actingAs($req)->put('/m/krs/' . $kr->id, $this->body($o))->assertSessionHasNoErrors();
        $ap = Approval::where('mod', 'krs')->firstOrFail();
        $this->assertSame('manual', $kr->fresh()->source);

        $res = $this->actingAs($blind)->post('/approvals/' . $ap->id . '/approve');
        $this->assertContains($res->getStatusCode(), [302, 422], 'لا ٥٠٠');
        $this->assertSame('manual', $kr->fresh()->source);
        $this->assertSame('معلّق', $ap->fresh()->status, 'لم يُحسم ما لم يُنفَّذ');

        $this->actingAs($this->owner);
        ApprovalService::decide($ap->fresh(), 'approve', $this->owner);
        $this->assertSame('معتمد', $ap->fresh()->status);
        $this->assertSame('sum', $kr->fresh()->source);
    }

    /** مؤشّرٌ يُعدَّل بعد أن رُبطت به نتيجة: كاتبُ المعادلة محصورٌ بعميلٍ فيقرأ في النتيجة مجموعَ المنشأة */
    public function test_تعديلُ_المؤشّر_بعد_الربط_لا_يفتح_ما_ليس_في_نطاق_معدِّله(): void
    {
        $this->seedCore();
        [$x, $y] = [Client::create(['name' => 'س']), Client::create(['name' => 'ص'])];
        foreach ([[$x, 1000], [$y, 755789]] as [$c, $total]) {
            FinDocument::create(['doc_no' => 'MD-' . $total, 'kind' => 'فاتورة مبيعات', 'date' => now()->toDateString(), 'total' => $total,
                'paid' => 0, 'state' => 'مرسلة', 'currency' => 'د.ك', 'client_id' => $c->id]);
        }
        $count = ['a' => ['agg' => 'count', 'module' => 'fin', 'col' => null, 'st' => ''], 'combine' => 'none'];
        $kpi = KpiDef::create(['name' => 'عدد الفواتير', 'good' => 'up', 'sort' => 1, 'formula' => $count]);
        $kr = KeyResult::create(['title' => 'فواتير', 'objective_id' => $this->objective()->id, 'source' => 'kpi', 'kpi_id' => $kpi->id,
            'start_value' => 0, 'target_value' => 10]);

        $u = $this->person(['fin' => ['v' => 1]], ['opsAnalytics' => 1], ['clients' => [$x->id]]);
        $this->actingAs($u)->put('/kpis/' . $kpi->id, ['name' => 'مجموع', 'good' => 'up', 'combine' => 'none',
            'a_agg' => 'sum', 'a_module' => 'fin', 'a_col' => 'total']);      // يُردّ أو يُحفظ ولا يُقرأ — كلاهما صواب
        auth()->logout();
        $this->artisan('hub:automation')->run();
        $this->assertFalse(str_contains((string) $this->actingAs($u)->get('/m/krs/' . $kr->id)->getContent(), '756,789'),
            'عدّل المؤشّرَ من يرى ١٬٠٠٠ فقرأ في النتيجة المربوطة به ' . $kr->fresh()->current_value);
    }

    /** سلاسلُ النظام (`security/org/score` و`quality/org/score`) ليست وحداتٍ في السجلّ: كان المالكُ يربط بها نتيجةً، والآن «ليس في صلاحيتك» */
    public function test_المالكُ_يقيس_درجةَ_الأمن_كما_كان(): void
    {
        $this->seedCore();
        $o = $this->objective();
        hub_metric_put('security', 'org', 'score', 72, now()->startOfDay(), 'auto');
        $r = $this->actingAs($this->owner)->post('/m/krs', ['source' => 'metric', 'srcModule' => 'security', 'srcRecord' => 'org', 'srcMetric' => 'score',
            'title' => 'درجة الأمن', 'objectiveId' => $o->id, 'startValue' => 0, 'targetValue' => 90]);
        $kr = KeyResult::where('title', 'درجة الأمن')->first();
        $this->assertNotNull($kr, 'رُدَّ المالك: ' . implode(' | ', session('errors')?->all() ?? []));
        auth()->logout();
        $this->artisan('hub:automation')->run();
        $this->assertSame(72.0, (float) $kr->fresh()->current_value);
    }
}
