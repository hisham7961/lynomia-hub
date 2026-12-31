<?php

namespace Tests\Feature\Law;

use App\Models\GovernanceAct;
use App\Models\LegalDividendPayment;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\Dividends;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\SpendPaper;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** الدفعةُ تتبع صاحبَها بحصّته أو كيانه أو رقم هويّته، ولا تتبعه باسمه أبداً. وما لا يُعرف صاحبُه يُقال ويوقف ما بعده حتى يقول شخصٌ لمن هو */
class PayeeTest extends TestCase
{
    use LawFixture;

    private const ID = '285010112345';

    private const OTHER = '290050554321';

    private LegalEntity $entity;

    private GovernanceAct $act;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->linked($this->entity = $this->entity(), $this->co);
        $this->clerk = $this->secretary();
        $this->act = $this->approved($this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']));
    }

    /** @param array<string, string> $more */
    private function owns(string $name, string $share, array $more = [], string $from = '2024-01-01'): LegalEntityFact
    {
        return $this->fact($this->entity, 'shareholder', ['name' => $name, 'percentage' => $share] + $more, $from);
    }

    /** @param array<string, string> $value */
    private function rewrite(LegalEntityFact $f, array $value, string $from, bool $correction = false): LegalEntityFact
    {
        return FactBook::record($this->owner, $this->entity, 'shareholder', $value, ['from' => $from], (string) $f->id, $correction, 'كما في السجل التجاريّ');
    }

    private function pay(string $to, string $amount)
    {
        return $this->actingAs($this->clerk)->from('/')->post(route('law.minute', $this->act->id), ['do' => 'pay', 'owner' => $to, 'amount' => $amount, 'paid_on' => '2027-03-05', 'reference' => 'TR-' . $amount]);
    }

    private function tell(string $to, string $why = 'صورةُ التحويل باسمه', ?User $by = null)
    {
        return $this->confirmed($by ?? $this->clerk)->from('/')->post(route('law.minute', $this->act->id), ['do' => 'whose', 'line' => LegalDividendPayment::query()->sole()->id, 'to' => $to, 'reason' => $why]);
    }

    /** @return array<string, mixed> */
    private function now(): array
    {
        return Dividends::of($this->clerk, $this->act->fresh());
    }

    /** @return array<string, ?string> المالكُ ⇒ ما دُفع له */
    private function paid(): array
    {
        return array_column($this->now()['owners'], 'paid', 'id');
    }

    /** لا صاحبَ لها: تُقال بمبلغها، ولا تُكتب بعدها دفعة */
    private function assertStray(string $amount, string $to): void
    {
        $now = $this->now();
        $this->assertSame([1, $amount, false], [$now['stray'], $now['astray'], $now['payable']]);
        foreach ($now['owners'] as $o) $this->assertSame('0', $o['paid']);
        $this->pay($to, '1')->assertSessionHasErrors('do');
        $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee(SpendPaper::say($amount, 'د.ك'))->assertSee('ولا يُعرف لمن هي من ملّاك يوم القرار')->assertSee('قل لمن هي')->assertDontSee('name="owner"', false);
    }

    public function test_two_owners_of_one_name_are_two_each_with_a_limit_and_payments(): void
    {
        $a = $this->owns('محمد العلي', '60');
        $b = $this->owns('محمد العلي', '40', [], '2025-01-01');
        $this->assertSame([(string) $a->id => '600.000', (string) $b->id => '400.000'], array_column($this->now()['owners'], 'due', 'id'));
        $this->pay((string) $b->id, '401')->assertSessionHasErrors('amount');
        $this->pay((string) $b->id, '400')->assertSessionHasNoErrors();
        $this->assertSame([(string) $a->id => '0', (string) $b->id => '400.000'], $this->paid());
        $this->pay((string) $b->id, '1')->assertSessionHasErrors('amount');
        $this->pay((string) $a->id, '600')->assertSessionHasNoErrors();
        $this->assertSame([(string) $a->id => '600.000', (string) $b->id => '400.000'], $this->paid());
        $this->assertSame(2, count(array_unique(array_column($this->now()['owners'], 'mark'))));
        // وتُسحب حصّةُ أحدهما: لا تنتقل دفعتُه إلى سميّه
        FactBook::withdraw($this->owner, $this->entity, (string) $b->id, 'لم يكن مالكاً');
        $this->assertSame([(string) $a->id => '600.000'], $this->paid());
        $this->assertSame([1, '400.000'], [$this->now()['stray'], $this->now()['astray']]);
    }

