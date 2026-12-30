<?php

namespace App\Support\Collaboration;

use App\Support\Platform\Approvals\ApprovalLife;
use App\Support\Platform\Severity;

/**
 * **ما الحرج؟** المكانُ الواحد الذي يعرّفه: الأعطالُ والتنبيهاتُ الحرجةُ بشدّتها، والأمن، وموافقةٌ تنتهي اليوم.
 *
 * الحرجُ لا تؤخّره ساعاتُ الهدوء، ولا يُطفأ دفعُه إلى جوال صاحبه.
 */
final class NotificationUrgency
{
    /** حرجٌ بنوعه */
    public const KINDS = ['sec', 'security', ApprovalLife::LAST_DAY];

    /** وما سواه حرجٌ إن أعلن مُرسلُه أن ما وراءه بهذه الشدّة */
    public const SEVERITY = 'critical';

    public static function is(?string $kind, ?string $severity = null): bool
    {
        return in_array((string) $kind, self::KINDS, true) || Severity::normalize($severity) === self::SEVERITY;
    }
}
