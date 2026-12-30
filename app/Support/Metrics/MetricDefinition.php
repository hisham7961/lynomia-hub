<?php

namespace App\Support\Metrics;

/** تعريفُ مؤشّرٍ واحد. الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/MetricDefinition.php */
final readonly class MetricDefinition
{
    /**
     * @param  list<string>  $entityGroups  مجموعاتُ الاستيراد التي يلزم اكتمالُها
     * @param  list<string>  $dimensions    ما يُفصَّل به
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $definition,
        public string $unit,
        public bool $additive,
        public array $entityGroups,
        public string $permission,
        public array $dimensions,
        public string $documents,
        public bool $higherIsBetter = true,
    ) {
    }

    /** ما يُعرض لهذا القارئ: التفصيلُ بالعميل لمن يرى الأسماء وحدَه @return list<string> */
    public function dimensionsFor(bool $customers): array
    {
        return $customers ? $this->dimensions : array_values(array_diff($this->dimensions, ['customer']));
    }
}
