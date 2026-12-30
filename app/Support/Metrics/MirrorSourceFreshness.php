<?php

namespace App\Support\Metrics;

use App\Support\Sources\MirrorFreshness;
use Illuminate\Support\Collection;

/** حداثةُ المؤشّرات من مرآة المصادر: تعريفٌ واحدٌ للاكتمال والقِدَم، لا نسخةٌ ثانية هنا. */
final class MirrorSourceFreshness implements SourceFreshness
{
    public function for(Collection $sources, string $entityGroup): array
    {
        return MirrorFreshness::for($sources, $entityGroup);
    }
}
