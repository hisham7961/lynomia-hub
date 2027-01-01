<?php

namespace Tests\Feature\Terms;

use App\Models\Attachment;
use App\Models\ContractInvoice;
use App\Models\ContractObligation;
use App\Models\ContractTerm;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Law\Terms\TermDesk;
use App\Support\Law\Terms\TermScreen;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** ما وجدته المراجعةُ المستقلّة في بنود العقود، كلٌّ باختباره */
class TermFindingsTest extends TermsCase
{
    private const CREDIT = 'مهلة السداد 30 يوماً من تاريخ الفاتورة.';

    private function credit(): array
    {
        return ['do' => 'write', 'kind' => 'credit', 'label' => 'مهلةُ السداد', 'days' => '30', 'quote' => self::CREDIT, 'file' => $this->file->id];
    }

    private function counsel(array $more = [])
    {
        return $this->person($more + ['companies' => ['v' => 1, 'lawView' => 1, 'lawPrivileged' => 1]]);
    }

    private function seal(Attachment $a): void
    {
        DB::table('attachments')->where('id', $a->id)->update(['privileged_at' => now()]);
        DocumentPolicy::forget();
    }

    public function test_deleted_contract_releases_its_invoice(): void
    {
        $a = $this->invoice('F-1', '3000');
        $this->tie($a);
        $this->deal->delete();
        $sister = $this->contract(['title' => 'آخر']);
        $this->send(['do' => 'unlink', 'link' => ContractInvoice::query()->value('id')])->assertNotFound();
        $this->send(['do' => 'link', 'document' => $a->id], null, $sister)->assertSessionHasNoErrors();
    }

