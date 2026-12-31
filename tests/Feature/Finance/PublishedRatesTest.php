<?php

namespace Tests\Feature\Finance;

use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Finance\Currency;
use App\Support\Finance\Rates\RateBook;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** E-078: سعرُ الصرف بيومه ومن نشره، من نموذجٍ أو ملفّ، ولا شيءَ من الشبكة */
class PublishedRatesTest extends TestCase
{
    use InteractsWithMobileAuth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 10:00:00');
        Http::preventStrayRequests();
        Currency::flush();
        $this->owner->forceFill(['password_changed_at' => now()])->saveQuietly();
        $this->owner->role->forceFill(['flags' => [AskPolicy::FLAG => 1] + (array) $this->owner->role->flags])->save();
    }

    private function enter(array $x = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->from('/admin/currency-rates')->post('/admin/currency-rates', $x + ['from_cur' => 'USD', 'to_cur' => 'KWD', 'rate' => '0.3071', 'as_of' => '2026-03-01', 'source' => 'بنك الكويت المركزي']);
    }

    private function file(string $csv, string $source = 'بنك الكويت المركزي', ?User $by = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($by ?? $this->owner)->from('/admin/currency-rates')->post('/admin/currency-rates/file', ['file' => UploadedFile::fake()->createWithContent('r.csv', $csv), 'source' => $source]);
    }

    public function test_a_rate_without_its_day_or_its_source_is_refused(): void
    {
        foreach ([['source' => ''], ['source' => '   '], ['source' => RateBook::NO_SOURCE], ['as_of' => ''], ['as_of' => '2026-03-11'], ['rate' => '0']] as $x) {
            $this->enter($x)->assertSessionHasErrors(array_key_first($x));
        }
        $this->identityConfirmed();
        $this->file("USD,KWD,2026-03-01,0.3071\n", '')->assertSessionHasErrors('source');
        $this->file("USD,KWD,,0.3071\n")->assertSessionHasErrors('file');
        $this->file("USD,KWD,2026-03-11,0.3071\n")->assertSessionHasErrors('file');
        $this->assertSame(0, DB::table('currency_rates')->count());
        $this->enter()->assertSessionHas('ok');
        $this->get('/admin/currency-rates')->assertOk()->assertSee('بنك الكويت المركزي');
    }

    /** قرارُ المالك: السعرُ الواحدُ وحذفُه كالملفّ، بتأكيد الهويّة. والحقُّ يُسأل أوّلاً، وما كُتب يعود بعد التأكيد */
    public function test_one_rate_is_written_or_deleted_only_after_identity_is_confirmed(): void
    {
        $ask = $this->enter(['note' => 'نشرةُ الصباح'])->assertRedirectContains('stepup')->headers->get('Location');
        $this->assertSame(0, DB::table('currency_rates')->count());
        $this->get($ask)->assertOk();
        $this->post(route('stepup.verify'), ['answer' => 'Secret!2026x', 'next' => '/admin/currency-rates', 'typed' => \Illuminate\Support\Str::after((string) $ask, 'typed=')]);
        $this->get('/admin/currency-rates')->assertOk()->assertSee('value="نشرةُ الصباح"', false)->assertSee('value="0.3071"', false);

        $this->identityConfirmed();
        $this->enter()->assertSessionHas('ok');
        $id = DB::table('currency_rates')->value('id');
        $this->withSession(['stepup.ok_until' => 0])->from('/admin/currency-rates')->delete("/admin/currency-rates/{$id}")->assertRedirectContains('stepup');
        $this->assertNull(DB::table('currency_rates')->value('deleted_at'));
        $this->actingAs($this->viewer)->delete("/admin/currency-rates/{$id}")->assertForbidden();
        $this->actingAs($this->owner)->identityConfirmed()->delete("/admin/currency-rates/{$id}")->assertSessionHas('ok');
        $this->assertNotNull(DB::table('currency_rates')->value('deleted_at'));
    }

    public function test_a_file_is_kept_whole_or_not_at_all(): void
    {
        $this->identityConfirmed();
        $this->file("from,to,day,rate\nUSD,KWD,2026-03-01,0.3071\nEUR,KWD,2026-02-30,0.33\nUSD,KWD,2026-03-01,0.3\nXX,KWD,2026-03-01,1\nEUR,KWD,2026-03-01,1e3\n")->assertSessionHasErrors('file');
        $said = session('errors')->first('file');
        foreach (['سطر 3: يومُه', 'سطر 4: تكرارٌ لسطر 2', 'سطر 5: عملةٌ', 'سطر 6: سعرُه'] as $x) $this->assertStringContainsString($x, $said);
        $this->assertSame(0, DB::table('currency_rates')->count());

        $this->file("from,to,day,rate\nUSD,KWD,2026-03-01,0.3071\nدولار;د.ك;2026-03-02;0.3075\n")->assertSessionHas('ok');
        $this->assertSame(['0.3071', '0.3075'], DB::table('currency_rates')->orderBy('as_of')->pluck('rate')->map(fn ($r) => RateBook::plain((string) $r))->all());
        // المسجَّلُ نفسُه يمرّ، والمختلفُ يردّ الملفَّ كلَّه ولا يُبدَّل
        $this->file("USD,KWD,2026-03-01,0.3099\nEUR,KWD,2026-03-01,0.33\n")->assertSessionHasErrors('file');
        $this->file("USD,KWD,2026-03-01,0.30710\nEUR,KWD,2026-03-01,0.33\n")->assertSessionHas('ok');
        $this->assertSame(3, DB::table('currency_rates')->count());
        $this->assertSame('0.3071', RateBook::used('USD', 'KWD', '2026-03-01')['rate']);
        $this->assertSame(2, DB::table('audits')->where('action', RateBook::AUDIT_FILE)->count());
    }

    public function test_only_the_owner_and_identity_is_asked_before_the_file_is_kept(): void
    {
        $fin = User::create(['name' => 'محاسبة', 'email' => 'f@r.local', 'password' => 'Secret!2026x', 'status' => 'نشط', 'password_changed_at' => now(),
            'role_id' => Role::create(['name' => 'مالية', 'scope' => 'all', 'flags' => [AskPolicy::FLAG => 1], 'matrix' => ['fin' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]]])->id]);
        $this->file("USD,KWD,2026-03-01,0.3071\n", 'x', $fin)->assertForbidden();
        $this->file("USD,KWD,2026-03-01,0.3071\n")->assertRedirectContains('stepup');
        $this->assertSame(0, DB::table('currency_rates')->count());
        $this->enter();
        $this->getJson('/api/mobile/v1/ops/exchange-rates', $this->bearer($this->mobileLogin($fin)['access_token']))->assertForbidden();
        $this->assertFalse(AskTools::run('hub_exchange_rates', [], $fin)['ok']);
    }

    public function test_the_rate_said_is_the_rate_that_converts(): void
    {
        $this->identityConfirmed();
        $this->enter(['as_of' => '2026-01-05', 'rate' => '0.30']);
        $this->enter(['as_of' => '2026-03-01', 'rate' => '0.3071']);
        DB::table('currency_rates')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'from_cur' => 'EUR', 'to_cur' => 'KWD', 'rate' => '0.33', 'as_of' => '2026-03-05', 'source' => RateBook::NO_SOURCE, 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
        foreach (['2026-01-04' => null, '2026-01-20' => '0.3', '2026-02-28' => '0.3', '2026-03-09' => '0.3071'] as $day => $rate) {
            $said = RateBook::used('USD', 'KWD', $day);
            $this->assertSame($rate, $said['rate'] ?? null, $day);
            $this->assertSame($rate === null ? null : (float) $rate, Currency::rate('USD', 'KWD', $day), $day);
            if ($said === null) continue;
            // وما فوق ٣١ يوماً لا يُحوَّل به في مبيعات أودو ودفاتره، ويقول السعرُ ذلك
            $this->assertSame($said['old'], (new CurrencyConverter(new HubExchangeRates()))->ageDays('USD', 'KWD', $day) === null, $day);
            if (! $said['old']) $this->assertSame(0, (new CurrencyConverter(new HubExchangeRates()))->convert(Money::of('100', 'USD'), 'KWD', $day)->amount->compareTo(\Brick\Math\BigDecimal::of($rate)->multipliedBy(100)));
        }
        $this->assertTrue(RateBook::used('KWD', 'USD', '2026-03-09')['inverted']);

        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);
        $this->getJson('/api/mobile/v1/ops/exchange-rates?day=2026-03-09', $h)->assertOk()->assertJsonPath('data.rates.0.rate', '0.3071')->assertJsonPath('data.rates.0.day', '2026-03-01')
            ->assertJsonPath('data.rates.0.source', 'بنك الكويت المركزي')->assertJsonPath('data.rates.1.source', null);
        $this->getJson('/api/mobile/v1/ops/exchange-rates?day=2026-04-09', $h)->assertStatus(422);
        $a = AskTools::run('hub_exchange_rates', ['from' => 'USD', 'to' => 'KWD', 'day' => '2026-03-09'], $this->owner);
        $this->assertSame(['0.3071', '2026-03-01', 'بنك الكويت المركزي'], [$a['rows'][0]['rate'], $a['rows'][0]['day'], $a['rows'][0]['source']]);
        $this->assertFalse(AskTools::run('hub_exchange_rates', ['from' => 'USD', 'to' => 'KWD', 'day' => '2026-01-01'], $this->owner)['ok']);
        $this->get('/admin/currency-rates')->assertOk()->assertSee('أسعارٌ بلا مصدرٍ مسجَّل: 1');
    }
}
