<?php

namespace Tests\Feature\Workforce;

use App\Models\AiDeployment;
use App\Support\Ai\Workforce\Staff;

/** شروطُ الموظّف الرقميّ: من لا حقَّ له يُقال له ذلك ولا يُسأل من هو، والرفضُ لا يُسأل عنه، والاعتمادُ يُسأل */
class TermsAskAfterTheRightTest extends DigitalCase
{
    protected function setUp(): void
    {
        parent::setUp();
        session()->forget('stepup.ok_until');
        $this->from('/');
    }

    public function test_whoever_may_not_write_terms_is_told_so_and_not_asked(): void
    {
        $d = $this->hired();
        $reader = $this->person('يطّلع', [$this->alpha->id], self::RIGHTS, ['aiView' => 1]);
        $this->actingAs($reader)->post(route('ai.workforce.store'), $this->terms(['name' => 'آخر']))->assertRedirect('/')->assertSessionHas('err');
        $this->post(route('ai.workforce.terms', $d->id), $this->terms())->assertRedirect('/')->assertSessionHas('err');
        $this->assertSame([1, 1], [AiDeployment::query()->count(), $d->versions()->count()]);

        // ومن يملكها يُسأل
        $this->actingAs($this->boss)->post(route('ai.workforce.terms', $d->id), $this->terms())->assertRedirectContains('/stepup');
        $this->assertSame(1, $d->versions()->count());
    }

    public function test_approving_asks_the_one_who_may_and_rejecting_asks_nobody(): void
    {
        $d = Staff::create($this->boss, $this->terms())['deployment'];
        $to = fn () => route('ai.workforce.decide', [$d->id, $d->versions()->where('state', 'draft')->sole()->id]);
        // كاتبُها لا يعتمدها، فلا يُسأل من هو
        $this->actingAs($this->boss)->post($to(), ['decision' => 'approve'])->assertRedirect('/')->assertSessionHas('err');
        $this->actingAs($this->lead)->post($to(), ['decision' => 'approve'])->assertRedirectContains('/stepup');
        $this->assertSame('draft', $d->versions()->sole()->state);
        $this->post($to(), ['decision' => 'reject', 'why' => 'السقفُ مرتفع'])->assertRedirect('/')->assertSessionHas('ok');
        $this->assertSame('rejected', $d->versions()->sole()->state);
    }
}
