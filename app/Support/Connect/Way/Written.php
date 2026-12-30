<?php

namespace App\Support\Connect\Way;

use App\Support\Connect\Contracts\Call;

/**
 * السؤالُ كما يمضي على الخطّ، يُكتب بطريقةٍ واحدة، فالتوقيعُ عليه توقيعٌ على ما يُرسَل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Written.php
 */
final class Written
{
    /** @param  array<string, mixed>  $query */
    public static function query(array $query): string
    {
        $pairs = [];

        foreach ($query as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                if ($one !== null) {
                    $pairs[] = rawurlencode((string) $name).'='.rawurlencode(is_bool($one) ? ($one ? 'true' : 'false') : (string) $one);
                }
            }
        }

        return implode('&', $pairs);
    }

    /** @param  array<string, mixed>  $more  ما يزيده توقيع */
    public static function address(Call $call, array $more = []): string
    {
        $query = self::query($call->query + $more);

        return 'https://'.$call->host.$call->path.($query === '' ? '' : '?'.$query);
    }

    /** @param  array<array-key, mixed>|null  $body */
    public static function body(?array $body, string $as = 'json'): string
    {
        return match (true) {
            $body === null => '',
            $as === 'form' => self::query($body),
            default => json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }
}
