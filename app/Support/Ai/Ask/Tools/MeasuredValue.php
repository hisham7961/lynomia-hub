<?php

namespace App\Support\Ai\Ask\Tools;

/**
 * **رقمٌ قاسه Hub** — لا يخرج بلا وحدتِه ومصدرِه وتعريفِه وفترتِه وحداثتِه.
 * والقيمةُ نصٌّ عشريّ: لا عددَ عائماً في طريقِ المال.
 */
final readonly class MeasuredValue
{
    public const UNITS = ['currency', 'percent', 'count', 'hours', 'days', 'quantity'];

    /**
     * @param  array{from:string, to:string}|null  $period  `null` = لحظيٌّ لا فترةَ له
     * @param  string|null  $asOf  مكتملٌ حتى — و`null` = حيٌّ من قاعدة Hub الآن. وما جاء من مصدرٍ خارجيّ يُمرَّر بساعته
     *   (`complete_through`) لا بيومه: بها وحدَها يُعرف تأخّرُه (`FigureAge`)
     * @param  bool  $expected  متوقَّعٌ لم يحصل: تعريفُه أساسُه، ولا يُنشر في جوابٍ إلا بأنه متوقَّع
     */
    public function __construct(
        public string $label,
        public string $value,
        public string $unit,
        public ?string $currency,
        public string $source,
        public string $definition,
        public ?array $period,
        public ?string $asOf,
        public bool $expected = false,
    ) {
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $value) !== 1) throw new \InvalidArgumentException("قيمةٌ مقيسةٌ ليست رقماً: {$label}");
        if (! in_array($unit, self::UNITS, true)) throw new \InvalidArgumentException("وحدةٌ غيرُ معروفة: {$unit}");
        if (($unit === 'currency') !== ($currency !== null)) throw new \InvalidArgumentException("المالُ بعملتِه وغيرُه بلا عملة: {$label}");
        if (trim($label) === '' || trim($source) === '' || trim($definition) === '') throw new \InvalidArgumentException('رقمٌ بلا اسمٍ أو مصدرٍ أو تعريف');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['label' => $this->label, 'value' => $this->value, 'unit' => $this->unit, 'currency' => $this->currency,
            'source' => $this->source, 'definition' => $this->definition, 'period' => $this->period,
            'as_of' => $this->asOf ?? 'الآن'] + ($this->expected ? ['expected' => true] : []);
    }
}
