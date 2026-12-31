<?php

namespace Tests\Feature\Law;

use App\Models\Approval;
use App\Models\FinDocument;
use App\Models\GovernanceAct;
use App\Models\LegalCaseCost;
use App\Models\LegalDividendPayment;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityFact;
use App\Models\LegalEntityGrant;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Law\ActDesk;
use App\Support\Law\GrantDesk;
use Tests\TestCase;

/** أفعالُ الملف القانوني من الهاتف: الحقُّ أولاً، ثم الرمزُ بغرضه، ثم الفعلُ مرّةً ولو أُعيد طلبُه */
class LawMobileDoorsTest extends TestCase
{
    use LawFixture;

    private const B = '/api/mobile/v1/ops/law';

    private LegalEntity $e;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->e = $this->entity();
        $this->linked($this->e, $this->co);
    }

    private function code(string $purpose): void
    {
        $this->postJson('/api/mobile/v1/auth/step-up', ['purpose' => $purpose, 'credential' => 'Secret!2026x'])->assertOk();
    }

    /**
     * من يصله ولا يملك فعلَه يُردّ بلا رمز، ومن يملكه يُسأل، ورمزُ غرضٍ آخر لا ينفعه.
     *
     * @param  array<string, mixed>  $in
     * @param  \Closure(): bool  $done
     */
    private function asks(User $mayNot, User $may, string $url, array $in, string $purpose, \Closure $done): void
    {
        $this->phone($mayNot)->postJson(self::B . $url, $in)->assertForbidden();
        $this->assertFalse($done(), $purpose . ': فُعل بلا حقّ');
        $h = $this->phone($may);
        $h->postJson(self::B . $url, $in)->assertStatus(428)->assertJsonPath('code', 'STEP_UP_REQUIRED')->assertJsonPath('details.purpose', $purpose);
        $this->code('action:law:other');
        $h->postJson(self::B . $url, $in)->assertStatus(428);
        $this->assertFalse($done(), $purpose . ': فُعل بلا رمزه');
        $this->code($purpose);
        $h->postJson(self::B . $url, $in)->assertOk();
        $this->assertTrue($done(), $purpose);
    }

    public function test_what_opens_a_file_to_others_or_shuts_it_asks_who_it_is(): void
    {
        $both = [$this->co->id, $this->sister->id];
        $at = '/entities/' . $this->e->id;
        $link = fn () => LegalEntityCompany::query()->where('company_id', $this->sister->id)->first(['id', 'state']);
        $this->asks($this->person(self::READ, $both), $this->person(self::WRITE, $both), $at, ['do' => 'propose', 'company' => $this->sister->id, 'basis' => 'الرقمُ نفسُه'], 'action:law:propose', fn () => $link()?->state === 'proposed');
        $l = LegalEntityCompany::query()->where('company_id', $this->sister->id)->sole();
        $this->asks($this->person(self::READ, $both), $this->person(self::WRITE, $both), $at, ['do' => 'verify', 'link' => $l->id, 'seen' => $this->seen($l)], 'action:law:verify', fn () => $link()->state === 'verified');
        $this->asks($this->person(self::READ, $both), $this->person(self::WRITE, $both), $at, ['do' => 'unlink', 'link' => $l->id, 'reason' => 'رُبطت بغير كيانها'], 'action:law:unlink', fn () => $link()->state === 'ended');

        $to = $this->person(self::READ, [$this->off->id]);
        $giver = $this->person(self::READ + ['lawGrant' => 1]);
        $standing = fn () => LegalEntityGrant::standing()->where('user_id', $to->id)->exists();
        $this->asks($this->person(self::WRITE), $giver, $at, ['do' => 'give', 'user' => $to->id, 'purpose' => 'مراجعةُ عقد التأسيس'], 'action:law:give', $standing);
        $g = LegalEntityGrant::query()->where('user_id', $to->id)->sole();
        $this->asks($this->person(self::WRITE), $giver, $at, ['do' => 'take', 'grant' => $g->id, 'reason' => 'انتهت المراجعة'], 'action:law:take', fn () => ! $standing());
    }

    public function test_approving_minutes_and_their_cancelling_asks_who_it_is(): void
    {
        $a = $this->minutes();
        $by = $this->secretary();
        $url = '/acts/' . $a->id;
        $this->phone($by)->postJson(self::B . $url, ['do' => 'ask'])->assertOk();
        $seen = $this->phone($me = $this->approver())->getJson(self::B . $url)->assertOk()->json('data.waits.seen');
        $this->asks($by, $me, $url, ['do' => 'approve', 'seen' => $seen], 'action:approvals:approve', fn () => $a->fresh()->status === GovernanceAct::APPROVED);
        $this->phone($by)->postJson(self::B . $url, ['do' => 'cancel', 'reason' => 'أُعيد الاجتماعُ بنصابه'])->assertOk();
        $this->travel(1)->minutes();
        $seen = $this->phone($other = $this->approver())->getJson(self::B . $url)->assertOk()->json('data.waits.seen');
        $this->asks($by, $other, $url, ['do' => 'approve', 'seen' => $seen], 'action:approvals:approve', fn () => $a->fresh()->status === GovernanceAct::CANCELLED);
    }

    public function test_lifting_privilege_asks_who_it_is_and_marking_does_not(): void
    {
        $p = $this->paper('contracts', \App\Models\Contract::create(['title' => 'عقدُ التوريد', 'company_id' => $this->co->id, 'type' => 'توريد', 'status' => 'ساري'])->id);
        $url = '/papers/attachment/' . $p->id;
        $may = $this->counsel();
        $this->phone($may)->postJson(self::B . $url, ['do' => 'mark', 'reason' => 'مشورةُ المكتب في النزاع'])->assertOk();
        $this->assertTrue(DocumentPolicy::privileged($p->fresh()));
        // من لا يحمل إذنَها لا يعرف بها، ومن يحمله ولا يعدّل سجلَّها لا يرفعها
        $this->phone($this->clerk())->postJson(self::B . $url, ['do' => 'lift', 'reason' => 'لم تعد سرية'])->assertForbidden();
        $reads = $this->person(self::READ + [DocumentPolicy::PRIVILEGED => 1], null, ['matrix' => ['contracts' => ['v' => 1]]]);
        $this->phone($reads)->getJson(self::B . $url)->assertOk()->assertJsonPath('data.may', ['mark' => false, 'lift' => false]);
        $this->asks($reads, $may, $url, ['do' => 'lift', 'reason' => 'أُرسلت إلى الطرف الآخر'], 'action:law:lift', fn () => ! DocumentPolicy::privileged($p->fresh()));
    }

    public function test_the_rest_is_done_without_a_code(): void
    {
        $u = $this->person(self::WRITE, [$this->co->id, $this->sister->id]);
        $h = $this->phone($u);
        $at = self::B . '/entities/' . $this->e->id;
        $h->postJson($at, ['do' => 'save', 'how' => 'change', 'from' => '2027-01-01', 'place' => 'حولّي'])->assertOk()->assertJsonPath('data.gone', false);
        $this->assertSame(['حولّي', '448812'], [$this->e->fresh()->place, $this->e->fresh()->registration_no], 'وما غاب عن الطلب بقي');
        // ردُّ اقتراحٍ لا يسأل
        $l = LegalEntityCompany::query()->create(['legal_entity_id' => $this->e->id, 'company_id' => $this->sister->id, 'state' => 'proposed', 'created_by' => $this->owner->id]);
        $h->postJson($at, ['do' => 'unlink', 'link' => $l->id, 'reason' => 'ليست له'])->assertOk();
        $this->assertSame('refused', $l->fresh()->state);
        // والحقيقةُ: كتابتُها وتغييرُها وتصحيحُها وسحبُها
        $save = fn (array $in) => $h->postJson($at . '/fact', $in);
        $id = $save(['do' => 'new', 'key' => 'shareholder', 'value' => ['name' => 'سالم', 'percentage' => '٦٠'], 'from' => '2024-01-01', 'note' => 'دفتر الحصص'])->assertOk()->json('data.id');
        $this->assertSame('60', LegalEntityFact::query()->findOrFail($id)->said()['percentage']);
        $save(['do' => 'new', 'key' => 'shareholder', 'value' => ['name' => 'هند', 'percentage' => '50'], 'from' => '2024-01-01'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['value.percentage']]);
        $next = $save(['do' => 'change', 'key' => 'shareholder', 'fact' => $id, 'value' => ['name' => 'سالم', 'percentage' => '100'], 'from' => '2026-01-01'])->assertOk()->json('data.id');
        $save(['do' => 'verify', 'fact' => $next])->assertStatus(422);
        $save(['do' => 'withdraw', 'fact' => $next, 'reason' => 'لم يتمّ النقل'])->assertOk();
        $save(['do' => 'nothing', 'fact' => $id])->assertStatus(422);
        $h->postJson($at, ['do' => 'nothing'])->assertStatus(422);

        // الكلفةُ والدفعة، وردُّ طلب الاعتماد
        $c = $this->lawsuit();
        $w = $this->person(['v' => 1], null, ['matrix' => ['cases' => ['v' => 1, 'e' => 1, 'fieldsec' => 1]]]);
        $cost = self::B . '/cases/' . $c->id . '/cost';
        $this->phone($w)->postJson($cost, ['do' => 'add', 'kind' => 'رسم قضائي', 'amount' => '40.500', 'currency' => 'د.ك', 'spent_on' => '2027-03-01'])->assertOk();
        $this->phone($w)->postJson($cost, ['do' => 'remove', 'line' => LegalCaseCost::query()->sole()->id, 'reason' => 'كُتبت على غير قضيتها'])->assertOk();
        $this->assertSame(0, LegalCaseCost::live()->count());
        $a = $this->minutes();
        $this->phone($this->secretary())->postJson(self::B . '/acts/' . $a->id, ['do' => 'ask'])->assertOk();
        $this->phone($this->approver())->postJson(self::B . '/acts/' . $a->id, ['do' => 'reject', 'note' => 'ينقصه توقيعُ الرئيس'])->assertOk();
        $this->assertSame([GovernanceAct::DRAFT, 'مرفوض'], [$a->fresh()->status, Approval::query()->where('record_id', $a->id)->sole()->status]);
    }

    public function test_a_paid_part_is_written_from_the_phone_on_approved_minutes_only(): void
    {
        $f = $this->fact($this->e, 'shareholder', ['name' => 'سالم', 'percentage' => '100'], '2020-01-01');
        $a = $this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']);
        $w = $this->secretary(role: ['matrix' => ['fin' => ['v' => 1]]]);
        $pay = ['do' => 'pay', 'owner' => $f->id, 'amount' => '400', 'paid_on' => '2027-03-05', 'reference' => 'TR-9'];
        $this->phone($w)->postJson(self::B . '/acts/' . $a->id, $pay)->assertStatus(422);
        $this->assertSame(0, LegalDividendPayment::query()->count());
        $a = $this->approved($a);
        $h = $this->phone($w);
        $h->withHeaders(['Idempotency-Key' => 'pay-1'])->postJson(self::B . '/acts/' . $a->id, $pay)->assertOk();
        $h->withHeaders(['Idempotency-Key' => 'pay-1'])->postJson(self::B . '/acts/' . $a->id, $pay)->assertOk()->assertHeader('X-Idempotent-Replay');
        $this->assertSame(1, LegalDividendPayment::query()->count());
        $this->assertSame([0, 0], [Approval::query()->where('status', 'معلّق')->count(), FinDocument::query()->count()], 'لا يدفع شيئاً ولا يكتب مستنداً');
    }

    public function test_a_retry_repeats_the_word_and_not_the_deed(): void
    {
        $h = $this->phone($this->owner);
        $h->withHeaders(['Idempotency-Key' => 's-1']);
        $in = ['name_ar' => 'شركةُ الرمال', 'country' => 'KW', 'company' => $this->sister->id];
        $id = $h->postJson(self::B . '/entities', $in)->assertCreated()->json('data.id');
        $this->assertSame($id, $h->postJson(self::B . '/entities', $in)->assertCreated()->json('data.id'));
        $this->assertSame(2, LegalEntity::query()->count());
        $draft = $this->entity(['name_ar' => 'مسودةٌ بلا ربط', 'registration_no' => '55', 'status' => 'draft']);

        // المسودةُ حُذفت، والإعادةُ تقول ما قيل أوّلَ مرّةٍ لا «غير موجود»
        $h->withHeaders(['Idempotency-Key' => 'd-1']);
        foreach ([1, 2] as $x) $h->postJson(self::B . '/entities/' . $draft->id, ['do' => 'discard'])->assertOk()->assertExactJsonStructure(['data' => ['said', 'id', 'gone'], 'request_id'])->assertJsonPath('data.gone', true);
        $this->assertNull(LegalEntity::query()->find($draft->id));
        $h->withHeaders(['Idempotency-Key' => 'd-2'])->postJson(self::B . '/entities/' . $draft->id, ['do' => 'discard'])->assertNotFound();

        // والرمزُ يُطلب ثم يُعاد الطلبُ بمفتاحه نفسِه
        $to = $this->person(self::READ, [$this->off->id]);
        $give = ['do' => 'give', 'user' => $to->id, 'purpose' => 'مراجعةُ عقد التأسيس'];
        $h = $this->phone($this->owner);
        $h->withHeaders(['Idempotency-Key' => 'g-1'])->postJson(self::B . '/entities/' . $this->e->id, $give)->assertStatus(428);
        $h->withHeaders(['Idempotency-Key' => 'c-1']);
        $this->code('action:law:give');
        $h->withHeaders(['Idempotency-Key' => 'g-1']);
        foreach ([1, 2] as $x) $h->postJson(self::B . '/entities/' . $this->e->id, $give)->assertOk();
        $this->assertSame(1, LegalEntityGrant::query()->where('user_id', $to->id)->count());
    }

    public function test_what_changed_after_it_was_shown_is_not_decided(): void
    {
        $l = LegalEntityCompany::query()->create(['legal_entity_id' => $this->e->id, 'company_id' => $this->sister->id, 'state' => 'proposed', 'created_by' => $this->person(self::WRITE)->id]);
        $u = $this->person(self::WRITE, [$this->co->id, $this->sister->id]);
        $h = $this->phone($u);
        $at = self::B . '/entities/' . $this->e->id;
        $seen = $h->getJson($at)->assertOk()->json('data.waiting.0.seen');
        $this->assertSame($this->seen($l), $seen);
        $this->sister->update(['reg_no' => '777']);
        $this->code('action:law:verify');
        $h->postJson($at, ['do' => 'verify', 'link' => $l->id, 'seen' => $seen])->assertStatus(422);
        $this->assertSame('proposed', $l->fresh()->state);
        // ومن اقترحه لا يتحقّق منه، ولا يُعطى بصمتَه
        $mine = $this->person(self::WRITE, [$this->co->id, $this->sister->id]);
        $l->update(['created_by' => $mine->id]);
        $w = $this->phone($mine)->getJson($at)->assertOk()->json('data.waiting.0');
        $this->assertNotNull($w['why_not']);
        $this->assertNull($w['seen']);

        $a = $this->minutes();
        $this->phone($this->secretary())->postJson(self::B . '/acts/' . $a->id, ['do' => 'ask'])->assertOk();
        $h = $this->phone($this->approver());
        $seen = $h->getJson(self::B . '/acts/' . $a->id)->json('data.waits.seen');
        GovernanceAct::query()->whereKey($a->id)->update(['resolution' => 'إقرارُ ميزانيةٍ أخرى', 'version' => $a->fresh()->version + 1]);
        $this->code('action:approvals:approve');
        $h->postJson(self::B . '/acts/' . $a->id, ['do' => 'approve', 'seen' => $seen])->assertStatus(422);
        $this->assertSame(GovernanceAct::DRAFT, $a->fresh()->status);
        $this->assertNotSame($seen, ActDesk::seen($a->fresh()));
    }

    public function test_who_writes_through_approvals_does_not_write_it_here(): void
    {
        $u = $this->person(self::WRITE);
        $h = $this->phone($u);
        $at = self::B . '/entities/' . $this->e->id;
        $h->getJson($at)->assertOk()->assertJsonPath('data.may.write', true);
        $this->hubSetting('approval.rules', 'companies:e');
        $h->getJson($at)->assertOk()->assertJsonPath('data.may.write', false)->assertJsonPath('data.adds', [])->assertJsonPath('data.linkable', []);
        $h->postJson($at, ['do' => 'save', 'how' => 'correct', 'reason' => 'خطأٌ في الاسم', 'name_ar' => 'غيرُه'])->assertForbidden();
        $h->postJson($at . '/fact', ['do' => 'new', 'key' => 'branch', 'value' => ['label' => 'فرع', 'country' => 'KW'], 'from' => '2024-01-01'])->assertForbidden();
        $h->getJson($at . '/edit')->assertForbidden();
        $h->getJson(self::B . '/entities/new')->assertForbidden();
        $h->postJson(self::B . '/entities', ['name_ar' => 'x', 'country' => 'KW'])->assertForbidden();
        $this->assertSame(1, LegalEntity::query()->count());
    }

    public function test_writing_from_another_company_finds_nothing(): void
    {
        $all = array_fill_keys(['cases', 'acts', 'letters', 'files', 'contracts'], ['v' => 1, 'a' => 1, 'e' => 1, 'approve' => 1, 'fieldsec' => 1]);
        $far = $this->person(self::WRITE + ['lawGrant' => 1, DocumentPolicy::PRIVILEGED => 1], [$this->sister->id], ['matrix' => $all]);
        $c = $this->lawsuit();
        $a = $this->minutes();
        $doc = $this->signed();
        $f = $this->fact($this->e, 'branch', ['label' => 'فرعُ السالمية', 'country' => 'KW']);
        $h = $this->phone($far);
        foreach ([['/entities/' . $this->e->id, ['do' => 'save', 'name_ar' => 'غيرُه']], ['/entities/' . $this->e->id, ['do' => 'give', 'user' => $far->id, 'purpose' => 'وصول']], ['/entities/' . $this->e->id . '/fact', ['do' => 'withdraw', 'fact' => $f->id, 'reason' => 'خطأ']],
            ['/companies/' . $this->co->id . '/fact', ['do' => 'new', 'key' => 'market', 'value' => ['country' => 'KW', 'stage' => 'present'], 'from' => '2024-01-01']], ['/cases/' . $c->id . '/cost', ['do' => 'add', 'kind' => 'توثيق', 'amount' => '5', 'currency' => 'د.ك', 'spent_on' => '2027-03-01']],
            ['/acts/' . $a->id, ['do' => 'ask']], ['/papers/document/' . $doc->id, ['do' => 'mark', 'reason' => 'مشورة']]] as [$url, $in]) $h->postJson(self::B . $url, $in)->assertNotFound();
        $this->assertNull($f->fresh()->withdrawn_at);
        $this->assertSame([0, 0, 1], [LegalCaseCost::query()->count(), Approval::query()->count(), LegalEntityFact::query()->count()]);
        $this->assertNull($doc->fresh()->privileged_at);
    }
}
