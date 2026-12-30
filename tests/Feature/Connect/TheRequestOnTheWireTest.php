<?php

namespace Tests\Feature\Connect;

use App\Support\Security\AddressRefused;
use App\Support\Security\CappedBody;
use App\Support\Security\PublicRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AnswersOverHttp;
use Tests\TestCase;

/**
 * ما أُضيف إلى حارس الصادر القائم: لا استثناءَ لعنوانٍ داخليّ، ورمزٌ لكلِّ رفض، وتثبيتٌ لا يلتفّ عليه وسيط، وسقفٌ يُغلق
 * الاتصال. وما يخصّ السلكَ يُسأل عنه العميلُ الحقيقيُّ وخادمٌ على هذا الجهاز.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Platform/OutgoingConnectionTest.php
 */
class TheRequestOnTheWireTest extends TestCase
{
    use AnswersOverHttp;

    #[Test]
    public function an_address_inside_is_refused_even_where_watching_ones_own_servers_is_allowed(): void
    {
        $this->app->instance('hub.dns', static fn (string $host): array => ['10.0.0.7']);
        $this->hubSetting('monitor.allow_private', '1');

        self::assertTrue(hub_outbound_ok('https://inside.example.com/')['ok'], 'المراقبةُ كما كانت');
        self::assertSame([false, 'address_is_not_public'], array_values(array_intersect_key(hub_outbound_ok('https://inside.example.com/', publicOnly: true), ['ok' => 1, 'code' => 1])));
        $this->assertReason(AddressRefused::NOT_PUBLIC, 'https://inside.example.com/');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function refused(): array
    {
        return [
            'بلا قفل' => ['http://shop.example.com/', AddressRefused::NOT_ENCRYPTED],
            'اسمٌ محلّيّ' => ['https://db.internal/', AddressRefused::NOT_PUBLIC],
            'عنوانُ بيانات الخادم' => ['https://169.254.169.254/latest', AddressRefused::NOT_PUBLIC],
            'اسمٌ لا يقود إلى شيء' => ['https://nowhere.example.com/', AddressRefused::DOES_NOT_RESOLVE],
            'واحدٌ من عنوانين في الداخل' => ['https://both.example.com/', AddressRefused::NOT_PUBLIC],
        ];
    }

    #[Test]
    #[DataProvider('refused')]
    public function every_refusal_has_its_code_and_no_word_of_the_address(string $address, string $why): void
    {
        $this->app->instance('hub.dns', static fn (string $host): array => ['nowhere.example.com' => [], 'both.example.com' => ['93.184.216.34', '10.0.0.7']][$host] ?? ['93.184.216.34']);
        $said = $this->assertReason($why, $address);
        self::assertStringNotContainsString((string) parse_url($address, PHP_URL_HOST), $said);
    }

    #[Test]
    public function nothing_goes_out_where_the_way_out_is_off(): void
    {
        config(['hub.outbound' => 'off']);
        $this->assertReason(AddressRefused::OUTBOUND_OFF, 'https://shop.example.com/');
    }

    #[Test]
    public function a_question_is_pinned_follows_no_redirect_and_asks_no_proxy(): void
    {
        self::assertSame(['allow_redirects' => false, 'proxy' => '', 'curl' => [CURLOPT_RESOLVE => ['shop.example.com:443:93.184.216.34']]], app(PublicRequest::class)->optionsFor('https://shop.example.com/orders'));
    }

    #[Test]
    public function a_request_goes_to_the_address_it_was_tied_to_and_past_a_proxy_of_the_environment(): void
    {
        $port = $this->serverSaying('echo $_SERVER["HTTP_HOST"];');
        $address = "http://no-such-name.example.test:{$port}/";
        $before = getenv('http_proxy');
        putenv('http_proxy=http://127.0.0.1:9');

        try {
            $answer = Http::withOptions(['allow_redirects' => false, 'proxy' => '', 'curl' => hub_resolve_pin($address, '127.0.0.1')])->timeout(5)->get($address);
        } finally {
            putenv($before === false ? 'http_proxy' : 'http_proxy='.$before);
        }

        self::assertSame("no-such-name.example.test:{$port}", $answer->body());
    }

    #[Test]
    public function an_endless_page_is_cut_off_at_the_ceiling_while_it_arrives(): void
    {
        $note = (string) tempnam(sys_get_temp_dir(), 'sent');
        $port = $this->serverSaying('for ($i = 1; $i <= 1600; $i++) { echo str_repeat("a", 65536); flush();
            file_put_contents('.var_export($note, true).', (string) ($i * 65536)); }');

        $this->assertCutOff($port);

        usleep(200_000);
        $sent = (int) file_get_contents($note);
        unlink($note);
        self::assertLessThan(20_000_000, $sent, 'مضى الخادمُ يرسل بعد السقف');
    }

    #[Test]
    public function a_page_that_unpacks_into_a_large_one_is_cut_off_at_the_same_ceiling(): void
    {
        $this->assertCutOff($this->serverSaying('header("Content-Encoding: gzip"); echo gzencode(str_repeat("a", 5000000));'));
    }

    #[Test]
    public function a_page_of_exactly_the_ceiling_is_kept_whole(): void
    {
        $port = $this->serverSaying('echo str_repeat("b", 100000);');
        $page = new CappedBody(100_000);
        $answer = Http::withOptions($page->options() + ['proxy' => ''])->timeout(5)->get("http://127.0.0.1:{$port}/");

        self::assertFalse($page->overflowed());
        self::assertSame(str_repeat('b', 100_000), $page->of($answer));
    }

    private function assertReason(string $why, string $address): string
    {
        try {
            app(PublicRequest::class)->optionsFor($address);
        } catch (AddressRefused $refused) {
            self::assertSame($why, $refused->reason, $address);

            return $refused->getMessage();
        }

        self::fail("أُجيز {$address}");
    }

    private function assertCutOff(int $port): void
    {
        $page = new CappedBody(100_000);

        try {
            Http::withOptions($page->options() + ['proxy' => ''])->timeout(20)->get("http://127.0.0.1:{$port}/");
            self::fail('دخلت الصفحةُ كلُّها');
        } catch (ConnectionException|RequestException) {
            self::assertTrue($page->overflowed());
        }
    }
}
