<?php

namespace App\Support\Connect\Life;

use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Said;
use DomainException;

/**
 * شيءٌ أراده شخصٌ لحسابٍ ولا يجوز. لكلِّ رمزٍ جملتُه في `connect_words.php`، ورسالتُه هي الجملة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/NotSo.php
 */
final class NotSo extends DomainException
{
    /**
     * @param  non-empty-list<string>  $problems  ما بعد النقطتين اسمُ الحقل
     * @param  list<string>  $sources  المصادرُ التي هو عنها. ويُسأل عن كلٍّ منها أيراه القارئ قبل أن يُسمّى
     */
    public function __construct(public readonly array $problems, public readonly array $sources = [])
    {
        parent::__construct(implode(' ', array_unique(array_map(Said::problem(...), $problems))));
    }

    public static function because(string ...$problems): self
    {
        return new self($problems === [] ? ['other'] : array_values($problems));
    }

    public static function of(Refused $refused): self
    {
        return self::because(self::word($refused->why, $refused->detail));
    }

    /**
     * رمزٌ له جملة: التفصيلُ إن كان من رموزنا، وإلا السبب. وكلمةٌ من جواب المزوّد لا تكون رمزاً أبداً.
     */
    public static function word(string $why, ?string $detail = null): string
    {
        $detail = $detail !== null && str_starts_with($detail, 'state_') ? 'state' : $detail;

        return $detail !== null && Said::has('problems', $detail) ? $detail : $why;
    }
}
