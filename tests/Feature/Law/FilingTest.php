<?php

namespace Tests\Feature\Law;

use App\Models\ComplianceFiling;
use App\Models\EvidenceLink;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Insights\Duties\Filings\FilingDesk;
use App\Support\Insights\Duties\Proof;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/** ما يُقدَّم لجهةٍ عن فترة: بقول من، ومن قرّر، وإيصالُه. ولا يصير «قُدّم» بغير إنسانٍ قرّر وإيصالٍ محفوظ */
class FilingTest extends TestCase
{
    use FilingFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
    }

    /** @return array<string, mixed> */
    private function row(?\App\Models\User $u = null): array
    {
        return FilingBook::forReader($u ?? $this->clerk, (string) $this->co->id)[0];
    }

    public function test_a_filing_goes_from_preparing_to_its_receipt_on_the_same_record(): void
    {
        $f = $this->filed();
        $this->assertSame(['filed', 'R-77', '2027-04-15'], [$f->state, $f->reference, $f->due_was?->toDateString()]);
        // الموعدُ القادمُ في السجلّ نفسِه، والإيصالُ دليلٌ عليه
        $this->assertSame('2027-06-15', $this->item->fresh()->due->toDateString());
        $this->assertTrue(Proof::stands('compliance', $this->item->id));
        $r = $this->row();
        $this->assertTrue($r['done']);
        $this->assertSame(['2027-04-15', $this->clerk->name, $this->boss->name, $this->clerk->name], [$r['due'], $r['by']['prepared'], $r['by']['decided'], $r['by']['filed']]);
        $this->assertSame('شركة الواحة للتجارة ذ.م.م', $r['entity']);
        // وما سُجّل لا يُكتب فوقه ولا يُترك
        $this->assertArrayHasKey('do', $this->refusal(fn () => $this->filed($f)));
        $this->assertArrayHasKey('do', $this->refusal(fn () => FilingDesk::write($this->clerk, $f, $this->said())));
        $this->assertArrayHasKey('do', $this->refusal(fn () => FilingDesk::drop($this->clerk, $f, 'خطأ')));
    }

    public function test_nothing_is_filed_without_a_decision(): void
    {
        foreach ([$this->opened(), null] as $f) {
            $f ??= FilingDesk::send($this->clerk, ComplianceFiling::firstOrFail());
            $this->assertArrayHasKey('do', $this->refusal(fn () => $this->filed($f)));
        }
        $this->assertSame(0, EvidenceLink::count());
    }

    public function test_the_receipt_is_asked_for_at_the_door(): void
    {
        $f = $this->decidedOn();
        $this->actingAs($this->clerk)->post(route('compliance.filing', $this->item->id), ['do' => 'record', 'filing' => $f->id, 'filed_on' => '2027-03-10'])->assertSessionHasErrors('file');
        $this->assertSame('approved', $f->fresh()->state);
        // والورقةُ نفسُها ليست إيصالاً لها
        $this->assertArrayHasKey('file', $this->refusal(fn () => FilingDesk::record($this->clerk, $f, $this->pdf(), ['filed_on' => '2027-03-10'])));
        $this->assertArrayHasKey('filed_on', $this->refusal(fn () => FilingDesk::record($this->clerk, $f, $this->pdf('x.pdf', 'إيصال'), ['filed_on' => '2027-03-11'])));
        $this->assertArrayHasKey('filed_on', $this->refusal(fn () => FilingDesk::record($this->clerk, $f, $this->pdf('x.pdf', 'إيصال'), ['filed_on' => '2027-03-01'])));
    }

    public function test_a_receipt_taken_away_is_no_longer_done(): void
    {
        $f = $this->filed();
        Proof::withdraw($this->clerk, 'compliance', $this->item->fresh(), (string) $f->receipt_id);
        $r = $this->row();
        $this->assertFalse($r['done']);
        $this->assertStringContainsString('سقط إيصالُه', (string) $r['receipt']);
        FilingDesk::replaceReceipt($this->clerk, $f, $this->pdf('بديل.pdf', 'إيصالٌ آخر'));
        $this->assertTrue($this->row()['done']);
        $this->assertArrayHasKey('do', $this->refusal(fn () => FilingDesk::replaceReceipt($this->clerk, $f, $this->pdf('ثالث.pdf', 'ثالث'))));
    }

    public function test_whoever_wrote_in_it_does_not_decide_it(): void
    {
        $both = $this->filer(['v' => 1, 'e' => 1, 'attach' => 1, 'approve' => 1]);
        $f = $this->opened();
        $this->actingAs($both);
        FilingDesk::write($both, $f, $this->said(['summary' => 'عدّلتُه']));
        FilingDesk::send($this->clerk, $f);
        $seen = fn () => FilingBook::seen($f->fresh(), $this->item->fresh());
        $this->assertStringContainsString('كتبتَ فيه', $this->refusal(fn () => $this->unasked(fn () => FilingDesk::approve($both, $f, $seen())))['do'][0]);
        // ومن وضع كلمةَ مرور من أعدّه ليس شخصاً ثانياً
        $this->clerk->forceFill(['password_set_by' => $this->boss->id])->save();
        $this->assertArrayHasKey('do', $this->refusal(fn () => $this->unasked(fn () => FilingDesk::approve($this->boss, $f, $seen()))));
        $this->clerk->forceFill(['password_set_by' => null])->save();
        $this->assertSame('approved', $this->unasked(fn () => FilingDesk::approve($this->boss, $f, $seen()))->state);
    }

    public function test_the_owner_decides_his_own_and_it_is_written_down(): void
    {
        $this->actingAs($this->owner);
        $f = FilingDesk::send($this->owner, FilingDesk::open($this->owner, $this->item->id, $this->said(), $this->pdf()));
        $this->unasked(fn () => FilingDesk::approve($this->owner, $f, FilingBook::seen($f->fresh(), $this->item->fresh())));
        $this->assertDatabaseHas('audits', ['action' => TwoPeople::AUDIT_OWNER_SELF, 'record_id' => $this->item->id]);
    }

    public function test_what_is_approved_is_what_was_shown(): void
    {
        $f = $this->waiting();
        $seen = FilingBook::seen($f, $this->item->fresh());
        $this->item->fresh()->update(['due' => '2027-05-01']);
        $this->assertStringContainsString('تغيّر', $this->refusal(fn () => $this->unasked(fn () => FilingDesk::approve($this->boss, $f, $seen)))['do'][0]);
        $f = $this->decidedOn($f);
        // ثم كُتب فيه: سقط القرار
        FilingDesk::write($this->clerk, $f, $this->said(['summary' => 'غيرُه']));
        $this->assertSame(['draft', null, null], [$f->fresh()->state, $f->fresh()->decided_by, $f->fresh()->digest]);
        // وورقةٌ تبدّلت تحته بعد القرار لا يُسجَّل بها
        $f = $this->decidedOn(FilingDesk::send($this->clerk, $f));
        DB::table('attachments')->where('id', $f->paper_id)->update(['checksum' => str_repeat('0', 64)]);
        $this->assertStringContainsString('تغيّر ما اعتُمد', $this->refusal(fn () => $this->filed($f))['do'][0]);
        FilingDesk::giveBack($this->boss, $f, 'تبدّلت الورقة');
        $this->assertSame('تبدّلت الورقة', $this->row()['returned']);
    }

    public function test_one_open_filing_and_one_for_a_period(): void
    {
        $f = $this->opened();
        $this->assertArrayHasKey('do', $this->refusal(fn () => $this->opened(['from' => '2027-03-01', 'to' => '2027-03-31'])));
        FilingDesk::send($this->clerk, $f);
        $this->filed($this->decidedOn($f));
        $this->assertArrayHasKey('from', $this->refusal(fn () => $this->opened(['from' => '2027-02-15', 'to' => '2027-03-31'])));
        $this->assertArrayHasKey('to', $this->refusal(fn () => $this->opened(['from' => '2027-04-30', 'to' => '2027-04-01'])));
        $a = FilingDesk::amend($this->clerk, $f->fresh(), $this->said(['summary' => 'تصحيح']), $this->pdf('ت.pdf', 'تصحيح'));
        $this->assertSame([2, $f->id], [$a->no, $a->amends_id]);
        $this->assertNull(collect(FilingBook::forReader($this->clerk, (string) $this->co->id))->firstWhere('id', $a->id)['due']);
        FilingDesk::drop($this->clerk, $a, 'لا حاجة');
        $this->assertSame('filed', $f->fresh()->state);
        // قاعدةُ البيانات تمنعه ولو فات القفل
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('compliance_filings')->insert(['id' => 'x', 'item_id' => $this->item->id, 'company_id' => $this->co->id, 'legal_entity_id' => $this->firm->id, 'period_from' => $f->period_from->toDateTimeString(), 'period_to' => $f->period_to->toDateTimeString(), 'no' => 1, 'basis' => 'person']);
    }

    public function test_a_rule_that_does_not_stand_or_apply_is_no_basis(): void
    {
        $this->coverage();
        $v = $this->passed($this->ready(['outcome' => ['form' => 'إقرارٌ تجريبيّ', 'authority' => 'جهةٌ تجريبية']], 'filing'));
        $by = $this->said(['basis' => 'rule', 'version' => $v->id]);
        // عددُ الموظفين غيرُ معروف: لا يُبنى على «لا نعرف»
        $this->assertArrayHasKey('version', $this->refusal(fn () => FilingDesk::open($this->clerk, $this->item->id, $by, $this->pdf())));
        $this->fact($this->firm, 'employee_count', ['count' => '9']);
        $this->actingAs($this->clerk);
        $f = FilingDesk::send($this->clerk, FilingDesk::open($this->clerk, $this->item->id, $by, $this->pdf()));
        $this->assertTrue($this->row()['basis']['stands']);
        $this->assertNull($f->said_by);
        $late = FilingDesk::open($this->clerk, $this->duty(['title' => 'إقرارٌ آخر'])->id, $by, $this->pdf('آخر.pdf', 'آخر'));
        RuleDesk::withdraw($this->second, $v->fresh(), 'نُقض مصدرُها');
        $this->assertStringContainsString('سُحبت', $this->refusal(fn () => FilingDesk::send($this->clerk, $late->fresh()))['do'][0]);
        FilingDesk::drop($this->clerk, $late->fresh(), 'لا حاجة');
        $late->newQuery()->whereKey($late->id)->delete();
        $this->assertFalse($this->row()['basis']['stands']);
        $this->assertStringContainsString('سقط ما بُني عليه', (string) $this->row()['needs']);
        $this->assertStringContainsString('سُحبت', $this->refusal(fn () => $this->unasked(fn () => FilingDesk::approve($this->boss, $f, FilingBook::seen($f->fresh(), $this->item->fresh()))))['do'][0]);
    }

    public function test_who_reads_it(): void
    {
        $f = $this->waiting();
        // بلا الملفّ القانوني: يقرأ التقديمَ بلا اسم الكيان
        $plain = $this->filer(['v' => 1], ['v' => 1]);
        $this->assertNull($this->row($plain)['entity']);
        $this->assertSame([], FilingBook::forReader($this->filer(['v' => 1], self::READ, [(string) $this->sister->id]), (string) $this->co->id));
        $this->assertSame([], FilingBook::forReader($this->person(), (string) $this->co->id));
        foreach ([$this->filer(['v' => 1, 'e' => 1, 'approve' => 1], self::READ, [(string) $this->sister->id]), $this->person()] as $far) {
            try {
                FilingDesk::giveBack($far, $f, 'لا');
                $this->fail('كتب من لا يصله');
            } catch (NotFoundHttpException) {
            }
        }
        // يقرأ ولا يكتب ولا يقرّر
        foreach (['write' => fn () => FilingDesk::write($plain, $f, $this->said()), 'approve' => fn () => FilingDesk::approve($plain, $f, 'x'), 'return' => fn () => FilingDesk::giveBack($plain, $f, 'x')] as $do) {
            try {
                $do();
                $this->fail('فعل ما ليس له');
            } catch (HttpException $x) {
                $this->assertSame(403, $x->getStatusCode());
            }
        }
        CompanyFeatures::set($this->owner, FilingBook::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->assertSame([], FilingBook::forReader($this->owner, (string) $this->co->id));
        $this->actingAs($this->owner)->post(route('compliance.filing', $this->item->id), ['do' => 'drop', 'filing' => $f->id, 'why' => 'x'])->assertNotFound();
        $this->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee('ما يُقدَّم للجهة');
    }

    public function test_a_record_moved_to_another_company_does_not_take_its_filings(): void
    {
        $this->filed();
        foreach ([FilingBook::FEATURE, \App\Support\Insights\Duties\DutyBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->sister->id, true, 'تجربة');
        $this->item->fresh()->update(['company_id' => $this->sister->id]);
        $this->assertSame([], FilingBook::forReader($this->owner, (string) $this->sister->id));
    }

    public function test_hidden_fields_stay_hidden_and_stop_the_decision(): void
    {
        $f = $this->waiting();
        $dark = $this->filer(['v' => 1, 'approve' => 1]);
        $dark->role->forceFill(['field_rules' => ['compliance' => ['due' => 'hide', 'title' => 'hide']]])->save();
        $r = $this->row($dark->fresh());
        $this->assertNull($r['due']);
        $this->assertStringContainsString('محجوب', $r['title']);
        $this->assertStringContainsString('ما لا يظهر لحسابك', (string) FilingDesk::whyNotApprove($dark->fresh(), $f->fresh(), $this->item->fresh()));
    }

    public function test_the_screens_say_it(): void
    {
        $f = $this->waiting();
        $this->confirmed($this->boss)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'filings']))->assertOk()->assertSee('إقرارٌ تجريبيّ')->assertSee('ينتظر القرار')->assertSee('محاسبُ الشركة');
        $this->get(route('compliance.board', ['company' => $this->co->id]))->assertSee('اقرأه واعتمده أو أعده');
        $this->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertSee('قرأتُه وورقتَه، أعتمده')->assertDontSee('اتركه');
        $this->post(route('compliance.filing', $this->item->id), ['do' => 'approve', 'filing' => $f->id, 'seen' => FilingBook::seen($f->fresh(), $this->item->fresh())])->assertSessionHasNoErrors();
        $this->actingAs($this->clerk)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertSee('قدّمتُه، أسجّل إيصالَه')->assertDontSee('أعتمده');
        $this->post(route('compliance.filing', $this->item->id), ['do' => 'record', 'filing' => $f->id, 'filed_on' => '2027-03-10', 'file' => $this->pdf('r.pdf', 'إيصال')])->assertSessionHasNoErrors();
        $this->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertSee('الإيصالُ محفوظ')->assertSee('سجّل جوابَ الجهة');
        $this->assertArrayHasKey('result_note', $this->refusal(fn () => FilingDesk::answered($this->clerk, $f, ['result' => 'accepted', 'result_on' => '2027-03-10'])));
    }

    public function test_the_phone_reads_the_same(): void
    {
        $this->waiting();
        $this->phone($this->clerk)->getJson('/api/mobile/v1/ops/compliance/filings?company=' . $this->co->id)->assertOk()->assertJsonPath('data.0.state', 'waiting')->assertJsonPath('data.0.done', false)->assertJsonMissingPath('data.0.company_id');
        $this->phone($this->filer(['v' => 1], self::READ, [(string) $this->sister->id]))->getJson('/api/mobile/v1/ops/compliance/filings?company=' . $this->co->id)->assertForbidden();
    }

    public function test_yesterdays_backup_does_not_revive_a_decision_taken_back(): void
    {
        $f = $this->decidedOn();
        $this->assertSame(0, Artisan::call('hub:backup'), Artisan::output());
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/filings-' . uniqid() . '.json'));
        FilingDesk::giveBack($this->boss, $f, 'خطأٌ في المبلغ');
        try {
            foreach ([[], ['--truncate' => true]] as $with) {
                $this->assertSame(0, Artisan::call('hub:import', ['file' => $file] + $with), Artisan::output());
                $this->assertSame(['draft', null], [$f->fresh()->state, $f->fresh()->decided_by]);
            }
            DB::table('compliance_filings')->delete();
            $this->assertSame(0, Artisan::call('hub:import', ['file' => $file]), Artisan::output());
            $this->assertSame('approved', $f->fresh()?->state);
        } finally {
            @unlink($file);
        }
    }

    public function test_the_app_works_before_the_table_is_there(): void
    {
        \Illuminate\Support\Facades\Schema::drop('compliance_filings');
        \App\Support\Platform\SchemaCache::flush();
        $this->actingAs($this->clerk)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee('ما يُقدَّم للجهة');
        $this->get(route('compliance.board', ['company' => $this->co->id]))->assertOk();
    }
}
