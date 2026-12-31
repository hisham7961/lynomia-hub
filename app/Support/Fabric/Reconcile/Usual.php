<?php

namespace App\Support\Fabric\Reconcile;

use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;

/**
 * كم يوماً يأخذ الطرفُ الآخرُ عادةً عند مصدر، وهل يأتي عادةً. اليومُ الذي وصل قبله تسعةٌ من عشرةٍ في آخر مئةٍ وثمانين
 * يوماً، ولا يُقال حتى يُعرف خمسة. وما لا يأتي لنصف أمثاله لا يُفتقد: متجرٌ لا يُقيَّد طلبُه في أودو ليس فيه نقص.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/WhatDiffers.php (`usually`). والنصفُ مزيدٌ هنا.
 */
final class Usual
{
    public const LOOKS_BACK = 180;

    /** أكثرُ ما يُنظر فيه لمعرفته */
    public const SAMPLE = 1000;

    private const SEEN_OFTEN = 5;

    /** @param list<array{0: string, 1: ?string}> $pairs يومُ الشيء، ويومُ طرفه الآخر. null = لم يأتِ */
    public function __construct(private readonly array $pairs) {}

    /** null = لم يُعرف بعد */
    public function days(): ?int
    {
        $after = [];
        foreach ($this->pairs as [$day, $later]) if ($later !== null) $after[] = max(0, self::between($day, $later));
        if (count($after) < self::SEEN_OFTEN) return null;
        sort($after);

        return $after[(int) ceil(count($after) * 9 / 10) - 1];
    }

    /** أيُفتقد حيث لا يأتي؟ يُسأل عمّا مضى عليه الوقتُ المعتادُ لا عمّا لم يفت موعدُه */
    public function isExpected(): bool
    {
        $days = $this->days();
        if ($days === null) return false;
        $last = CarbonImmutable::parse(BusinessDate::today())->subDays($days)->toDateString();
        $old = array_filter($this->pairs, static fn (array $pair): bool => $pair[1] !== null || $pair[0] < $last);

        return count(array_filter($old, static fn (array $pair): bool => $pair[1] !== null)) * 2 >= count($old);
    }

    public function due(string $day): ?string
    {
        $days = $this->days();

        return $days === null ? null : CarbonImmutable::parse($day)->addDays($days)->toDateString();
    }

    public static function since(): string
    {
        return CarbonImmutable::parse(BusinessDate::today())->subDays(self::LOOKS_BACK)->toDateString();
    }

    private static function between(string $day, string $later): int
    {
        return (int) CarbonImmutable::parse($day)->diffInDays(CarbonImmutable::parse($later));
    }
}
