<?php

namespace Tests\Support;

use App\Models\User;

/** اعتمادٌ رسميّ: من لا يملكه يُردّ أوّلاً، ومن يملكه يؤكّد هويّتَه، ولا يُكتب شيءٌ قبل ذلك */
trait AsksWhoIsThere
{
    /** @param array<string, mixed> $in @param \Closure(): mixed $state */
    protected function asksWho(User $may, User $mayNot, string $url, array $in, \Closure $state, mixed $before, mixed $after): void
    {
        $this->forgetIdentity();
        $this->actingAs($mayNot)->post($url, $in)->assertForbidden();
        $this->actingAs($may)->from('/')->post($url, $in)->assertRedirectContains('/stepup');
        $this->assertSame($before, $state(), 'كُتب الاعتمادُ قبل تأكيد الهوية');

        $this->identityConfirmed()->actingAs($may)->from('/')->post($url, $in)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($after, $state());
        $this->forgetIdentity();
    }

    protected function forgetIdentity(): void
    {
        session()->forget('stepup.ok_until');
    }
}
