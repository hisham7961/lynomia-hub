<?php

namespace App\Support\Fabric\Intake;

/**
 * ما يقوم لمفتاحٍ واحدٍ أثناء دخول صفحة: حالتُه الأخيرة، وما يُكتب من حقيقته إن قيل جديد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Intake/Standing.php
 *
 * @internal
 */
final class Standing
{
    /** لا يُكتب من الحقيقة شيء، أو أنّها قيلت لاحقاً وحدَه، أو كلُّها */
    public const UNTOUCHED = 0;

    public const LATER = 1;

    public const WHOLE = 2;

    public int $writes = self::UNTOUCHED;

    /** ما تحمله الحقيقةُ بعد هذه الصفحة، حيث تُكتب كلُّها */
    public ?Told $values = null;

    public ?string $goneAt = null;

    /**
     * @param  int  $revision  رقمُ الحالة القائمة
     * @param  int  $top  أعلى رقمٍ موجود، ومنه ما جاء متأخّراً وهو أقدم
     * @param  string  $at  لحظةُ الحالة القائمة
     * @param  string  $confirmedAt  آخرُ لحظةٍ أعطاها المصدرُ للحالة نفسها
     * @param  bool  $isOurs  اللحظةُ لحظةُ القراءة، لأنّ المصدر لم يعطِ واحدة
     * @param  array<string, mixed>  $body  جسمُ الحالة القائمة؛ ولما ذهب ما كانه قبل ذهابه
     * @param  ?int  $record  رقمُ سجلّها متى كُتب
     */
    public function __construct(
        public int $revision,
        public int $top,
        public string $at,
        public string $confirmedAt,
        public bool $isOurs,
        public string $digest,
        public array $body,
        public bool $isGone,
        public ?string $person,
        public ?int $record,
        public ?int $fact,
    ) {}
}