    public function test_an_owner_renamed_before_the_day_without_a_number_waits_for_a_person_to_say_it(): void
    {
        $was = $this->owns('شركة النور', '100');
        $this->pay((string) $was->id, '700')->assertSessionHasNoErrors();
        $new = $this->rewrite($was, ['name' => 'شركة النور القابضة', 'percentage' => '100'], '2026-06-01');
        $this->assertStray('700.000', (string) $new->id);
        $this->tell((string) $new->id)->assertSessionHasNoErrors();
        $this->assertSame([(string) $new->id => '700.000'], $this->paid());
        $this->pay((string) $new->id, '301')->assertSessionHasErrors('amount');
        $this->pay((string) $new->id, '300')->assertSessionHasNoErrors();
        // وما قيل يتبع الحصّةَ إن صُحّحت بعده
        $again = $this->rewrite($new, ['name' => 'شركة النور القابضة ش.م.ك', 'percentage' => '100'], '2026-06-01', true);
        $this->assertSame([(string) $again->id => '1000.000'], $this->paid());
    }

    public function test_what_a_person_said_stands_over_the_name_but_not_over_the_number(): void
    {
        $was = $this->owns('محمد العلي', '100');
        $this->pay((string) $was->id, '1000')->assertSessionHasNoErrors();
        $new = $this->rewrite($was, ['name' => 'محمد العلي', 'percentage' => '100'], '2026-06-01');
        // تبعت الحصّةَ باسمها: تُحسب له، وتقول الصفحةُ إن لا رقمَ يُثبتها
        $this->assertSame([(string) $new->id => '1000.000'], $this->paid());
        $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('وليس عليها رقمُ هويّةٍ يُثبت أنها له')->assertSee('قل لمن هي');
        $this->tell(Dividends::NONE)->assertSessionHasNoErrors();
        $this->assertSame([(string) $new->id => '0'], $this->paid());
        // وتغييرٌ بعدها بالاسم نفسِه لا يعيدها إليه، ويُصحَّح القولُ بقولٍ بعده
        $again = $this->rewrite($new, ['name' => 'محمد العلي', 'percentage' => '100'], '2026-07-01');
        $this->assertSame([(string) $again->id => '0'], $this->paid());
        $this->tell((string) $again->id)->assertSessionHasNoErrors();
        $this->assertSame([(string) $again->id => '1000.000'], $this->paid());
    }

    public function test_a_renamed_owner_is_followed_by_number_or_entity(): void
    {
        $holder = $this->entity(['name_ar' => 'القابضة', 'registration_no' => '99']);
        $a = $this->owns('بدر', '60', ['identifier' => self::ID]);
        $b = $this->owns('القابضة', '40', ['holder_entity_id' => (string) $holder->id]);
        $this->pay((string) $a->id, '600')->assertSessionHasNoErrors();
        $this->pay((string) $b->id, '400')->assertSessionHasNoErrors();
        $c = $this->rewrite($a, ['name' => 'بدر الراشد', 'percentage' => '60', 'identifier' => self::ID], '2026-06-01');
        $d = $this->rewrite($b, ['name' => 'مجموعةُ القابضة', 'percentage' => '40', 'holder_entity_id' => (string) $holder->id], '2026-06-01');
        $this->assertSame([(string) $c->id => '600.000', (string) $d->id => '400.000'], $this->paid());
        $this->assertSame(0, $this->now()['stray']);
    }

    public function test_the_sale_of_the_whole_share_neither_pays_the_buyer_for_the_seller_nor_blocks_for_good(): void
    {
        $was = $this->owns('سالم', '100', ['identifier' => self::ID]);
        $this->pay((string) $was->id, '1000')->assertSessionHasNoErrors();
        $buyer = $this->rewrite($was, ['name' => 'هدى', 'percentage' => '100', 'identifier' => self::OTHER], '2026-06-01');
        $this->assertStray('1000.000', (string) $buyer->id);
        $this->tell(Dividends::NONE, 'قبضها البائعُ قبل أن يُعرف البيع')->assertSessionHasNoErrors();
        $now = $this->now();
        $this->assertSame([0, true, '1000.000', '0.000'], [$now['stray'], $now['payable'], $now['left'], (string) BigDecimal::of($now['over'])->toScale(3)]);
        $this->pay((string) $buyer->id, '1001')->assertSessionHasErrors('amount');
        $this->pay((string) $buyer->id, '1000')->assertSessionHasNoErrors();
        $this->pay((string) $buyer->id, '1')->assertSessionHasErrors('amount');
        $this->assertSame([(string) $buyer->id => '1000.000'], $this->paid());
        // ويُقال إن ما دُفع زاد عمّا وُزّع
        $this->assertSame('1000.000', $this->now()['over']);
    }

