<?php

namespace Tests\Feature\Platform;

use App\Models\Approval;
use App\Models\ApprovalEvent;
use App\Models\Attachment;
use App\Models\ContractSigner;
use App\Models\HubNotification;
use App\Models\Purchase;
use App\Models\SignRequest;
use App\Models\User;
use App\Models\VaultSecret;
use App\Support\Documents\Esign\EsignFinalizer;
use App\Support\Platform\Approvals\ApprovalContent;
use App\Support\Platform\Approvals\ApprovalLife;
use App\Support\Platform\ApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/** E-080: معدُّ الطلب لا يعتمده، ولا يُعتمد غيرُ ما عُرض، والتغيّرُ يُسقط الحسم. */
class ApprovalContentTest extends TestCase
{
    use InteractsWithMobileAuth, MakesApprovals;

    // ── عيوبٌ كانت قائمة ──

    public function test_restoring_an_old_version_never_reopens_a_decided_request(): void
    {
        $this->seedCore();
        $t = $this->aTask();
        $ap = $this->protectedEdit($this->employee, $t, ['status' => 'قيد التنفيذ'], ['status']);
        $this->actingAs($this->owner);
        $this->assertTrue(ApprovalService::decide($ap, 'approve', $this->owner)->decided());

        $this->post(route('m.version.restore', ['approvals', $ap->id, 1]));
        $after = $ap->fresh();
        $this->assertSame('معتمد', $after->status, 'استعادةُ نسخةٍ أعادت طلباً نُفّذ إلى الانتظار، فيُنفَّذ مرّتين');
        $this->assertNotNull($after->decided_at);
        $this->assertSame((string) $this->owner->id, (string) $after->decided_by);

        // ولا يُعرض زرٌّ يردّه الخادم
        $page = (string) $this->get("/m/approvals/{$ap->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString(route('m.version.restore', ['approvals', $ap->id, 1]), $page);

        // ومن يملك التعديلَ دون الملكيّة لا يمحو أثرَ القرار ولا الحمولة
        $this->actingAs($this->employee)->post(route('m.version.restore', ['approvals', $ap->id, 1]));
        $this->assertSame((string) $this->owner->id, (string) $ap->fresh()->decided_by);
        $kept = (array) $ap->fresh()->payload;
        $this->assertSame(['status'], array_keys($kept));
        $this->assertSame('قيد التنفيذ', $kept['status']);
    }

    public function test_a_field_hidden_from_the_approver_is_not_shown_to_them(): void
    {
        $this->seedCore();
        $t = $this->aTask(['description' => 'التفصيلُ الحاليّ 918273']);
        $ap = $this->protectedEdit($this->employee, $t, ['title' => 'عنوانٌ جديد', 'desc' => 'تفصيلٌ مطلوب 645546'], ['title', 'desc']);
        $blind = $this->approver('blind@test.local', ['field_rules' => ['tasks' => ['desc' => 'hide']]]);

        $html = $this->actingAs($blind)->get("/m/approvals/{$ap->id}")->assertOk()->getContent();
        $this->assertMaskedValueAbsent($html, '918273', 'القيمةُ الحاليّة لحقلٍ محجوبٍ عُرضت على معتمِدٍ لا يراه');
        $this->assertMaskedValueAbsent($html, '645546', 'القيمةُ المطلوبة لحقلٍ محجوبٍ عُرضت على معتمِدٍ لا يراه');
        $this->assertStringContainsString('عنوانٌ جديد', $html);
        // ومن يراه يراه
        $this->assertStringContainsString('645546', (string) $this->actingAs($this->owner)->get("/m/approvals/{$ap->id}")->getContent());
    }

    /** نقاطٌ في الخانتين لا تقول للمعتمِد إنّ السرَّ يتغيّر: يُقال إنه جديد، ولا يُعرض لا هو ولا ما قبله */
    public function test_a_secret_that_will_change_is_said_and_never_shown(): void
    {
        $this->seedCore();
        $v = VaultSecret::create(['title' => 'لوحةُ الخادم', 'type' => 'كلمة مرور', 'secret_cipher' => 'OLD-VALUE-3131']);
        $boss = $this->approver('boss@test.local');
        $page = function (array $in) use ($v, $boss) {
            $this->actingAs($this->owner);
            $ap = ApprovalService::submit(hub_mod('vault'), 'vault', 'e', $v->fresh(), Request::create('/', 'POST', $in), array_keys($in));

            return (string) $this->actingAs($boss)->get("/m/approvals/{$ap->id}")->assertOk()->getContent();
        };

        $said = $page(['title' => 'اسمٌ آخر', 'secret' => 'NEW-VALUE-7788']);
        $this->assertStringContainsString('قيمة جديدة', $said);
        foreach (['NEW-VALUE-7788', 'OLD-VALUE-3131'] as $secret) $this->assertStringNotContainsString($secret, $said);

        $same = $page(['title' => 'اسمٌ ثالث', 'secret' => 'OLD-VALUE-3131']);
        $this->assertStringContainsString('اسمٌ ثالث', $same);
        $this->assertStringNotContainsString('قيمة جديدة', $same, 'السرُّ نفسُه ليس تغييراً');
    }

    public function test_custom_fields_survive_and_are_shown_when_a_request_touches_them(): void
    {
        $this->seedCore();
        $this->hubSetting('custom.fields', json_encode(['tasks' => [
            ['key' => 'po_no', 'label' => 'رقمُ أمر العميل', 'type' => 'text'], ['key' => 'urgent', 'label' => 'عاجل', 'type' => 'bool']]]));
        $t = $this->aTask();
        $t->forceFill(['custom' => ['po_no' => 'PO-774411', 'urgent' => true]])->save();

        // طلبٌ على الحالة وحدَها: ما لم يُذكر فيه لا يُمحى
        $ap = $this->protectedEdit($this->employee, $t, ['status' => 'قيد التنفيذ'], ['status']);
        $this->actingAs($this->owner);
        $this->assertTrue(ApprovalService::decide($ap, 'approve', $this->owner)->decided());
        $custom = (array) $t->fresh()->custom;
        $this->assertSame('PO-774411', $custom['po_no'] ?? null, 'اعتمادُ تغيير الحالة محا حقلاً مخصّصاً لم يذكره الطلب');
        $this->assertTrue((bool) ($custom['urgent'] ?? false));

        // وطلبٌ يغيّرها يُري المعتمدَ ما سيتغيّر
        $ap2 = $this->protectedEdit($this->employee, $t, ['custom' => ['po_no' => 'PO-990022', 'urgent' => '1']], ['custom']);
        $html = (string) $this->actingAs($this->owner)->get("/m/approvals/{$ap2->id}")->assertOk()->getContent();
        $this->assertStringContainsString('رقمُ أمر العميل', $html, 'يُنفَّذ باعتماده تغييرٌ لا تعرضه الصفحة');
        $this->assertStringContainsString('PO-990022', $html);
    }

    // ── البصمة ──

    private function digestOnPage(User $u, Approval $ap): string
    {
        $html = (string) $this->actingAs($u)->get("/m/approvals/{$ap->id}")->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen_digest" value="([0-9a-f]{64})"/', $html, $m), 'الصفحةُ لا تحمل بصمةَ ما عرضته');

        return $m[1];
    }

    public function test_a_request_that_changed_after_it_was_shown_is_not_decided(): void
    {
        $this->seedCore();
        $boss = $this->approver('boss@test.local');
        $ap = $this->workRequest($this->employee, $boss);
        $this->assertSame(ApprovalContent::digest($ap), $ap->payload_digest);
        $read = $this->digestOnPage($boss, $ap);

        // عدّل صاحبُه المبلغَ بعد أن فُتح
        $this->actingAs($this->employee);
        $ap->fresh()->forceFill(['amount' => 9000])->save();
        $this->actingAs($boss)->post("/approvals/{$ap->id}/approve", ['seen_digest' => $read])->assertSessionHasErrors('approval');
        $this->assertSame('معلّق', $ap->fresh()->status, 'اعتُمد مبلغٌ لم يره المعتمِد');
        $this->post("/approvals/{$ap->id}/reject", ['seen_digest' => $read])->assertSessionHasErrors('approval');
        $this->assertSame('معلّق', $ap->fresh()->status);
        $no = ApprovalEvent::where('approval_id', $ap->id)->where('action', 'refused')->orderBy('id')->get();
        $this->assertSame(['digest_mismatch', 'digest_mismatch'], $no->pluck('reason')->all());
        $this->assertSame([$read, $read], $no->pluck('seen_digest')->all());
        $this->assertSame([(string) $boss->id], $no->pluck('actor_id')->unique()->values()->all());

        // ومرفقٌ أُضيف بعد القراءة تغيُّرٌ أيضاً
        $read = $this->digestOnPage($boss, $ap);
        Attachment::create(['module' => 'approvals', 'record_id' => $ap->id, 'disk' => 'local', 'path' => 'x/quote.pdf', 'original_name' => 'quote.pdf', 'size' => 10]);
        $this->post("/approvals/{$ap->id}/approve", ['seen_digest' => $read])->assertSessionHasErrors('approval');

        // وبعد أن يقرأه من جديد يعتمده، ويُحفظ على أيِّ محتوى وافق
        $this->post("/approvals/{$ap->id}/approve", ['seen_digest' => $this->digestOnPage($boss, $ap)])->assertSessionHasNoErrors();
        $done = $ap->fresh();
        $this->assertSame('معتمد', $done->status);
        $this->assertSame(ApprovalContent::digest($done), $done->decided_digest);

        // وتغيّرُه بعد القرار يُقال على صفحته، والقرارُ يبقى (الافتراض)
        $this->actingAs($this->employee);
        $done->forceFill(['amount' => 12000])->save();
        $this->assertSame('معتمد', $done->fresh()->status);
        $this->assertStringContainsString('تغيّر محتوى هذا الطلب بعد قراره', (string) $this->actingAs($boss)->get("/m/approvals/{$ap->id}")->getContent());
    }

    /**
     * من يعرف المحتوى كلَّه إلا حقلاً محجوباً عنه يجرّب قيمَه حتى تطابق البصمة. فما يُرسل منها بمفتاح الخادم،
     * والمخزونةُ لا تخرج: لا في الواجهات ولا في التدقيق ولا في نسخ الطلب.
     */
    public function test_a_fingerprint_does_not_give_away_a_masked_value(): void
    {
        $this->seedCore();
        $boss = $this->approver('boss@test.local');
        $ap = $this->workRequest($this->employee, $boss);
        $raw = fn () => array_unique(array_map(fn (array $c) => ApprovalContent::hash($c), [ApprovalContent::of($ap->fresh()),
            ['content' => ApprovalContent::of($ap->fresh()), 'target' => null]]));
        $bell = HubNotification::create(['user_id' => $boss->id, 'kind' => 'approval', 'text' => 'طلبٌ ينتظرك', 'module' => 'approvals', 'record_id' => $ap->id, 'created_at' => now()]);
        $doors = function () use ($ap, $boss, $bell) {
            $out = ['صفحةُ الطلب' => (string) $this->actingAs($boss)->get("/m/approvals/{$ap->id}")->assertOk()->getContent(),
                'الإشعارات' => (string) $this->get(route('notifications.index', ['n' => $bell->id]))->assertOk()->getContent(),
                'بوابتي' => (string) $this->get(route('portal.me'))->assertOk()->getContent()];
            $this->app['auth']->forgetGuards();
            $out['واجهةُ التكامل'] = (string) $this->getJson("/api/v1/approvals/{$ap->id}", ['Authorization' => 'Bearer ' . $this->apiToken($boss)])->assertOk()->getContent();
            $this->app['auth']->forgetGuards();
            $phone = $this->bearer($this->mobileLogin($boss)['access_token']);
            foreach (["approvals/{$ap->id}", 'sync/approvals'] as $url) $out[$url] = (string) $this->getJson("/api/mobile/v1/{$url}", $phone)->assertOk()->getContent();
            $this->flushHeaders();
            $out['التدقيق'] = DB::table('audits')->where('module', 'approvals')->where('record_id', $ap->id)->orderBy('id')->get(['before', 'after'])->toJson();
            $out['النسخ'] = DB::table('record_versions')->where('module', 'approvals')->where('record_id', $ap->id)->orderBy('id')->pluck('snapshot')->toJson();

            return $out;
        };
        $mine = null;
        foreach ([false, true] as $decided) {
            if ($decided) $this->assertTrue(ApprovalService::decide((string) $ap->id, 'approve', $boss, ['seen_digest' => $mine])->decided());
            $pages = $doors();
            if (! $decided) {
                // وما يُرسل من القائمة ومن صفحة الإشعار يُقبل مع القرار
                foreach (['بوابتي', 'الإشعارات'] as $door) $this->assertSame(1, preg_match('/name="seen_digest" value="([0-9a-f]{64})"/', $pages[$door], $m), $door);
                $this->assertTrue(ApprovalContent::matches($ap->fresh(), $mine = $m[1]));
            }
            foreach ($pages as $door => $text) {
                foreach ($raw() as $hash) $this->assertFalse(str_contains($text, $hash), $door . ($decided ? ' بعد القرار' : ''));
                $this->assertFalse(str_contains($text, 'payload_digest') || str_contains($text, 'decided_digest'), $door);
            }
        }
    }

    public function test_content_written_behind_the_model_is_not_decided_blindly(): void
    {
        $this->seedCore();
        $boss = $this->approver('boss@test.local');
        $ap = $this->workRequest($this->employee, $boss);
        DB::table('approvals')->where('id', $ap->id)->update(['amount' => 77000]);

        // تطبيقٌ قديمٌ لا يرسل بصمة: كان يعتمد ما تغيّر من وراء بابه
        $this->actingAs($boss);
        $r = ApprovalService::decide((string) $ap->id, 'approve', $boss);
        $this->assertSame('digest_missing', $r->reason);
        $this->assertSame('معلّق', $ap->fresh()->status);
        // ومن قرأه الآن وأرسل بصمةَ ما قرأ يحسمه
        $this->post("/approvals/{$ap->id}/approve", ['seen_digest' => $this->digestOnPage($boss, $ap)])->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $ap->fresh()->status);
    }

