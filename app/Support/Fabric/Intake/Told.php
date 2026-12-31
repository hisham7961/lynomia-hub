<?php

namespace App\Support\Fabric\Intake;

/**
 * صفٌّ قُرئ وصحّ: ما يدخل السجلّ (`body`)، وما يقوم في الحقيقة وحدها (`sealed`).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Intake/Told.php
 *
 * @internal
 */
final class Told
{
    /**
     * @param  ?string  $at  لحظةُ المصدر لهذه الحالة، كما يكتبها `Reads::MOMENT`
     * @param  array<string, mixed>  $body  ما قيل من الحقول، والتوابعُ تحت أنواعها
     * @param  array<string, string>  $sealed  نصوصُ البنك مختومةً
     * @param  array<string, mixed>  $emptied  حقولٌ قيلت فارغة، بأسمائها؛ وما في تابعٍ فتحت نوعه ورقمه
     * @param  array<string, mixed>  $assumed  حقولٌ سكت عنها الصفُّ ويجيب عنها المصدرُ لكلِّ ما عنده
     * @param  ?int  $workedOutFrom  السجلُّ الذي أُعيدت قراءتُه
     */
    public function __construct(
        public readonly string $key,
        public readonly ?string $at,
        public readonly array $body,
        public readonly array $sealed = [],
        public readonly bool $isGone = false,
        public readonly array $emptied = [],
        public readonly array $assumed = [],
        public readonly ?int $workedOutFrom = null,
    ) {}
}
