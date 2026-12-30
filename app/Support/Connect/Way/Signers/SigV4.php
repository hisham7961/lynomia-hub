<?php

namespace App\Support\Connect\Way\Signers;

use App\Support\Connect\Contracts\Call;
use App\Support\Connect\Contracts\SignsARequest;
use App\Support\Connect\Way\Written;

/**
 * توقيعُ خدمات أمازون، النسخة ٤: على الطريقة والمسار والاستعلام والمضيف واللحظة والمتن، وعلى كلِّ رأسٍ يبدأ بـ`x-amz-`.
 * تحت `with` يقف `service` و`region`، وبلا أيٍّ منهما يُقرآن من مضيفٍ يُكتب `service.region.amazonaws.com`؛ والأسرارُ
 * `access_key` و`secret_key`، و`session` لحقٍّ قصير.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Signers/SigV4.php
 */
final class SigV4 implements SignsARequest
{
    public function headers(Call $call, array $secrets, array $settings): array
    {
        $moment = now('UTC')->format('Ymd\THis\Z');
        $day = substr($moment, 0, 8);
        $named = preg_match('/^([a-z0-9-]+)\.([a-z]{2}-[a-z-]+-\d+)\.amazonaws\.com$/D', $call->host, $of) === 1 ? $of : [1 => '', 2 => 'us-east-1'];
        [$region, $service] = isset($settings['service']) ? [(string) ($settings['region'] ?? 'us-east-1'), (string) $settings['service']] : [$named[2], $named[1]];
        $body = hash('sha256', Written::body($call->body, $call->bodyAs));
        $headers = array_filter(['host' => $call->host, 'x-amz-content-sha256' => $body, 'x-amz-date' => $moment, 'x-amz-security-token' => $secrets['session'] ?? null]);
        $more = array_change_key_case(array_filter($call->headers, static fn (string $name): bool => str_starts_with(strtolower($name), 'x-amz-'), ARRAY_FILTER_USE_KEY));
        $headers += $more;
        ksort($headers);
        $names = implode(';', array_keys($headers));
        $pairs = $call->query === [] ? [] : explode('&', Written::query($call->query));
        sort($pairs, SORT_STRING);
        // المسارُ هُرّب مرّةً للخطّ ويُهرَّب مرّةً أخرى للتوقيع، كما تريد كلُّ خدمةٍ عدا المخزن.
        $path = implode('/', array_map(rawurlencode(...), explode('/', $call->path)));
        $asked = implode("\n", [
            strtoupper($call->method), $path, implode('&', $pairs),
            ...array_map(static fn (string $name, string $value): string => $name.':'.$value, array_keys($headers), $headers), '', $names, $body,
        ]);
        $scope = "{$day}/{$region}/{$service}/aws4_request";
        $key = 'AWS4'.($secrets['secret_key'] ?? '');

        foreach ([$day, $region, $service, 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        $signature = hash_hmac('sha256', implode("\n", ['AWS4-HMAC-SHA256', $moment, $scope, hash('sha256', $asked)]), $key);
        $headers = array_diff_key($headers, $more, ['host' => 1]);

        return [...$headers, 'Authorization' => 'AWS4-HMAC-SHA256 Credential='.($secrets['access_key'] ?? '')."/{$scope}, SignedHeaders={$names}, Signature={$signature}"];
    }
}
