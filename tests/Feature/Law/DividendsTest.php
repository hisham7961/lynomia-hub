<?php

namespace Tests\Feature\Law;

use App\Models\FinDocument;
use App\Models\GovernanceAct;
use App\Models\LegalCaseCost;
use App\Models\LegalDividendPayment;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\Dividends;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\SpendPaper;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** الأرباحُ تُقسم على ملّاك يوم القرار كلِّهم أو لا تُقسم، ولا تُكتب دفعةٌ منها إلا على محضرٍ معتمدٍ له ورقتُه */
class DividendsTest extends TestCase
{
    use LawFixture;

    private LegalEntity $entity;

    private GovernanceAct $act;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->entity = $this->entity();
        $this->linked($this->entity, $this->co);
        $this->clerk = $this->secretary(role: ['matrix' => ['fin' => ['v' => 1]]]);
        $this->act = $this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك', 'minute_no' => '21']);
    }

    private function owner(string $name, string $share, string $from = '2024-01-01', ?string $to = null, array $more = []): LegalEntityFact
    {
        return $this->fact($this->entity, 'shareholder', ['name' => $name, 'percentage' => $share] + $more, $from, $to);
    }

    /** @return array<string, ?string> */
    private function dues(?User $u = null): array
    {
        return array_column(Dividends::of($u ?? $this->clerk, $this->act->fresh())['owners'], 'due', 'name');
    }

    /** @param array<string, mixed> $in */
    private function pay(array $in, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->clerk)->from(route('m.show', ['acts', $this->act->id]))->post(route('law.minute', $this->act->id), $in + ['do' => 'pay']);
    }

    /** @param array<string, mixed> $in */
    private function word(LegalEntityFact $to, string $amount, array $in = [], ?User $u = null)
    {
        return $this->pay($in + ['owner' => $to->id, 'amount' => $amount, 'paid_on' => '2027-03-05', 'reference' => 'TR-' . $amount], $u);
    }

    /** @param array<string, mixed> $a */
    private function paper(array $a = []): FinDocument
    {
        return FinDocument::create($a + ['doc_no' => 'P-' . (FinDocument::withTrashed()->count() + 1), 'kind' => 'دفعة صادرة', 'company_id' => $this->co->id, 'partner' => 'مالك', 'date' => '2027-03-04', 'total' => '250.000', 'paid' => null, 'currency' => 'KWD', 'state' => 'معتمدة']);
    }

    public function test_the_parts_add_up_to_what_was_distributed(): void
    {
        $parts = fn (string $total, int $places, array $shares) => array_map('strval', Dividends::parts(BigDecimal::of($total), $places, array_map(BigDecimal::of(...), $shares)));
        $this->assertSame(['600.000', '400.000'], $parts('1000', 3, ['60', '40']));
        $this->assertSame(['33.34', '33.33', '33.33'], $parts('100', 2, ['33.3334', '33.3333', '33.3333']));
        // ما بقي يذهب إلى من خسر بالتقريب أكثر، لا إلى الأول
        $this->assertSame(['0.500', '0.334', '0.167'], $parts('1.001', 3, ['50', '33.3333', '16.6667']));
        $this->assertSame(['0.01', '0.00', '0.00'], $parts('0.01', 2, ['34', '33', '33']));
        foreach ([['10000.001', 3, ['17.5', '17.5', '65']], ['999999999.99', 2, ['12.3456', '43.21', '44.4444']], ['7', 0, ['33.33', '33.33', '33.34']]] as [$total, $places, $shares]) {
            $sum = array_reduce($parts($total, $places, $shares), fn (BigDecimal $s, string $x) => $s->plus($x), BigDecimal::zero());
            $this->assertTrue($sum->isEqualTo($total), "$total ≠ $sum");
        }
    }

    public function test_it_is_divided_among_the_owners_of_that_day_or_not_at_all(): void
    {
        $why = fn (?User $u = null) => Dividends::of($u ?? $this->clerk, $this->act->fresh())['because'];
        $this->assertSame('no_owners', $why());
        $a = $this->owner('سالم الراشد', '60');
        $this->assertSame(['incomplete', ['سالم الراشد' => null]], [$why(), $this->dues()]);
        $this->owner('هدى الراشد', '30', to: '2027-02-28');
        $this->owner('بدر الراشد', '40', from: '2027-03-01');
        $this->owner('شريكٌ جديد', '40', from: '2027-03-05');   // بعد يوم القرار: لا نصيبَ له
        DB::table('legal_entity_facts')->where('id', $a->id)->update(['effective_to' => '2027-03-04']);
        $this->assertSame([null, ['سالم الراشد' => '600.000', 'بدر الراشد' => '400.000']], [$why(), $this->dues()]);
        $page = $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('600.000 د.ك')->assertSee('تُوزّع إن اعتُمد المحضر')->assertDontSee('شريكٌ جديد');
        $page->assertDontSee('name="owner"', false);
        // حقيقةٌ مقترحةٌ لا تدخل القسمة
        $this->fact($this->entity, 'shareholder', ['name' => 'مقترح', 'percentage' => '5'], '2024-01-01', null, 'proposed');
        $this->assertNull($why());
        $this->owner('زائد', '1', from: '2027-03-01', to: '2027-03-01');
        $this->assertSame('over', $why());
        DB::table('legal_entity_facts')->where('fact_key', 'shareholder')->update(['withdrawn_at' => now()]);
        $this->owner('ممتاز', '100', more: ['share_class' => 'ممتازة']);
        $this->owner('عادي', '100');
        $this->assertSame('classes', $why());
        $this->act->update(['decided_on' => null]);
        $this->assertSame('no_day', $why());
        $this->act->update(['decided_on' => '2027-03-01', 'amount' => null]);
        $this->assertSame('no_amount', $why());
        // ومحضرُ شركةٍ لم تُربط بكيان، ومن لا يصل إلى ملفِّ الكيان
        $this->act = $this->minutes(['company_id' => $this->sister->id, 'kind' => GovernanceAct::DIVIDEND, 'amount' => '10', 'currency' => 'د.ك', 'document_id' => null]);
        $this->assertSame('no_entity', $why($this->secretary(only: [$this->sister->id])));
        $this->linked($this->entity(), $this->sister);
        $this->assertSame('no_owners', $why($this->secretary(only: [$this->sister->id])));
        $keyOnly = $this->person(['v' => 1, 'lawPrivate' => 1], [$this->sister->id], ['matrix' => ['acts' => ['v' => 1, 'fieldsec' => 1]]]);
        $this->assertSame('hidden', $why($keyOnly));
        $this->actingAs($keyOnly)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('ملفُّ الكيان لا يظهر لحسابك');
    }

    public function test_nothing_is_written_as_paid_but_on_approved_minutes_with_their_paper(): void
    {
        $o = $this->owner('المالك الوحيد', '100');
        $this->word($o, '10')->assertSessionHasErrors('do');
        $this->approved($this->act);
        $this->word($o, '10')->assertSessionHasNoErrors()->assertRedirect(route('m.show', ['acts', $this->act->id]) . '#dividend');
        $doc = \App\Models\Document::query()->findOrFail($this->act->document_id);
        foreach ([['doc_status' => 'ملغى'], ['att_id' => null]] as $bad) {
            $was = array_intersect_key($doc->fresh()->getAttributes(), $bad);
            $doc->fresh()->update($bad);
            $this->word($o, '11')->assertSessionHasErrors('do');
            $doc->fresh()->update($was);
        }
        $doc->fresh()->delete();
        $this->word($o, '11')->assertSessionHasErrors('do');
        $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertDontSee('name="owner"', false);
        $doc->fresh()->restore();
        $this->word($o, '11')->assertSessionHasNoErrors();
        // ومحضرٌ لا يوزّع أرباحاً
        [$dividend, $this->act] = [$this->act, $this->approved($this->minutes(['minute_no' => '22']))];
        $this->word($o, '1')->assertSessionHasErrors('do');
        $this->act = $dividend;
        $this->assertSame(2, LegalDividendPayment::count());
        // ولا يُلغى المحضرُ وعليه دفعة
        $this->actingAs($this->clerk)->post(route('law.minute', $this->act->id), ['do' => 'cancel', 'reason' => 'كُتب على شركةٍ أخرى خطأً'])->assertSessionHasErrors('reason');
    }

    public function test_no_owner_is_paid_more_than_their_part_nor_twice_for_one_payment(): void
    {
        [$a, $b] = [$this->owner('سالم الراشد', '75'), $this->owner('هدى الراشد', '25')];
        $this->approved($this->act);
        $this->word($b, '250.001')->assertSessionHasErrors(['amount' => 'هذا أكثرُ ممّا بقي له: 250.000 د.ك.']);
        $this->word($b, '200', ['reference' => 'TR-1'])->assertSessionHasNoErrors();
        $this->word($b, '200', ['reference' => 'tr-1'])->assertSessionHasErrors();
        $this->word($b, '10', ['reference' => 'TR-1'])->assertSessionHasNoErrors();
        $this->word($b, '10', ['reference' => 'TR-1'])->assertSessionHasErrors('reference');
        $this->word($b, '10', ['reference' => 'TR-1', 'paid_on' => '2027-03-06'])->assertSessionHasNoErrors();
        $this->word($b, '30.001')->assertSessionHasErrors(['amount' => 'هذا أكثرُ ممّا بقي له: 30.000 د.ك.']);
        foreach (['', '0', '-5', '1,000', '1.0001', 'مئة'] as $bad) $this->word($a, $bad)->assertSessionHasErrors('amount');
        foreach (['', '2027-02-28', '2027-03-11', '2027-13-01'] as $bad) $this->word($a, '1', ['paid_on' => $bad])->assertSessionHasErrors('paid_on');
        $this->word($a, '1', ['reference' => ''])->assertSessionHasErrors('reference');
        $this->pay(['owner' => 'لا أحد', 'amount' => '1', 'paid_on' => '2027-03-05', 'reference' => 'x'])->assertSessionHasErrors('owner');
        $r = Dividends::of($this->clerk, $this->act->fresh());
        $this->assertSame([['سالم الراشد', '750.000', '0', '750.000'], ['هدى الراشد', '250.000', '220.000', '30.000']], array_map(fn (array $o) => [$o['name'], $o['due'], $o['paid'], $o['left']], $r['owners']));
        $this->assertSame('780.000', $r['left']);
        $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('780.000 د.ك')->assertSee('ولم يُكتب أنه دُفع له شيء')->assertSee('30.000 د.ك')->assertSee('TR-1');
        // وما أُزيل خرج من الحساب وبقي بسببه
        $line = LegalDividendPayment::orderBy('amount')->orderBy('paid_on')->orderByDesc('id')->get()->last();
        $this->pay(['do' => 'unpay', 'line' => $line->id, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->pay(['do' => 'unpay', 'line' => $line->id, 'reason' => 'كُتبت لغير صاحبها'])->assertSessionHasNoErrors();
        $this->pay(['do' => 'unpay', 'line' => $line->id, 'reason' => 'كُتبت لغير صاحبها'])->assertSessionHasErrors('line');
        $this->assertSame('كُتبت لغير صاحبها', $line->fresh()->removed_reason);
        $this->word($b, '200', ['reference' => 'TR-1'])->assertSessionHasNoErrors();
    }

    public function test_where_no_part_is_known_the_whole_is_still_the_limit(): void
    {
        $a = $this->owner('سالم الراشد', '60');
        $this->approved($this->act);
        $this->word($a, '900')->assertSessionHasNoErrors();
        $this->word($a, '100.001')->assertSessionHasErrors(['amount' => 'هذا أكثرُ ممّا بقي من الأرباح الموزَّعة: 100.000 د.ك.']);
        $this->word($a, '100')->assertSessionHasNoErrors();
        $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('لا يُعرف كلُّ ملّاك الكيان في ذلك اليوم')->assertSee('كُتب أنه دُفع له')->assertSee('1,000.000 د.ك');
    }

    public function test_a_paper_gives_its_own_amount_and_belongs_to_one_thing(): void
    {
        [$a, $b] = [$this->owner('سالم الراشد', '75'), $this->owner('هدى الراشد', '25')];
        $this->approved($this->act);
        $d = $this->paper();
        $this->assertArrayHasKey((string) $d->id, Dividends::documents($this->clerk, $this->act));
        $this->pay(['owner' => $b->id, 'document' => $d->id])->assertSessionHasNoErrors();
        $this->assertNull(LegalDividendPayment::firstOrFail()->amount);
        $this->assertArrayNotHasKey((string) $d->id, Dividends::documents($this->clerk, $this->act));
        $this->pay(['owner' => $a->id, 'document' => $d->id])->assertSessionHasErrors('document');
        // ما لم يُدفع منه بعدُ يحجز نصيبَه ولا يُعدّ مدفوعاً
        $part = $this->paper(['kind' => 'مصروف', 'total' => '700', 'paid' => '100', 'state' => 'مدفوعة جزئياً']);
        $this->pay(['owner' => $a->id, 'document' => $part->id])->assertSessionHasNoErrors();
        $this->word($a, '50.001')->assertSessionHasErrors('amount');
        $r = Dividends::of($this->clerk, $this->act->fresh());
        $this->assertSame([['100.000', '600.000', '650.000'], ['250.000', '0.000', '0.000']], array_map(fn (array $o) => [$o['paid'], $o['owed'], $o['left']], $r['owners']));
        $this->assertSame('650.000', $r['left']);
        // وما لا يصلح لا يُعرض ولا يُقبل، ولو للمالك
        foreach (['شركةٌ أخرى' => ['company_id' => $this->sister->id], 'عملةٌ أخرى' => ['currency' => 'دولار'], 'قبضٌ لا صرف' => ['kind' => 'دفعة واردة'], 'ملغاة' => ['state' => 'ملغاة']] as $x => $bad) {
            $id = $this->paper($bad + ['total' => '1'])->id;
            $this->assertArrayNotHasKey((string) $id, Dividends::documents($this->owner, $this->act), $x);
            $this->pay(['owner' => $a->id, 'document' => $id], $this->owner)->assertSessionHasErrors('document');
        }
        $before = $this->paper(['date' => '2027-02-28', 'total' => '1']);
        $this->assertArrayNotHasKey((string) $before->id, Dividends::documents($this->clerk, $this->act));
        $this->pay(['owner' => $a->id, 'document' => $before->id])->assertSessionHasErrors(['document' => 'المستندُ قبل يوم القرار (2027-03-01).']);
        $this->assertArrayHasKey((string) $this->paper(['date' => '2027-03-01', 'total' => '1'])->id, Dividends::documents($this->clerk, $this->act));
        $this->pay(['owner' => $a->id, 'document' => $this->paper(['total' => '50.001'])->id])->assertSessionHasErrors('document');
        // ومستندُ كلفةٍ لقضيةٍ ليس دفعةً من أرباح، ولا العكس
        $case = $this->lawsuit();
        $cost = $this->paper(['total' => '2']);
        LegalCaseCost::create(['legal_case_id' => $case->id, 'kind' => 'أخرى', 'fin_document_id' => $cost->id, 'live_key' => $cost->id]);
        $this->assertArrayNotHasKey((string) $cost->id, Dividends::documents($this->clerk, $this->act));
        $this->pay(['owner' => $a->id, 'document' => $cost->id])->assertSessionHasErrors(['document' => 'هذا المستندُ مكتوبٌ كلفةً لقضيةٍ من قبل.']);
        $this->assertSame('هذا المستندُ مكتوبٌ دفعةً من أرباحٍ من قبل.', SpendPaper::taken((string) $d->id));
        $this->assertArrayNotHasKey((string) $d->id, SpendPaper::offered($this->owner, (string) $this->co->id));
        // ومستندٌ أُلغي بعد ربطه لا يُحسب، ويُقال لماذا
        $d->update(['state' => 'ملغاة']);
        $this->assertSame('900.000', Dividends::of($this->clerk, $this->act->fresh())['left']);
        $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('المستندُ «ملغاة»، فلا يُحسب.');
        $this->expectException(QueryException::class);
        LegalDividendPayment::create(['legal_act_id' => $this->act->id, 'holding_id' => $a->id, 'fin_document_id' => $part->id, 'live_key' => $part->id]);
    }

    public function test_the_currency_is_asked_before_the_ceiling_of_the_list(): void
    {
        $this->approved($this->act);
        $mine = $this->paper(['date' => '2027-03-02', 'currency' => 'د.ك']);
        FinDocument::insert(array_map(fn (int $i) => ['id' => (string) \Illuminate\Support\Str::uuid(), 'doc_no' => "U-$i", 'kind' => 'مصروف', 'company_id' => $this->co->id, 'date' => '2027-03-09', 'total' => '1', 'currency' => 'دولار', 'state' => 'معتمدة', 'created_at' => now(), 'updated_at' => now()], range(1, SpendPaper::OFFERED)));
        $this->assertSame([(string) $mine->id], array_keys(Dividends::documents($this->clerk, $this->act)));
    }

    public function test_who_cannot_open_a_paper_is_not_told_what_is_left(): void
    {
        [$a, $b] = [$this->owner('سالم الراشد', '75'), $this->owner('هدى الراشد', '25')];
        $this->approved($this->act);
        $this->pay(['owner' => $b->id, 'document' => $this->paper(['total' => '137.250'])->id])->assertSessionHasNoErrors();
        $this->word($a, '40')->assertSessionHasNoErrors();
        $blind = $this->secretary();
        $r = Dividends::of($blind, $this->act->fresh());
        $this->assertSame([1, null, ['40.000', null]], [$r['unseen'], $r['left'], array_column($r['owners'], 'paid')]);
        $page = (string) $this->actingAs($blind)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('دفعة واحدة من مستندٍ لا يظهر لحسابك')->assertDontSee('P-1')->getContent();
        foreach (['137.250', '112.750', '822.750'] as $n) $this->assertMaskedValueAbsent($page, $n);
        // ولا يكتب عليه، فلا يُستنتج ما بقي بالتجربة
        $this->word($a, '1', [], $blind)->assertSessionHasErrors('do');
        $this->word($b, '200', [], $blind)->assertSessionHasErrors('do');
        // ومن حُجبت عنه المبالغُ لا يرى منها شيئاً ولا يكتبها
        $bare = $this->secretary(['v' => 1, 'e' => 1]);
        $page = (string) $this->actingAs($bare)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('المبالغُ تظهر لمن يحمل «الحقول الحسّاسة» على المحاضر')->assertDontSee('سالم الراشد')->getContent();
        foreach (['1,000.000', '750.000', '40.000'] as $n) $this->assertMaskedValueAbsent($page, $n);
        $this->word($a, '1', [], $bare)->assertForbidden();
        // ومن لا يعدّل المحاضر، ومن تمرّ تعديلاتُه بالموافقات
        $this->word($a, '1', [], $this->secretary(['v' => 1, 'fieldsec' => 1]))->assertForbidden();
        $this->hubSetting('approval.rules', 'acts:e');
        $this->word($a, '1')->assertForbidden();
        $this->pay(['do' => 'unpay', 'line' => LegalDividendPayment::orderBy('id')->firstOrFail()->id, 'reason' => 'كُتبت خطأً'])->assertForbidden();
    }

    public function test_a_corrected_holding_keeps_what_was_paid_to_it(): void
    {
        [$a, $b] = [$this->owner('سالم الراشد', '75'), $this->owner('هدى', '25')];
        $this->approved($this->act);
        $this->word($b, '250')->assertSessionHasNoErrors();
        $new = FactBook::record($this->owner, $this->entity, 'shareholder', ['name' => 'هدى الراشد', 'percentage' => '25'], ['from' => '2024-01-01', 'reason' => 'الاسمُ ناقص'], $b->id, true, 'الاسمُ ناقص');
        $r = Dividends::of($this->clerk, $this->act->fresh());
        $this->assertSame([['سالم الراشد', '0'], ['هدى الراشد', '250.000']], array_map(fn (array $o) => [$o['name'], $o['paid']], $r['owners']));
        $this->assertSame([(string) $new->id, 'هدى الراشد'], [$r['lines'][0]['holding'], $r['lines'][0]['name']]);
        // ومن سُحبت حصّتُه من ذلك اليوم تبقى دفعتُه مكتوبةً باسمه، وتُقال
        FactBook::withdraw($this->owner, $this->entity, (string) $new->id, 'لم تكن مالكة');
        $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('هدى الراشد')->assertSee('لا يُعرف لمن هي</b> من ملّاك يوم القرار كما هم مكتوبون الآن', false);
        $this->assertNotNull($a);
    }

    public function test_a_payment_leaves_its_trace_without_amounts_or_names(): void
    {
        $o = $this->owner('سالم الراشد', '100');
        $this->approved($this->act);
        $this->word($o, '310.500')->assertSessionHasNoErrors();
        $log = DB::table('audits')->where('action', Dividends::AUDIT)->orderBy('id')->get();
        $this->assertCount(1, $log);
        $said = json_encode($log[0], JSON_UNESCAPED_UNICODE);
        $this->assertSame(['acts', (string) $this->act->id, (string) $this->co->id], [$log[0]->module, $log[0]->record_id, $log[0]->company_id]);
        $this->assertMaskedValueAbsent($said, '310.5');
        $this->assertStringNotContainsString('سالم', $said);
    }
}
