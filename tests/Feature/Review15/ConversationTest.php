<?php

namespace Tests\Feature\Review15;

use App\Contracts\AskGenerator;
use App\Models\AskThread;
use App\Models\Project;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مراجعة C-023 على الويب: وعدُ `AskMemory` أن «من بدّل شركتَه لا يقرأ رقمَ الأخرى تحت اسمها» */
class ConversationTest extends AskReadyCase
{
    /**
     * الجوابُ القديمُ يُخفى ويُقال «اسأل من جديد». فيسأل والشركةُ ألفا مختارة، والأدواتُ لا تعرف مبدّلَ الويب،
     * فيعود رقمُ الشركتين نفسُه. وهذه المرّةَ يُحفظ «سُئل تحت ألفا» فيبقى معروضاً تحتها.
     */
    public function test_من_اختار_شركةً_وسأل_من_جديدٍ_يقرأ_عددَ_الشركتين_تحت_اسمها(): void
    {
        $both = $this->scopedUser('both@ask.local', [$this->alpha->id, $this->beta->id]);
        $this->assertSame([1, 1], [Project::query()->where('company_id', $this->alpha->id)->count(), Project::query()->where('company_id', $this->beta->id)->count()]);
        $this->app->bind(AskGenerator::class, LiteLlmAskGenerator::class);
        Http::swap(new Factory());
        Http::fake(function ($req) {
            $m = (array) json_decode((string) $req->body(), true)['messages'];
            if (count($m) <= 3) return Http::response(LiteLlmFixtures::toolCall([['name' => 'hub_count', 'args' => ['module' => 'projects']]]));
            preg_match('/"count"\s*:\s*(\d+)/', implode("\n", array_map(fn ($x) => (string) ($x['content'] ?? ''), $m)), $n);

            return Http::response(LiteLlmFixtures::answer('عدد المشاريع QWXZ-' . ($n[1] ?? '؟') . ' [#1].', LiteLlmFixtures::usage()));
        });
        $ask = fn (?string $t = null) => $this->actingAs($both)->post(route('ask.run'), ['q' => 'كم مشروعاً؟', 'thread' => $t])->assertOk();

        $ask();
        $t = AskThread::query()->where('user_id', $both->id)->sole();
        $this->actingAs($both)->post(route('company.switch'), ['company' => $this->alpha->id])->assertSessionHas('hub.company', $this->alpha->id);
        $this->actingAs($both)->get(route('ask.index', ['thread' => $t->id]))->assertSee(AskMemory::OTHER_COMPANY)->assertDontSee('QWXZ-');

        $ask((string) $t->id);
        $page = (string) $this->actingAs($both)->get(route('ask.index', ['thread' => $t->id]))->getContent();
        preg_match_all('/QWXZ-\S+/u', $page, $said);
        $this->assertSame([], array_values(array_filter($said[0], fn ($s) => $s !== 'QWXZ-1')), 'لألفا مشروعٌ واحد');
    }
}
