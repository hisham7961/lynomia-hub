<?php

namespace Tests\Feature\Law;

use App\Models\GovernanceAct;
use App\Models\LegalEntityCompany;
use App\Models\User;
use App\Support\Ai\Privacy\NameBook;
use App\Support\Law\ActDesk;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\LinkDesk;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ما يحسمه اثنان لا يحسمه حسابان لشخصٍ واحد، ومن لا يُقبل طلبُه لا يُسأل من هو */
class OnePersonTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    /** حسابٌ كلمةُ مروره كتبها الأوّلُ بيده: يدخله متى شاء */
    private function sameHand(User $of, User $second): User
    {
        DB::table('users')->where('id', $second->id)->update(['password_set_by' => $of->id]);

        return $second->fresh();
    }

    public function test_the_second_account_of_who_asked_does_not_approve_the_minutes(): void
    {
        $by = $this->secretary();
        $a = $this->minutes();
        $this->actingAs($by);
        ActDesk::ask($by, $a, GovernanceAct::APPROVED);
        $again = $this->sameHand($by, $this->approver());
        $why = ActDesk::whyNotApprove($again, $a->fresh(), ActDesk::pending($a->fresh())['ap']);
        $this->assertNotNull($why);
        $post = ['do' => 'approve', 'seen' => ActDesk::seen($a->fresh())];
        $this->confirmed($again)->post(route('law.minute', $a->id), $post)->assertForbidden();
        $this->assertSame(GovernanceAct::DRAFT, $a->fresh()->status);
        $this->phone($again)->getJson('/api/mobile/v1/ops/law/acts/' . $a->id)->assertOk()->assertJsonPath('data.waits.why_not_approve', $why)->assertJsonPath('data.waits.seen', null);
        // وغيرُه يعتمده
        $this->confirmed($this->approver())->post(route('law.minute', $a->id), $post)->assertSessionHasNoErrors();
        $this->assertSame(GovernanceAct::APPROVED, $a->fresh()->status);
    }

    /** كتب فيه الأوّلُ وطلبه ثالث: حسابُه الآخرُ لا يعتمد ما كتبه */
    public function test_the_second_account_of_who_wrote_the_minutes_does_not_approve_them(): void
    {
        $this->actingAs($writer = $this->secretary());
        $a = $this->minutes();
        $this->actingAs($asks = $this->secretary());
        ActDesk::ask($asks, $a, GovernanceAct::APPROVED);
        $again = $this->sameHand($writer, $this->approver());
        $this->confirmed($again)->post(route('law.minute', $a->id), ['do' => 'approve', 'seen' => ActDesk::seen($a->fresh())])->assertForbidden();
        $this->assertSame(GovernanceAct::DRAFT, $a->fresh()->status);
    }

    public function test_the_second_account_does_not_verify_a_link_or_a_fact(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $both = [$this->co->id, $this->sister->id];
        $by = $this->person(self::WRITE, $both);
        $again = $this->sameHand($by, $this->person(self::WRITE, $both));
        $l = LegalEntityCompany::query()->create(['legal_entity_id' => $e->id, 'company_id' => $this->sister->id, 'state' => 'proposed', 'created_by' => $by->id]);
        $f = FactBook::insert($e, 'branch', ['label' => 'فرعُ السالمية', 'country' => 'KW'], '2024-01-01', null, ['provenance' => 'asserted', 'source_note' => 'الرخصة', 'created_by' => $by->id]);
        $this->assertNotSame([], $this->refusal(fn () => LinkDesk::verify($again, $e, (string) $l->id, $this->seen($l))));
        $this->assertNotSame([], $this->refusal(fn () => FactBook::verify($again, $e, (string) $f->id)));
        $this->assertSame(['proposed', 'asserted'], [$l->fresh()->state, $f->fresh()->provenance]);
        $other = $this->person(self::WRITE, $both);
        LinkDesk::verify($other, $e, (string) $l->id, $this->seen($l));
        FactBook::verify($other, $e, (string) $f->id);
        $this->assertSame(['verified', 'verified'], [$l->fresh()->state, $f->fresh()->provenance]);
    }

    /** ما يُردّ لنقصه يُردّ به، لا بعد رمزٍ يُكتب ثم يُقال إنه ناقص */
    public function test_what_would_be_refused_is_refused_before_asking_who_it_is(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $at = '/api/mobile/v1/ops/law';
        $h = $this->phone($this->person(self::WRITE + ['lawGrant' => 1]));
        foreach ([['do' => 'propose', 'company' => $this->off->id], ['do' => 'give', 'user' => '', 'purpose' => ''], ['do' => 'verify', 'link' => LegalEntityCompany::query()->sole()->id, 'seen' => 'x'], ['do' => 'unlink', 'link' => LegalEntityCompany::query()->sole()->id, 'reason' => '']] as $in) {
            $h->postJson("$at/entities/$e->id", $in)->assertStatus(422);
        }
        $a = $this->minutes();
        $this->actingAs($by = $this->secretary());
        ActDesk::ask($by, $a, GovernanceAct::APPROVED);
        $this->phone($this->approver())->postJson("$at/acts/$a->id", ['do' => 'approve', 'seen' => 'قديمة'])->assertStatus(422);
    }

    /** اسمُ الخصم لا يخرج إلى نموذجٍ خارجيّ باسمه */
    public function test_the_other_party_is_known_as_a_name(): void
    {
        $this->lawsuit(['opponent' => 'مؤسسة الدانة للمقاولات']);
        $text = 'ما آخرُ ما جرى مع مؤسسة الدانة للمقاولات؟';
        $this->assertSame(['مؤسسة الدانة للمقاولات'], array_map(fn (array $n) => substr($text, $n['from'], $n['to'] - $n['from']), (new NameBook())->in($text)));
    }
}
