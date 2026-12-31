<?php

namespace App\Support\Fabric\Identity;

use App\Support\Money\CurrencyCode;

/** ما تقوله القواعدُ والقراراتُ بالعربية، للشاشة والجوال و«اسأل Hub» سواءً */
final class Sentences
{
    public const RULES = [
        'first_told' => 'ظهر هنا أول مرة', 'by_hand' => 'قرار شخص', 'named_order' => 'أمر أودو يذكر رقم الطلب', 'marketplace_number' => 'الطلب يذكر رقمه في السوق الإلكتروني',
        'same_gtin' => 'الباركود نفسه', 'same_sku' => 'رمز الصنف نفسه', 'like_name' => 'اسم مشابه', 'same_orders' => 'طلبات هذا العميل كلها على سجل واحد في أودو',
        'reference_in_the_bank' => 'كشف البنك يذكر مرجع التحويل', 'same_amount_and_day' => 'المبلغ نفسه في أيام متقاربة',
    ];

    public const SURENESS = [Pair::CERTAIN => 'مؤكد', Pair::LIKELY => 'مرجّح', Pair::WEAK => 'مجرد شبه'];

    public const ACTS = ['link' => 'رُبطا', 'reject' => 'قيل إنهما اثنان', 'join' => 'رُبطا يدوياً', 'split' => 'فُصل', 'undo' => 'رُجع عن قرار'];

    /** ما يقف مع الرابط */
    private const FOR = ['same_bar_code' => 'الباركود نفسه', 'same_sku' => 'رمز الصنف نفسه', 'like_name' => 'الاسمان متشابهان', 'names_the_number' => 'أحدهما يذكر رقم الآخر', 'same_orders' => 'طلباته المربوطة كلها على هذا السجل',
        'names_the_reference' => 'البنك يذكر مرجع التحويل', 'same_amount' => 'المبلغ نفسه', 'same_days' => 'أيام متقاربة'];

    /** وما يقف ضدّه */
    private const AGAINST = [
        'stands_more_than_once' => 'مكرر في أحد الجانبين', 'bar_code_differs' => 'الباركود مختلف', 'sku_differs' => 'رمز الصنف مختلف', 'size_differs' => 'الأحجام أو الأرقام في الاسم مختلفة', 'price_differs' => 'السعران متباعدان',
        'made_in_house' => 'باركود يطبعه المتجر لنفسه وقد يستعمله غيره', 'too_short' => 'الرمز أقصر من أن يُعتمد عليه', 'only_a_number' => 'الرمز رقم قصير قد يستعمله غيره، والاسمان مختلفان', 'currency_differs' => 'العملتان مختلفتان', 'amount_differs' => 'المبلغان مختلفان', 'day_differs' => 'اليومان متباعدان',
        'refused_before' => 'قيل من قبل إنهما اثنان', 'two_in_one_origin' => 'سيصير سجلان من مصدر واحد سجلاً واحداً',
    ];

    /** ما يُحفظ دليلُه مبلغاً: «39.500 KWD» */
    private const MONEY = ['same_amount', 'amount_differs', 'price_differs'];

    /**
     * @param  list<array<string, scalar|null>>  $said
     * @param  bool  $isWhole  أيرى القارئُ الطرفين؟ وإلا يُقال الدليلُ بلا قيمِه
     * @return list<array{code: string, text: string, ours: ?string, theirs: ?string}>
     */
    public static function of(array $said, bool $isWhole): array
    {
        return array_map(static fn (array $one): array => [
            'code' => (string) $one['code'], 'text' => (self::FOR[$one['code']] ?? self::AGAINST[$one['code']] ?? (string) $one['code']) . (isset($one['percent']) ? " ({$one['percent']}%)" : '') . (isset($one['many']) ? " ({$one['many']})" : ''),
            'ours' => $isWhole ? self::value($one, 'ours') : null, 'theirs' => $isWhole ? self::value($one, 'theirs') : null,
        ], $said);
    }

    /** @param array<string, scalar|null> $one */
    private static function value(array $one, string $side): ?string
    {
        if (! isset($one[$side])) return null;
        $its = (string) $one[$side];
        if ($one['code'] === 'currency_differs') return CurrencyCode::label($its);

        return in_array($one['code'], self::MONEY, true) && preg_match('/^(-?\d+(?:\.\d+)?) ([A-Z]{3})$/', $its, $m) === 1 ? Sides::money($m[1], $m[2]) : $its;
    }

    /** @return list<string> كلُّ ما تقوله قاعدة، لمن يفحص أنّ لكلٍّ منها كلاماً */
    public static function codes(): array
    {
        return [...array_keys(self::FOR), ...array_keys(self::AGAINST)];
    }
}
