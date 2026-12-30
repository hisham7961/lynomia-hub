<?php

namespace Tests\Feature\Review15;

use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProfileModel;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Routing\AiProfiles;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AiHub\AiGuardCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مراجعة C-010: ما يُحسب على البوّابة وهي تردّ */
class BreakerTest extends AiGuardCase
{
    /**
     * أربعةُ أسئلةٍ معاً على غرضٍ مزوّدُه بطيء: كلُّ واحدٍ خرج قبل أن يعود الذي قبله، فلا تبلغه تهدئةُ المزوّد.
     * ومهلةُ الجواب تُحسب على البوّابة، فيتوقّف غرضٌ آخرُ مزوّدُه سليمٌ يردّ في اللحظة نفسِها.
     */
    public function test_مزوّدٌ_بطيءٌ_تزاحم_عليه_أربعةٌ_يوقف_كلَّ_ميزةٍ_على_مزوّدٍ_سليم(): void
    {
        $other = AiProfile::query()->where('key', '!=', 'general')->where('required_capability', $this->profile->required_capability)->orderBy('key')->firstOrFail();
        $healthy = AiModel::query()->where('litellm_model_name', 'hub-second')->sole();
        AiProfiles::detach(AiProfileModel::query()->where('model_id', $healthy->id)->sole());
        $this->assertTrue(AiProfiles::attach($other, $healthy)['ok']);

        $waiting = 0;
        $this->answers(function ($req) use (&$waiting) {
            if (json_decode((string) $req->body(), true)['model'] === 'hub-second') return Http::response(LiteLlmFixtures::answer('تم', LiteLlmFixtures::usage()));
            if (++$waiting < 4) $this->say($this->trip('assist', 1));
            throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received');
        });
        $this->say($this->trip('assist', 1));
        $this->assertSame(4, $waiting);

        $gov = GovernedCompletion::authorize(null, $other, 'assist', 'corr-x')['gov'];
        $r = $this->say(GovernedCompletion::open($other, $gov, ['feature' => 'assist', 'max_calls' => 2, 'max_output' => 200, 'in_tokens' => 50]));
        $this->assertSame([true, null], [$r['ok'], $r['code'] ?? null]);
    }
}
