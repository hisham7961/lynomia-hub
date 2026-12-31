<?php

namespace Tests\Feature\AiHub;

use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Center\AiAccess;
use App\Support\Ai\Privacy\Minimiser;
use Illuminate\Support\Facades\DB;

/** (C-014) الإخفاءُ من مركز الذكاء: مطفأٌ حتى يُختار، وخلف تأكيد الهوية، ومقيَّد */
class AiNamesScreenTest extends AiGuardCase
{
    public function test_يُختار_من_الشاشة_ويُقيَّد(): void
    {
        $page = fn () => (string) $this->actingAs($this->owner)->get(route('ai.levels'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/value="off"\s+checked/', $page());

        $this->actingAs($this->owner)->post(route('ai.names'), ['hide' => Minimiser::NAMES])->assertRedirect();
        $this->assertSame(Minimiser::OFF, Minimiser::level(), 'بلا تأكيد الهوية لا يُحفظ');

        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
        foreach ([[], ['hide' => 'all'], ['hide' => ['names']]] as $bad) $this->post(route('ai.names'), $bad)->assertSessionHasErrors('hide');
        $this->post(route('ai.names'), ['hide' => Minimiser::NAMES])->assertSessionHas('ok');
        $this->assertSame(Minimiser::NAMES, Minimiser::level());
        $this->assertMatchesRegularExpression('/value="names"\s+checked/', $page());
        $this->assertSame(1, DB::table('audits')->where('name', 'إخفاء الأسماء عن مزوّدي الذكاء')->count());
    }

    public function test_القارئُ_يرى_الحالةَ_ولا_يبدّلها(): void
    {
        $role = Role::create(['name' => 'قارئ الذكاء', 'scope' => 'all', 'flags' => [AiAccess::VIEW_FLAG => 1], 'matrix' => []]);
        $reader = User::create(['name' => 'قارئ', 'email' => 'reader@names.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $html = (string) $this->actingAs($reader)->get(route('ai.levels'))->assertOk()->getContent();
        $this->assertStringContainsString(Minimiser::LEVELS[Minimiser::OFF], $html);
        $this->assertStringNotContainsString('name="hide"', $html);
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->post(route('ai.names'), ['hide' => Minimiser::NAMES])->assertForbidden();
    }
}
