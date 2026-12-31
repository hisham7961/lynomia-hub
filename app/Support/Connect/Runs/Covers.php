<?php

namespace App\Support\Connect\Runs;

use Carbon\CarbonImmutable;

/**
 * ما قُرئ كاملاً: مُدَدٌ لا تتلامس ولا تتداخل، وآخرُ كلٍّ منها فيها. وبدايةٌ فارغةٌ هي أوّلُ ما يعطيه المصدر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Covers.php
 */
final readonly class Covers
{
    /** ينتهي اليومُ قبل الذي يليه بثانية */
    private const TOUCHES = 1;

    /** @param  list<array{0: ?CarbonImmutable, 1: CarbonImmutable}>  $spans */
    private function __construct(public array $spans) {}

    /** @param  array<array-key, mixed>|null  $kept  كما يقف في القاعدة */
    public static function read(?array $kept): self
    {
        return self::of(array_values(array_map(
            static fn (array $one): array => [$one[0] === null ? null : CarbonImmutable::parse($one[0]), CarbonImmutable::parse($one[1])],
            array_filter((array) $kept, static fn (mixed $one): bool => is_array($one) && count($one) === 2 && $one[1] !== null),
        )));
    }

    /** @param  list<array{0: ?CarbonImmutable, 1: CarbonImmutable}>  $spans */
    private static function of(array $spans): self
    {
        $spans = array_values(array_filter($spans, static fn (array $one): bool => $one[0] === null || $one[0]->lessThanOrEqualTo($one[1])));
        usort($spans, static fn (array $one, array $other): int => ($one[0]?->getTimestamp() ?? PHP_INT_MIN) <=> ($other[0]?->getTimestamp() ?? PHP_INT_MIN));
        $all = [];

        foreach ($spans as [$from, $to]) {
            $last = array_key_last($all);
            if ($last !== null && ($from === null || $from->lessThanOrEqualTo($all[$last][1]->addSeconds(self::TOUCHES)))) {
                $all[$last][1] = $all[$last][1]->greaterThan($to) ? $all[$last][1] : $to;
            } else {
                $all[] = [$from, $to];
            }
        }

        return new self($all);
    }

    public function with(?CarbonImmutable $from, CarbonImmutable $to): self
    {
        return self::of([...$this->spans, [$from, $to]]);
    }

    /** مدّةٌ تنتهي في لحظةٍ لم تأتِ كُتبت بساعةٍ خاطئة: يُصدَّق منها ما كان إلى آخر علامةٍ صحيحة، ولا شيءَ منها حيث لا علامة */
    public function withoutAfter(CarbonImmutable $edge, ?CarbonImmutable $holds): self
    {
        $spans = array_map(static fn (array $one): ?array => $one[1]->lessThanOrEqualTo($edge) ? $one : ($holds === null ? null : [$one[0], $holds]), $this->spans);

        return self::of(array_values(array_filter($spans)));
    }

    public function isEmpty(): bool
    {
        return $this->spans === [];
    }

    public function begins(): ?CarbonImmutable
    {
        return $this->spans[0][0] ?? null;
    }

    public function ends(): ?CarbonImmutable
    {
        $last = array_key_last($this->spans);

        return $last === null ? null : $this->spans[$last][1];
    }

    /**
     * ما ينقص بين أوّل لحظةٍ وآخرها، وقبل الأولى حيث أُريد من قبلها.
     *
     * @return list<array{from: CarbonImmutable, to: CarbonImmutable}>
     */
    public function holes(?CarbonImmutable $wantedFrom = null): array
    {
        $holes = [];
        foreach ($this->spans as $nth => [$from]) {
            $after = $nth === 0 ? $wantedFrom : $this->spans[$nth - 1][1]->addSecond();
            if ($from !== null && $after !== null && $after->lessThan($from)) $holes[] = ['from' => $after, 'to' => $from->subSecond()];
        }

        return $holes;
    }

    /** @return list<array{0: ?string, 1: string}> */
    public function kept(): array
    {
        return array_map(static fn (array $one): array => [$one[0]?->utc()->toIso8601ZuluString(), $one[1]->utc()->toIso8601ZuluString()], $this->spans);
    }
}
