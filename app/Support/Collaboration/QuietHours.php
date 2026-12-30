<?php

namespace App\Support\Collaboration;

use App\Support\Platform\BusinessDate;
use Illuminate\Support\Carbon;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Notifications/EffectiveRule.php (isQuietAt)
 *
 * **ساعاتُ الهدوء**: الدفعُ إلى الجوال وتلجرام والبريد ينتظر نهايتَها، والجرسُ داخل النظام لا ينتظر.
 *
 * الإعداد `notify.quiet` بتوقيت المنشأة ومن مركز المراسلة، ومطفأٌ حتى يُشغَّل. والنافذةُ تعبر منتصفَ الليل.
 */
final class QuietHours
{
    /**
     * ما ينتظر من الصندوق الصادر: ما يرسله النظامُ من نفسه. وما عداه (رمزُ دخول، رابطُ توقيع، تفعيلُ حساب،
     * رسالةُ تجربة) جوابُ فعلٍ وقع الآن، أو لمن هو خارج المنشأة، فلا ينتظر.
     */
    public const WAITS = ['rule', 'digest', 'flow'];

    public const OFF = ['on' => false, 'from' => 22, 'to' => 7];

    /** @return array{on: bool, from: int, to: int} */
    public static function window(): array
    {
        $q = setting('notify.quiet', self::OFF);
        $q = is_array($q) ? $q : (json_decode((string) $q, true) ?: []);
        $hour = fn (string $k) => max(0, min(23, (int) ($q[$k] ?? self::OFF[$k])));

        return ['on' => filter_var($q['on'] ?? false, FILTER_VALIDATE_BOOL), 'from' => $hour('from'), 'to' => $hour('to')];
    }

    /** نهايةُ الهدوء إن كانت اللحظةُ فيه، وإلا null. وبدايةٌ ونهايةٌ في الساعة نفسها لا مدّةَ بينهما */
    public static function until(?Carbon $at = null): ?Carbon
    {
        ['on' => $on, 'from' => $from, 'to' => $to] = self::window();
        if (! $on || $from === $to) return null;
        $at = ($at ?? Carbon::now())->copy()->setTimezone(BusinessDate::tz());
        $h = $at->hour;
        if (! ($from < $to ? $h >= $from && $h < $to : $h >= $from || $h < $to)) return null;
        $end = $at->copy()->setTime($to, 0);

        return $end->greaterThan($at) ? $end : $end->addDay();
    }
}