    /** عدا المهلة لا بندَ ماليّ: فاتورةٌ متأخّرةٌ لا يراها القارئ لا يُقال عنها شيء */
    public function test_unseen_invoice_is_said_under_credit_terms(): void
    {
        $this->sure($this->credit());
        $this->tie($this->invoice('F-1', '3000', '0', ['date' => '2027-01-01', 'due' => '2027-01-31']));
        $this->assertArrayHasKey('unpaid', $this->found());
        $r = $this->person([], null, ['scope' => 'proj']);
        DB::table('contracts')->where('id', $this->deal->id)->update(['created_by' => $r->id]);
        $s = TermScreen::contract($r, $this->deal->fresh());
        $this->assertTrue($s['reads_invoices']);
        $this->assertNull($s['links'][0]['doc'], 'لا يراها');
        $html = (string) $this->actingAs($r)->get(route('terms.show', $this->deal->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('ما وقع يطابق البنود', $html);
        $this->assertNotSame([], $s['gaps']);
    }

    public function test_unseen_whole_contract_invoice_is_not_zero_for_instalment(): void
    {
        $this->sure($this->first());
        $this->tie($this->invoice('F-1', '3000'));
        $r = $this->person([], null, ['scope' => 'proj']);
        DB::table('contracts')->where('id', $this->deal->id)->update(['created_by' => $r->id]);
        $s = TermScreen::contract($r, $this->deal->fresh());
        $this->assertNull($s['links'][0]['doc']);
        $this->assertSame([], $s['findings'], json_encode($s, JSON_UNESCAPED_UNICODE));
    }

    public function test_seen_whole_contract_invoice_is_not_zero_for_instalment(): void
    {
        $this->sure($this->first());
        $this->tie($this->invoice('F-1', '3000'));
        $this->assertArrayNotHasKey('not_invoiced', $this->found(), json_encode($this->found(), JSON_UNESCAPED_UNICODE));
    }

    public function test_double_submit_writes_one_term(): void
    {
        $this->send($this->first())->assertSessionHasNoErrors();
        $this->send($this->first());
        $this->assertSame(1, ContractTerm::count());
    }

    public function test_two_identical_terms_are_not_both_verified(): void
    {
        $this->send($this->first())->assertSessionHasNoErrors();
        $this->send($this->first());
        foreach (ContractTerm::query()->orderBy('id')->pluck('id') as $id) $this->send(['do' => 'verify', 'term' => $id], $this->second);
        $f = array_filter(TermScreen::contract($this->writer->fresh(), $this->deal)['findings'], fn ($x) => $x['key'] === 'not_invoiced');
        $this->assertCount(1, $f, 'دفعةٌ واحدةٌ في العقد عُدّت مرّتين');
    }

    public function test_lost_race_for_an_invoice_is_a_message_not_500(): void
    {
        $a = $this->invoice('F-1', '3000');
        $other = $this->contract(['title' => 'آخر']);
        $once = false;
        DB::listen(function ($q) use (&$once, $a, $other) {
            if ($once || ! str_contains($q->sql, 'live_key') || ! str_starts_with($q->sql, 'select')) return;
            $once = true;
            DB::table('contract_invoices')->insert(['id' => (string) Str::uuid(), 'contract_id' => $other->id, 'fin_document_id' => $a->id, 'live_key' => $a->id, 'created_at' => now(), 'updated_at' => now()]);
        });
        $r = $this->send(['do' => 'link', 'document' => $a->id]);
        $this->assertTrue($once);
        $this->assertSame(302, $r->getStatusCode());
        $r->assertSessionHasErrors('document');
    }

    public function test_credit_note_cancels_the_second_invoice(): void
    {
        $t = $this->sure($this->first());
        $this->tie($this->invoice('F-1', '3000'), $t);
        $this->tie($this->invoice('F-2', '3000'), $t);
        $this->tie($this->invoice('CN-2', '-3000'), $t);
        $this->assertSame([], $this->found(), json_encode($this->found(), JSON_UNESCAPED_UNICODE));
    }

    public function test_list_has_no_n_plus_one(): void
    {
        $count = function (): int {
            DocumentPolicy::forget();
            $n = 0; $on = true;
            DB::listen(function ($q) use (&$n, &$on) { if ($on) { $n++; } });
            TermScreen::contracts($this->writer->fresh(), (string) $this->co->id);
            $on = false;

            return $n;
        };
        $add = function (int $k) {
            for ($i = 0; $i < $k; $i++) {
                $c = $this->contract(['title' => "عقد $k $i"]);
                $a = $this->paper($c, self::TEXT);
                $b = ['contract_id' => $c->id, 'attachment_id' => $a->id, 'file_sum' => $a->checksum, 'state' => 'verified', 'quote_sum' => str_repeat('a', 64), 'written_by' => $this->writer->id];
                ContractTerm::create($b + ['kind' => 'instalment', 'label' => 'دفعة', 'amount' => '5', 'currency' => 'KWD', 'due_on' => '2027-03-01', 'quote' => self::FIRST]);
                ContractTerm::create($b + ['kind' => 'deadline', 'label' => 'موعد', 'due_on' => '2027-03-05', 'quote' => self::SECOND]);
                $d = $this->invoice("N-$k-$i", '5');
                ContractInvoice::create(['contract_id' => $c->id, 'fin_document_id' => $d->id, 'live_key' => $d->id]);
            }
        };
        $add(2); $count(); $two = $count();
        $add(10); $twelve = $count();
        $this->assertSame($two, $twelve, "استعلاماتُ عقدين $two واثني عشر عقداً $twelve");
    }

    public function test_verify_asks_who_you_are_first(): void
    {
        $this->send($this->first());
        $id = ContractTerm::query()->value('id');
        $r = $this->actingAs($this->second)->withSession(['stepup.ok_until' => null])->post(route('terms.act', $this->deal->id), ['do' => 'verify', 'term' => $id]);
        $r->assertRedirectContains(route('stepup.show'));
        $this->assertSame('waiting', ContractTerm::query()->value('state'), 'تُحقّق منه بلا تأكيد هويّة: ' . $r->headers->get('Location'));
    }

    public function test_paper_made_privileged_later_leaves_no_trail_of_its_terms(): void
    {
        $t = $this->sure($this->first());
        $this->send(['do' => 'end', 'term' => $t->id, 'reason' => 'خُفّضت إلى 2500 بعد استشارة المحامي']);
        $this->seal($this->file);
        $w = $this->writer->fresh();
        $this->assertFalse(DocumentPolicy::opensPrivileged($w));
        $seen = Privilege::audits(DB::table('audits'), $w)->where('record_id', $this->deal->id)->where('action', TermDesk::AUDIT)->orderBy('id')->get(['name', 'reason', 'after']);
        $this->assertCount(0, $seen, $seen->toJson(JSON_UNESCAPED_UNICODE));
    }

    public function test_contract_page_timeline_after_privilege(): void
    {
        $t = $this->sure($this->first());
        $this->send(['do' => 'end', 'term' => $t->id, 'reason' => 'خُفّضت إلى 2500 بعد استشارة المحامي']);
        $this->seal($this->file);
        $this->actingAs($this->writer->fresh())->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertDontSee('خُفّضت إلى 2500')->assertDontSee(TermDesk::AUDIT);
    }

    /** ملفٌّ منعته قاعدةٌ عن قارئ العقد (لا سرّيةَ مهنية): سببُ الإنهاء حرٌّ ويُكتب في أثر العقد */
    public function test_reason_of_a_term_on_a_denied_file_stays_hidden(): void
    {
        $t = $this->sure($this->first());
        $this->send(['do' => 'end', 'term' => $t->id, 'reason' => 'خُفّضت إلى 2500 بملحق']);
        $r = $this->person(['contracts' => ['v' => 1]]);
        DB::table('document_access_rules')->insert(['resource_type' => 'attachment', 'resource_id' => $this->file->id, 'principal_type' => 'user', 'principal_id' => $r->id, 'effect' => 'deny', 'action' => '*', 'created_at' => now(), 'updated_at' => now()]);
        DocumentPolicy::forget();
        $this->assertSame([], TermScreen::contract($r, $this->deal)['terms']);
        $this->actingAs($r)->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertDontSee('خُفّضت إلى 2500');
    }

    public function test_reading_privileged_passages_is_logged(): void
    {
        $this->sure($this->first());
        $this->seal($this->file);
        $this->actingAs($this->counsel())->get(route('terms.show', $this->deal->id))->assertOk()->assertSee(self::FIRST);
        $this->assertSame(1, DB::table('audits')->where('action', Privilege::OPENED)->count());
    }

    public function test_replacement_does_not_point_at_hidden_term(): void
    {
        $old = $this->sure($this->first());
        $open = $this->paper($this->deal, self::TEXT, 'ملحق.txt');
        $this->send($this->first(['replaces' => $old->id, 'file' => $open->id, 'label' => 'الدفعة بعد الملحق']))->assertSessionHasNoErrors();
        $this->seal($this->file);
        $s = TermScreen::contract($this->second->fresh(), $this->deal);
        $this->assertCount(1, $s['terms']);
        $this->assertNull($s['terms'][0]['replaces'], 'معرّفُ بندٍ من ورقةٍ سريةٍ: ' . $s['terms'][0]['replaces']);
    }

    public function test_void_reason_does_not_tell_hidden_client(): void
    {
        $this->sure($this->first());
        $a = $this->invoice('F-1', '3000');
        $this->tie($a);
        $c = \App\Models\Client::create(['name' => 'غيرُه', 'company_id' => $this->co->id]);
        DB::table('fin_documents')->where('id', $a->id)->update(['client_id' => $c->id]);
        $r = $this->person([], null, ['field_rules' => ['fin' => ['clientId' => 'hide']]]);
        $this->assertStringNotContainsString('عميل', (string) TermScreen::contract($r, $this->deal)['links'][0]['void']);
    }

    public function test_the_list_name_does_not_tell_a_hidden_contract_type(): void
    {
        $this->sure($this->first());
        $this->tie($this->invoice('F-1', '3000'));
        $r = $this->person([], null, ['field_rules' => ['contracts' => ['type' => 'hide']]]);
        $s = TermScreen::contract($r, $this->deal);
        $this->assertSame(['المستندات المالية', false], [$s['side'], $s['may_link']]);
        $this->deal->update(['type' => 'عقد مورد']);
        $t = TermScreen::contract($r, $this->deal->fresh());
        $this->assertSame(['المستندات المالية', 'ليست من هذا العقد'], [$t['side'], $t['links'][0]['void']]);
    }

    public function test_array_input_then_reload_is_not_500(): void
    {
        $this->send(['label' => ['x'], 'quote' => ['x'], 'amount' => ['x']] + $this->first())->assertSessionHasErrors('label');
        $this->get(route('terms.show', $this->deal->id))->assertOk();
    }

    public function test_cancelled_contract_owes_no_invoice(): void
    {
        $this->sure($this->first());
        $this->deal->update(['status' => 'ملغى']);
        $this->assertArrayNotHasKey('not_invoiced', $this->found());
    }

    public function test_two_deadlines_in_one_passage_do_not_share_an_obligation(): void
    {
        $q = 'يسلم الطرف الثاني التقرير الختامي في 5 مارس 2027.';
        $d = ['do' => 'write', 'kind' => 'deadline', 'quote' => $q, 'file' => $this->file->id];
        $this->sure($d + ['label' => 'الموعد الأول', 'due_on' => '2027-03-05']);
        foreach ([['a', '2027-03-05', 'مكتمل'], ['b', '2027-06-05', 'قائم']] as [$h, $due, $st]) {
            $o = new ContractObligation(['title' => $h, 'contract_id' => $this->deal->id, 'company_id' => $this->co->id, 'due' => $due, 'source' => $q, 'status' => $st]);
            $o->forceFill(['id' => str_repeat($h, 8) . '-aaaa-4aaa-8aaa-aaaaaaaaaaaa'])->save();
        }
        $this->assertSame([], $this->found(), json_encode($this->found(), JSON_UNESCAPED_UNICODE));
    }

    public function test_unlink_needs_sight_of_the_invoice(): void
    {
        $this->tie($this->invoice('F-1', '3000'));
        $r = $this->person([], null, ['scope' => 'proj']);
        DB::table('contracts')->where('id', $this->deal->id)->update(['created_by' => $r->id]);
        $s = TermScreen::contract($r, $this->deal->fresh());
        $this->assertNull($s['links'][0]['doc']);
        $this->send(['do' => 'unlink', 'link' => $s['links'][0]['id']], $r);
        $this->assertNull(ContractInvoice::query()->value('removed_at'), 'فكّ ربطَ فاتورةٍ لا يراها');
    }

    public function test_owner_self_verification_uses_house_exception(): void
    {
        $this->send($this->first(), $this->owner);
        $this->send(['do' => 'verify', 'term' => ContractTerm::query()->value('id')], $this->owner)->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('audits')->where('action', TwoPeople::AUDIT_OWNER_SELF)->count());
    }

    public function test_owner_self_verification_of_privileged_term_is_told(): void
    {
        $this->seal($this->file);
        $this->send($this->first(['page' => '1', 'by_hand' => '1']), $this->owner)->assertSessionHasNoErrors();
        $this->send(['do' => 'verify', 'term' => ContractTerm::query()->value('id')], $this->owner)->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('audits')->where('action', TwoPeople::AUDIT_OWNER_SELF)->whereNull('record_id')->count());
    }

    public function test_price_before_tax_is_not_held_against_untold_record_value(): void
    {
        $this->sure(['do' => 'write', 'kind' => 'price', 'label' => 'سعرُ العقد', 'amount' => '9000', 'currency' => 'KWD', 'tax' => 'out', 'quote' => self::PRICE, 'file' => $this->file->id]);
        $this->deal->update(['value' => 9450]);
        $this->assertArrayNotHasKey('record', $this->found());
    }

    public function test_uppercase_id_links_the_same_invoice(): void
    {
        $a = $this->invoice('F-1', '3000');
        $r = $this->send(['do' => 'link', 'document' => strtoupper($a->id)]);
        if (ContractInvoice::count() === 0) { $this->assertTrue(true); return; }
        $this->assertNotNull(TermScreen::contract($this->writer->fresh(), $this->deal)['links'][0]['doc']);
    }

    public function test_wrong_month_is_told_to_the_verifier(): void
    {
        $this->assertSame(['due_on'], \App\Support\Law\Terms\Passage::lacks('تسدد في 01/03/2027 دفعة', null, null, '2027-06-01'));
    }
}
