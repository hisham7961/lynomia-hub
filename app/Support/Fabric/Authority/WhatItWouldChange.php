<?php

namespace App\Support\Fabric\Authority;

use App\Models\User;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Figures\Ordered;
use App\Support\Fabric\Lineage\Together;
use App\Support\Money\Money;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;

/**
 * الرقمُ كما هو، وكما يصير لو قُرّر: يُعرض على المالك قبل أن يقرّر، ويُحفظ مع قراره. لا يكتب شيئاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Trust/WhatItWouldChange.php
 */
final class WhatItWouldChange
{
    /** أطولُ ما يُقارَن */
    private const MOST_DAYS = 92;

    public function __construct(private readonly Authorities $authorities, private readonly Ordered $ordered) {}

    /**
     * @param  list<string>  $sources
     * @return array{asked: Speaks, seen: string, days: ?Span, before: ?Together, after: ?Together, compared: ?array<string, mixed>}
     */
    public function of(User $by, string $company, string $fact, string $from, ?string $to, array $sources): array
    {
        $asked = $this->authorities->asked($by, $company, $fact, $from, $to, $sources);
        $days = $fact === Facts::ORDERED ? self::days($from, $to) : null;
        [$before, $after] = $days === null ? [null, null] : [$this->ordered->together($by, $company, $days), $this->ordered->together($by, $company, $days, $asked)];

        return ['asked' => $asked, 'seen' => $this->authorities->seen($company, $fact, $asked), 'days' => $days, 'before' => $before, 'after' => $after,
            'compared' => $before === null || $after === null || $days === null ? null : ['from' => $days->from->toDateString(), 'to' => $days->to->toDateString(), 'before' => self::plain($before), 'after' => self::plain($after)]];
    }

    /** أيّامُ القرار التي مضت، وآخرُها إن طالت. وقرارٌ لما لم يأتِ لا رقمَ له بعد */
    private static function days(string $from, ?string $to): ?Span
    {
        $last = min($to ?? BusinessDate::today(), BusinessDate::today());
        if ($from > $last) return null;

        return new Span(CarbonImmutable::parse(max($from, WhichHolds::beside($last, 1 - self::MOST_DAYS))), CarbonImmutable::parse($last));
    }

    /** @return array{state: string, orders: int, amounts: list<string>} */
    private static function plain(Together $one): array
    {
        return ['state' => $one->state, 'orders' => $one->facts, 'amounts' => array_map(static fn (Money $its): string => (string) $its, $one->amounts)];
    }
}