    public function test_an_older_app_and_older_requests_work_as_before(): void
    {
        $this->seedCore();
        $boss = $this->approver('boss@test.local');
        // تطبيقٌ لا يعرف البصمة، وطلبٌ جديد
        $ap = $this->workRequest($this->employee, $boss);
        $this->actingAs($boss)->post("/approvals/{$ap->id}/approve")->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $ap->fresh()->status);

        // وطلبٌ سبق الهجرة: بلا بصمة ولا موعد، ويُحسم كما كان يُحسم — وإن تغيّر محتواه من قبل
        $this->hubSetting('approval.expire_days', '1');
        $id = (string) Str::uuid();
        DB::table('approvals')->insert(['id' => $id, 'title' => 'قديم', 'type' => 'مصروف', 'amount' => 10, 'approver_id' => $boss->id,
            'requested_by' => $this->employee->id, 'status' => 'معلّق', 'created_at' => now()->subYear(), 'updated_at' => now()->subYear()]);
        DB::table('approvals')->where('id', $id)->update(['amount' => 20]);
        $this->assertSame(0, ApprovalLife::expireDue());
        $old = Approval::findOrFail($id);
        $this->actingAs($this->employee);
        $old->forceFill(['amount' => 30])->save();
        $this->assertNull($old->fresh()->payload_digest, 'خُتمت بصمةٌ على طلبٍ سبق الهجرة');
        $this->assertNull($old->fresh()->expires_at);
        $this->actingAs($boss)->post("/approvals/{$id}/approve")->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $old->fresh()->status);
    }

    /** المبلغُ نفسُه بصمةٌ واحدة، وترتيبُ مفاتيح الحمولة لا يغيّرها (MySQL 8 يعيد ترتيبها) */
    public function test_the_digest_follows_the_content_and_nothing_else(): void
    {
        $this->seedCore();
        $ap = $this->workRequest($this->employee, null, ['payload' => ['b' => 1, 'a' => ['y' => 'س', 'x' => null]]]);
        $was = $ap->payload_digest;
        $same = fn (array $set) => ApprovalContent::digest(tap(Approval::findOrFail($ap->id))->forceFill($set));
        $this->assertSame($was, $same(['amount' => '1500.000']));
        $this->assertSame($was, $same(['payload' => ['a' => ['x' => null, 'y' => 'س'], 'b' => 1]]));
        $this->assertSame($was, $same(['approver_id' => (string) $this->owner->id, 'chain' => ['x'], 'status' => 'معتمد']), 'نقلُ الطلب لمعتمِدٍ آخر ليس تغييراً في محتواه');
        foreach ([['amount' => '1500.001'], ['reason' => 'غيرُه'], ['title' => 'غيرُه'], ['payload' => ['b' => 2, 'a' => ['y' => 'س', 'x' => null]]],
            ['due' => '2027-01-01'], ['custom' => ['k' => 'v']], ['currency' => 'USD'], ['details' => 'تفصيل']] as $change) {
            $this->assertNotSame($was, $same($change), (string) json_encode($change, JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_a_reader_without_the_module_does_not_read_its_values_from_the_request(): void
    {
        $this->seedCore();
        $t = $this->aTask(['title' => 'مهمةٌ سرّية', 'description' => 'التفصيلُ الحاليّ 918273']);
        $ap = $this->protectedEdit($this->employee, $t, ['desc' => 'تفصيلٌ مطلوب 645546'], ['desc']);
        $none = $this->approver('none@test.local', ['matrix' => ['approvals' => ['v' => 1]], 'flags' => []]);
        $html = (string) $this->actingAs($none)->get("/m/approvals/{$ap->id}")->assertOk()->getContent();
        $this->assertMaskedValueAbsent($html, '918273');
        $this->assertMaskedValueAbsent($html, '645546');
        $this->assertStringContainsString('خارجَ ما تراه', $html);
    }

    /** ما لا يملك المعتمِدُ كتابتَه لا يُكتب باعتماده — ويُقال، لا «نُفّذ طلبك» مطلقة */
    public function test_what_the_approver_cannot_write_is_said_not_claimed(): void
    {
        $this->seedCore();
        $t = $this->aTask(['description' => 'قديم']);
        $ap = $this->protectedEdit($this->employee, $t, ['title' => 'عنوانٌ جديد', 'desc' => 'جديد'], ['title', 'desc']);
        $half = $this->approver('half@test.local', ['field_rules' => ['tasks' => ['desc' => 'ro']]]);
        $this->actingAs($half);
        $r = ApprovalService::decide((string) $ap->id, 'approve', $half);
        $this->assertTrue($r->decided());
        $this->assertSame('عنوانٌ جديد', $t->fresh()->title);
        $this->assertSame('قديم', $t->fresh()->description);
        $this->assertStringContainsString('لم يُكتب ما لا يملك المعتمِدُ كتابتَه (حقل واحد)', $r->message);
        $this->assertStringContainsString('حقل واحد', (string) HubNotification::where('user_id', $this->employee->id)->where('kind', 'approval')->orderByDesc('created_at')->value('text'));
    }

    /** قيمةُ قرارٍ ليست له («معتمد» على أمرٍ أعدّه) لا يكتبها محرّكُ التعبئة باعتماده: كان يُوعد بها ثم يُقال «يطابق المطلوب أصلاً» */
    public function test_a_decision_value_that_is_not_theirs_is_not_promised(): void
    {
        $this->seedCore();
        $buyer = $this->approver('buyer@test.local');
        $this->actingAs($buyer);
        $po = Purchase::create(['doc_no' => 'PO-1', 'amount' => 90, 'status' => 'مسودة', 'supplier_id' => \App\Models\Supplier::create(['name' => 'مورّد'])->id]);
        $po->forceFill(['created_by' => $buyer->id])->saveQuietly();
        $ask = function (array $payload) use ($po): Approval {
            $this->actingAs($this->employee);

            return ApprovalService::submit(hub_mod('purchases'), 'purchases', 'e', $po->fresh(), Request::create('/', 'POST', $payload));
        };
        $page = fn (User $u, Approval $ap) => html_entity_decode((string) $this->actingAs($u)->get("/m/approvals/{$ap->id}")->assertOk()->getContent());

        // وحدَها: يُقال قبل الحسم إنّ شيئاً لن يُكتب، ولماذا
        $ap = $ask(['status' => 'معتمد']);
        $html = $page($buyer, $ap);
        $this->assertStringContainsString('قرارٌ ليس لك في هذا السجل، فلا يُكتب باعتمادك', $html);
        $this->assertStringContainsString('لن يُكتب شيءٌ من هذا الطلب باعتمادك', $html);
        foreach ([$this->owner, $this->approver('other@test.local')] as $may) {
            $html = $page($may, $ap);
            $this->assertStringNotContainsString('فلا يُكتب باعتمادك', $html, $may->email);
            $this->assertStringNotContainsString('لن يُكتب شيءٌ', $html, $may->email);
        }

        // ومع غيرها: يُكتب ما له، ويُقال ما رُدّ للطرفين
        $ap = $ask(['status' => 'معتمد', 'no' => 'PO-2']);
        $this->assertStringNotContainsString('لن يُكتب شيءٌ', $page($buyer, $ap));
        $r = ApprovalService::decide((string) $ap->id, 'approve', $buyer);
        $this->assertSame([200, 'PO-2', 'مسودة'], [$r->status, $po->fresh()->doc_no, $po->fresh()->status]);
        $this->assertStringContainsString('لم يُكتب ما لا يملك المعتمِدُ كتابتَه (حقل واحد)', $r->message);
        $this->assertStringContainsString('حقل واحد', (string) HubNotification::where('user_id', $this->employee->id)->where('record_id', $ap->id)->value('text'));

        // ومن يحقّ له الاعتمادُ لا يكتب المبلغَ ويعتمده في حفظةٍ واحدة: يُسأل على السجل وقد كُتب فيه ما سوى القرار
        $other = User::where('email', 'other@test.local')->firstOrFail();
        $ap = $ask(['status' => 'معتمد', 'amount' => 500]);
        $this->assertStringContainsString('قرارٌ ليس لك في هذا السجل', $page($other, $ap));
        $this->assertTrue(ApprovalService::decide((string) $ap->id, 'approve', $other)->decided());
        $this->assertSame([500.0, 'مسودة'], [(float) $po->fresh()->amount, $po->fresh()->status], 'وما قيل قبل الحسم هو ما وقع');

        // ومن يحقّ له يكتبها
        $ap = $ask(['status' => 'معتمد']);
        $this->actingAs($this->owner);
        $this->assertSame('اعتُمدت العملية ونُفّذت', ApprovalService::decide((string) $ap->id, 'approve', $this->owner)->message);
        $this->assertSame('معتمد', $po->fresh()->status);
    }

    // ── الحفظُ بعد القرار ──

    /** قُرئ الطلبُ معلّقاً، وحُسم أو عُدّل قبل أن يُحفظ التعديل: لا يُكتب فوقه من أيِّ باب */
    public function test_a_save_read_before_the_decision_is_refused_after_it(): void
    {
        $this->seedCore();
        $boss = $this->approver('boss@test.local');
        $body = ['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'amount' => '9000', 'reason' => 'سبب', 'approverId' => $boss->id];
        // يُحسم بين قراءة طلب التعديل للسجل وحفظه
        $between = function (Approval $ap, \Closure $edit) use ($boss) {
            $done = false;
            Approval::retrieved(function (Approval $x) use (&$done, $ap, $boss) {
                if ($done || $x->id !== $ap->id) return;
                $done = true;
                DB::table('approvals')->where('id', $ap->id)->update(['status' => 'معتمد', 'decided_at' => now(), 'decided_by' => $boss->id, 'version' => DB::raw('version + 1')]);
            });
            $r = $edit();
            $this->assertTrue($done);
            $this->assertSame(['معتمد', '1500.000'], [$ap->fresh()->status, (string) $ap->fresh()->amount], 'معتمدٌ بمبلغٍ لم يره من اعتمده');

            return $r;
        };
        $say = 'تغيّر هذا الطلب أو حُسم بينما كنت تعدّله';

        $ap = $this->workRequest($this->employee, $boss);
        $r = $between($ap, fn () => $this->actingAs($this->employee)->put(route('m.update', ['approvals', $ap->id]), $body));
        $r->assertSessionHasErrors('_version');
        $this->assertStringContainsString($say, session('errors')->first('_version'));

        $key = ['Authorization' => 'Bearer ' . $this->apiToken($this->owner)];
        foreach (['putJson' => $body, 'patchJson' => ['amount' => '9000']] as $verb => $in) {
            $ap = $this->workRequest($this->employee, $boss);
            $now = (int) $ap->version + 1;
            $between($ap, function () use ($verb, $ap, $in, $key) {
                $this->app['auth']->forgetGuards();

                return $this->{$verb}('/api/v1/approvals/' . $ap->id, $in, $key);
            })->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT')->assertJsonPath('details.current_version', $now);
        }

        // ونسخةٌ واحدةٌ تُحفظ مرّتين لا يردّها القفل
        $ap = $this->workRequest($this->employee, $boss);
        $one = Approval::findOrFail($ap->id);
        $one->forceFill(['reason' => 'أوّل'])->save();
        $one->forceFill(['reason' => 'ثانٍ'])->save();
        $this->assertSame('ثانٍ', $ap->fresh()->reason);
        // والاستعادةُ من السلة حفظٌ كذلك
        $ap->fresh()->delete();
        $this->assertTrue(Approval::withTrashed()->findOrFail($ap->id)->restore());
    }

    // ── بابُ التوقيع ──

    private function signFor(Approval $ap, User $by, ?string $email = null): SignRequest
    {
        $this->actingAs($by);
        $req = SignRequest::create(['title' => 'اعتماد: ' . $ap->title, 'body' => 'نص', 'token' => Str::random(48), 'pass' => 'x',
            'verify_code' => 'LYN-' . Str::upper(Str::random(8)), 'doc_hash' => hash('sha256', 'نص'), 'mode' => 'مفرد', 'status' => 'وُقّع',
            'link_module' => 'approvals', 'link_id' => $ap->id, 'opts' => [], 'created_by' => $by->id]);
        ContractSigner::create(['request_id' => $req->id, 'order' => 1, 'role' => 'موقّع', 'name' => 'موقّع', 'email' => $email,
            'token' => Str::random(48), 'status' => 'وُقّع']);

        return $req;
    }

    public function test_the_author_cannot_approve_their_own_request_by_signing_it(): void
    {
        $this->seedCore();
        [$me, $boss] = [$this->approver('me@test.local'), $this->approver('boss@test.local')];
        $ap = $this->workRequest($me, $boss);
        // أنشأ طلبَ التوقيع لنفسه ووقّعه ببريده
        EsignFinalizer::completeLinked($this->signFor($ap, $me, 'me@test.local'), 'أنا', Request::create('/'));
        $this->assertSame('معلّق', $ap->fresh()->status, 'اعتمد صاحبُ الطلب طلبَه من باب التوقيع');

        // وبلا بريدٍ يعرّف الموقّع: من أنشأ الرابط هو صاحبُ الطلب
        EsignFinalizer::completeLinked($this->signFor($ap, $me), 'فلان', Request::create('/'));
        $this->assertSame('معلّق', $ap->fresh()->status, 'اعتمد طلبَه بتوقيعٍ لا يُعرف صاحبُه من رابطٍ أنشأه هو');

        // ولا معتمِدٌ لا ينتظره الطلب: تردّه الشاشة، فلا يفتح له التوقيعُ باباً
        $this->approver('other@test.local');
        EsignFinalizer::completeLinked($this->signFor($ap, $me, 'other@test.local'), 'غيرُه', Request::create('/'));
        $this->assertSame('معلّق', $ap->fresh()->status);

        // وتوقيعُ من ينتظره يعتمده كما كان، ويُعرف من حسمه
        EsignFinalizer::completeLinked($this->signFor($ap, $me, 'boss@test.local'), 'المدير', Request::create('/'));
        $this->assertSame('معتمد', $ap->fresh()->status);
        $this->assertSame((string) $boss->id, (string) $ap->fresh()->decided_by);
        $this->assertSame(['signer_is_author', 'signer_unknown', 'signer_no_right'], ApprovalEvent::where('approval_id', $ap->id)->where('action', 'refused')->orderBy('id')->pluck('reason')->all());
    }

    /** والوثيقةُ التي أُرسلت على محتوى لا تعتمد غيرَه، وما سبق الدفعةَ بلا بصمةٍ يعتمد كما كان */
    public function test_a_signature_approves_what_was_signed(): void
    {
        $this->seedCore();
        $boss = $this->approver('boss@test.local');
        $ap = $this->workRequest($this->employee, $boss);
        $req = $this->signFor($ap, $this->employee, 'boss@test.local');
        $req->forceFill(['opts' => ['approval_digest' => ApprovalContent::digest($ap)]])->save();
        $this->actingAs($this->employee);
        $ap->fresh()->forceFill(['amount' => 9000])->save();
        EsignFinalizer::completeLinked($req->fresh(), 'المدير', Request::create('/'));
        $this->assertSame('معلّق', $ap->fresh()->status, 'اعتمد التوقيعُ محتوى تغيّر بعد إرساله');

        $old = $this->signFor($ap->fresh(), $this->employee, 'boss@test.local');       // بلا بصمة: كما كان قبل الدفعة
        EsignFinalizer::completeLinked($old, 'المدير', Request::create('/'));
        $this->assertSame('معتمد', $ap->fresh()->status);
    }
}