    public function test_a_sale_after_the_day_changes_nothing(): void
    {
        $was = $this->owns('سالم', '100');
        $this->pay((string) $was->id, '400')->assertSessionHasNoErrors();
        $this->rewrite($was, ['name' => 'هدى', 'percentage' => '100'], '2027-03-06');
        $this->assertSame([(string) $was->id => '400.000'], $this->paid());
        $this->pay((string) $was->id, '601')->assertSessionHasErrors('amount');
        $this->pay((string) $was->id, '600')->assertSessionHasNoErrors();
    }

    public function test_a_number_added_later_does_not_move_a_payment(): void
    {
        $a = $this->owns('محمد العلي', '50');
        $b = $this->owns('محمد العلي', '50', [], '2025-01-01');
        $this->pay((string) $a->id, '500')->assertSessionHasNoErrors();
        // رقمٌ كُتب على سميّه لا ينقل إليه دفعةً لم تحمل رقماً
        $c = $this->rewrite($b, ['name' => 'محمد العلي', 'percentage' => '50', 'identifier' => self::ID], '2025-01-01', true);
        $this->assertEquals([(string) $a->id => '500.000', (string) $c->id => '0'], $this->paid());
        // ورقمٌ كُتب على حصّته هو يبقيها له
        $d = $this->rewrite($a, ['name' => 'محمد العلي', 'percentage' => '50', 'identifier' => self::OTHER], '2024-01-01', true);
        $this->assertEquals([(string) $d->id => '500.000', (string) $c->id => '0'], $this->paid());
        FactBook::withdraw($this->owner, $this->entity, (string) $d->id, 'كُتبت خطأً');
        $this->assertSame([[(string) $c->id => '0'], 1], [$this->paid(), $this->now()['stray']]);
    }

    public function test_a_holding_withdrawn_and_written_again_is_followed_only_by_its_number(): void
    {
        foreach ([[['identifier' => self::ID], 0, '250.000'], [[], 1, '0']] as [$id, $stray, $paid]) {
            LegalDividendPayment::query()->delete();
            LegalEntityFact::query()->where('fact_key', 'shareholder')->delete();
            $was = $this->owns('سالم الراشد', '100', $id);
            $this->pay((string) $was->id, '250')->assertSessionHasNoErrors();
            FactBook::withdraw($this->owner, $this->entity, (string) $was->id, 'كُتبت على غير ورقتها');
            $new = $this->owns('سالم الراشد', '100', $id);
            $this->assertSame([$stray, [(string) $new->id => $paid]], [$this->now()['stray'], $this->paid()]);
        }
    }

    public function test_a_redated_holding_keeps_its_payment(): void
    {
        $was = $this->owns('سالم الراشد', '50');
        $huda = $this->owns('هدى الراشد', '50');
        $more = $this->rewrite($was, ['name' => 'سالم الراشد', 'percentage' => '50'], '2026-01-01');
        $this->pay((string) $more->id, '500')->assertSessionHasNoErrors();
        // صُحّح يومُ التغيير فصار بعد القرار: صاحبُها على ما قبله
        $this->rewrite($more, ['name' => 'سالم الراشد', 'percentage' => '50'], '2027-03-05', true);
        $this->assertSame(0, $this->now()['stray']);
        $this->assertEqualsCanonicalizing(['500.000', '0'], array_values($this->paid()));
        $this->assertSame('0', $this->paid()[(string) $huda->id]);
    }

