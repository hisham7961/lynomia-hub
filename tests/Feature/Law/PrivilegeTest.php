<?php

namespace Tests\Feature\Law;

use App\Models\Contract;
use App\Models\Document;
use App\Models\LegalCase;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Legal/DocumentPrivilegeTest.php
 *
 * السريةُ المهنية على ورقة: من يضعها، ومن يرفعها، وما يُكتب عنها، وأثرُ من فتحها.
 */
class PrivilegeTest extends TestCase
{
    use LawFixture;

    private Contract $deal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->deal = Contract::create(['title' => 'توريدُ الواحة', 'type' => 'توريد', 'company_id' => $this->co->id]);
    }

    /** @param array<string, mixed> $in */
    private function ask(string $of, string $id, array $in): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('m.show', ['contracts', $this->deal->id]))->post(route('law.paper', [$of, $id]), $in);
    }

    /** @return list<object> */
    private function trace(string $action): array
    {
        return DB::table('audits')->where('action', $action)->orderBy('id')->get()->all();
    }

    public function test_marking_says_why_and_who_and_keeps_both_from_the_general_trail(): void
    {
        $a = $this->paper('contracts', $this->deal->id);
        $case = $this->lawsuit();
        $this->actingAs($by = $this->counsel());
        $this->ask('attachment', $a->id, ['do' => 'mark', 'reason' => 'لا'])->assertSessionHasErrors('reason');
        $this->assertNull($a->refresh()->privileged_at);

        $this->ask('attachment', $a->id, ['do' => 'mark', 'reason' => 'رأيُ مكتبِ السالم في النزاع', 'case' => $case->id])->assertSessionHasNoErrors()->assertRedirect(route('m.show', ['contracts', $this->deal->id]) . '#attachments');
        $a->refresh();
        $this->assertSame([$by->id, 'رأيُ مكتبِ السالم في النزاع', $case->id], [$a->privileged_by, $a->privilege_reason, $a->privileged_for_case_id]);

        // الأثرُ يقول إن ورقةً وُسمت، ولا يقول ما هي ولا لماذا ولا على أيِّ سجلّ
        $row = $this->trace(Privilege::MARKED)[0];
        $this->assertSame([Privilege::NAMELESS, null, null, $this->co->id, null], [$row->name, $row->module, $row->record_id, $row->company_id, $row->reason]);
        foreach (['السالم', 'مشورة', $case->id, $this->deal->id] as $told) $this->assertStringNotContainsString($told, json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->assertSame($a->id, json_decode((string) $row->after, true)['paper']);

        $this->ask('attachment', $a->id, ['do' => 'mark', 'reason' => 'مرةً أخرى'])->assertSessionHasErrors(['reason' => 'هذه الورقةُ سريةٌ مهنياً أصلاً.']);
    }

    public function test_the_case_it_is_about_is_one_of_the_same_company_that_the_marker_reads(): void
    {
        $a = $this->paper('contracts', $this->deal->id);
        $theirs = $this->lawsuit(['company_id' => $this->sister->id, 'title' => 'قضيةُ الأخت']);
        $this->actingAs($by = $this->counsel());
        $this->assertSame([], Privilege::cases($by, 'contracts', $this->deal->id));
        $this->ask('attachment', $a->id, ['do' => 'mark', 'reason' => 'رأيُ المكتب', 'case' => $theirs->id])->assertSessionHasErrors('case');
        $this->assertNull($a->refresh()->privileged_at);

        // وما على قضيةٍ فهو عنها، قيل ذلك أو لم يُقل
        $on = $this->paper('cases', $theirs->id);
        $this->actingAs($this->owner);
        Privilege::mark($this->owner, $on, 'مذكرةُ الدفاع');
        $this->assertSame($theirs->id, $on->refresh()->privileged_for_case_id);
    }

    public function test_only_who_holds_the_right_and_edits_the_record_decides(): void
    {
        $a = $this->paper('contracts', $this->deal->id);
        $d = $this->signed(['name' => 'مذكرةُ المكتب']);
        $holds = [DocumentPolicy::PRIVILEGED => 1];
        $reads = $this->person(self::READ + $holds, null, ['matrix' => ['contracts' => ['v' => 1], 'files' => ['v' => 1]]]);
        $elsewhere = $this->person(self::READ + $holds, [$this->sister->id], ['matrix' => ['contracts' => ['v' => 1, 'e' => 1], 'files' => ['v' => 1, 'e' => 1]]]);
        foreach ([[$this->clerk(), 403, 403], [$reads, 403, 403], [$elsewhere, 403, 404]] as [$u, $onAttachment, $onDocument]) {
            $this->actingAs($u);
            $this->assertFalse(Privilege::mayMark($u, 'contracts', $this->deal->id));
            $this->ask('attachment', $a->id, ['do' => 'mark', 'reason' => 'رأيُ المكتب'])->assertStatus($onAttachment);
            $this->ask('document', $d->id, ['do' => 'mark', 'reason' => 'رأيُ المكتب'])->assertStatus($onDocument);
        }
        // ومن تمرّ تعديلاتُه بالموافقات لا يقرّر: لا طابورَ لهذا
        $this->hubSetting('approval.rules', 'contracts:e');
        $this->actingAs($by = $this->counsel());
        $this->ask('attachment', $a->id, ['do' => 'mark', 'reason' => 'رأيُ المكتب'])->assertForbidden();
        $this->assertSame([null, null, 0], [$a->refresh()->privileged_at, $d->refresh()->privileged_at, count($this->trace(Privilege::MARKED))]);
    }

    public function test_lifting_asks_who_it_is_after_the_right_and_says_why(): void
    {
        $a = $this->privileged($this->paper('contracts', $this->deal->id), 'رأيُ مكتبِ السالم');
        // من لا يحمل الإذنَ لا يُسأل عن رمز
        $this->actingAs($this->clerk());
        $this->ask('attachment', $a->id, ['do' => 'lift', 'reason' => 'انتهت القضية'])->assertForbidden();
        $reads = $this->person(self::READ + [DocumentPolicy::PRIVILEGED => 1], null, ['matrix' => ['contracts' => ['v' => 1]]]);
        $this->actingAs($reads);
        $this->ask('attachment', $a->id, ['do' => 'lift', 'reason' => 'انتهت القضية'])->assertForbidden();

        $this->actingAs($by = $this->counsel());
        $this->assertStringContainsString('stepup', (string) $this->ask('attachment', $a->id, ['do' => 'lift', 'reason' => 'انتهت القضية'])->assertRedirect()->headers->get('Location'));
        $this->assertNotNull($a->refresh()->privileged_at);
        $this->confirmed($by);
        $this->ask('attachment', $a->id, ['do' => 'lift', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->ask('attachment', $a->id, ['do' => 'lift', 'reason' => 'انتهت القضية وصدر الحكم'])->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame([null, null, null, null], [$a->privileged_at, $a->privileged_by, $a->privilege_reason, $a->privileged_for_case_id]);
        $row = $this->trace(Privilege::LIFTED)[0];
        $this->assertSame(['انتهت القضية وصدر الحكم', 'رأيُ مكتبِ السالم', Privilege::NAMELESS], [$row->reason, json_decode((string) $row->after, true)['كان سببُها'], $row->name]);
        $this->ask('attachment', $a->id, ['do' => 'lift', 'reason' => 'مرةً أخرى'])->assertSessionHasErrors(['reason' => 'هذه الورقةُ ليست سريةً مهنياً.']);
        $this->actingAs($this->clerk())->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertSee($a->original_name);
    }

    public function test_where_the_companies_have_it_off_nothing_new_is_marked_and_what_was_stays_shut_and_can_be_lifted(): void
    {
        $a = $this->privileged($this->paper('contracts', $this->deal->id));
        $other = $this->paper('contracts', $this->deal->id, 'ملحق.txt');
        foreach ([$this->co, $this->sister] as $c) CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $c->id, false, 'تجربة');
        $this->confirmed($by = $this->counsel());
        $this->ask('attachment', $other->id, ['do' => 'mark', 'reason' => 'رأيُ المكتب'])->assertForbidden();
        $this->actingAs($this->clerk())->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertDontSee($a->original_name);
        $this->confirmed($by)->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertSee($a->original_name)->assertDontSee('عمَّ هي، ومع أيِّ محامٍ؟');
        $this->ask('attachment', $a->id, ['do' => 'lift', 'reason' => 'لم تعد مشورة'])->assertSessionHasNoErrors();
        $this->assertNull($a->refresh()->privileged_at);
    }

    public function test_a_document_a_register_names_is_unlinked_first_and_what_is_marked_is_not_named_again(): void
    {
        $act = $this->minutes();
        $d = Document::query()->findOrFail($act->document_id);
        $this->actingAs($by = $this->counsel());
        $this->assertStringContainsString('المحاضر', $this->refusal(fn () => Privilege::mark($by, $d, 'مذكرةُ المكتب'))['reason'][0]);
        $this->assertNull($d->refresh()->privileged_at);

        $held = $this->privileged($this->signed(['name' => 'مذكرةُ المكتب']));
        $write = fn (string $doc) => $this->refusal(fn () => $act->forceFill(['document_id' => $doc])->save())['documentId'][0];
        // من يعرف بها يُقال له لماذا، ومن لا يعرف يأخذ جوابَ ورقةٍ لا وجودَ لها
        $this->actingAs($by);
        $this->assertStringContainsString('سريةٌ مهنياً', $write($held->id));
        $this->actingAs($this->secretary());
        $this->assertSame($write('00000000-0000-4000-8000-000000000000'), $write($held->id));
    }

    public function test_a_marked_document_is_not_shared_with_a_client_from_any_writing_door(): void
    {
        $client = \App\Models\Client::create(['name' => 'عميل']);
        $d = $this->signed(['name' => 'مذكرةُ المكتب', 'audience' => 'client', 'client_id' => $client->id]);
        $this->privileged($d);
        $this->assertSame('internal', $d->audience, 'والوسمُ نفسُه يخرجها من جمهور العميل');
        $this->actingAs($this->owner);
        $this->assertArrayHasKey('audience', $this->refusal(fn () => $d->fresh()->update(['audience' => 'both'])));
        $version = DB::table('record_versions')->where('module', 'files')->where('record_id', $d->id)->orderBy('version')->limit(1)->get()->get(0);
        if ($version !== null) $this->post(route('m.version.restore', ['files', $d->id, $version->id]));
        $this->assertSame('internal', $d->fresh()->audience);
        // ولا تُكتب أعمدتُها من نموذجٍ ولا من واجهة
        $d->fresh()->update(['privileged_at' => null, 'privilege_reason' => 'شيءٌ آخر']);
        $this->assertSame('مشورةُ المكتب في نزاع التوريد', $d->fresh()->privilege_reason);
        $this->assertNotNull($d->fresh()->privileged_at);
    }

    public function test_opening_one_leaves_a_trace_without_its_name_and_without_a_trace_nothing_opens(): void
    {
        $a = $this->privileged($this->paper('contracts', $this->deal->id, 'مشورةُ المكتب.pdf'));
        $d = $this->privileged($this->signed(['name' => 'مذكرةُ المكتب']));
        $this->actingAs($by = $this->counsel());
        $this->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertSee($a->original_name);
        $this->assertCount(0, $this->trace(Privilege::OPENED), 'رؤيةُ اسمها في سجلّها ليست فتحاً لها');
        $this->assertSame('رأيُ المحامي في النزاع', $this->get(route('att.dl', $a->id))->assertOk()->streamedContent());
        $this->get(route('m.show', ['files', $d->id]))->assertOk()->assertSee('هذه الوثيقةُ سريةٌ مهنياً');
        $rows = $this->trace(Privilege::OPENED);
        $this->assertCount(2, $rows);
        foreach ([$a->id, $d->id] as $i => $id) $this->assertSame([$by->id, null, null, Privilege::NAMELESS, $id], [$rows[$i]->user_id, $rows[$i]->module, $rows[$i]->record_id, $rows[$i]->name, json_decode((string) $rows[$i]->after, true)['paper']]);

        // أثرٌ لم يُكتب: لا تُعطى الورقة
        $got = DB::table('download_log')->count();
        \App\Models\AuditEntry::creating(function ($e) { if ($e->action === Privilege::OPENED) throw new \RuntimeException('تعذّر القيد'); });
        foreach ([route('att.dl', $a->id), route('att.view', $a->id), route('m.show', ['files', $d->id])] as $door) {
            $this->assertSame('تعذّر القيد', $this->getJson($door)->assertStatus(500)->json('message'), $door);
        }
        $this->assertSame($got, DB::table('download_log')->count());
    }

    public function test_two_do_not_mark_one_paper(): void
    {
        $d = $this->signed(['name' => 'مذكرةُ المكتب']);
        $stale = Document::query()->findOrFail($d->id);
        $this->privileged($d, 'السببُ الأول');
        $this->actingAs($by = $this->counsel());
        $this->assertArrayHasKey('reason', $this->refusal(fn () => Privilege::mark($by, $stale, 'السببُ الثاني')));
        $this->assertSame('السببُ الأول', $d->fresh()->privilege_reason);
    }

    public function test_the_same_file_left_unmarked_elsewhere_is_said_to_who_holds_the_right(): void
    {
        $a = $this->paper('contracts', $this->deal->id);
        $deal = fn (string $title, string $co) => (string) Contract::create(['title' => $title, 'type' => 'توريد', 'company_id' => $co])->id;
        $copy = $this->paper('contracts', $near = $deal('عقدُ الصيانة', $this->co->id), 'نسخةٌ منها.txt');
        $this->paper('contracts', $deal('عقدُ الأخت', $this->sister->id), 'نسخةٌ ثانية.txt');
        $this->paper('contracts', $deal('عقدُ التنظيف', $this->co->id), 'غيرُها.txt', 'نصٌّ آخر');
        $this->privileged($a);
        $page = fn (\App\Models\User $u) => $this->actingAs($u)->get(route('m.show', ['contracts', $this->deal->id]))->assertOk();
        $page($this->counsel())->assertSee('والملفُّ نفسُه غيرُ موسوم')->assertSee(route('m.show', ['contracts', $near]) . '#attachments', false)->assertSee('ومنه ملف واحد حيث لا تقرأ')->assertDontSee('عقدُ الأخت')->assertDontSee('عقدُ التنظيف');
        $page($this->clerk())->assertDontSee('والملفُّ نفسُه');
        $this->privileged($copy);
        $page($this->counsel())->assertSee('في مكانٍ آخر:')->assertDontSee('عقدُ الصيانة');
        // والوثيقةُ بملفِّها
        $d = $this->signed(['name' => 'مذكرةُ المكتب']);
        Storage::disk('local')->put($d->att_id, 'نصٌّ آخر');
        $this->privileged($d);
        $this->actingAs($this->counsel())->get(route('m.show', ['files', $d->id]))->assertOk()->assertSee('والملفُّ نفسُه غيرُ موسوم')->assertSee('عقدُ التنظيف');
    }

    public function test_what_is_attached_to_a_marked_document_is_held_with_it_and_is_lifted_with_it(): void
    {
        $d = $this->signed(['name' => 'مذكرةُ المكتب']);
        $a = $this->paper('files', $d->id, 'مسودةُ المذكرة.txt');
        $this->privileged($d);
        $later = $this->paper('files', $d->id, 'نسخةٌ أحدث.txt');
        foreach ([$a, $later] as $x) $this->assertTrue(DocumentPolicy::privileged($x));
        $this->confirmed($by = $this->counsel());
        $this->ask('attachment', $a->id, ['do' => 'lift', 'reason' => 'لم تعد مشورة'])->assertSessionHasErrors(['reason' => 'سريتُها من الوثيقة التي هي ملفُّها، فتُرفع عنها.']);
        $this->ask('attachment', $a->id, ['do' => 'mark', 'reason' => 'وهذه أيضاً'])->assertSessionHasErrors('reason');
        $this->get(route('m.show', ['files', $d->id]))->assertOk()->assertSee('سريتُها من الوثيقة التي هي ملفُّها');
        $this->ask('document', $d->id, ['do' => 'lift', 'reason' => 'لم تعد مشورة'])->assertSessionHasNoErrors()->assertRedirect(route('m.show', ['files', $d->id]) . '#privilege');
        foreach ([$a, $later] as $x) $this->assertFalse(DocumentPolicy::privileged($x));
        $this->assertNull($d->fresh()->privileged_sum);
    }
}
