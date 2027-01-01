<?php

namespace App\Support\Metrics;

/** سؤالُ المبيعات الواحد — يسأله البشرُ والتنبيهُ وأداةُ الذكاء بالشكل نفسِه. */
final readonly class SalesQuestion
{
    public const BY = ['product' => 'المنتج', 'channel' => 'القناة', 'customer' => 'العميل'];
    public const MAX_LIMIT = 50;

    public const CHANNEL = '/^(none|[wt]:[0-9a-f-]{36}:\d{1,18})$/';

    public DateRange $range;

    public string $from;

    public string $to;

    /** @throws \InvalidArgumentException لسؤالٍ غيرِ صحيح الشكل */
    public function __construct(
        public string $metric,
        public string $companyId,
        \DateTimeInterface|string $from,
        \DateTimeInterface|string $to,
        public string $comparison = DateRange::PREVIOUS,
        public ?string $by = null,
        public int $limit = 10,
        ?string $span = null,
        public ?string $within = null,
    ) {
        MetricRegistry::get($metric);
        if (! isset(DateRange::MODES[$comparison])) throw new \InvalidArgumentException("مقارنةٌ غيرُ معروفة: {$comparison}");
        if ($by !== null && ! isset(self::BY[$by])) throw new \InvalidArgumentException("تفصيلٌ غيرُ معروف: {$by}");
        if ($limit < 1 || $limit > self::MAX_LIMIT) throw new \InvalidArgumentException('عددُ المجموعات من ١ إلى ' . self::MAX_LIMIT);
        // داخلَ قناةٍ بمفتاحها: المجموعُ مجموعُها، والتفصيلُ لما بيع منها
        if ($within !== null && ($by === 'channel' || preg_match(self::CHANNEL, $within) !== 1 || ! in_array('channel', MetricRegistry::get($metric)->dimensions, true))) throw new \InvalidArgumentException('قناةٌ غيرُ معروفة');
        $this->range = DateRange::of($from, $to, $span);
        $this->from = $this->range->from();
        $this->to = $this->range->to();
    }
}
