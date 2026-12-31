<?php

namespace Tests\Feature\Review28;

use App\Models\Client;
use App\Models\GovernanceAct;
use App\Models\HubNotification;
use App\Models\LegalDividendPayment;
use App\Models\User;
use App\Support\Insights\KpiMath;
use App\Support\Law\ActDesk;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\GrantDesk;
use App\Support\Law\LinkDesk;
use App\Support\Platform\CompanyFeatures;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Law\LawFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلّةٌ للملف القانوني: من يقرأ ومن يكتب ومن يستنتج */
class LawAccessReviewTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    /** @return iterable<string, array{0: string}> */
    public static function limited(): iterable
    {
        yield 'بمشاريع' => ['proj'];
        yield 'بعملاء' => ['clients'];
    }

    // من قُيِّد بمشاريع أو بعملاء يُغلق عنه ملفُّ الكيان، ويقرأ من المحاضر قراراتِ الملاك ومبالغَ أرباحهم كلَّها
    #[DataProvider('limited')]
    public function test_who_is_limited_to_projects_or_clients_does_not_read_the_minutes(string $by): void
    {
        $a = $this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']);
        $u = $this->secretary(role: $by === 'proj' ? ['scope' => 'proj'] : []);
        if ($by === 'clients') $u->update(['clients' => [Client::create(['name' => 'عميل'])->id]]);
        $u = User::findOrFail($u->id);
        $this->assertFalse(EntityScope::byCompany($u));
        $r = $this->actingAs($u)->get(route('m.show', ['acts', $a->id]));
        $this->assertContains($r->status(), [403, 404]);
    }

    // من حُجبت عنه حالُ المحضر يعرف أينتظر طلباً أم لا: 403 إن كان ينتظر، ورسالةُ «لا طلبَ» إن لم يكن
    public function test_deciding_without_the_right_answers_the_same_whether_or_not_a_request_waits(): void
    {
        $u = $this->secretary(['v' => 1], null, ['field_rules' => ['acts' => ['status' => 'hide']]]);
        $a = $this->minutes();
        $try = fn () => $this->actingAs($u)->from('/')->post(route('law.minute', $a->id), ['do' => 'approve', 'seen' => 'x'])->status();
        $before = $try();
        $this->actingAs($by = $this->secretary());
        ActDesk::ask($by, $a, GovernanceAct::APPROVED);
        $this->assertSame([403, 403], [$before, $try()]);
    }

    // من حُجبت عنه حالُ المحضر يكتب دفعاتِ أرباحٍ لا تظهر له، ويعرف من الجواب أاعتُمد المحضرُ أم لا
    public function test_who_does_not_see_the_state_does_not_write_a_payment_nor_learn_it(): void
    {
        $this->linked($e = $this->entity(), $this->co);
        $f = $this->fact($e, 'shareholder', ['name' => 'سالم الراشد', 'percentage' => '100']);
        $a = $this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']);
        $u = $this->secretary(role: ['field_rules' => ['acts' => ['status' => 'hide']]]);
        $try = fn () => $this->actingAs($u)->from('/')->post(route('law.minute', $a->id), ['do' => 'pay', 'owner' => $f->id, 'amount' => '10', 'paid_on' => '2027-03-05', 'reference' => 'TR-1'])->status();
        $draft = $try();
        $this->approved($a);
        $this->assertSame([403, 403, 0], [$draft, $try(), LegalDividendPayment::count()]);
    }

    // من كتب رقمَ السجل في الكيان يتحقّق وحدَه من أنه يطابق الشركة، فيُفتح الملفُّ لأهلها بعين شخصٍ واحد
    public function test_who_wrote_the_identity_does_not_verify_that_it_matches(): void
    {
        $two = $this->person(self::WRITE);
        $e = $this->entity(['registration_no' => '1', 'status' => 'draft']);
        $this->confirmed($this->owner);
        $l = LinkDesk::propose($this->owner, $e, (string) $this->co->id, null, false);
        GrantDesk::give($this->owner, $e, ['user' => (string) $two->id, 'purpose' => 'مراجعةُ عقد التأسيس كلِّه', 'areas' => ['write']]);
        $this->confirmed($two);
        EntityDesk::update($two, $e, ['registration_no' => '448812', 'another' => 1], null, null);
        $this->assertSame('448812', $e->fresh()->registration_no);
        $this->assertNotNull(LinkDesk::unverifiable($two, $l->fresh()));
    }

    // تُطفأ القدرةُ فتختفي القضيةُ من كلِّ شاشة، ويبقى عنوانُها يُقرأ في إشعارٍ أُرسل قبل الإطفاء
    public function test_a_notification_does_not_name_a_case_after_the_feature_is_off(): void
    {
        $c = $this->lawsuit(['title' => 'نزاعُ الشريك المنسحب']);
        $u = $this->clerk();
        hub_notify((string) $u->id, 'case', 'فات موعدُه: نزاعُ الشريك المنسحب', 'cases', (string) $c->id);
        $n = HubNotification::where('user_id', $u->id)->firstOrFail();
        $this->assertStringContainsString('الشريك المنسحب', hub_notification_text($u, $n));
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'أُطفئت');
        $this->assertStringNotContainsString('الشريك المنسحب', hub_notification_text(User::findOrFail($u->id), $n));
    }

    // مؤشّرُ المنشأة المحفوظ يعدّ قضايا شركةٍ أُطفئت قدرتُها، فيقول عددَها لمن لا تظهر له، ويخالف الرقمَ الحيَّ للمالك
    public function test_a_saved_number_does_not_count_what_the_feature_hides(): void
    {
        $this->lawsuit();
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'أُطفئت');
        $of = ['module' => 'cases', 'agg' => 'count'];
        $this->assertSame(0.0, KpiMath::metric($of, $this->owner)['value']);
        $this->assertSame(0.0, KpiMath::metric($of)['value']);
    }
}
