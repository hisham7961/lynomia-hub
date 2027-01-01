<?php

namespace Tests\Feature\Mobile;

use App\Models\Purchase;
use App\Models\Quote;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

class OrderAbilitiesMatchTest extends TestCase
{
    use InteractsWithMobileAuth;

    private function person(array $matrix, array $rules): User
    {
        $role = Role::create(['name' => 'دور ' . Str::random(5), 'scope' => 'all', 'flags' => [], 'matrix' => $matrix, 'field_rules' => $rules]);

        return User::create(['name' => 'شخص', 'email' => Str::random(9) . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    public function test_receive_not_allowed_means_the_action_refuses(): void
    {
        $this->seedCore();
        $u = $this->person(['purchases' => ['v' => 1, 'e' => 1]], ['purchases' => ['status' => 'hide']]);
        $p = Purchase::create(['doc_no' => 'P-1', 'title' => 'أمر', 'status' => 'معتمد', 'items' => '']);
        $h = $this->bearer($this->mobileLogin($u)['access_token']);
        $a = $this->withHeaders($h)->getJson("/api/mobile/v1/purchases/{$p->id}/abilities")->assertOk()->json('data.receive');
        $code = $this->withHeaders($h)->postJson("/api/mobile/v1/purchases/{$p->id}/receive")->getStatusCode();
        $this->assertSame($a['allowed'], $code === 200, 'allowed=' . json_encode($a, JSON_UNESCAPED_UNICODE) . ' والفعلُ ' . $code);
    }

    public function test_hidden_total_under_the_limit_in_review(): void
    {
        $this->seedCore();
        $this->hubSetting('quotes.approve_amount', '500');
        $u = $this->person(['quotes' => ['v' => 1, 'e' => 1]], ['quotes' => ['total' => 'hide']]);
        $q = Quote::create(['doc_no' => 'Q-1', 'title' => 'خُفّض تحت الحدّ', 'total' => 100, 'status' => 'مراجعة داخلية']);
        $h = $this->bearer($this->mobileLogin($u)['access_token']);
        $a = $this->withHeaders($h)->getJson("/api/mobile/v1/quotes/{$q->id}/abilities")->assertOk()->json('data.send');
        $r = $this->withHeaders($h)->postJson("/api/mobile/v1/quotes/{$q->id}/send");
        $this->assertSame($a['allowed'], $r->getStatusCode() === 200 && $r->json('data.outcome') === 'sent', json_encode($a, JSON_UNESCAPED_UNICODE) . ' والفعلُ ' . $r->getStatusCode() . ' ' . $r->json('data.outcome'));
    }
}
