<?php

namespace Tests\Feature\AiHub;

use App\Contracts\AskGenerator;
use App\Models\AiBenchmarkRun;
use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProfileModel;
use App\Models\AiProvider;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Benchmark\Questions;
use App\Support\Ai\Benchmark\Runs;
use App\Support\Ai\Routing\AiProfiles;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\AskReadyCase;

/** بوّابةٌ مزيّفةٌ تجيب بالصواب ما لم يُملَ عليها غيرُه، ونموذجان في سلسلةِ «اسأل Hub» */
abstract class BenchmarkCase extends AskReadyCase
{
    protected const DOLLAR = 1_000_000;

    /** @var list<array<string, mixed>> أجسامُ ما وصل البوّابة */
    protected array $sent = [];

    /** @var ?\Closure(array<string, mixed>): ?array{0: array<string, mixed>, 1: int} ردٌّ غيرُ الصواب، أو null */
    protected ?\Closure $says = null;

    protected AiModel $first;

    protected AiModel $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->first = AiModel::query()->sole();
        $this->first->forceFill(['display_name' => 'النموذج الأول'])->save();
        $this->second = $this->model('second-chat', 'النموذج الثاني');

        $this->app->bind(AskGenerator::class, fn () => new LiteLlmAskGenerator);
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $this->sent[] = $body = $r->data();
            [$json, $status] = ($this->says === null ? null : ($this->says)($body)) ?? [BenchmarkOracle::answers($body), 200];

            return Http::response($json, $status);
        });
    }

    protected function model(string $name, string $label, bool $chained = true, float $price = 0.001): AiModel
    {
        $provider = AiProvider::create(['catalog_key' => 'openai', 'label' => 'مزوّد ' . $name, 'enabled' => true,
            'credential_name' => 'hub-' . $name, 'credential_state' => 'configured']);
        $model = AiModel::create(['provider_id' => $provider->id, 'litellm_model_name' => $name, 'upstream_model' => 'fake/' . $name, 'display_name' => $label,
            'enabled' => true, 'health' => 'UNKNOWN', 'capabilities' => ['chat' => ['v' => true, 'src' => 'litellm'], 'tools' => ['v' => true, 'src' => 'litellm']],
            'limits' => ['context_window' => ['v' => 32000, 'src' => 'litellm']], 'params' => [],
            'pricing' => ['input_per_1k' => ['v' => $price, 'src' => 'litellm'], 'output_per_1k' => ['v' => $price, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        if ($chained) AiProfiles::attach($this->profile(), $model);

        return $model;
    }

    protected function profile(): AiProfile
    {
        return AiProfile::query()->where('key', AskPolicy::PROFILE)->firstOrFail();
    }

    /** @return list<string> أسماءُ حلقاتِ السلسلةِ بترتيبها */
    protected function chain(): array
    {
        return AiProfileModel::query()->with('model')->where('profile_id', $this->profile()->id)->orderBy('rank')->get()->map(fn (AiProfileModel $l) => $l->model->litellm_model_name)->all();
    }

    protected function begin(int $budget = self::DOLLAR, ?array $models = null): AiBenchmarkRun
    {
        $this->assertNull(Runs::start($this->owner, $models ?? [$this->first->id, $this->second->id], $budget));

        return Runs::open() ?? $this->fail('لم تُفتح جولة');
    }

    /** يمضي بها حتى تقف: كلُّ دفعةٍ بعد إحدى عشرة دقيقة، فتنقضي تهدئةُ مزوّدٍ تعثّر */
    protected function untilItStops(AiBenchmarkRun $run): AiBenchmarkRun
    {
        for ($i = 0; $i < 40 && $run->fresh()->state === 'running'; $i++) {
            Runs::tick();
            $this->travel(11)->minutes();
        }

        return $run->fresh();
    }

    /** جولةٌ انتهت بهذه النتائج: لكلِّ نموذجٍ كم صحَّ وكم سُئل وكلفةُ سؤالِه @param array<string, array{0: int, 1: int, 2: int}> $of */
    protected function finished(array $of): AiBenchmarkRun
    {
        $run = AiBenchmarkRun::create(['started_by' => $this->owner->id, 'questions_version' => Questions::version(), 'budget_micro' => self::DOLLAR, 'state' => 'done', 'finished_at' => now()]);
        $at = 0;
        foreach ($of as $id => [$passed, $asked, $cost]) {
            foreach (array_keys(Questions::ALL) as $i => $question) {
                if ($i >= $asked) break;
                $run->cases()->create(['model_id' => $id, 'model_print' => Runs::printOf(AiModel::query()->findOrFail($id)), 'question' => $question, 'position' => $at++, 'state' => 'asked',
                    'passed' => $i < $passed, 'verdict' => ['right' => $i < $passed, 'figures' => true, 'sources' => true, 'arabic' => true, 'tool' => true], 'cost_micro' => $cost, 'ms' => 900, 'tries' => 1, 'asked_at' => now()]);
            }
        }

        return $run;
    }
}
