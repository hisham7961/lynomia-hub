<?php

namespace Tests\Feature\Review28;

use App\Models\AuditEntry;
use App\Models\Document;
use App\Models\FinDocument;
use App\Models\GovernanceAct;
use App\Models\LegalEntityFact;
use App\Models\Role;
use App\Models\User;
use App\Support\Law\ActDesk;
use App\Support\Law\Dividends;
use App\Support\Law\EntityDesk;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\GrantDesk;
use App\Support\Law\LinkDesk;
use App\Support\Law\SpendPaper;
use App\Support\Platform\TwoPeople;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\Feature\Law\LawFixture;
use Tests\TestCase;

/** مراجعةُ إصلاحات الملف القانوني */
class LawFixesReviewTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    /** @param array<string, string> $value */
    private function rewrite($e, LegalEntityFact $f, array $value, string $from): LegalEntityFact
    {
        $this->actingAs($by = $this->person(self::WRITE));

        return FactBook::record($by, $e, 'shareholder', $value, ['from' => $from], (string) $f->id);
    }

    private function pay(User $u, GovernanceAct $a, LegalEntityFact $to, string $amount)
    {
        return $this->actingAs($u)->from('/')->post(route('law.minute', $a->id), ['do' => 'pay', 'owner' => $to->id, 'amount' => $amount, 'paid_on' => '2027-03-05', 'reference' => 'TR-' . $amount]);
    }

    // مالكان باسمٍ واحد، وأُضيف رقمُ هويّة أحدهما بعد الدفع: تُنسب دفعتُه إلى الآخر، فيُدفع له مرّتين ويُمنع الآخرُ من نصيبه
    public function test_a_payment_stays_with_its_holding_when_another_owner_has_the_same_name(): void
    {
        $this->linked($e = $this->entity(), $this->co);
        $mine = $this->fact($e, 'shareholder', ['name' => 'محمد الراشد', 'percentage' => '50']);
        $this->fact($e, 'shareholder', ['name' => 'محمد الراشد', 'percentage' => '50', 'identifier' => '222']);
        $a = $this->approved($this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']));
        $u = $this->secretary();
        $this->pay($u, $a, $mine, '500')->assertSessionHasNoErrors();
        $now = $this->rewrite($e, $mine, ['name' => 'محمد الراشد', 'percentage' => '40', 'identifier' => '111'], '2027-02-01');
        $this->fact($e, 'shareholder', ['name' => 'بدر', 'percentage' => '10'], '2027-02-01');
        $paid = array_column(Dividends::of($u, $a->fresh())['owners'], 'paid', 'id');
        $this->assertSame('500.000', $paid[$now->id]);
        $this->pay($u, $a, $now, '400')->assertSessionHasErrors('amount');
    }

    // ثلاثةٌ باسمٍ واحد، لاثنين منهم رقما هويّةٍ مختلفان والثالثُ بلا رقم: يُحسبون شخصاً واحداً، فيُكتب لأحدهم نصيبُ غيره
    public function test_owners_with_different_identifiers_do_not_share_one_limit(): void
    {
        $this->linked($e = $this->entity(), $this->co);
        $this->fact($e, 'shareholder', ['name' => 'محمد الراشد', 'percentage' => '50']);
        $one = $this->fact($e, 'shareholder', ['name' => 'محمد الراشد', 'percentage' => '30', 'identifier' => '111']);
        $this->fact($e, 'shareholder', ['name' => 'محمد الراشد', 'percentage' => '20', 'identifier' => '222']);
        $a = $this->approved($this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']));
        $this->pay($this->secretary(), $a, $one, '1000')->assertSessionHasErrors('amount');
    }

    // المالكُ كتب هويّةَ الكيان وتحقّق وحدَه من تطابقها: لا يُسجَّل أنه استثناء
    public function test_the_owner_verifying_an_identity_they_wrote_is_recorded(): void
    {
        $e = $this->entity(['registration_no' => '1', 'status' => 'draft']);
        $by = $this->person(self::WRITE);
        \App\Models\LegalEntityGrant::query()->create(['legal_entity_id' => $e->id, 'user_id' => $by->id, 'areas' => ['private', 'write'], 'purpose' => 'كتابةُ الملفّ', 'starts_on' => '2027-01-01']);
        $this->confirmed($by);
        $l = LinkDesk::propose($by, $e, (string) $this->co->id, null, false);
        $this->confirmed($this->owner);
        EntityDesk::update($this->owner, $e, ['registration_no' => '448812', 'another' => 1], null, null);
        $this->unasked(fn () => LinkDesk::verify($this->owner, $e->fresh(), (string) $l->id, LinkDesk::seen($l->fresh())));
        $this->assertSame(1, AuditEntry::where('action', TwoPeople::AUDIT_OWNER_SELF)->count());
    }

    // المالكُ بدّل الورقةَ الموقعة واعتمد عليها المحضرَ وحدَه: لا يُسجَّل أنه استثناء
    public function test_the_owner_approving_a_paper_they_replaced_is_recorded(): void
    {
        $a = $this->minutes();
        $this->actingAs($this->owner);
        Document::findOrFail($a->document_id)->update(['att_id' => 'hub/another.pdf']);
        $this->actingAs($by = $this->secretary());
        ActDesk::ask($by, $a, GovernanceAct::APPROVED);
        $this->actingAs($this->owner);
        $this->unasked(fn () => ActDesk::decide($this->owner, $a, true, ActDesk::seen($a->fresh())));
        $this->assertSame(1, AuditEntry::where('action', TwoPeople::AUDIT_OWNER_SELF)->count());
    }

    // منحةٌ واسعةٌ من المالك تبدأ غداً يستبدلها اليومَ من لا يقدر أن يعطي مثلَها
    public function test_a_narrower_giver_does_not_replace_a_wider_grant_that_has_not_begun(): void
    {
        $this->linked($e = $this->entity(), $this->co);
        $to = $this->person(self::WRITE, [$this->sister->id]);
        $giver = $this->person(self::READ + ['lawGrant' => 1]);
        $this->confirmed($this->owner);
        $wide = GrantDesk::give($this->owner, $e, ['user' => (string) $to->id, 'purpose' => 'مراجعةُ عقد التأسيس', 'areas' => ['private'], 'from' => '2027-03-11']);
        $this->confirmed($giver);
        try {
            GrantDesk::give($giver, $e, ['user' => (string) $to->id, 'purpose' => 'قراءةٌ فقط من اليوم']);
        } catch (\Illuminate\Validation\ValidationException) {
        }
        $this->assertNull($wide->fresh()->revoked_at);
    }

    // حسابان لم يُحفظا (معاينةُ دورٍ، وهويّةُ خدمة) يتقاسمان جواباً واحداً في الطلب: يُقاس الثاني بقيد الأول
    public function test_two_accounts_not_saved_do_not_share_one_answer_in_a_request(): void
    {
        $r = Request::create('/');
        $r->setRouteResolver(fn () => new Route('GET', '/', fn () => null));
        app()->instance('request', $r);
        $can = fn (string $scope) => hub_can((new User)->setRelation('role', new Role(['scope' => $scope, 'matrix' => ['cases' => ['v' => 1]]])), 'cases');
        $this->assertSame([true, false], [$can('all'), $can('proj')]);
    }

    // من طلب تغييرَ هويّة الشركة ونفّذه المالكُ باعتماده: يُكتب المالكُ وحدَه كاتباً، فيتحقّق الطالبُ من تطابقٍ صنعه
    public function test_who_asked_for_the_change_of_the_companys_identity_does_not_verify_the_link(): void
    {
        $e = $this->entity(['status' => 'draft']);
        $by = $this->person(self::WRITE + ['e' => 1]);
        \App\Models\LegalEntityGrant::query()->create(['legal_entity_id' => $e->id, 'user_id' => $by->id, 'areas' => ['private', 'write'], 'purpose' => 'كتابةُ الملفّ', 'starts_on' => '2027-01-01']);
        $this->confirmed($this->owner);
        $l = LinkDesk::propose($this->owner, $e, (string) $this->co->id, null, false);
        \App\Models\Setting::updateOrCreate(['key' => 'approval.rules'], ['value' => 'companies:e']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->confirmed($by)->put(route('m.update', ['companies', $this->co->id]), ['nameAr' => $this->co->name_ar, 'regNo' => '448812', '_reason' => 'تصحيحُ الرقم'])->assertSessionHasNoErrors();
        $ap = \App\Models\Approval::where('mod', 'companies')->sole();
        $this->confirmed($this->owner);
        $done = $this->unasked(fn () => \App\Support\Platform\ApprovalService::decide($ap, 'approve', $this->owner));
        $this->assertSame('448812', (string) $this->co->fresh()->reg_no, json_encode($done, JSON_UNESCAPED_UNICODE));
        $this->actingAs($by);
        $this->assertNotNull(LinkDesk::unverifiable($by, $l->fresh()));
    }
}
