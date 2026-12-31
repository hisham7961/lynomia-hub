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

    /** يؤكّد هويّتَه من الشاشة نفسِها، ويعيد إلى أين أعادته. وصفحتُها تسأل عن الإشعارات وهو يكتب كلمتَه (`app.js`) */
    protected function confirmAt(string $stepup): string
    {
        $this->get($stepup)->assertOk()->assertSee('أكّد هويتك للمتابعة');
        $this->getJson(route('notifications.count'))->assertOk();
        parse_str((string) parse_url($stepup, PHP_URL_QUERY), $q);

        return (string) $this->post(route('stepup.verify'), ['answer' => 'Secret!2026x'] + $q)->assertRedirect()->headers->get('Location');
    }

    protected function forgetIdentity(): void
    {
        session()->forget('stepup.ok_until');
    }
}
