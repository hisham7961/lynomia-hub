<?php

namespace Tests\Feature\Review33;

use App\Models\{Client, ClientMembership, Decision, Role, User};
use Illuminate\Support\Facades\Route;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Workforce\DigitalCase;

/** قرارٌ يحمل العميل لا يبلغ حسابَه من الجوال أيضاً، ولو أُعطي دورُه الوحدةَ خطأً */
class ClientPhoneTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    public function test_قرارٌ_يحمل_العميل_لا_يبلغه_من_الجوال(): void
    {
        $c = Client::create(['name' => 'عميل البوابة', 'company_id' => (string) $this->alpha->id, 'stage' => 'عميل حالي']);
        $made = Decision::create(['title' => 'نرفع سعر زبرجد', 'date' => '2026-12-31', 'status' => 'لم يبدأ', 'company_id' => (string) $this->alpha->id, 'client_id' => $c->id]);
        $role = Role::create(['name' => 'عميل', 'scope' => 'all', 'flags' => [], 'matrix' => ['decisions' => ['v' => 1, 'a' => 1, 'e' => 1], 'projects' => ['v' => 1]]]);
        $u = User::create(['name' => 'حساب العميل', 'email' => 'c@portal.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'account_type' => 'client', 'password_changed_at' => now()]);
        ClientMembership::create(['client_id' => $c->id, 'user_id' => $u->id, 'role' => 'viewer', 'status' => 'active', 'activated_at' => now()]);
        $in = $this->mobileLogin($u->fresh());
        $auth = $this->bearer((string) ($in['access_token'] ?? $in['data']['access_token'] ?? ''));
        $opened = [];
        foreach (Route::getRoutes() as $r) {
            if (! str_starts_with($r->uri(), 'api/mobile/v1/') || ! in_array('GET', $r->methods(), true)) continue;
            $url = '/' . preg_replace_callback('/\{([^}?]+)\??\}/', fn ($x) => $x[1] === 'module' ? 'decisions' : (string) $made->id, $r->uri());
            $x = $this->withHeaders($auth)->getJson($url . '?q=' . urlencode('زبرجد'));
            if ($x->isOk()) $opened[] = $r->uri();
            $said = $x->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? '' : json_encode(json_decode((string) $x->getContent()), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('نرفع سعر', (string) $said, $r->uri());
        }
        $this->assertGreaterThan(5, count($opened), implode(' ', $opened));
    }
}
