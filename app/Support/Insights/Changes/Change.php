<?php

namespace App\Support\Insights\Changes;

use App\Support\Metrics\DateRange;
use Brick\Math\BigDecimal;

/**
 * ملاحظةٌ واحدة: ما تغيّر، ورقمُه، وفترتُه، ومصدرُه، وما وراءه.
 *
 * `title` و`body` يبلغان من قد لا يملك المبالغ: فيهما نسبٌ وتواريخُ ولا مبلغَ أبداً. والمبالغُ في `facts` لمن فتح الشاشة.
 */
final readonly class Change
{
    /**
     * @param  string  $subject  هويّةُ ما تغيّر داخل كاشفه: لا تتبدّل ما بقي هو نفسَه
     * @param  BigDecimal  $weight  أثرُه بعملة الشركة، للترتيب وحدَه
     * @param  list<array{label: string, type: 'money'|'percent'|'number'|'text'|'day', value: ?string, currency?: ?string}>  $facts  الرقمُ أوّلاً، ثم ما يُقاس عليه
     * @param  ?string  $open  شاشةُ ما وراءه، مسارٌ داخليّ
     */
    public function __construct(
        public string $what,
        public string $subject,
        public string $title,
        public string $body,
        public string $severity,
        public BigDecimal $weight,
        public array $facts,
        public string $source,
        public DateRange $period,
        public ?DateRange $against = null,
        public ?string $open = null,
        public ?string $openLabel = null,
    ) {
    }

    /** مفتاحُ حالته في راصد مجموعته */
    public function key(): string
    {
        return $this->what . ':' . $this->subject;
    }
}