    public function test_who_says_whose_it_was_gives_a_reason_confirms_who_they_are_and_leaves_a_trace(): void
    {
        $was = $this->owns('سالم', '60');
        $huda = $this->owns('هدى', '40');
        $this->pay((string) $was->id, '100')->assertSessionHasNoErrors();
        // معروفٌ لمن هي: لا تُنقل
        $this->tell((string) $huda->id)->assertSessionHasErrors('line');
        $new = $this->rewrite($was, ['name' => 'بدر', 'percentage' => '60'], '2026-06-01');
        $line = LegalDividendPayment::query()->sole();
        $said = fn () => $line->fresh()->said_at !== null;
        $in = ['do' => 'whose', 'line' => $line->id, 'to' => (string) $new->id, 'reason' => 'صورةُ التحويل'];
        // الحقُّ أولاً، ثم «من أنت»، ثم الكتابة: على الشاشة وفي الهاتف
        $reader = $this->secretary(['v' => 1, 'fieldsec' => 1]);
        $this->confirmed($reader)->post(route('law.minute', $this->act->id), $in)->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->clerk)->post(route('law.minute', $this->act->id), $in)->assertRedirect();
        $this->assertFalse($said());
        $this->tell((string) $new->id, 'نعم')->assertSessionHasErrors('reason');
        $this->tell('غيرُ موجود')->assertSessionHasErrors('to');
        $this->assertFalse($said());
        app('auth')->forgetGuards();
        $at = '/api/mobile/v1/ops/law/acts/' . $this->act->id;
        $this->phone($reader)->postJson($at, $in)->assertForbidden();
        $this->phone($this->clerk)->postJson($at, $in)->assertStatus(428)->assertJsonPath('details.purpose', 'action:law:whose');
        $this->assertFalse($said());
        app('auth')->forgetGuards();
        $this->flushHeaders();
        $this->tell((string) $new->id, 'صورةُ التحويل باسم بدر')->assertSessionHasNoErrors();
        $line->refresh();
        $this->assertSame([(string) $new->id, (string) $this->clerk->id, 'صورةُ التحويل باسم بدر', (string) $was->id], [$line->said_holding_id, $line->said_by, $line->said_reason, $line->holding_id]);
        $log = DB::table('audits')->where('action', Dividends::AUDIT)->orderByDesc('id')->first();
        $this->assertSame([(string) $this->clerk->id, 'صورةُ التحويل باسم بدر'], [$log->user_id, $log->reason]);
        $this->assertStringNotContainsString('100.000', (string) json_encode($log));
        // ويُصحَّح القولُ بقولٍ آخر، ولا يُكتب القولُ نفسُه مرّتين
        $this->tell((string) $new->id)->assertSessionHasErrors('to');
        $this->tell((string) $huda->id, 'التحويلُ لهدى لا لبدر')->assertSessionHasNoErrors();
        $this->assertSame([(string) $new->id => '0', (string) $huda->id => '100.000'], $this->paid());
        $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('التحويلُ لهدى لا لبدر')->assertSee('صحّح لمن هي');
    }

    public function test_the_phone_reads_what_no_owner_is_known_for(): void
    {
        $was = $this->owns('سالم', '100');
        $this->pay((string) $was->id, '100')->assertSessionHasNoErrors();
        $this->rewrite($was, ['name' => 'بدر', 'percentage' => '100'], '2026-06-01');
        app('auth')->forgetGuards();
        $d = $this->phone($this->clerk)->getJson('/api/mobile/v1/ops/law/acts/' . $this->act->id)->assertOk()->json('data.dividend');
        $this->assertSame(['100.000', true, null], [$d['unattached'], $d['payments'][0]['unattached'], $d['payments'][0]['owner_id']]);
    }

    public function test_the_number_it_was_paid_to_is_kept_sealed(): void
    {
        $was = $this->owns('سالم', '100', ['identifier' => self::ID]);
        $this->pay((string) $was->id, '100')->assertSessionHasNoErrors();
        $raw = (string) DB::table('legal_dividend_payments')->value('paid_identifier');
        $this->assertStringNotContainsString(self::ID, $raw);
        $this->assertSame(self::ID, LegalDividendPayment::query()->sole()->numbered());
    }

    public function test_before_the_columns_come_payments_are_written_and_followed_by_their_holding(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('تغييرُ الجدول في MySQL يُنهي معاملةَ الاختبار');
        $m = require database_path('migrations/2027_01_11_000102_keep_whom_a_dividend_was_paid_to.php');
        Schema::table('legal_dividend_payments', fn ($t) => $t->dropColumn(['paid_entity_id', 'paid_identifier', 'said_holding_id', 'said_by', 'said_at', 'said_reason']));
        try {
            $was = $this->owns('سالم', '100', ['identifier' => self::ID]);
            $this->pay((string) $was->id, '100')->assertSessionHasNoErrors();
            $new = $this->rewrite($was, ['name' => 'سالم الراشد', 'percentage' => '100', 'identifier' => self::ID], '2026-06-01');
            $this->assertSame([(string) $new->id => '100.000'], $this->paid());
            $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk();
        } finally {
            $m->up();
        }
    }
}
