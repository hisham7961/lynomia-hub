<?php

namespace App\Support\Insights;

use App\Support\Platform\Modules\FieldMask;

/**
 * تقدّمُ المشروع **بعين قارئه**: `hub_progress` خبيئةٌ واحدةٌ لكلِّ القرّاء، والنسبةُ محسوبةٌ من
 * أوزان بنود الخطة وحالاتها ونتائج اختبارها، ومن حالات المهام ونسبها. فمن حُجب عنه واحدٌ منها
 * لا تُعرض له نسبةٌ تقوله، ولا تُحسب له نسبةٌ ثانيةٌ تخالف ما يراه غيرُه: تُكتب محجوبة.
 */
final class ProjectProgress
{
    /** أيُحجَب عن القارئ شيءٌ ممّا تُحسب منه النسبة؟ */
    public static function hidden($user = null): bool
    {
        return FieldMask::hidden('feats', ['projectId', 'weight', 'progress', 'status', 'test'], $user)
            || FieldMask::hidden('tasks', ['projectId', 'status', 'progress'], $user);
    }

    /** ما تعيده `hub_progress` نفسُه، وما حُجب أصلُه `null` @return array<string, mixed> */
    public static function seen(string $projectId, $user = null): array
    {
        $p = hub_progress($projectId);
        if (! self::hidden($user)) return $p;

        $p['pct'] = null;
        if (FieldMask::hidden('feats', ['projectId', 'weight', 'progress', 'status'], $user)) $p['feats']['pct'] = null;
        // والعددُ من ربط البند بمشروعه ومن حالته: الملغى لا يُعدّ
        if (FieldMask::hidden('feats', ['projectId', 'status'], $user)) $p['feats']['n'] = null;
        if (FieldMask::hidden('feats', ['projectId', 'status', 'test'], $user)) $p['tests'] = ['pct' => null, 'pass' => null, 'n' => null];
        if (FieldMask::hidden('tasks', ['projectId', 'status', 'progress'], $user)) $p['tasks'] = ['pct' => null, 'done' => null, 'total' => null];

        return $p;
    }

    /** النسبةُ كما تُكتب: رقمُها، أو «محجوب عن دورك»، أو `—` حين لا قياس */
    public static function text(?int $pct, $user = null): string
    {
        return self::hidden($user) ? FieldMask::TEXT : ($pct !== null ? $pct . '٪' : '—');
    }
}
