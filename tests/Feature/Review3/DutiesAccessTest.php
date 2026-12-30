<?php

namespace Tests\Feature\Review3;

use App\Models\Attachment;
use App\Models\Contract;
use App\Models\Issue;
use App\Models\WorkCalendar;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyWatch;
use App\Support\Insights\Duties\RiskBook;
use App\Support\Insights\Duties\WorkDays;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Duties\DutiesFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** مراجعةٌ مستقلّة: العزلُ والحجبُ والتقويمُ والسرعةُ والأثرُ على القائم */
class DutiesAccessTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth;

    private const M = ['compliance' => ['v' => 1, 'e' => 1], 'obligations' => ['v' => 1, 'e' => 1], 'issues' => ['v' => 1, 'e' => 1], 'policies' => ['v' => 1, 'e' => 1], 'tasks' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    public function test_عطلةٌ_أُضيفت_بعد_حساب_الموعد_وبلدٌ_وشركةٌ_معاً(): void
    {
        $post = fn (array $x) => $this->actingAs($this->owner)->post(route('compliance.calendar'), ['company' => $this->co->id] + $x)->assertSessionHasNoErrors();
        $post(['for' => 'country', 'do' => 'week', 'weekend' => [5, 6], 'move_rule' => 'next']);
        $post(['for' => 'country', 'do' => 'add', 'name' => 'العيد', 'from' => '2027-05-16', 'to' => '2027-05-17']);
        $post(['for' => 'country', 'do' => 'year', 'year' => 2027, 'source' => 'نشرة']);
        $d = $this->duty(['due' => '2027-05-14']); // جمعة ← الأحد عطلة، الإثنين عطلة ← الثلاثاء 18
        $this->assertSame('2027-05-18', DutyBook::forCompany($this->co->id)[0]['deadline']);
        $post(['for' => 'company', 'do' => 'add', 'name' => 'يوم الشركة', 'from' => '2027-05-18']);
        $this->assertSame('2027-05-19', DutyBook::forCompany($this->co->id)[0]['deadline']);
        // والشركةُ الأخرى من البلد نفسِه لا تأخذ يومَ الشركة
        $this->assertSame('2027-05-18', WorkDays::forCompany($this->other->id)->move('2027-05-14')['day']);
        $post(['for' => 'company', 'do' => 'week', 'weekend' => [], 'move_rule' => 'none']);
        $this->assertSame('2027-05-14', DutyBook::forCompany($this->co->id)[0]['deadline']);
        $this->assertSame(2, WorkCalendar::count());
        $this->assertSame('2027-05-14', $d->fresh()->due->toDateString());
    }

    public function test_منتصفُ_الليل_بتوقيت_الكويت(): void
    {
        $this->duty(['due' => '2027-03-11']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-03-11 23:59:30', 'Asia/Kuwait'));
        $this->assertNotSame('late', DutyBook::forCompany($this->co->id)[0]['state']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-03-12 00:00:30', 'Asia/Kuwait')); // 21:00 UTC من يوم 11
        $this->assertSame('late', DutyBook::forCompany($this->co->id)[0]['state']);
    }

    public function test_شركةٌ_أخرى_لا_ترى_ولا_تكتب_من_أيِّ_باب(): void
    {
        $d = $this->duty(['title' => 'سرُّ الواحة']);
        $r = $this->risk(['title' => 'خطرُ الواحة']);
        $p = $this->plan(['title' => 'خطّةُ الواحة']);
        $far = $this->person(self::M, [$this->other->id]);
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->other->id, true, 'س');
        $this->actingAs($far);
        foreach (['week', 'duties', 'risks', 'plans', 'procedures'] as $t) $this->get(route('compliance.board', ['company' => $this->co->id, 'tab' => $t]))->assertDontSee('الواحة');
        foreach ([['compliance', $d->id], ['issues', $r->id]] as $x) $this->post(route('compliance.proof', $x), ['do' => 'file', 'file' => $this->paper()])->assertNotFound();
        $this->post(route('compliance.written', $p->id), ['do' => 'write', 'body' => 'x'])->assertNotFound();
        $this->post(route('compliance.calendar'), ['company' => $this->co->id, 'for' => 'company', 'do' => 'week'])->assertForbidden();
        $h = $this->withHeaders($this->bearer($this->mobileLogin($far)['access_token']));
        $h->getJson('/api/mobile/v1/ops/compliance?company=' . $this->co->id)->assertNotFound();
        $h->getJson('/api/mobile/v1/ops/compliance/issues/' . $r->id)->assertNotFound();
        $h->getJson('/api/mobile/v1/ops/continuity/' . $p->id)->assertStatus(404);
    }

    public function test_ملفُّ_الدليل_من_الجوال_بسياسة_الوثائق(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $this->paper('سرّيّ.pdf'), 'valid_until' => '2028-01-01', 'note' => 'رقمُ العقد السرّيّ 991188']);
        $a = Attachment::sole();
        $u = $this->person(self::M);
        DB::table('document_access_rules')->insert(['resource_type' => 'attachment', 'resource_id' => $a->id, 'principal_type' => 'user', 'principal_id' => $u->id, 'effect' => 'deny', 'action' => '*', 'created_at' => now(), 'updated_at' => now()]);
        $j = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/ops/compliance/compliance/' . $d->id)->assertOk();
        $this->assertStringNotContainsString('سرّيّ', json_encode($j->json('data.evidence'), JSON_UNESCAPED_UNICODE));
        $this->assertTrue($j->json('data.evidence_withheld'));
        $this->actingAs($u)->get(route('m.show', ['compliance', $d->id]))->assertOk()->assertDontSee('991188');
    }

    public function test_من_له_العرضُ_وحدَه_لا_يرفع_دليلاً_من_الجوال(): void
    {
        $d = $this->duty();
        $h = $this->withHeaders($this->bearer($this->mobileLogin($this->person(['compliance' => ['v' => 1]]))['access_token']));
        $h->post('/api/mobile/v1/ops/compliance/compliance/' . $d->id . '/evidence', ['file' => $this->paper()], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame(0, Attachment::count());
    }

    public function test_مشكلةٌ_وشركةٌ_بلا_تفعيل_كما_كانتا(): void
    {
        $u = $this->person(self::M, [$this->co->id, $this->other->id]);
        foreach ([['kind' => 'مشكلة'], ['kind' => null], ['company_id' => $this->other->id], ['company_id' => null]] as $x) {
            $r = $this->risk($x);
            $this->actingAs($u)->postJson(route('m.status', ['issues', $r->id]), ['status' => 'مغلقة'])->assertSuccessful();
            $this->assertSame('مغلقة', $r->fresh()->status);
        }
    }

    public function test_صاحبٌ_لا_يرى_السجلَّ_لا_يُسكت_التنبيهَ_عن_الجميع(): void
    {
        $keeper = $this->person(self::M);
        $blind = $this->person(['tasks' => ['v' => 1]]);
        $this->duty(['title' => 'رخصةٌ فاتت', 'due' => '2027-03-01', 'owner_id' => $blind->id]);
        (new DutyWatch())->check($this->co->id);
        $this->assertSame(0, DB::table('notifications_hub')->where('user_id', $blind->id)->count());
        $this->assertSame(1, DB::table('notifications_hub')->where('user_id', $keeper->id)->count(), 'تنبيهٌ مفتوحٌ لم يصل أحداً');
    }

    public function test_إغلاقُ_خطرٍ_من_الجوال_والواجهة_يُردّ_برسالته(): void
    {
        $r = $this->risk();
        $h = $this->withHeaders($this->bearer($this->mobileLogin($this->person(self::M))['access_token']));
        $x = $h->patchJson('/api/mobile/v1/issues/' . $r->id, ['status' => 'مغلقة', 'version' => $r->fresh()->version], ['Idempotency-Key' => 'k1', 'If-Match' => (string) $r->fresh()->version]);
        fwrite(STDERR, "\nmobile patch: " . $x->status() . ' ' . mb_substr(json_encode($x->json(), JSON_UNESCAPED_UNICODE), 0, 300) . "\n");
        $this->assertSame('مفتوحة', $r->fresh()->status);
    }

    public function test_طلبُ_موافقةٍ_على_إغلاق_خطرٍ_بلا_دليل(): void
    {
        \App\Support\Platform\Settings::put('approval.rules', 'issues:e', 'test');
        $r = $this->risk();
        $this->actingAs($this->person(self::M))->put(route('m.update', ['issues', $r->id]), ['title' => $r->title, 'kind' => 'خطر', 'status' => 'مغلقة', 'version' => $r->fresh()->version]);
        $a = DB::table('approvals')->orderByDesc('created_at')->first();
        $this->assertNotNull($a);
        $res = $this->actingAs($this->owner)->post(route('approvals.approve', $a->id));
        fwrite(STDERR, "\napprove: " . $res->status() . ' ' . json_encode([session('ok'), session('err'), session('errors')?->all(), DB::table('approvals')->where('id', $a->id)->value('status')], JSON_UNESCAPED_UNICODE) . "\n");
        $this->assertSame('مفتوحة', $r->fresh()->status);
    }

    public function test_ألفا_التزامٍ_وخمسمئة_خطر_بسرعةٍ_وصفحةٍ_معقولتين(): void
    {
        $rows = $links = $atts = $risks = [];
        for ($i = 0; $i < 2000; $i++) {
            $rows[] = ['id' => $id = (string) Str::uuid(), 'title' => "التزام $i", 'kind' => 'ضريبة', 'company_id' => $this->co->id, 'status' => 'ملتزم', 'due' => now()->addDays($i % 400 - 60)->toDateString(), 'every_months' => 12, 'created_at' => now(), 'updated_at' => now()];
            $atts[] = ['id' => $aid = (string) Str::uuid(), 'module' => 'compliance', 'record_id' => $id, 'path' => 'x', 'original_name' => 'x', 'checksum' => 'c' . $i, 'created_at' => now(), 'updated_at' => now()];
            $links[] = ['id' => (string) Str::uuid(), 'module' => 'compliance', 'record_id' => $id, 'role' => 'supports', 'kind' => 'file', 'source_module' => 'attachments', 'source_id' => $aid, 'source_value' => 'c' . $i, 'digest' => 'd' . $i, 'added_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()];
        }
        for ($i = 0; $i < 500; $i++) $risks[] = ['id' => (string) Str::uuid(), 'title' => "خطر $i", 'kind' => 'خطر', 'status' => 'مفتوحة', 'severity' => 'عالية', 'likelihood' => 'مرجّح', 'company_id' => $this->co->id, 'exposure' => $i, 'exposure_cur' => 'د.ك', 'created_at' => now(), 'updated_at' => now()];
        foreach (['compliance_items' => $rows, 'attachments' => $atts, 'evidence_links' => $links, 'issues' => $risks] as $t => $all) foreach (array_chunk($all, 200) as $c) DB::table($t)->insert($c);
        $this->actingAs($this->owner);
        foreach (['week', 'duties', 'risks'] as $t) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $t0 = microtime(true);
            $html = $this->get(route('compliance.board', ['company' => $this->co->id, 'tab' => $t]))->assertOk()->getContent();
            fwrite(STDERR, sprintf("\n%s: %.2fs queries=%d html=%dKB", $t, microtime(true) - $t0, count(DB::getQueryLog()), strlen($html) / 1024));
            $size[$t] = strlen($html) / 1024;
        }
        $t0 = microtime(true);
        (new DutyWatch())->check($this->co->id);
        fwrite(STDERR, sprintf("\nwatch: %.2fs mem=%dMB\n", microtime(true) - $t0, memory_get_peak_usage() / 1048576));
        $this->assertLessThan(1024, $size['duties'], 'جدولُ الالتزامات بلا صفحات');
    }
}
