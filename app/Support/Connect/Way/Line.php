<?php

namespace App\Support\Connect\Way;

use App\Support\Connect\Contracts\Refused;
use App\Support\Security\AddressRefused;
use App\Support\Security\CappedBody;
use App\Support\Security\PublicRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

/**
 * الموضعُ الوحيد في المحرّك الذي يفتح اتصالاً. يمرّ بحارس الصادر القائم، ويُثبَّت على العنوان الذي أجازه، ولا يتبع
 * تحويلاً، ويقف عند سقف. ولا استثناءَ عنده لعنوانٍ داخليّ ولو سُمح به لمراقبة الخوادم.
 *
 * ولا يحكم على جواب، ولا يستعمله إلا البوّابةُ ومن يأخذ لها حقّاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Line.php
 */
final class Line
{
    /** من يسأل: يُقال لكلِّ مزوّدٍ كما هو، بلا شيءٍ عن المالك. */
    public const READER = 'LynomiaHub/1.0';

    public const SECONDS = 30;

    public const SECONDS_TO_CONNECT = 10;

    /** لملفٍّ صُنع، وهو أطولُ من جواب. */
    public const SECONDS_TO_FETCH = 120;

    public function __construct(private readonly PublicRequest $request) {}

    /**
     * @param  array<string, string>  $headers
     * @throws Refused بلا كلمةٍ من العنوان أو الرأس أو المتن: رسالةُ العميل نفسِه تحملها كلَّها
     */
    public function ask(string $method, string $address, array $headers, ?string $body, int $ceiling): Raw
    {
        $page = new CappedBody($ceiling);
        $began = hrtime(true);
        $response = $this->send($method, $address, $headers, $body, $page, ['decode_content' => 'gzip, deflate'], self::SECONDS);

        return self::raw($response, $page->of($response), $began);
    }

    /**
     * ملفٌّ يُكتب كما جاء. لا يذهب معه إلا العنوانُ نفسُه، ولا يعود منه إلا بدايتُه التي يُعرف بها ما هو.
     *
     * @throws Refused
     */
    public function fetch(#[SensitiveParameter] string $address, string $into, int $ceiling): Raw
    {
        $page = new CappedBody($ceiling);
        $began = hrtime(true);
        $response = $this->send('GET', $address, [], null, $page, ['decode_content' => false], self::SECONDS_TO_FETCH);
        $came = $response->toPsrResponse()->getBody();
        $came->isSeekable() && $came->rewind();
        $file = fopen($into, 'wb');
        $long = 0;
        $begins = '';

        while (! $page->overflowed() && ! $came->eof() && $long <= $ceiling) {
            $piece = $came->read(65_536);
            $long += strlen($piece);
            $begins = strlen($begins) < 4_096 ? $begins.substr($piece, 0, 4_096) : $begins;
            fwrite($file, $piece);
        }

        fclose($file);

        return self::raw($response, $page->overflowed() || $long > $ceiling ? null : $begins, $began);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $more
     */
    private function send(string $method, #[SensitiveParameter] string $address, array $headers, ?string $body, CappedBody $page, array $more, int $seconds): Response
    {
        try {
            $way = $this->request->optionsFor($address);
        } catch (AddressRefused $e) {
            throw $e->reason === AddressRefused::DOES_NOT_RESOLVE ? new Refused(Refused::THEIR_FAULT, 'name_unknown') : new Refused(Refused::NOT_ASKED, $e->reason);
        } catch (Throwable) {
            throw new Refused(Refused::NOT_ASKED, 'way_out');
        }

        try {
            $pending = Http::withOptions([...$way, ...$page->options(), ...$more])
                ->withHeaders($headers)
                ->withUserAgent(self::READER)
                ->connectTimeout(self::SECONDS_TO_CONNECT)
                ->timeout($seconds);

            return $method === 'POST'
                ? $pending->withBody((string) $body, $headers['Content-Type'] ?? 'application/json')->post($address)
                : $pending->get($address);
        } catch (Throwable $e) {
            throw $page->overflowed() ? new Refused(Refused::NOT_AN_ANSWER, 'too_large') : new Refused(Refused::THEIR_FAULT, self::whatBroke($e));
        }
    }

    private static function raw(Response $response, ?string $body, int $began): Raw
    {
        return new Raw(
            $response->status(),
            array_change_key_case(array_map(static fn (array $said): string => trim(implode(', ', $said)), $response->headers())),
            $body,
            intdiv(hrtime(true) - $began, 1_000_000),
        );
    }

    private static function whatBroke(Throwable $e): string
    {
        // يُقرأ منه رقمٌ واحد، ولا تُحفظ من كلماته كلمة.
        $code = preg_match('/cURL error (\d+)/', $e->getMessage(), $said) === 1 ? (int) $said[1] : 0;

        return match ($code) {
            CURLE_OPERATION_TIMEOUTED => 'timed_out',
            CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_PROXY => 'no_connection',
            // و51 في libcurl قبل 7.62
            CURLE_SSL_CACERT, 51, CURLE_SSL_CONNECT_ERROR => 'certificate',
            CURLE_PARTIAL_FILE => 'cut_off',
            default => 'broken_off',
        };
    }
}
