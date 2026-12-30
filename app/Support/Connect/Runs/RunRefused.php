<?php

namespace App\Support\Connect\Runs;

use App\Support\Connect\Said;
use DomainException;

/**
 * شيءٌ طُلب من القراءة ولا يكون كما طُلب. رسالتُه جملتُه العربيّة بما فيها من يومٍ أو إيقاع.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/RunRefused.php
 */
final class RunRefused extends DomainException
{
    /** @param  array{day?: string, minutes?: int, why?: string}  $with  ما في الجملة */
    public function __construct(public readonly string $problem, public readonly array $with = [])
    {
        parent::__construct(match (true) {
            isset($with['why']) => Said::why($with['why']),
            $with === [] => Said::problem($problem),
            default => strtr(Said::of('asked', $problem), [':day' => $with['day'] ?? '', ':every' => Rhythm::told($with['minutes'] ?? 0)]),
        });
    }
}
