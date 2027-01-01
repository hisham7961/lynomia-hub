<?php

namespace Tests\Feature\Law;

use App\Models\Decision;
use App\Models\LegalEntity;
use App\Models\Meeting;
use App\Models\User;
use App\Support\Law\GrantDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Platform\CompanyFeatures;
use Tests\Feature\Mobile\MatchesMobileSpec;
use Tests\TestCase;

/** مفاتيحُ `ops/overview` للقواعد وتغيّراتها والآراء: ما يقوله المفتاحُ هو ما تفعله النقطةُ نفسُها */
class OverviewDoorKeysTest extends TestCase
{
    use MatchesMobileSpec, RuleFixture;

    private LegalEntity $e;

    /** @var array<string, string> */
    private array $doors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
        $this->linked($this->e = $this->entity(), $this->co);
        $at = ['company_id' => $this->co->id];
        $d = Decision::create(['title' => 'قرارٌ معروض'] + $at);
        $m = Meeting::create(['title' => 'اجتماعٌ قادم', 'date' => '2027-03-20'] + $at);
        $this->doors = ['law_rules' => "ops/law/entities/{$this->e->id}/rules", 'law_changes' => 'ops/law/changes', 'voices_decisions' => 'ops/workforce/voices/decisions/' . $d->id, 'voices_meetings' => 'ops/workforce/voices/meetings/' . $m->id];
    }

    /** @param list<string> $open */
    private function agree(User $u, array $open, string $who): void
    {
        $this->phone($u);
        $keys = $this->assertMatchesSpec('mobile.ops.overview', $this->getJson('/api/mobile/v1/ops/overview'))->json('data.access');
        foreach ($this->doors as $key => $at) {
            $this->assertSame(in_array($key, $open, true), $keys[$key] ?? null, "$who: $key");
            $this->assertSame($keys[$key], $this->getJson('/api/mobile/v1/' . $at)->isOk(), "$who: $at");
        }
    }

    public function test_each_key_says_what_its_endpoint_does(): void
    {
        $sees = ['matrix' => ['decisions' => ['v' => 1], 'meetings' => ['v' => 1]]];
        $this->agree($this->person(role: $sees), array_keys($this->doors), 'من له الأربعة');
        $this->agree($this->owner, array_keys($this->doors), 'المالك');
        $this->agree($this->person(['v' => 1]), [], 'من لا يملك منها شيئاً');
        $this->agree($this->person(['v' => 1], null, ['matrix' => ['meetings' => ['v' => 1]]]), ['voices_meetings'], 'من يرى الاجتماعات وحدَها');

        // المنحةُ على كيانٍ بعينه تفتح حكمَ القواعد عليه، لا قائمةَ ما تغيّر
        $to = $this->person(self::READ, [$this->off->id]);
        $this->agree($to, [], 'قبل المنحة');
        $this->unasked(fn () => $this->actingAs($this->owner) && GrantDesk::give($this->owner, $this->e, ['user' => (string) $to->id, 'purpose' => 'مراجعةُ عقد التأسيس']));
        $this->agree($to, ['law_rules'], 'من له منحة');

        CompanyFeatures::set($this->owner, RuleScope::FEATURE, (string) $this->co->id, false, 'إيقاف');
        $this->agree($this->person(role: $sees), ['voices_decisions', 'voices_meetings'], 'والقواعدُ مطفأة');
        $this->agree($to, [], 'منحةٌ والقواعدُ مطفأة');
    }
}
