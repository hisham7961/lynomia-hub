<?php

namespace App\Support\Research\Rules;

use App\Support\Research\Limits\DayLimits;
use App\Support\Research\Way\Errand;

/**
 * **ما يُسأل قبل كلِّ طلبٍ يخرج.** جوابُه سببٌ من عندنا (`OURS`)، لا قولٌ عن الصفحة: صفحةٌ لم نطلبها لم تتغيّر ولم تختفِ ولم تتعطّل.
 */
final class Manners
{
    public const STOPPED = 'STOPPED';

    public const CLOSED = 'SITE_CLOSED';

    public const RESTS = 'SITE_RESTS';

    public const WAITS = 'SITE_WAITS';

    public const FULL = 'DAY_FULL';

    /** أسبابٌ من عندنا وما يُقال عنها */
    public const OURS = [
        self::STOPPED => 'أوقف المالكُ القراءةَ من الإنترنت',
        self::CLOSED => 'منع المالكُ قراءةَ هذا الموقع',
        self::RESTS => 'تعثّر الموقعُ مراراً، فنتركه حتى يستريح',
        self::WAITS => 'قرأنا من هذا الموقع قبل قليل، وبين الطلبين وقتٌ نحترمه',
        self::FULL => 'بلغت القراءةُ من الإنترنت حدَّ اليوم',
    ];

    public static function ours(?string $code): bool
    {
        return isset(self::OURS[$code ?? '']);
    }

    /**
     * أيخرج هذا الطلبُ الآن؟ وآخرُ ما يُسأل مفتاحُ الإيقاف: قد يُضغط ونحن ننتظر الدور.
     *
     * @param  bool  $strange  موقعٌ ليس لنا: له دورٌ وراحة. ومواقعُ مشاريعنا تُقرأ بلا انتظار ما لم يُغلقها المالك
     * @param  bool  $first  أوّلُ طلبٍ إلى هذا الموقع في هذه القراءة؟ الدورُ يُؤخذ مرّةً لا لكلِّ قفزة
     */
    public static function whyNot(string $url, Errand $errand, bool $strange, bool $first): ?string
    {
        $site = Sites::of($url);
        if (ReadingStop::on()) return self::STOPPED;
        if (Sites::closed($site)) return self::CLOSED;
        if ($strange && Sites::rests($site, $errand->own)) return self::RESTS;
        if (! $errand->counts) return null;
        if ($strange && $first && ! Sites::turn($site)) return self::WAITS;
        if (! DayLimits::take($site, $errand->company)) return self::FULL;

        return ReadingStop::on() ? self::STOPPED : null;
    }

    /** ما كان من الموقع. لمواقع غيرنا وحدَها */
    public static function heard(string $url, ?int $status, ?int $asked, Errand $errand): void
    {
        $site = Sites::of($url);
        if ($status === null || $status >= 500 || $status === 429) Sites::wentWrong($site, $asked);
        elseif ($errand->counts) Sites::wentWell($site);   // ملفُّ robots.txt قد يُجيب والصفحاتُ معطّلة
    }
}
