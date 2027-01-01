<?php

namespace Tests\Feature\Law;

use App\Models\FinDocument;
use App\Models\LegalCase;
use App\Models\LegalCaseCost;
use App\Models\User;
use App\Support\Law\CaseCosts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** كلفةُ القضية: من مستندها، أو ممّا دُفع بلا مستند، وكلُّ كلفةٍ مرّةً واحدة */
class CaseCostsTest extends TestCase
{
    use LawFixture;

    private LegalCase $case;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->case = $this->lawsuit();
    }

    private function clerk(array $cases = ['v' => 1, 'e' => 1, 'fieldsec' => 1], array $fin = ['v' => 1], array $role = []): User
    {
        return $this->person(['v' => 1], null, ['matrix' => ['cases' => $cases, 'fin' => $fin]] + $role);
    }

    /** @param array<string, mixed> $a */
    private function paper(array $a = []): FinDocument
    {
        return FinDocument::create($a + ['doc_no' => 'P-' . (FinDocument::withTrashed()->count() + 1), 'kind' => 'فاتورة مشتريات', 'company_id' => $this->co->id, 'partner' => 'مكتب المحاماة', 'date' => '2027-03-01', 'total' => '1200.000', 'paid' => '700.000', 'currency' => 'د.ك', 'state' => 'مدفوعة جزئياً']);
    }

    /** @param array<string, mixed> $in */
    private function write(User $u, array $in)
    {
        return $this->actingAs($u)->from(route('m.show', ['cases', $this->case->id]))->post(route('law.case.cost', $this->case->id), $in + ['do' => 'add', 'kind' => 'أتعاب مستشار']);
    }

    public function test_the_amount_is_the_papers_and_follows_it(): void
    {
        $d = $this->paper();
        $u = $this->clerk();
        $this->write($u, ['document' => $d->id])->assertSessionHasNoErrors();
        $this->assertNull(LegalCaseCost::firstOrFail()->amount);
        $this->assertSame(['د.ك' => ['paid' => '700.000', 'owed' => '500.000']], CaseCosts::of($u, $this->case)['totals']);
        $this->get(route('m.show', ['cases', $this->case->id]))->assertOk()->assertSee('700.000')->assertSee('500.000')->assertSee('مستحقّةٌ لم تُدفع بعد')->assertSee('P-1');
        $d->update(['paid' => '1200.000', 'state' => 'مدفوعة']);
        $this->assertSame(['د.ك' => ['paid' => '1200.000', 'owed' => '0.000']], CaseCosts::of($u, $this->case)['totals']);
        // ومستندٌ أُلغي أو حُذف لا يُحسب، ويُقال لماذا
        $d->update(['paid' => null, 'state' => 'ملغاة']);
        $r = CaseCosts::of($u, $this->case);
        $this->assertSame([[], 1], [$r['totals'], $r['void']]);
        $this->get(route('m.show', ['cases', $this->case->id]))->assertSee('المستندُ «ملغاة»، فلا يُحسب.');
        $d->fresh()->delete();
        $this->assertSame('المستندُ محذوف، فلا يُحسب.', CaseCosts::of($u, $this->case)['lines'][0]['why']);
    }

    public function test_currencies_stand_apart_and_what_is_owed_is_not_what_was_paid(): void
    {
        $u = $this->clerk();
        $this->write($u, ['document' => $this->paper()->id]);
        $this->write($u, ['document' => $this->paper(['currency' => 'KWD', 'total' => '50.000', 'paid' => null, 'state' => 'معتمدة'])->id]);
        $this->write($u, ['amount' => '90.25', 'currency' => 'ريال', 'spent_on' => '2027-03-02']);
        $this->write($u, ['document' => $this->paper(['currency' => 'دولار', 'kind' => 'دفعة صادرة', 'total' => '30', 'paid' => null, 'state' => 'معتمدة'])->id]);
        $this->assertSame(['د.ك' => ['paid' => '700.000', 'owed' => '550.000'], 'دولار' => ['paid' => '30.000', 'owed' => '0.000'], 'ريال' => ['paid' => '90.250', 'owed' => '0.000']], $this->sorted(CaseCosts::of($u, $this->case)['totals']));
    }

    public function test_who_cannot_open_the_paper_is_not_told_its_amount(): void
    {
        $this->write($this->clerk(), ['document' => $this->paper()->id]);
        $this->write($this->clerk(), ['amount' => '15', 'currency' => 'د.ك', 'spent_on' => '2027-03-02', 'kind' => 'ترجمة']);
        foreach ([$this->clerk(fin: []), $this->clerk(role: ['field_rules' => ['fin' => ['total' => 'hide']]]), $this->clerk(fin: ['v' => 1], role: ['field_rules' => ['fin' => ['currency' => 'hide']]])] as $u) {
            $r = CaseCosts::of($u, $this->case);
            $this->assertSame([['د.ك' => ['paid' => '15.000', 'owed' => '0']], 1], [array_map(fn ($t) => ['paid' => $t['paid'], 'owed' => '0'], $r['totals']), $r['unseen']]);
            $page = $this->actingAs($u)->get(route('m.show', ['cases', $this->case->id]))->assertOk()->assertSee('ولا يدخل في هذا مستند واحد لا يظهر لحسابك')->assertDontSee('P-1');
            foreach (['700.000', '1,200', '1200.000'] as $n) $this->assertMaskedValueAbsent((string) $page->getContent(), $n);
            // ولا يُستنتج بالتجربة: مبلغٌ يساوي المحجوبَ يمرّ كغيره
            $this->write($u, ['amount' => '1200', 'currency' => 'د.ك', 'spent_on' => '2027-03-02', 'kind' => 'توثيق'])->assertSessionHasNoErrors();
            LegalCaseCost::where('kind', 'توثيق')->delete();
        }
        // ومستندٌ صار لشركةٍ ليست له لا يُقال عنه شيء، ولا يُكتب من معرّفه. والمالكُ يُقال له ما فيه
        $this->actingAs($this->owner);   // من تحدّه شركةٌ لا ينقل إلى غيرها
        $this->paper(['company_id' => $this->sister->id]);
        [$gone, $theirs] = [FinDocument::where('doc_no', 'P-1')->firstOrFail(), FinDocument::where('doc_no', 'P-2')->firstOrFail()];
        $gone->update(['company_id' => $this->sister->id]);
        $line = fn (User $u) => array_values(array_filter(CaseCosts::of($u, $this->case)['lines'], fn (array $l) => $l['state'] !== 'word'))[0];
        $this->assertSame(['unseen', null], [$line($this->clerk())['state'], $line($this->clerk())['doc']]);
        $this->assertSame('المستندُ لشركةٍ أخرى، فلا يُحسب.', $line($this->owner)['why']);
        $this->write($this->clerk(), ['document' => $theirs->id])->assertSessionHasErrors(['document' => 'اختر المستندَ من القائمة.']);
        // ومن حُجبت عنه مبالغُ القضايا لا يرى من الكلفة شيئاً، ولا يكتبها
        $bare = $this->clerk(['v' => 1, 'e' => 1]);
        $page = $this->actingAs($bare)->get(route('m.show', ['cases', $this->case->id]))->assertOk()->assertSee('المبالغُ تظهر لمن يحمل «الحقول الحسّاسة» على القضايا');
        foreach (['700.000', '15.000', 'P-1'] as $n) $this->assertMaskedValueAbsent((string) $page->getContent(), $n);
        $this->write($bare, ['amount' => '1', 'currency' => 'د.ك', 'spent_on' => '2027-03-02'])->assertForbidden();
    }

    public function test_a_paper_is_the_cost_of_one_case_and_only_if_it_fits(): void
    {
        $u = $this->clerk();
        $d = $this->paper();
        $this->write($u, ['document' => $d->id])->assertSessionHasNoErrors();
        $this->write($u, ['document' => $d->id, 'apart' => 1])->assertSessionHasErrors('document');
        $this->case = $this->lawsuit(['title' => 'قضيةٌ أخرى']);
        $this->write($u, ['document' => $d->id, 'apart' => 1])->assertSessionHasErrors('document');
        $this->assertArrayNotHasKey((string) $d->id, CaseCosts::documents($u, $this->case));
        foreach ([['company_id' => $this->sister->id], ['kind' => 'فاتورة مبيعات'], ['state' => 'مسودة', 'paid' => null], ['state' => 'ملغاة', 'paid' => null]] as $bad) {
            $x = $this->paper($bad);
            $this->assertArrayNotHasKey((string) $x->id, CaseCosts::documents($u, $this->case));
            $this->write($u, ['document' => $x->id])->assertSessionHasErrors('document');
            // ولا للمالك، وهو يقرأ مستنداتِ الشركات كلِّها
            $this->write($this->owner, ['document' => $x->id])->assertSessionHasErrors('document');
        }
        // والقاعدةُ نفسُها لا تقبل سطرَين حيَّين لمستند
        $this->expectException(QueryException::class);
        LegalCaseCost::create(['legal_case_id' => $this->case->id, 'kind' => 'أخرى', 'fin_document_id' => $d->id, 'live_key' => $d->id]);
    }

    public function test_one_expense_is_written_once(): void
    {
        $u = $this->clerk();
        $word = ['amount' => '1200', 'currency' => 'KWD', 'spent_on' => '2027-03-02', 'note' => 'دفعةٌ أولى للمكتب'];
        $this->write($u, $word)->assertSessionHasNoErrors();
        $first = LegalCaseCost::firstOrFail();
        // المبلغُ نفسُه مرّةً أخرى، بلا مستندٍ ثم بمستندِه
        $this->write($u, $word)->assertSessionHasErrors('apart');
        $d = $this->paper();
        $this->write($u, ['document' => $d->id])->assertSessionHasErrors('apart');
        $this->get(route('m.show', ['cases', $this->case->id]))->assertSee('هي كلفةٌ أخرى بالمبلغ نفسِه');
        $this->assertSame(1, LegalCaseCost::count());
        // وصل مستندُها: يحلّ محلَّها ولا يُجمعان
        $this->write($u, ['document' => $d->id, 'replaces' => $first->id])->assertSessionHasNoErrors();
        $this->assertSame('وصل مستندُها.', $first->fresh()->removed_reason);
        $this->assertSame(['د.ك' => ['paid' => '700.000', 'owed' => '500.000']], CaseCosts::of($u, $this->case)['totals']);
        // وما قال كاتبُه إنه غيرُها يُكتب ويُعرف أنه سُئل
        $this->write($u, $word + ['apart' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(LegalCaseCost::live()->whereNull('fin_document_id')->firstOrFail()->stands_apart);
        $this->write($u, ['document' => $this->paper()->id, 'replaces' => $first->id])->assertSessionHasErrors('line');
    }

    public function test_what_was_not_paid_yet_is_not_written_as_paid(): void
    {
        $u = $this->clerk();
        $good = ['amount' => '12.500', 'currency' => 'د.ك', 'spent_on' => '2027-03-10'];
        foreach ([[['spent_on' => '2027-03-11'], 'spent_on'], [['spent_on' => ''], 'spent_on'], [['amount' => '0'], 'amount'], [['amount' => '-5'], 'amount'], [['amount' => '1,200'], 'amount'], [['amount' => '12.505', 'currency' => 'دولار'], 'amount'],
            [['currency' => ''], 'currency'], [['currency' => 'لؤلؤ'], 'currency'], [['kind' => 'هدية'], 'kind']] as [$bad, $field]) $this->write($u, $bad + $good)->assertSessionHasErrors($field);
        $this->assertSame(0, LegalCaseCost::count());
        $this->get(route('m.show', ['cases', $this->case->id]))->assertSee('لم تُكتب لها كلفة.')->assertDontSee('0.000');
        $this->write($u, ['amount' => '١٢٫٥'] + $good)->assertSessionHasNoErrors();
        $this->assertSame('12.500', LegalCaseCost::firstOrFail()->amount);
    }

    public function test_who_writes_it_and_what_is_left_behind(): void
    {
        $good = ['amount' => '12.500', 'currency' => 'د.ك', 'spent_on' => '2027-03-10', 'note' => 'ترجمةُ العقد'];
        $this->write($this->clerk(['v' => 1, 'fieldsec' => 1]), $good)->assertForbidden();
        $this->write($this->clerk(role: ['field_rules' => ['cases' => ['claimed' => 'ro']]]), $good)->assertForbidden();
        $this->write($this->person(['v' => 1], [$this->sister->id], ['matrix' => ['cases' => ['v' => 1, 'e' => 1, 'fieldsec' => 1]]]), $good)->assertNotFound();
        // ومن تمرّ تعديلاتُه بالموافقات لا يلتفّ على القاعدة من هنا
        $u = $this->clerk();
        $this->hubSetting('approval.rules', 'cases:e');
        $this->write($u, $good)->assertForbidden();
        $this->assertSame(0, LegalCaseCost::count());
        $this->hubSetting('approval.rules', '');
        $this->write($u, $good)->assertSessionHasNoErrors();
        $l = LegalCaseCost::firstOrFail();
        $this->write($u, ['do' => 'remove', 'line' => $l->id, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->write($u, ['do' => 'remove', 'line' => $l->id, 'reason' => 'ليست من هذه القضية'])->assertSessionHasNoErrors();
        $this->assertSame([], CaseCosts::of($u, $this->case)['lines']);
        $this->assertSame(['ليست من هذه القضية', $u->id], [$l->fresh()->removed_reason, $l->fresh()->removed_by]);
        $this->write($u, ['do' => 'remove', 'line' => $l->id, 'reason' => 'مرّةً أخرى'])->assertSessionHasErrors('line');
        $log = DB::table('audits')->where('action', CaseCosts::AUDIT)->orderBy('id')->get();
        $this->assertCount(2, $log);
        foreach ($log as $a) $this->assertStringNotContainsString('12.5', json_encode($a, JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, mixed> $x @return array<string, mixed> */
    private function sorted(array $x): array
    {
        ksort($x);

        return $x;
    }
}
