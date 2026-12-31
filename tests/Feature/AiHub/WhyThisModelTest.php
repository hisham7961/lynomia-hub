<?php

namespace Tests\Feature\AiHub;

use App\Models\AiPolicyRule;
use App\Models\AiUsageEvent;
use App\Models\User;
use App\Support\Ai\Center\AiDiagnostics;
use App\Support\Ai\Privacy\Classification;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** سببُ تخطّي نموذجٍ إلى الذي بعده محفوظٌ في دفتره ويُعرض في التشخيص (C-009) */
class WhyThisModelTest extends AiGuardCase
{
    private function lastRow(): AiUsageEvent
    {
        return AiUsageEvent::query()->orderByDesc('attempt')->firstOrFail();
    }

    private function deny(): void
    {
        AiPolicyRule::create(['key' => 'not-first', 'label' => 'بلا الأول', 'scope_type' => 'global', 'effect' => 'deny', 'enabled' => true,
            'priority' => 100, 'provider_id' => (string) $this->first->id]);
    }

    public function test_أوّلُ_تمنعه_السياسة_فيجيب_الثاني_والسببُ_محفوظٌ_ويُعرض(): void
    {
        $this->deny();

        $this->assertTrue($this->say($this->trip('ask'))['ok']);
        $this->assertSame('hub-second', $this->sent[0]['model']);

        $row = $this->lastRow();
        $this->assertSame('hub-second', $row->model_name);
        $this->assertCount(1, $row->route);
        $this->assertSame('hub-first', $row->route[0]['model']);
        $this->assertSame('policy_denied', $row->route[0]['cause']);

        $said = AiDiagnostics::choices()[0];
        $this->assertSame('corr-ask', $said['correlation']);
        $this->assertTrue($said['ok']);

        $owner = User::query()->whereHas('role', fn ($q) => $q->where('is_owner', true))->orderBy('id')->firstOrFail();
        $this->actingAs($owner)->get(route('ai.diagnostics'))->assertOk()
            ->assertSee('لماذا هذا النموذج؟')->assertSee('hub-first')->assertSee('السياسةُ لا تسمح بهذا النموذجِ لهذا الطلب');
    }

    public function test_والسقفُ_كذلك_ولا_يتكرّر_السببُ_في_صفّ_ما_بعده(): void
    {
        $this->ceiling($this->first, Classification::INTERNAL);
        $gc = $this->trip('ask');
        $this->say($gc);
        $this->say($gc);
        $rows = AiUsageEvent::query()->orderBy('attempt')->get();
        $this->assertSame('above_ceiling', $rows[0]->route[0]['cause']);
        $this->assertNull($rows[1]->route);

    }

    public function test_وإخفاقُ_الأوّل_يُقال_في_صفّ_الثاني_وحدَه(): void
    {
        $this->answers(fn ($r, int $n) => $n === 1 ? Http::response(LiteLlmFixtures::rateLimited(), 429) : Http::response(LiteLlmFixtures::answer('تم', LiteLlmFixtures::usage())));
        $this->assertTrue($this->say($this->trip('ask'))['ok']);
        $rows = AiUsageEvent::query()->orderBy('attempt')->get();
        $this->assertNull($rows[0]->route, 'الأوّلُ لم يسبقه أحد');
        $this->assertSame('hub-first', $rows[1]->route[0]['model']);
    }

    public function test_وقبل_الهجرة_يمضي_النداءُ_ولا_يُعرض_القسم(): void
    {
        (require database_path('migrations/2027_01_10_000101_keep_why_this_model.php'))->down();
        SchemaCache::flush();
        $this->deny();

        $this->assertTrue($this->say($this->trip('ask'))['ok']);
        $this->assertSame([], AiDiagnostics::choices());
        (require database_path('migrations/2027_01_10_000101_keep_why_this_model.php'))->up();
        SchemaCache::flush();
    }
}
