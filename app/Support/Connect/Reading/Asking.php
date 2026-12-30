<?php

namespace App\Support\Connect\Reading;

use App\Models\Connect\ConnectAccount;
use App\Support\Connect\Contracts\Call;
use App\Support\Connect\Manifest\Asked;
use App\Support\Connect\Manifest\Blanks;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Way\Destinations;

/**
 * يملأ سؤالاً من البيان. والبوّابةُ تقيس الناتجَ بالبيان نفسِه قبل أن يخرج شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/Asking.php
 */
final readonly class Asking
{
    /** @param  array<string, string>  $settings */
    public function __construct(private Manifest $manifest, private array $settings) {}

    public static function for(ConnectAccount $account, Manifest $manifest): self
    {
        return new self($manifest, Destinations::settings($account, $manifest));
    }

    /** @return array<string, string> */
    public function settings(): array
    {
        return $this->settings;
    }

    /**
     * @param  array<string, scalar|null>  $words  `since` و`source` و`cursor` وما يعرفه القارئُ غيرَها
     * @param  array<string, scalar>|null  $turned  الاستعلامُ كلُّه، حيث أعطى المزوّدُ استعلامَ الصفحة التالية
     * @param  array<string, scalar|null>  $more  كلماتٌ تزيدها الصفحاتُ في الاستعلام
     */
    public function call(Asked $asked, array $words = [], ?array $turned = null, array $more = []): Call
    {
        $words += $this->settings;
        $graph = $asked->isGraph() ? ($asked->body['query'] ?? null) : null;
        $body = $asked->body === null ? null : Blanks::fill($graph === null ? $asked->body : array_diff_key($asked->body, ['query' => 1]), $words);

        return new Call(
            $asked->of, $asked->method, $this->manifest->hostsFor($this->settings)[$asked->host ?? $this->manifest->hosts[0]] ?? '',
            Blanks::path($asked->path, $words),
            $turned ?? [...Blanks::fill($asked->query, $words), ...array_filter($more, static fn (mixed $one): bool => $one !== null)],
            $graph === null ? $body : ['query' => $graph] + $body,
            $asked->ceiling,
            headers: Blanks::fill($asked->headersToFill(), $words),
        );
    }
}
