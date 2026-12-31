<?php

namespace Tests\Feature\Review15;

use App\Contracts\AskGenerator;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Privacy\Minimiser;
use App\Support\Platform\Settings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مراجعة C-014: الدفترُ يُقرأ من كلِّ الشركات، وصفةُ من فيه تُكتب للنموذج ولو كان السائلُ لا يراه */
class NamesOfOthersTest extends AskReadyCase
{
    public function test_شرحُ_الرمز_يقول_لمن_لا_يرى_العملاء_إن_هذا_الاسم_عميل(): void
    {
        DB::table('clients')->insert(['id' => (string) Str::uuid(), 'name' => 'النخيل الذهبية', 'company_id' => $this->beta->id, 'created_at' => now(), 'updated_at' => now()]);
        $u = $this->scopedUser('none@ask.local', [$this->alpha->id], ['projects']);
        $this->assertFalse(hub_can($u, 'clients', 'v'));
        Settings::put('ai.hide_names', Minimiser::NAMES, 'test');
        $this->app->bind(AskGenerator::class, LiteLlmAskGenerator::class);
        Http::swap(new Factory());
        // نموذجٌ يبحث فلا يجد، ثم يقول ما كُتب له في الشرح وحدَه
        Http::fake(function ($req) {
            $m = (array) json_decode((string) $req->body(), true)['messages'];
            if (count($m) <= 3) return Http::response(LiteLlmFixtures::toolCall([['name' => 'hub_search', 'args' => ['q' => '[[C1]]']]]));
            $client = str_contains(implode("\n", array_map(fn ($x) => (string) ($x['content'] ?? ''), $m)), 'أخفاه Hub: C عميل');

            return Http::response(LiteLlmFixtures::answer($client ? 'العميل [[C1]] لا تظهر له نتائج في البحث [#1].' : 'لا نتائج لهذا الاسم في البحث [#1].', LiteLlmFixtures::usage()));
        });
        $page = (string) $this->actingAs($u)->post(route('ask.run'), ['q' => 'هل النخيل الذهبية من عملائنا؟'])->assertOk()->getContent();
        $this->assertSame([true, false], [str_contains($page, 'في البحث [#1]'), str_contains($page, 'العميل النخيل الذهبية')]);
    }
}
