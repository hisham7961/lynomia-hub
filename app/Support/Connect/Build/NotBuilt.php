<?php

namespace App\Support\Connect\Build;

use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Said;
use DomainException;

/**
 * لماذا لم يُفعل شيءٌ بموصلٍ يُكتب هنا. لكلِّ رمزٍ جملتُه في `connect_build_words.php`، ورسالتُه هي الجملة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Build/NotBuilt.php
 */
final class NotBuilt extends DomainException
{
    /** @param  non-empty-list<string>  $problems  ما بعد النقطتين اسمُ الموضع */
    public function __construct(public readonly array $problems, private readonly bool $isOfAnAccount = false, ?string $said = null)
    {
        parent::__construct($said ?? implode(' ', array_unique(array_map($isOfAnAccount ? Said::problem(...) : Words::problem(...), $problems))));
    }

    public static function because(string ...$problems): self
    {
        return new self($problems === [] ? ['other'] : array_values($problems));
    }

    /** جملةٌ قيلت كاملةً من قبل: لماذا لا يعتمد هذا الشخص */
    public static function saying(string $said): self
    {
        return new self(['not_permitted'], said: $said);
    }

    /** مزوّدٌ لم يُسأل أو لم يجب، بالجملة التي لمكتب الحساب */
    public static function of(Refused $refused): self
    {
        return new self([NotSo::word($refused->why, $refused->detail)], true);
    }

    /** @param  non-empty-list<string>  $problems  من رموز مكتب الحساب */
    public static function account(array $problems): self
    {
        return new self($problems, true);
    }

    public function isOfAnAccount(): bool
    {
        return $this->isOfAnAccount;
    }
}
