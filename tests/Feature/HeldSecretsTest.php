<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Carrier;
use App\Models\PhoneNumber;
use App\Models\Role;
use App\Models\User;
use App\Models\VaultSecret;
use App\Support\Platform\Approvals\ApprovalContent;
use App\Support\Platform\ApprovalService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * سرٌّ عُدّل تحت قاعدة موافقة كان ينتظر القرارَ بنصّه: في الطلب، وفي قيد التدقيق، وفي نسخة الطلب، وفي ردّ `/api/v1/approvals`
 * لكلِّ من يقرأ الموافقات. والشاشةُ تعرضه «••••».
 */
class HeldSecretsTest extends TestCase
{
    use InteractsWithMobileAuth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->hubSetting('approval.rules', 'vault:ed, phones:e, carriers:e');
    }

    public function test_a_secret_waiting_for_approval_is_written_nowhere_as_it_was_typed(): void
    {
        $secret = $this->secret('كلمة قديمة 1');
        $ap = $this->ask($secret, 'NEW-VALUE-7788');

        $this->assertSame([], $this->foundAt('NEW-VALUE-7788'));
        $this->assertSame('لوحة الخادم', $ap->payload['title'], 'وما ليس سراً يبقى كما هو');

        $this->approve($ap);
        $this->assertSame('NEW-VALUE-7788', $secret->fresh()->secret_cipher);
        $this->assertSame([], $this->foundAt('NEW-VALUE-7788'));
    }

    /** أسرارُ الخطوط وبوّابات الشحن تمرّ من الباب نفسِه، ومن الهاتف كذلك */
    public function test_every_module_that_keeps_a_secret_and_the_phone_too(): void
    {
        $line = PhoneNumber::create(['number' => '+96550001122', 'pin' => '1111', 'puk' => '11112222', 'status' => 'نشط']);
        $carrier = Carrier::create(['name' => 'شركة شحن', 'portal_password' => 'old-pass-1']);
        $h = $this->bearer($this->mobileLogin($this->employee, 'inst-held-secret-1')['access_token']);

        $this->withHeaders($h)->patchJson("/api/mobile/v1/phones/{$line->id}", ['pin' => '90817263', 'puk' => '55443322'])->assertStatus(202);
        $this->withHeaders($h)->patchJson("/api/mobile/v1/carriers/{$carrier->id}", ['portalPassword' => 'NEW-PORTAL-4455'])->assertStatus(202);

        foreach (['90817263', '55443322', 'NEW-PORTAL-4455'] as $typed) $this->assertSame([], $this->foundAt($typed), $typed);

        Approval::orderBy('id')->get()->each(fn (Approval $ap) => $this->approve($ap));
        $this->assertSame(['90817263', '55443322'], [$line->fresh()->pin, $line->fresh()->puk]);
        $this->assertSame('NEW-PORTAL-4455', $carrier->fresh()->portal_password);
    }

    /** الطلبُ يحمل ما كتبه صاحبُه لحقولٍ قد لا يراها قارئُ الموافقات. وشاشتُه تعرض منه ما يحقّ لقارئها */
    public function test_the_api_does_not_hand_out_what_was_asked_for(): void
    {
        $ap = $this->ask($this->secret('كلمة قديمة 1'), 'NEW-VALUE-7788');

        foreach ([$this->viewer, $this->owner] as $reader) {
            $h = ['Authorization' => 'Bearer ' . $this->apiToken($reader)];
            $one = $this->withHeaders($h)->getJson("/api/v1/approvals/{$ap->id}")->assertOk()->json('data');
            $all = $this->withHeaders($h)->getJson('/api/v1/approvals')->assertOk()->json('data');
            $this->assertArrayNotHasKey('payload', $one);
            $this->assertArrayNotHasKey('payload', $all[0]);
            $this->assertSame($ap->title, $one['title']);
        }
    }

    public function test_whoever_decides_is_told_that_the_secret_changes(): void
    {
        $page = fn (Approval $ap) => preg_replace('/\s+/u', ' ', strip_tags($this->actingAs($this->owner)->get("/m/approvals/{$ap->id}")->assertOk()->getContent()));

        $said = $page($this->ask($this->secret('كلمة قديمة 1'), 'NEW-VALUE-7788'));
        $this->assertStringContainsString('قيمة جديدة', $said);
        $this->assertStringNotContainsString('NEW-VALUE-7788', $said);

        $same = $page($this->ask($this->secret('كلمة قديمة 1'), 'كلمة قديمة 1', ['title' => 'اسم آخر']));
        $this->assertStringNotContainsString('قيمة جديدة', $same);
        $this->assertStringContainsString('اسم آخر', $same);
    }

    /** من نسخ معمّى من قاعدة البيانات ولصقه لا يُفكّ له: يعود النصُّ الذي كتبه */
    public function test_a_ciphertext_typed_as_the_secret_stays_what_was_typed(): void
    {
        $stolen = (string) DB::table('vault_secrets')->where('id', $this->secret('سر غيره')->id)->value('secret_cipher');
        $mine = $this->secret('كلمة قديمة 1');

        $this->approve($this->ask($mine, $stolen));

        $this->assertSame($stolen, $mine->fresh()->secret_cipher);
    }

    /** بُدّل مفتاحُ التطبيق ولم يُذكر السابق: لا يُكتب المعمّى سرّاً، ويبقى الطلبُ قابلاً للرفض */
    public function test_a_request_no_key_opens_is_not_carried_out(): void
    {
        $secret = $this->secret('كلمة قديمة 1');
        $ap = $this->ask($secret, 'NEW-VALUE-7788');
        $was = DB::table('vault_secrets')->where('id', $secret->id)->value('secret_cipher');
        $this->newKey();

        $answer = ApprovalService::decide($ap->fresh(), 'approve', $this->owner);
        $this->assertFalse($answer->decided());
        $this->assertStringContainsString('APP_PREVIOUS_KEYS', $answer->message);
        $this->assertSame('معلّق', $ap->fresh()->status);
        $this->assertSame($was, DB::table('vault_secrets')->where('id', $secret->id)->value('secret_cipher'));
        $this->get("/m/approvals/{$ap->id}")->assertOk()->assertSee('قيمة جديدة');

        $this->assertTrue(ApprovalService::decide($ap->fresh(), 'reject', $this->owner)->decided());
    }

    /** طلباتٌ قُدّمت قبل هذا: يُشفَّر ما فيها، وتُنفَّذ كما كانت ستُنفَّذ */
    public function test_requests_from_before_are_encrypted_and_still_carried_out(): void
    {
        $secret = $this->secret('كلمة قديمة 1');
        $ap = $this->asBefore($this->ask($secret, 'NEW-VALUE-7788'), 'NEW-VALUE-7788');
        $cut = $this->asBefore($this->ask($other = $this->secret('سر آخر', 'حساب البريد'), 'MAIL-VALUE-9911'), 'MAIL-VALUE-9911', cut: true);
        DB::table('approvals')->where('id', $cut->id)->update(['payload_digest' => ApprovalContent::digest($cut)]);   // وبُصمته بنصِّه
        $this->assertSame(['approvals.payload', 'audits.after', 'record_versions.snapshot'], $this->foundAt('NEW-VALUE-7788'));

        $this->artisan('hub:encrypt-vault', ['--dry' => true])->expectsOutputToContain('طلبات موافقة فيها سرٌّ بنصّه: 2')->assertExitCode(0);
        $this->assertSame(['approvals.payload', 'audits.after', 'record_versions.snapshot'], $this->foundAt('NEW-VALUE-7788'));

        $this->artisan('hub:encrypt-vault')->expectsOutputToContain('طلبات موافقة فيها سرٌّ بنصّه: 2')->assertExitCode(0);
        // وقيدُ التدقيق حلقةٌ في سلسلةٍ مختومة، لا يُمسّ
        $this->assertSame(['audits.after'], $this->foundAt('NEW-VALUE-7788'));
        $this->assertSame(['audits.after'], $this->foundAt('MAIL-VALUE-9911'));

        $this->approve($ap->fresh());
        $this->approve($cut->fresh());
        $this->assertSame('NEW-VALUE-7788', $secret->fresh()->secret_cipher);
        $this->assertSame('MAIL-VALUE-9911', $other->fresh()->secret_cipher);
    }

    /** ما في التدقيق لا يُمحى، فيُسمّى ما بقي يُستعمل من أسراره لتُبدَّل عند مصدرها */
    public function test_the_command_names_the_secrets_to_change(): void
    {
        $still = $this->secret('كلمة قديمة 1', 'لوحة الخادم');
        $this->approve($this->asBefore($this->ask($still, 'NEW-VALUE-7788'), 'NEW-VALUE-7788'));
        $changed = $this->secret('كلمة قديمة 1', 'حساب البريد');
        $this->approve($this->asBefore($this->ask($changed, 'MAIL-VALUE-9911'), 'MAIL-VALUE-9911'));
        $changed->fresh()->update(['secret_cipher' => 'بُدّل بعدها 3']);
        $refused = $this->secret('كلمة قديمة 1', 'لوحة النطاق');
        $this->asBefore($this->ask($refused, 'DNS-VALUE-1234'), 'DNS-VALUE-1234');

        $this->artisan('hub:encrypt-vault')
            ->expectsOutputToContain('الخزنة الآمنة: لوحة الخادم')
            ->doesntExpectOutputToContain('حساب البريد')
            ->doesntExpectOutputToContain('لوحة النطاق')
            ->doesntExpectOutputToContain('NEW-VALUE-7788')
            ->assertExitCode(0);
    }

    private function secret(string $value, string $title = 'لوحة الخادم'): VaultSecret
    {
        return VaultSecret::create(['title' => $title, 'type' => 'كلمة مرور', 'secret_cipher' => $value]);
    }

    private function ask(VaultSecret $secret, string $typed, array $more = []): Approval
    {
        $this->actingAs($this->employee)
            ->put("/m/vault/{$secret->id}", $more + ['title' => $secret->title, 'type' => 'كلمة مرور', 'secret' => $typed])->assertRedirect();

        return Approval::where('record_id', $secret->id)->where('status', 'معلّق')->sole();
    }

    private function approve(Approval $ap): void
    {
        $this->actingAs($this->owner);
        $answer = ApprovalService::decide($ap, 'approve', $this->owner);
        $this->assertTrue($answer->decided(), $answer->message);
    }

    /** كما كان الطلبُ يُحفظ قبل هذا: السرُّ بنصّه في مواضعه الثلاثة، وفي لقطاتٍ أقدم مقصوصاً */
    private function asBefore(Approval $ap, string $typed, bool $cut = false): Approval
    {
        $payload = json_encode(['secret' => $typed] + $ap->payload);
        $kept = $cut ? mb_substr($payload, 0, 40) . '…' : $payload;
        DB::table('approvals')->where('id', $ap->id)->update(['payload' => $payload, 'payload_digest' => null]);   // والبصمةُ بعد ذلك جاءت
        foreach ([['audits', 'after'], ['record_versions', 'snapshot']] as [$table, $column]) {
            $row = DB::table($table)->where('module', 'approvals')->where('record_id', $ap->id)->sole();
            DB::table($table)->where('id', $row->id)->update([$column => json_encode(['payload' => $kept] + json_decode($row->{$column}, true), JSON_UNESCAPED_UNICODE)]);
        }

        return $ap->fresh();
    }

    /** @return list<string> أين يُقرأ النصُّ في القاعدة كلِّها */
    private function foundAt(string $typed): array
    {
        $at = [];
        foreach (['approvals' => ['payload', 'meta', 'reason', 'details'], 'audits' => ['before', 'after', 'reason'], 'record_versions' => ['snapshot'],
            'notifications_hub' => ['text'], 'vault_secrets' => ['secret_cipher', 'notes'], 'phone_numbers' => ['pin', 'puk'], 'carriers' => ['portal_password']] as $table => $columns) {
            foreach ($columns as $column) {
                if (DB::table($table)->where($column, 'like', '%' . $typed . '%')->exists()) $at[] = "{$table}.{$column}";
            }
        }

        return $at;
    }

    private function newKey(): void
    {
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
    }
}
