<?php

namespace Tests\Feature\Mobile;

use App\Models\Company;
use App\Models\Purchase;
use App\Models\Quote;
use App\Models\Role;
use App\Models\User;
use App\Support\Platform\Approvals\ApprovingWrite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** أيظهر زرُّ العرض وأمرِ الشراء لهذا القارئ (F-041): المسموحُ ينجح فعلُه، والممنوعُ معه سببُه، والقراءةُ لا تكتب ولا تقول المحجوب */
class MobileOrderAbilitiesTest extends TestCase
{
    use InteractsWithMobileAuth, MatchesMobileSpec;

    /** @var array<string, string> */
    private array $tokens = [];

    private function person(array $matrix, array $rules = [], array $flags = []): User
    {
        $role = Role::create(['name' => 'دور ' . Str::random(5), 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix] + ($rules ? ['field_rules' => $rules] : []));

        return User::create(['name' => 'شخص', 'email' => Str::random(9) . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    /** دخولٌ واحدٌ لكلِّ شخص: الدخولُ مخنوقٌ بعشرٍ في الدقيقة */
    private function token(User $u): string
    {
        return $this->tokens[$u->id] ??= $this->mobileLogin($u)['access_token'];
    }

    /** @return array<string, mixed> */
    private function ask(User $u, string $module, string $id): array
    {
        $this->flushHeaders();
        $r = $this->withHeaders($this->bearer($this->token($u)))->getJson("/api/mobile/v1/{$module}/{$id}/abilities")->assertOk();

        return $this->assertMatchesSpec("mobile.{$module}.abilities", $r)->json('data');
    }

    private function act(User $u, string $path)
    {
        $this->flushHeaders();

        return $this->withHeaders($this->bearer($this->token($u)))->postJson('/api/mobile/v1/' . $path);
    }

    public function test_أزرارُ_العرض_بحالته_وبحدّ_الاعتماد(): void
    {
        $this->seedCore();
        $this->hubSetting('quotes.approve_amount', '500');
        $u = $this->person(['quotes' => ['v' => 1, 'e' => 1]]);
        $boss = $this->person(['quotes' => ['v' => 1, 'e' => 1, 'approve' => 1]]);
        $small = Quote::create(['doc_no' => 'Q-1', 'title' => 'صغير', 'total' => 100, 'status' => 'مسودة']);
        $big = Quote::create(['doc_no' => 'Q-2', 'title' => 'كبير', 'total' => 900, 'status' => 'مسودة']);

        $a = $this->ask($u, 'quotes', $small->id);
        $this->assertSame([true, null, 'sent'], [$a['send']['allowed'], $a['send']['reason'], $a['send']['outcome']]);
        $this->assertSame([false, 'wrong_state'], [$a['accept']['allowed'], $a['accept']['reason']]);
        $this->assertNotSame('', (string) $a['accept']['says']);

        $this->assertSame('escalated', $this->ask($u, 'quotes', $big->id)['send']['outcome']);
        $this->assertSame('مسودة', $big->fresh()->status, 'القراءةُ لم تُحِله');
        $this->act($u, "quotes/{$big->id}/send")->assertOk()->assertJsonPath('data.outcome', 'escalated');
        $this->assertSame('under_review', $this->ask($u, 'quotes', $big->id)['send']['reason']);

        // المعتمِد: إرسالُه اعتماد، فيُسأل عن هويّته إن شُغّل ذلك
        $this->assertNull($this->ask($boss, 'quotes', $big->id)['send']['step_up_purpose']);
        $this->hubSetting('approval.stepup', '1');
        $b = $this->ask($boss, 'quotes', $big->id)['send'];
        $this->assertSame([true, 'sent', ApprovingWrite::PURPOSE], [$b['allowed'], $b['outcome'], $b['step_up_purpose']]);
        $this->act($boss, "quotes/{$big->id}/send")->assertStatus(428);
        $this->hubSetting('approval.stepup', '0');

        $this->act($u, "quotes/{$small->id}/send")->assertOk();
        $a = $this->ask($u, 'quotes', $small->id);
        $this->assertSame([false, true], [$a['send']['allowed'], $a['accept']['allowed']]);
        $this->act($u, "quotes/{$small->id}/accept")->assertOk()->assertJsonPath('data.accepted', true);
        $this->assertSame('accepted', $this->ask($u, 'quotes', $small->id)['accept']['reason']);
    }

    public function test_المحجوبُ_لا_يُستدلّ_عليه_والمقفولُ_يُقال(): void
    {
        $this->seedCore();
        $this->hubSetting('quotes.approve_amount', '500');
        $draft = Quote::create(['doc_no' => 'Q-1', 'title' => 'أ', 'total' => 100, 'status' => 'مسودة']);
        $done = Quote::create(['doc_no' => 'Q-2', 'title' => 'ب', 'total' => 900, 'status' => 'مقبول']);
        $big = Quote::create(['doc_no' => 'Q-3', 'title' => 'ج', 'total' => 900, 'status' => 'مسودة']);
        $only = fn (array $d) => array_diff_key($d, ['id' => 1]);

        $noState = $this->person(['quotes' => ['v' => 1, 'e' => 1]], ['quotes' => ['status' => 'hide']]);
        $this->assertSame($only($this->ask($noState, 'quotes', $draft->id)), $only($d = $this->ask($noState, 'quotes', $done->id)));
        $this->assertSame('status_locked', $d['accept']['reason']);

        $noSum = $this->person(['quotes' => ['v' => 1, 'e' => 1]], ['quotes' => ['total' => 'hide']]);
        $this->assertSame($only($this->ask($noSum, 'quotes', $draft->id)), $only($this->ask($noSum, 'quotes', $big->id)), 'لا يقول أين هو من الحدّ');

        $this->hubSetting('quotes.approve_amount', '0');
        $this->hubSetting('quotes.margin_floor', '20');
        $dear = Quote::create(['doc_no' => 'Q-4', 'title' => 'د', 'total' => 100, 'cost' => 95, 'status' => 'مسودة']);
        $cheap = Quote::create(['doc_no' => 'Q-5', 'title' => 'ه', 'total' => 100, 'cost' => 5, 'status' => 'مسودة']);
        $plain = $this->person(['quotes' => ['v' => 1, 'e' => 1]], ['quotes' => ['cost' => 'hide']]);
        $this->assertSame($only($d = $this->ask($plain, 'quotes', $dear->id)), $only($this->ask($plain, 'quotes', $cheap->id)), 'ولا أين هامشُه');
        $this->assertSame([true, null], [$d['send']['allowed'], $d['send']['outcome']]);
        $this->hubSetting('quotes.margin_floor', '0');
        $this->hubSetting('quotes.approve_amount', '500');

        $locked = $this->person(['quotes' => ['v' => 1, 'e' => 1]], ['quotes' => ['status' => 'ro']]);
        $this->assertSame('status_locked', $this->ask($locked, 'quotes', $draft->id)['send']['reason']);
        $this->act($locked, "quotes/{$draft->id}/send")->assertForbidden();
        $lockedBlind = $this->person(['quotes' => ['v' => 1, 'e' => 1]], ['quotes' => ['status' => 'ro', 'total' => 'hide']]);
        $this->assertSame($only($this->ask($lockedBlind, 'quotes', $draft->id)), $only($this->ask($lockedBlind, 'quotes', $big->id)));

        $po = Purchase::create(['doc_no' => 'P-1', 'title' => 'أمر', 'status' => 'مستلم', 'items' => '']);
        $noPo = $this->person(['purchases' => ['v' => 1, 'e' => 1]], ['purchases' => ['status' => 'hide']]);
        $this->assertSame('status_hidden', $this->ask($noPo, 'purchases', $po->id)['receive']['reason']);
    }

    public function test_استلامُ_أمر_الشراء_بحالته_وبالطابور(): void
    {
        $this->seedCore();
        $u = $this->person(['purchases' => ['v' => 1, 'e' => 1]]);
        $po = fn (string $st) => Purchase::create(['doc_no' => 'P-' . Str::random(4), 'title' => 'أمر', 'status' => $st, 'items' => '']);
        foreach (['مسودة' => 'not_approved', 'بانتظار الاعتماد' => 'not_approved', 'مستلم' => 'received', 'مرتجع' => 'closed', 'ملغى' => 'closed'] as $st => $why) {
            $p = $po($st);
            $this->assertSame([false, $why], array_slice(array_values($this->ask($u, 'purchases', $p->id)['receive']), 0, 2), $st);
            $this->act($u, "purchases/{$p->id}/receive")->assertStatus(422);
        }
        $n = DB::table('stock_moves')->count();
        $p = $po('أُرسل للمورد');
        $this->assertSame(['allowed' => true, 'reason' => null, 'says' => null], $this->ask($u, 'purchases', $p->id)['receive']);
        $this->assertSame(['أُرسل للمورد', $n], [$p->fresh()->status, DB::table('stock_moves')->count()]);
        $this->hubSetting('approval.rules', 'purchases:e');
        $this->assertSame('queued', $this->ask($u, 'purchases', $p->id)['receive']['reason']);
        $this->act($u, "purchases/{$p->id}/receive")->assertStatus(409);
        $this->hubSetting('approval.rules', '');
        $this->act($u, "purchases/{$p->id}/receive")->assertOk();
    }

    public function test_بوّابتُها_بوّابةُ_الفعل(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف', 'status' => 'نشطة']), Company::create(['name_ar' => 'باء', 'status' => 'نشطة'])];
        $q = Quote::create(['doc_no' => 'Q-1', 'title' => 'أ', 'total' => 1, 'status' => 'مسودة', 'company_id' => $b->id]);
        $p = Purchase::create(['doc_no' => 'P-1', 'title' => 'أ', 'status' => 'معتمد', 'items' => '', 'company_id' => $b->id]);
        $look = $this->person(['quotes' => ['v' => 1], 'purchases' => ['v' => 1]]);
        $iso = $this->person(['quotes' => ['v' => 1, 'e' => 1], 'purchases' => ['v' => 1, 'e' => 1]]);
        $iso->forceFill(['companies' => [$a->id]])->save();
        $client = User::create(['name' => 'عميل', 'email' => 'cl@ext.local', 'password' => 'Secret!2026x', 'role_id' => $iso->role_id, 'status' => 'نشط', 'account_type' => 'client', 'password_changed_at' => now()]);
        foreach ([[$look, 403], [$iso, 404], [$client, 404]] as [$who, $code]) {
            $h = $this->bearer($this->token($who));
            foreach (["quotes/{$q->id}", "purchases/{$p->id}"] as $path) {
                $this->flushHeaders();
                $this->withHeaders($h)->getJson("/api/mobile/v1/{$path}/abilities")->assertStatus($code);
            }
        }
    }
}
