<?php

namespace Tests\Feature\Duties;

use App\Models\EvidenceLink;
use App\Models\Flow;
use App\Models\Issue;
use App\Models\Policy;
use App\Models\User;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\RiskBook;
use App\Support\Insights\Duties\Written;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\FlowRunner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** لا يُغلق خطرٌ بلا دليل ولا يتغيّر نصٌّ معتمدٌ من أيّ بابٍ يكتب السجلّ */
class DutyDoorsTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth;

    private const M = ['issues' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1], 'policies' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1], 'compliance' => ['v' => 1, 'e' => 1], 'obligations' => ['v' => 1, 'e' => 1], 'tasks' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    /** إجراءٌ معتمدٌ نصُّه «المعتمد» */
    private function procedure(User $w): Policy
    {
        $p = $this->plan(['title' => 'إجراءُ الصرف'], Written::PROCEDURE);
        $this->approved($p, $w, [], 'المعتمد');

        return $p;
    }

    private function same(Issue $r, Policy $p, string $door): void
    {
        $this->assertSame('مفتوحة', $r->fresh()->status, $door);
        $this->assertSame(['المعتمد', '1.0', 'سارية'], [$p->fresh()->body, $p->fresh()->ver, $p->fresh()->status], $door);
    }

    public function test_كلُّ_حفظٍ_للنموذج_بأحداثٍ_وبلا_أحداث(): void
    {
        $r = $this->risk();
        $p = $this->procedure($this->person(self::M));
        foreach ([
            'save' => fn ($m, array $a) => $m->fill($a)->save(),
            'saveQuietly' => fn ($m, array $a) => $m->forceFill($a)->saveQuietly(),
            'update' => fn ($m, array $a) => $m->update($a),
            'updateQuietly' => fn ($m, array $a) => $m->updateQuietly($a),
            'saveOrFail' => fn ($m, array $a) => $m->forceFill($a)->saveOrFail(),
            'withoutEvents' => fn ($m, array $a) => $m::withoutEvents(fn () => $m->update($a)),
        ] as $door => $write) {
            foreach ([[$r, ['status' => 'مغلقة']], [$p, ['body' => 'غيره']], [$p, ['ver' => '9.0']]] as [$m, $a]) {
                try {
                    $write($m->fresh(), $a);
                    $this->fail("{$door} مرّ");
                } catch (ValidationException) {
                }
            }
            $this->same($r, $p, $door);
        }
        $this->expectException(ValidationException::class);
        Issue::create(['title' => 'وُلد مغلقاً', 'kind' => 'خطر', 'status' => 'مغلقة', 'company_id' => $this->co->id]);
    }

    public function test_مسارُ_العمل_يُردّ_ويُكمل_إجراءاته_بلا_حفظ_المردود(): void
    {
        $r = $this->risk();
        Flow::create(['name' => 'مسار', 'module' => 'issues', 'event' => 'update', 'enabled' => true, 'actions' => [
            ['type' => 'set', 'field' => 'status', 'value' => 'مغلقة'], ['type' => 'set', 'field' => 'controls', 'value' => 'ضابطٌ كتبه المسار']]]);
        FlowRunner::run('update', 'issues', $r);
        $this->assertSame(['مفتوحة', 'ضابطٌ كتبه المسار'], [$r->fresh()->status, $r->fresh()->controls]);
    }

    public function test_الدفعةُ_والحالةُ_والاستعادةُ_من_الويب(): void
    {
        $w = $this->person(self::M);
        $r = $this->risk();
        $p = $this->procedure($w);
        $this->actingAs($w);
        $said = $this->post(route('m.bulk', 'issues'), ['do' => 'status', 'ids' => [$r->id], 'status' => 'مغلقة'])->getSession()->get('err');
        $this->assertStringContainsString('لا يُغلق خطرٌ بلا دليل', (string) $said);
        $this->post(route('m.bulk', 'policies'), ['do' => 'status', 'ids' => [$p->id], 'status' => 'مؤرشفة']);
        $this->post(route('m.bulk', 'policies'), ['do' => 'delete', 'ids' => [$p->id]]);
        $this->postJson(route('m.status', ['issues', $r->id]), ['status' => 'محلولة']);
        $this->same($r, $p, 'الدفعة');
        $this->assertFalse($p->fresh()->trashed());

        // خطرٌ أُغلق قبل التفعيل ثم أُعيد فتحُه: استعادةُ نسخته المغلقة تُردّ
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'س');
        $r->fresh()->update(['status' => 'مغلقة']);
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, true, 'س');
        $r->fresh()->update(['status' => 'مفتوحة']);
        foreach (range(1, 4) as $n) $this->post(route('m.version.restore', ['issues', $r->id, $n]));
        $this->assertSame('مفتوحة', $r->fresh()->status);
    }

    public function test_استيرادُ_ملفٍّ_يتخطّى_الصفَّ_بسببه(): void
    {
        \App\Models\Project::create(['name' => 'متجر', 'company_id' => $this->co->id, 'status' => 'نشط']);
        Storage::forgetDisk('local');   // المستوردُ يقرأ ملفَّه من القرص بمساره
        $csv = "\xEF\xBB\xBFالعنوان,النوع,الحالة,المشروع\nخطرٌ مغلق,خطر,مغلقة,متجر\nخطرٌ مفتوح,خطر,مفتوحة,متجر\n";
        $this->actingAs($this->owner)->post('/m/issues/import', ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)])->assertOk();
        $keys = ['title', 'kind', 'status', 'projectId'];
        $this->post('/m/issues/import/run', ['map' => $keys])->assertOk()->assertSee('لا يُغلق خطرٌ بلا دليل');
        $this->assertSame(['خطرٌ مفتوح'], Issue::query()->pluck('title')->all());

        $csv = "\xEF\xBB\xBFالعنوان,التصنيف,الحالة,النسخة,النص,الشركة\nإجراءٌ جاهز," . Written::PROCEDURE . ",سارية,1.0,الخطوات,{$this->co->name_ar}\n";
        $this->post('/m/policies/import', ['file' => UploadedFile::fake()->createWithContent('p.csv', $csv)])->assertOk();
        $this->post('/m/policies/import/run', ['map' => ['title', 'cat', 'status', 'ver', 'body', 'companyId']])->assertOk()->assertSee('يسري باعتماد نسخة');
        $this->assertSame(0, Policy::count());
    }

    public function test_مفاتيحُ_التكامل_والجوال(): void
    {
        $w = $this->person(self::M);
        $r = $this->risk();
        $p = $this->procedure($w);
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($w, '*')];
        $this->withHeaders($h)->patchJson("/api/v1/issues/{$r->id}", ['status' => 'مغلقة'])->assertStatus(422);
        $this->withHeaders($h)->patchJson("/api/v1/policies/{$p->id}", ['body' => 'غيره'])->assertStatus(422);
        $this->withHeaders($h)->deleteJson("/api/v1/policies/{$p->id}")->assertStatus(422);
        $this->withHeaders($h)->postJson('/api/v1/issues', ['title' => 'وُلد مغلقاً', 'kind' => 'خطر', 'status' => 'مغلقة', 'companyId' => $this->co->id])->assertStatus(422);
        $this->same($r, $p, '/api/v1');
        $this->assertSame(1, Issue::count());

        $m = $this->withHeaders($this->bearer($this->mobileLogin($w)['access_token']));
        $v = (string) $p->fresh()->version;
        $m->patchJson("/api/mobile/v1/policies/{$p->id}", ['body' => 'غيره', 'version' => $p->fresh()->version], ['Idempotency-Key' => 'a1', 'If-Match' => $v])->assertStatus(422);
        $m->deleteJson("/api/mobile/v1/policies/{$p->id}", [], ['Idempotency-Key' => 'a2', 'If-Match' => $v]);
        $this->same($r, $p, 'الجوال');
        $this->assertFalse($p->fresh()->trashed());
    }

    public function test_استعادةُ_النسخة_الاحتياطية_تُسمّي_ما_خالف(): void
    {
        $w = $this->person(self::M);
        $r = $this->risk(['title' => 'عاد مغلقاً']);
        $p = $this->procedure($w);
        $file = storage_path('framework/testing/import-' . getmypid() . '.json');
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, json_encode(['issues' => [['id' => $r->id, 'title' => 'عاد مغلقاً', 'kind' => 'خطر', 'status' => 'مغلقة', 'companyId' => $this->co->id]],
            'policies' => [['id' => $p->id, 'title' => 'إجراءُ الصرف', 'cat' => Written::PROCEDURE, 'status' => 'سارية', 'ver' => '1.0', 'body' => 'نصٌّ من نسخةٍ قديمة', 'companyId' => $this->co->id]]], JSON_UNESCAPED_UNICODE));
        try {
            $this->artisan('hub:import', ['file' => $file])->expectsOutputToContain('نصُّه غيرُ نسخته المعتمدة: إجراءُ الصرف')->expectsOutputToContain('مخاطرُ مغلقةٌ بلا دليلٍ قائم: 1')->assertSuccessful();
        } finally {
            @unlink($file);
        }
        $this->actingAs($this->owner)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'risks']))->assertOk()->assertSee('مغلقٌ بلا دليلٍ قائم')->assertSee('عاد مغلقاً');
    }

    public function test_حذفُ_العقد_يُخرج_التزاماته_من_الحساب_واستعادتُه_تعيدها(): void
    {
        $c = \App\Models\Contract::create(['title' => 'عقد', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري']);
        $o = \App\Models\ContractObligation::create(['title' => 'دفعة', 'contract_id' => $c->id, 'company_id' => $this->co->id, 'due' => '2027-03-01', 'status' => 'قائم']);
        $state = fn () => DutyBook::forCompany($this->co->id)[0]['state'];
        $this->assertSame('late', $state());
        $c->delete();
        $this->assertSame('closed', $state());
        $c->restore();
        $this->assertSame('late', $state());
        $this->assertSame('قائم', $o->fresh()->status);
    }

    // ── وهو مغلق ──

    public function test_المغلقُ_الذي_يصير_خطراً_محكوماً_يُسأل_عن_دليله(): void
    {
        $far = $this->risk(['company_id' => $this->other->id, 'status' => 'مغلقة']);
        $was = Issue::create(['title' => 'مشكلةٌ مغلقة', 'kind' => 'مشكلة', 'status' => 'مغلقة', 'company_id' => $this->co->id]);
        foreach ([[$far, ['company_id' => $this->co->id]], [$was, ['kind' => 'خطر']]] as [$i, $a]) {
            try {
                $i->fresh()->update($a);
                $this->fail('صار خطراً مغلقاً بلا دليل');
            } catch (ValidationException) {
            }
        }
        // وبدليله يصير
        $far->fresh()->update(['status' => 'مفتوحة', 'company_id' => $this->co->id]);
        $this->actingAs($this->owner)->post(route('compliance.proof', ['issues', $far->id]), ['do' => 'file', 'file' => $this->paper()])->assertSessionHasNoErrors();
        $far->fresh()->update(['status' => 'مغلقة']);
        $far->fresh()->update(['title' => 'اسمٌ أوضح']);
        $this->assertSame(['مغلقة', 'اسمٌ أوضح'], [$far->fresh()->status, $far->fresh()->title]);
    }

    public function test_دليلُ_الإغلاق_الأوّل_لا_يُغلقه_بعد_إعادة_فتحه_ولا_يُسحب_وهو_مغلق(): void
    {
        $r = $this->risk();
        $this->actingAs($this->owner);
        $to = route('compliance.proof', ['issues', $r->id]);
        $this->post($to, ['do' => 'file', 'file' => $this->paper()])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $r->fresh()->update(['status' => 'مغلقة']);
        $this->post($to, ['do' => 'withdraw', 'evidence' => EvidenceLink::sole()->id])->assertSessionHasErrors('evidence');
        $this->assertNull(EvidenceLink::sole()->withdrawn_at);
        $r->fresh()->update(['status' => 'مفتوحة']);
        try {
            $r->fresh()->update(['status' => 'مغلقة']);
            $this->fail('أُغلق بدليل إغلاقه الأوّل');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('أُعيد فتحُ', $e->getMessage());
        }
        $this->travel(1)->minutes();
        $this->post($to, ['do' => 'file', 'file' => $this->paper()])->assertSessionHasNoErrors();
        $r->fresh()->update(['status' => 'مغلقة']);
        $this->assertSame('مغلقة', $r->fresh()->status);
        $this->assertSame([], RiskBook::closedBare($this->owner, $this->co->id));
        DB::table('attachments')->update(['deleted_at' => now()]);
        $this->assertCount(1, RiskBook::closedBare($this->owner, $this->co->id));
        $this->assertSame([], RiskBook::closedBare($this->person(['compliance' => ['v' => 1]]), $this->co->id));
    }

    // ── النصّ ──

    public function test_سارية_قبل_التفعيل_تُعرض_لم_تُعتمد_وتُطلب_إقراراتُها_من_جديد(): void
    {
        $w = $this->person(self::M);
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'س');
        $p = $this->plan(['title' => 'إجراءُ الصرف', 'status' => 'سارية', 'body' => 'القديم', 'ver' => '3.0'], Written::PROCEDURE);
        $this->actingAs($this->owner)->get(route('m.index', 'policies'))->assertOk()->assertDontSee(Written::CLAIMED);
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, true, 'س');
        foreach ([route('m.index', 'policies'), route('m.index', ['policies', 'shape' => 'table']), route('m.show', ['policies', $p->id]), route('compliance.board', ['company' => $this->co->id, 'tab' => 'procedures'])] as $at) $this->get($at)->assertOk()->assertSee(Written::CLAIMED);
        $this->approved($p, $w, [], 'الجديد');
        $this->assertSame(['4.0', 'الجديد'], [$p->ver, $p->body]);
        $this->get(route('m.index', 'policies'))->assertOk()->assertDontSee(Written::CLAIMED);
    }
}
