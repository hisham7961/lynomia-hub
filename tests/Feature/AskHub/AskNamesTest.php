<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AskThread;
use App\Models\Client;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Privacy\Minimiser;
use App\Support\Platform\Settings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** (C-014) السائلُ يكتب الاسمَ ويقرؤه، والأداةُ تبحث به، والمزوّدُ لا يراه في خطوةٍ ولا في سؤال متابعة */
class AskNamesTest extends AskReadyCase
{
    use InteractsWithMobileAuth;

    /** @var list<string> متونُ ما خرج، مقروءة */
    private array $left = [];

    protected function setUp(): void
    {
        parent::setUp();
        Client::create(['name' => 'شركة النخيل للتجارة', 'contact' => 'سعاد الرويلي', 'phone' => '22223333', 'company_id' => $this->alpha->id]);
        Client::create(['name' => 'مؤسسة الغدير', 'company_id' => $this->beta->id]);
        Settings::put('ai.hide_names', Minimiser::NAMES, 'test');
        $this->app->bind(AskGenerator::class, LiteLlmAskGenerator::class);
        $this->model('مسؤول [[N1]] هو [[U1]] وهاتفه [[T1]] [#1].');
    }

    /** نموذجٌ لا يعرف إلا الرموز: يبحث بما في السؤال، ثم يجيب بما قيل له */
    private function model(string $answer): void
    {
        Http::swap(new Factory());
        $this->left = [];
        Http::fake(function ($req) use ($answer) {
            $body = (array) json_decode((string) $req->body(), true);
            $this->left[] = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            preg_match('/\[\[N\d+\]\]/', (string) $body['messages'][1]['content'], $m);

            return Http::response(count($body['messages']) <= 3
                ? LiteLlmFixtures::toolCall([['name' => 'hub_list', 'args' => ['module' => 'clients', 'filters' => [['field' => 'name', 'op' => 'contains', 'value' => $m[0] ?? '؟']]]]])
                : LiteLlmFixtures::answer($answer, LiteLlmFixtures::usage()));
        });
    }

    private function assertNobodyLeft(): void
    {
        $this->assertNotSame([], $this->left);
        foreach ($this->left as $body) foreach (['النخيل', 'سعاد', 'الرويلي', '22223333', 'الغدير'] as $name) $this->assertStringNotContainsString($name, $body);
    }

    public function test_الاسمُ_عند_السائل_والأداة_والرمزُ_عند_المزوّد(): void
    {
        $this->travelTo(now()->addMinute()->startOfMinute());
        $token = $this->mobileLogin($this->asker)['access_token'];
        $said = 'مسؤول شركة النخيل للتجارة هو سعاد الرويلي وهاتفه 22223333 [#1].';

        $m = $this->postJson('/api/mobile/v1/ask', ['q' => 'من مسؤول شركة النخيل للتجارة؟'], $this->bearer($token))->assertOk()->json('data');
        $this->assertSame([true, $said], [$m['ok'], $m['answer']]);
        $this->assertCount(2, $this->left);
        $this->assertNobodyLeft();

        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'من مسؤول شركة النخيل للتجارة؟'])->assertOk()->assertSee('مسؤول شركة النخيل للتجارة هو سعاد الرويلي');
        $this->assertNobodyLeft();

        // والمحفوظُ باسمه، وسؤالُ المتابعة يحمل السؤالَ السابقَ رمزاً
        $thread = AskThread::query()->where('user_id', $this->asker->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame([$said], array_column(AskMemory::turns($this->asker, $thread), 'answer'));
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'ومن مسؤول مؤسسة الغدير؟', 'thread' => $thread->id])->assertOk();
        $this->assertCount(6, $this->left);
        $this->assertNobodyLeft();
        $this->assertStringContainsString('من مسؤول [[N', $this->left[4]);
    }

    /** اسمُ عميلٍ لا يراه السائل يُخفى مثلَ غيره، ولا يعود منه إلا ما كتبه هو */
    public function test_رمزٌ_مخترعٌ_لا_يصير_عميلاً(): void
    {
        $this->model('الأكبر [[N1]] ثم [[N2]] [#1].');
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'هل شركة النخيل للتجارة أكبر عميل؟'])->assertOk()
            ->assertSee('الأكبر شركة النخيل للتجارة ثم ' . Minimiser::INVENTED)->assertDontSee('الغدير');
    }

    public function test_ومطفأً_يخرج_كما_كان(): void
    {
        Settings::put('ai.hide_names', Minimiser::OFF, 'test');
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'من مسؤول شركة النخيل للتجارة؟'])->assertOk();
        $this->assertStringContainsString('سؤالُ المستخدم: من مسؤول شركة النخيل للتجارة؟', $this->left[0]);
        $this->assertStringNotContainsString('تقوم مقام ما أخفاه', $this->left[0]);
    }
}
