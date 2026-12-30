<?php

namespace App\Support\Fabric\History;

use Carbon\CarbonImmutable;

/**
 * كيف سار حقلٌ واحدٌ لشيءٍ واحدٍ في مدّة: ما كان عليه حين بدأت، وكلُّ تغيّرٍ فيها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/History/Course.php
 */
final class Course
{
    /**
     * @param  ?Step  $atStart  null حيث لا يُعرف شيءٌ عن ذلك الوقت، وليس ذلك «لا شيء»
     * @param  list<Step>  $steps
     * @param  ?CarbonImmutable  $knownFrom  أوّلُ حالةٍ له هنا أصلاً
     */
    public function __construct(public readonly ?Step $atStart, public readonly array $steps, public readonly ?CarbonImmutable $knownFrom) {}

    /** ما كان عليه في لحظةٍ داخل المدّة. null حيث لا يُعرف */
    public function on(CarbonImmutable $moment): ?Step
    {
        $held = $this->atStart;
        foreach ($this->steps as $step) if ($step->at->lessThanOrEqualTo($moment)) $held = $step;

        return $held;
    }

    public function hasChanged(): bool
    {
        return $this->steps !== [] && ($this->atStart !== null || count($this->steps) > 1);
    }
}
