<?php

namespace Tests\Feature\Law;

use App\Models\Company;
use App\Models\LegalCase;
use App\Models\LegalCaseCost;
use App\Models\User;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Brain\Brain;
use App\Support\Insights\ActivityFeed;
use App\Support\Insights\CalendarFeed;
use App\Support\Law\EntityScope;
use App\Support\Law\LawDates;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\ModuleGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** القضيةُ وحدةُ سجلٍّ معزولةٌ بشركتها وحقولها، ولا أثرَ لها حيث القدرةُ مطفأة */
class CasesTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    private function lawyer(array $ops = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'fieldsec' => 1], ?array $only = null): User
    {
        $u = $this->person(['v' => 1], $only, ['matrix' => ['cases' => $ops + ['export' => 1]]]);
        $u->forceFill(['prefs' => ['cols' => ['cases' => ['title', 'claimed', 'currency', 'status']]]])->save();   // يطلب عمودَ المبلغ في قائمته وملفِّه

        return $u;
    }

    /** ما يُقرأ من أبوابه كلِّها @return array<string, string> */
    private function doors(User $u, LegalCase $c): array
    {
        $this->actingAs($u);
        $out = ['list' => $this->get(route('m.index', 'cases'))->getContent(), 'record' => $this->get(route('m.show', ['cases', $c->id]))->getContent(), 'file' => $this->get(route('m.export', 'cases'))->streamedContent(),
            'search' => $this->get(route('search', ['q' => 'توريد']))->getContent(), 'calendar' => json_encode(CalendarFeed::range($u, now(), now()->addMonths(2), true), JSON_UNESCAPED_UNICODE)];
        $this->app['auth']->forgetGuards();
        $out['api'] = $this->withHeader('Authorization', 'Bearer ' . $this->apiToken($u))->getJson('/api/v1/cases')->getContent();
        $this->flushHeaders();

        return $out;
    }

    public function test_a_case_is_read_in_its_company_only(): void
    {
        $c = $this->lawsuit(['next_hearing' => '2027-03-20']);
        foreach ($this->doors($this->lawyer(), $c) as $door => $said) $this->assertStringContainsString($door === 'api' ? json_encode('نزاعُ توريدٍ مع المورّد') : 'نزاعُ توريدٍ مع المورّد', $said, $door);
        $other = $this->lawyer(only: [$this->sister->id]);
        foreach ($this->doors($other, $c) as $door => $said) $this->assertStringNotContainsString($door === 'api' ? json_encode('نزاعُ توريدٍ مع المورّد') : 'نزاعُ توريدٍ مع المورّد', $said, $door);
        $this->actingAs($other)->get(route('m.show', ['cases', $c->id]))->assertNotFound();
        // ولا يكتبها لشركةٍ ليست له
        $this->actingAs($other)->post(route('m.store', 'cases'), ['title' => 'x', 'companyId' => $this->co->id, 'kind' => 'نزاع', 'status' => 'قيد الإعداد'])->assertSessionHasErrors('companyId');
        // ولا تُفتح بلا إذن الوحدة
        $this->actingAs($this->person(['v' => 1]))->get(route('m.show', ['cases', $c->id]))->assertForbidden();
    }

    public function test_where_the_feature_is_off_there_is_no_case_at_all(): void
    {
        $c = $this->lawsuit();
        $u = $this->lawyer();
        $here = $this->lawyer(only: [$this->off->id]);
        $this->assertStringContainsString('القضايا والنزاعات', json_encode(hub_nav($u), JSON_UNESCAPED_UNICODE));
        $this->assertArrayHasKey('cases', AskTools::catalog($u));
        $this->assertArrayHasKey('m:cases', hub_pin_targets($u));
        // من ليس في شركاته شركةٌ مفعَّلة
        $this->assertGone($here, $c);
        // مفعَّلةٌ لشركةٍ ومطفأةٌ لأخرى: ما كُتب في المطفأة لا يُقرأ، ولو للمالك
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        foreach ($this->doors($this->owner, $c) as $door => $said) $this->assertStringNotContainsString($door === 'api' ? json_encode('نزاعُ توريدٍ مع المورّد') : 'نزاعُ توريدٍ مع المورّد', $said, $door);
        $this->assertSame(0, ActivityFeed::query($this->owner)->where('audits.module', 'cases')->count());
        $this->actingAs($this->owner)->get(route('m.index', 'cases'))->assertOk();
        // ومطفأةٌ للكلّ: لا وحدة
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->sister->id, false, 'تجربة');
        $this->assertGone($this->owner, $c);
        // والإطفاءُ لا يمحو
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->actingAs($u)->get(route('m.show', ['cases', $c->id]))->assertOk()->assertSee('نزاعُ توريدٍ مع المورّد');
    }

    private function assertGone(User $u, LegalCase $c): void
    {
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . ($token = $this->apiToken($u)))->getJson('/api/v1/cases')->assertNotFound();
        $this->assertNotContains('cases', array_column($this->getJson('/api/v1/modules')->assertOk()->json('modules'), 'key'));
        $this->assertStringNotContainsString('/cases', (string) $this->getJson('/api/v1/openapi.json')->getContent());
        $this->flushHeaders();
        $this->actingAs($u)->get(route('m.index', 'cases'))->assertNotFound();
        $this->get(route('m.show', ['cases', $c->id]))->assertNotFound();
        $this->get(route('m.create', 'cases'))->assertNotFound();
        $this->assertStringNotContainsString('القضايا والنزاعات', json_encode(hub_nav($u), JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('cases', AskTools::catalog($u));
        $this->assertArrayNotHasKey('m:cases', hub_pin_targets($u));
        $this->assertFalse(ModuleGate::isOn($u, 'cases'));
        $this->assertStringNotContainsString(route('m.index', 'cases'), $this->get(route('dashboard'))->getContent());
        $this->assertNotSame('', $token);
    }

    public function test_the_amount_is_for_who_holds_the_sensitive_fields(): void
    {
        $c = $this->lawsuit(['claimed' => '48213.500', 'currency' => 'د.ك']);
        $sees = $this->doors($this->lawyer(), $c);
        $this->assertStringContainsString('48,213', $sees['record']);
        $this->assertStringContainsString('48213', $sees['file']);
        foreach ($this->doors($this->lawyer(['v' => 1, 'e' => 1]), $c) as $door => $said) foreach (['48213', '48,213'] as $n) $this->assertMaskedValueAbsent($said, $n, $door);
        // ورسالةُ الخطأ لا تقول إن وراءها مبلغاً
        LegalCase::where('id', $c->id)->toBase()->update(['currency' => null]);
        $this->actingAs($this->lawyer(['v' => 1, 'e' => 1]))->put(route('m.update', ['cases', $c->id]), ['title' => 'عنوانٌ آخر', 'companyId' => $this->co->id, 'kind' => 'نزاع', 'status' => 'قيد النظر', '_version' => $c->version])->assertSessionHasNoErrors();
        $this->assertSame('عنوانٌ آخر', $c->fresh()->title);
    }

    public function test_what_cannot_be_is_refused_from_every_door(): void
    {
        $this->actingAs($u = $this->lawyer());
        $good = ['title' => 'دعوى إيجار', 'companyId' => $this->co->id, 'kind' => 'دعوى', 'status' => 'قيد النظر'];
        $no = function (array $in, string $field) use ($good) {
            $n = LegalCase::count();
            $this->post(route('m.store', 'cases'), $in + $good)->assertSessionHasErrors($field);
            $this->assertSame($n, LegalCase::count());
        };
        $no(['companyId' => ''], 'companyId');
        $this->assertSame(['اختر الشركةَ صاحبةَ القضية.'], $this->refusal(fn () => $this->lawsuit(['company_id' => null]))['companyId']);
        $no(['filedOn' => '2027-03-11'], 'filedOn');
        $no(['filedOn' => '2027-03-01', 'nextHearing' => '2027-02-20'], 'nextHearing');
        $no(['status' => 'صدر الحكم', 'filedOn' => '2027-03-01', 'decidedOn' => '2027-02-20', 'outcome' => 'لنا', 'decision' => 'رُدّت الدعوى'], 'decidedOn');
        $no(['status' => 'صدر الحكم', 'decidedOn' => '2027-03-11', 'outcome' => 'لنا', 'decision' => 'رُدّت الدعوى'], 'decidedOn');
        $no(['claimed' => '100'], 'currency');
        $no(['claimed' => '-1', 'currency' => 'د.ك'], 'claimed');
        $no(['outcome' => 'لنا'], 'outcome');
        // وما يلزم الحالَ يُطلب
        $this->post(route('m.store', 'cases'), ['status' => 'صدر الحكم'] + $good)->assertStatus(422);
        $this->post(route('m.store', 'cases'), ['status' => 'مقيدة'] + $good)->assertStatus(422);
        $this->post(route('m.store', 'cases'), ['filedOn' => '2027-03-01', 'nextHearing' => '2027-03-25', 'claimed' => '100', 'currency' => 'د.ك'] + $good)->assertSessionHasNoErrors();
        // ومن الجماعيّ وشريط الحال
        $c = LegalCase::orderBy('created_at')->firstOrFail();
        $c->update(['status' => 'مسحوبة', 'outcome' => 'علينا']);
        $this->post(route('m.bulk', 'cases'), ['do' => 'status', 'ids' => [$c->id], 'status' => 'قيد النظر'])->assertRedirect();
        $this->assertSame('مسحوبة', $c->fresh()->status);
        $this->assertNotNull($u);
    }

    public function test_an_appeal_contests_a_case_of_the_same_company_and_never_itself(): void
    {
        $first = $this->lawsuit();
        $appeal = $this->lawsuit(['title' => 'استئنافُ الحكم', 'kind' => 'استئناف', 'about_id' => $first->id]);
        $theirs = $this->lawsuit(['title' => 'قضيةُ الأخت', 'company_id' => $this->sister->id]);
        $no = fn (callable $do) => $this->assertArrayHasKey('aboutId', $this->refusal($do));
        $no(fn () => $appeal->fresh()->update(['about_id' => $theirs->id]));
        $no(fn () => $first->fresh()->update(['about_id' => $appeal->id]));
        $no(fn () => $first->fresh()->update(['about_id' => $first->id]));
        $this->actingAs($u = $this->lawyer())->get(route('m.show', ['cases', $first->id]))->assertOk()->assertSee('يعترض عليها:')->assertSee('استئنافُ الحكم');
        $this->get(route('m.show', ['cases', $appeal->id]))->assertOk()->assertSee('استئناف على:')->assertSee('نزاعُ توريدٍ مع المورّد');
        $this->assertArrayHasKey('title', $this->refusal(fn () => $first->fresh()->delete()));
        $loose = $this->lawsuit(['title' => 'اعتراضٌ بلا أصل', 'kind' => 'اعتراض']);
        $this->get(route('m.show', ['cases', $loose->id]))->assertOk()->assertSee('لم يُكتب على أيِّ قضيةٍ هذا الاعتراض');
        $this->assertNotNull($u);
    }

    public function test_a_case_with_a_cost_does_not_leave_its_company_and_is_not_deleted(): void
    {
        $c = $this->lawsuit();
        $cost = LegalCaseCost::create(['legal_case_id' => $c->id, 'kind' => 'ترجمة', 'amount' => '12.500', 'currency' => 'د.ك', 'spent_on' => '2027-03-01']);
        $this->assertArrayHasKey('companyId', $this->refusal(fn () => $c->fresh()->update(['company_id' => $this->sister->id])));
        $this->assertArrayHasKey('title', $this->refusal(fn () => $c->fresh()->delete()));
        $cost->update(['removed_at' => now(), 'removed_reason' => 'كُتبت خطأً']);
        $c->fresh()->update(['company_id' => $this->sister->id]);
        // ولا إلى شركةٍ مطفأة
        $this->assertArrayHasKey('companyId', $this->refusal(fn () => $c->fresh()->update(['company_id' => $this->off->id])));
        $c->fresh()->delete();
        LegalCase::withTrashed()->findOrFail($c->id)->forceDelete();
        $this->assertSame(0, LegalCaseCost::count());
    }

    public function test_what_an_open_case_waits_for_is_said_where_it_is_looked_for(): void
    {
        $c = $this->lawsuit(['next_hearing' => '2027-03-20', 'step_by' => '2027-03-08']);
        $e = $this->entity();
        $this->linked($e, $this->co);
        $u = $this->lawyer();
        $page = $this->actingAs($u)->get(route('m.show', ['cases', $c->id]))->assertOk();
        $page->assertSee('فاتت المهلةُ ولم يُكتب ما جرى')->assertSee('الجلسة القادمة');
        // وفي ملفِّ الكيان لمن يقرأ القضايا، ولا تُقال لغيره
        $both = $this->person(self::READ, null, ['matrix' => ['cases' => ['v' => 1]]]);
        $this->actingAs($both)->get(route('law.entity', $e->id))->assertOk()->assertSee('نزاعُ توريدٍ مع المورّد')->assertSee('مع شركة التوريد');
        $this->actingAs($both)->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertSee('فاتت المهلةُ ولم يُكتب ما جرى');
        $this->actingAs($this->person())->get(route('law.entity', $e->id))->assertOk()->assertDontSee('نزاعُ توريدٍ مع المورّد')->assertDontSee('القضايا والنزاعات')->assertSee('مواعيدُ السجلات والرخص والقضايا');
        // والمنتهيةُ لا تنتظر شيئاً، وتخرج من قوائم المفتوح
        $c->update(['status' => 'مسحوبة']);
        $this->actingAs($u)->get(route('m.show', ['cases', $c->id]))->assertOk()->assertDontSee('فاتت المهلة');
        $this->assertSame([], LawDates::ofCase($u, $c->fresh()));
        $this->assertSame([], array_diff(LegalCase::ENDED, hub_closed_states()));
        $this->actingAs($both)->get(route('law.entity', $e->id))->assertOk()->assertDontSee('نزاعُ توريدٍ مع المورّد');
        // ومفتوحةٌ بلا موعدٍ يُقال ذلك عنها
        $c->update(['status' => 'قيد النظر', 'next_hearing' => null, 'step_by' => null]);
        $this->actingAs($u)->get(route('m.show', ['cases', $c->id]))->assertOk()->assertSee('ولا جلسةَ ولا مهلةَ مكتوبةٌ لها');
    }

    public function test_legal_text_is_not_sent_to_be_indexed(): void
    {
        $this->hubSetting('brain.scope', 'all');
        $this->assertArrayNotHasKey('cases', Brain::sources());
        $this->assertArrayHasKey('contracts', Brain::sources());
    }

    /** @return array<string, mixed> */
    private function refusal(callable $do): array
    {
        try {
            $do();
        } catch (ValidationException $x) {
            return $x->errors();
        }
        $this->fail('مرّ ما يجب أن يُردّ');
    }
}
