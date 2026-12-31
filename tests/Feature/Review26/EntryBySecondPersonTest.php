<?php

namespace Tests\Feature\Review26;

use App\Models\Decision;
use App\Models\Strategy\MarketPaper;
use App\Models\User;
use Tests\Feature\Strategy\EntryFixture;
use Tests\TestCase;

/** «ندخل» يقوله شخصٌ ثانٍ. والخطةُ الاستراتيجية بجانبها تسأل `TwoPeople::oneOf` وتعدّ كلَّ من كتب، وورقةُ الدخول لا تسأل */
class EntryBySecondPersonTest extends TestCase
{
    use EntryFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootEntry();
    }

    private function go(User $u): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])
            ->post(route('markets.act'), ['do' => 'decide', 'market' => $this->market->id, 'verdict' => 'go', 'why' => 'نعم', 'seen' => $this->seen($u)]);
    }

    public function test_من_وضع_كلمةَ_مرور_كاتب_الورقة_يقول_ندخل(): void
    {
        $this->paper();
        $this->rep->forceFill(['password_set_by' => $this->decider->id])->saveQuietly();

        $status = $this->go($this->decider)->status();
        $this->assertSame([403, null, 0], [$status, MarketPaper::query()->sole()->verdict, Decision::count()]);
    }

    public function test_من_كتب_أجوبةَ_السوق_والنسخةَ_الأولى_يقول_ندخل_بعد_أن_نسخها_غيرُه(): void
    {
        $both = $this->reader([$this->co->id], self::marketMatrix() + ['decisions' => ['v' => 1, 'a' => 1]], ['flags' => ['approve' => 1]]);
        $this->fact('sales', [], $both);
        $this->paper([], $both);
        $this->go($both)->assertForbidden();   // كاتبُ الأخيرة يُردّ
        $this->paper(['note' => 'فاصلةٌ زيدت']);   // وغيرُه يحفظها كما هي

        $status = $this->go($both)->status();
        $this->assertSame([403, null, 0], [$status, MarketPaper::query()->where('version', 2)->sole()->verdict, Decision::count()]);
    }
}
