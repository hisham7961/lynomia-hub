<?php

namespace App\Support\Metrics;

use App\Support\Money\CurrencyCode;

/**
 * جوابُ سؤال المبيعات. `state = ok` يضمن الأرقامَ الثلاثة (`current`، `previous`، `delta`)؛ وغيرُه رمزُ سببٍ من
 * `Unavailable` ونصُّه في `reason`، وقد يبقى `current` معلوماً وحدَه حين يكون المجهولُ فترةَ المقارنة.
 *
 * الأرقامُ نصوصٌ عشريّةٌ بمنازل العملة. وشكلُ `toArray()` ثابت: المفاتيحُ كلُّها حاضرةٌ في كلِّ حالة.
 */
final readonly class SalesAnswer implements \JsonSerializable
{
    /**
     * @param  list<array{key: string, kind: string, label: string, count: int, present_in: string, current: string, previous: string, delta: string, share: ?string}>  $groups
     * @param  list<string>  $notes
     */
    public function __construct(
        public string $state,
        public ?string $reason,
        public SalesQuestion $question,
        public ?string $currency = null,
        public ?string $current = null,
        public ?string $previous = null,
        public ?string $delta = null,
        public ?string $pct = null,
        public ?string $pctReason = null,
        public string $direction = 'unknown',
        public array $groups = [],
        public ?string $groupsReason = null,
        public ?DateRange $period = null,
        public ?DateRange $comparable = null,
        public ?string $completeThrough = null,
        public bool $partialDay = false,
        public array $notes = [],
        public int $held = 0,   // صفوفٌ في المصدر لم تُحفظ بعد: الرقمُ قد ينقصها
    ) {
    }

    public static function unavailable(SalesQuestion $q, string $code, ?string $detail = null, ?DateRange $period = null, ?DateRange $comparable = null, ?string $completeThrough = null): self
    {
        return new self($code, Unavailable::text($code, $detail), $q, period: $period, comparable: $comparable, completeThrough: $completeThrough);
    }

    public function isOk(): bool
    {
        return $this->state === 'ok';
    }

    public function definition(): MetricDefinition
    {
        return MetricRegistry::get($this->question->metric);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $q = $this->question;
        $def = $this->definition();
        $period = $this->period ?? $q->range;

        return [
            'state' => $this->state,
            'reason' => $this->reason,
            'metric' => $def->key,
            'label' => $def->label,
            'definition' => $def->definition,
            'company_id' => $q->companyId,
            'currency' => $this->currency,
            'decimals' => $this->currency === null ? null : CurrencyCode::decimals($this->currency),
            'period' => $period->toArray(),
            'comparison' => ['mode' => $q->comparison] + ($this->comparable ?? $period->comparable($q->comparison))->toArray(),
            'current' => $this->current,
            'previous' => $this->previous,
            'delta' => $this->delta,
            'pct' => $this->pct,
            'pct_reason' => $this->pctReason === null ? null : ['code' => $this->pctReason, 'text' => Unavailable::text($this->pctReason)],
            'direction' => $this->direction,
            'by' => $q->by,
            'groups' => $this->groups,
            'groups_reason' => $this->groupsReason === null ? null : ['code' => $this->groupsReason, 'text' => Unavailable::text($this->groupsReason)],
            'complete_through' => $this->completeThrough,
            'partial_day' => $this->partialDay,
            'notes' => $this->notes,
            'source_link' => route('companysales.index', array_filter(['metric' => $def->key, 'company' => $q->companyId, 'period' => 'custom',
                'from' => $q->from, 'to' => $q->to, 'span' => $q->range->kind, 'compare' => $q->comparison, 'by' => $q->by])),
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
