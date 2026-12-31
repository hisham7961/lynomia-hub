<?php

namespace App\Support\Insights\Strategy\Entry;

use App\Models\Strategy\MarketFact;
use App\Support\Insights\Strategy\Market\PriceBeside;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\Counted;

/**
 * ما يُسأل عن كلِّ سوقٍ قبل دخوله. القائمةُ ثابتةٌ في الكود ليُقال ما لا نعرفه: السؤالُ بلا جوابٍ يبقى ظاهراً.
 * وما يطلبه القانونُ والترخيصُ ليس سؤالاً هنا: هو ممّا يُحسم في ورقة الدخول.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Markets/{MarketTopic,EntryDesk}.php
 */
final class Questions
{
    /** السؤالُ ⇒ [نصُّه، نوعُ جوابه، ما يُكتب ليُعرف ماذا يعدّ الرقم، أيلزمه عام؟] */
    public const ALL = [
        'buyers' => ['من يشتري هناك، ولماذا؟', 'text', null, false],
        'lack' => ['ما الذي لا يجدونه اليوم؟', 'text', null, false],
        'size' => ['كم يُنفَق هناك في السنة على مثل ما نبيعه؟', 'money', 'ما الذي يدخل في الرقم', true],
        'growth' => ['كم يتغيّر ذلك في السنة؟', 'percent', 'ما الذي يتغيّر', true],
        'reach' => ['كم عميلاً نستطيع أن نصل إليه؟', 'count', 'من نعدّ منهم', false],
        'rivals' => ['من يبيع هناك مثلَ ما نبيعه؟', 'text', null, false],
        'price' => ['بكم يُباع هناك مثلُ ما نبيعه؟', 'money', 'سعرُ ماذا', false],
        'channels' => ['أين يشترون؟', 'text', null, false],
        'delivery' => ['في كم يومٍ يصل الطلب؟', 'days', 'من أين إلى أين', false],
        'delivery_cost' => ['كم يكلّف توصيلُ الطلب؟', 'money', 'طلبُ ماذا، وإلى أين', false],
        'start_cost' => ['كم يكلّف البدء؟', 'money', 'ما الذي يدخل في المبلغ', false],
        'month_cost' => ['كم يكلّف كلَّ شهر بعد البدء؟', 'money', 'ما الذي يدخل في المبلغ', false],
        'sales' => ['كم نبيع في الشهر بعد البدء؟', 'money', 'بعد كم شهر، وبأيِّ أصناف', false],
        'danger' => ['ما أشدُّ ما قد يُفشلنا هناك؟', 'text', null, false],
    ];

    /** ما لم يحدث بعد لا مصدرَ له: توقُّعٌ مهما كان من قاله */
    public const ONLY_ASSUMED = ['sales'];

    public const KINDS = ['source' => 'من مصدر', 'told' => 'قيل لنا', 'assumed' => 'مفترض'];

    /** بماذا يُسأل عن أصل الجواب */
    public const FROM = ['source' => 'المصدر', 'told' => 'من قاله', 'assumed' => 'على أيِّ أساس'];

    public const BUYERS = ['people' => 'للأفراد', 'firms' => 'للشركات', 'both' => 'للأفراد والشركات'];

    /** ما يُحسم قبل الدخول، بعملٍ لا بمعلومة */
    public const ASKS = [
        'permits' => 'التراخيص وما يطلبه القانون', 'rules' => 'اشتراطاتُ الصنف', 'customs' => 'الجمارك والضرائب', 'goods' => 'البضاعة', 'shipping' => 'الشحن والتخزين',
        'place' => 'المكان', 'people' => 'من يعمل عليه', 'payment' => 'كيف يدفع العميل', 'bank' => 'الحساب البنكي', 'money' => 'المالُ اللازم',
    ];

    public const ASK_STATES = ['open' => 'لم يُحسم', 'done' => 'حُسم', 'none' => 'لا يلزم'];

    public static function isText(string $q): bool
    {
        return self::ALL[$q][1] === 'text';
    }

    /** أنواعُ الجواب المقبولة لهذا السؤال @return array<string, string> */
    public static function kinds(string $q): array
    {
        return in_array($q, self::ONLY_ASSUMED, true) ? ['assumed' => self::KINDS['assumed']] : self::KINDS;
    }

    /** الجوابُ للعين: نصُّه، أو رقمُه بوحدته وماذا يعدّ */
    public static function say(MarketFact $f): string
    {
        if (self::isText($f->question)) return (string) $f->body;
        $n = self::number($f);
        $of = array_filter([$f->counts, $f->about_year === null ? null : "عام {$f->about_year}"]);

        return $n . ($of === [] ? '' : ' (' . implode('، ', $of) . ')');
    }

    /** الرقمُ بوحدته: «من 3 إلى 5 أيّام»، «12٪»، «1,200,000 د.ك» */
    public static function number(MarketFact $f): string
    {
        $type = self::ALL[$f->question][1];
        $plain = fn (?string $v) => $v === null ? null : PriceBeside::plain($v);
        [$from, $to] = [$plain($f->value), $plain($f->value_to)];
        if ($from === null) return '';
        $unit = match ($type) {
            'money' => fn (string $v) => Money::of($v, (string) $f->currency)->forHumans(),
            'percent' => fn (string $v) => str_replace('-', '−', $v) . '٪',
            default => fn (string $v) => Money::group($v),
        };
        $said = $to === null ? $unit($from) : 'من ' . $unit($from) . ' إلى ' . $unit($to);

        return match ($type) {
            'money' => $said . ' ' . CurrencyCode::label((string) $f->currency),
            'days' => $to === null ? Counted::of((int) $from, 'day') : 'من ' . $from . ' إلى ' . Counted::of((int) $to, 'day'),
            default => $said,
        };
    }
}
