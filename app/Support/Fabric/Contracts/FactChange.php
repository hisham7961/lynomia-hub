<?php

namespace App\Support\Fabric\Contracts;

use Carbon\CarbonImmutable;

/**
 * ما غيّره صفٌّ واحدٌ ممّا يقوم. الحقولُ حقولُ النوع، والمبلغُ كما قيل، والشخصُ بصمة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/FactChange.php
 */
final class FactChange
{
    /**
     * @param  int  $fact  صفُّه في جدول نوعه
     * @param  int  $record  الحالةُ القائمةُ الآن
     * @param  CarbonImmutable  $seenAt  لحظةُ المصدر، وإلا لحظةُ القراءة
     * @param  string  $mode  كيف جاء (`Taking`): تاريخٌ أُدخل متأخّراً ليس خبراً
     * @param  ?array<string, mixed>  $before  null حيث لم يكن شيء
     * @param  array<string, mixed>  $now  فارغٌ حين لم يعد عند المصدر
     * @param  bool  $isSaid  اللحظةُ قالها المصدر، لا لحظةُ القراءة
     * @param  bool  $isReadAgain  لم يتغيّر شيءٌ هناك: ما قاله يُقرأ الآن بشكلٍ آخر
     */
    public function __construct(
        public readonly string $company,
        public readonly string $source,
        public readonly string $dataset,
        public readonly string $key,
        public readonly int $fact,
        public readonly int $record,
        public readonly int $revision,
        public readonly CarbonImmutable $seenAt,
        public readonly string $mode,
        public readonly ?array $before,
        public readonly array $now,
        public readonly bool $wasGone = false,
        public readonly bool $isGone = false,
        public readonly bool $isSaid = false,
        public readonly bool $isReadAgain = false,
    ) {}

    public function isNew(): bool
    {
        return $this->before === null;
    }

    public function hasChanged(string $field): bool
    {
        return ($this->before[$field] ?? null) !== ($this->now[$field] ?? null);
    }
}
