<?php

namespace App\Support\Metrics\Books\Kinds;

/**
 * **ممَّ جاء الإيرادُ وفيمَ صُرف** — أنواعٌ يقولها إنسانٌ عن حساباتِ شركته. رمزُ الحساب واسمُه يختلف معناهما من دليلٍ إلى
 * آخر، فلا نوعَ يُستنتج منهما: هما دليلُ اقتراحٍ ينتظر من يقبله (`AccountSorting`).
 *
 * وما يقوله نوعُ الحساب في أودو نفسِه (`STATED`) قولُ المصدر لا تخمين، ولمن يصنّف أن يقول غيرَه. وما لم يُقل فيه شيءٌ
 * «غيرُ مصنَّف»، ولا يدخل «متفرّقات»: تلك نوعٌ يختاره إنسان.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Business/{ExpenseCategory,RevenueCategory}.php
 */
final class KindList
{
    /** ⇒ [قسمُه في قائمة الدخل، اسمُ تقريره، سؤالُه، سطرُ غير المصنَّف] */
    public const SIDES = [
        'expense' => ['operating_expenses', 'المصروفات بأنواعها', 'فيمَ صُرف المال، بحسب ما قلناه عن كلِّ حساب', 'مصروفاتٌ غيرُ مصنَّفة'],
        'income' => ['income', 'الإيرادات بأنواعها', 'ممَّ جاء الإيراد، بحسب ما قلناه عن كلِّ حساب', 'إيراداتٌ غيرُ مصنَّفة'],
    ];

    /** النوعُ ⇒ [اسمُه، ما يدخل فيه، كلماتٌ في اسم الحساب تُقترح لها — كما يطبّعها `hub_ar_norm`] */
    private const KINDS = [
        'expense' => [
            'payroll' => ['الرواتب والأجور', 'الرواتبُ والبدلاتُ والتأمينات ومكافأةُ نهاية الخدمة', ['راتب', 'رواتب', 'اجور', 'بدلات', 'نهايه الخدمه', 'تامينات اجتماعيه', 'salar', 'payroll', 'wage', 'indemnity']],
            'rent' => ['الإيجارات', 'إيجارُ المقارّ والمعدّات', ['ايجار', 'rent']],
            'marketing' => ['البيع والتسويق', 'الإعلانُ والترويجُ والعمولات', ['اعلان', 'تسويق', 'دعايه', 'ترويج', 'عمولات بيع', 'advertis', 'marketing', 'promotion']],
            'software' => ['الاستضافة والبرمجيات', 'الاشتراكاتُ والتراخيصُ والاستضافة', ['استضافه', 'برمجيات', 'برامج', 'hosting', 'software', 'saas', 'cloud']],
            'logistics' => ['الشحن والنقل', 'الشحنُ والتخليصُ والتوصيل', ['شحن', 'توصيل', 'تخليص', 'shipping', 'freight', 'delivery', 'customs']],
            'utilities' => ['المرافق', 'الكهرباءُ والماءُ والهاتفُ والإنترنت', ['كهرباء', 'مياه', 'هاتف', 'انترنت', 'electric', 'utilit', 'telephone', 'internet']],
            'legal' => ['القانون والامتثال', 'أتعابُ المحامين ورسومُ الجهات والتجديد والغرامات', ['محام', 'قانوني', 'غرامات', 'رسوم حكوميه', 'legal', 'lawyer', 'penalt', 'licen']],
            'financial' => ['مصروفات التمويل', 'رسومُ البنوك والفوائد', ['بنكيه', 'فوائد', 'bank charge', 'bank fee', 'interest']],
            'administrative' => ['مصروفات إداريّة', 'أتعابٌ مهنيّةٌ وتأمينٌ ومكتب', ['قرطاسيه', 'مكتبيه', 'تدقيق', 'stationery', 'office', 'audit fee', 'insurance']],
            'depreciation' => ['الإهلاك', 'تناقصُ قيمة ما تملكه الشركة، ولا يُدفع عنه نقد', []],
            'operating' => ['مصروفات تشغيليّة أخرى', 'تشغيلٌ يوميٌّ لا يدخل فيما قبله، بقرار من صنّفه', []],
        ],
        'income' => [
            'products' => ['مبيعات بضائع', 'بيعُ البضاعة', ['مبيعات بضا', 'مبيعات منتج', 'product sale', 'sales of goods']],
            'services' => ['إيرادات خدمات', 'عملٌ أُدّي لا بضاعةٌ سُلّمت', ['خدمات', 'service']],
            'subscriptions' => ['إيرادات اشتراكات', 'اشتراكاتٌ واتّفاقيّاتٌ متكرّرة', ['اشتراكات', 'subscription']],
            'rental' => ['إيرادات إيجار', 'إيجارٌ يُحصَّل على مقرٍّ أو معدّات', ['ايجار', 'rental']],
            'commission' => ['عمولات', 'عمولةٌ على بيعِ غيرنا', ['عمول', 'commission']],
            'shipping' => ['شحن ومناولة', 'توصيلٌ يدفعه العميل', ['شحن', 'توصيل', 'shipping', 'delivery']],
            'financial' => ['إيرادات تمويل', 'فوائدُ مكتسبةٌ وفروقُ صرف', ['فوائد', 'فروق عمله', 'interest', 'exchange gain']],
            'non_operating' => ['إيرادات خارج النشاط', 'مكسبٌ خارج البيع المعتاد، كبيع أصل', []],
            'operating' => ['إيرادات تشغيليّة أخرى', 'إيرادُ نشاطٍ لا يدخل فيما قبله، بقرار من صنّفه', []],
        ],
    ];

    /** نوعُ الحساب في أودو ⇒ ما يقوله عنه. وما سواه («مصروف»، «إيراد») لا يقول شيئاً */
    private const STATED = ['expense' => ['expense_depreciation' => 'depreciation'], 'income' => ['income_other' => 'non_operating']];

    public static function known(string $side, string $kind): bool
    {
        return isset(self::KINDS[$side][$kind]);
    }

    /** @return array<string, string> */
    public static function names(string $side): array
    {
        return array_map(fn (array $k) => $k[0], self::KINDS[$side]);
    }

    public static function name(string $side, string $kind): string
    {
        return self::KINDS[$side][$kind][0];
    }

    /** @return array<string, string> ما يدخل في كلِّ نوع */
    public static function meanings(string $side): array
    {
        return array_map(fn (array $k) => $k[1], self::KINDS[$side]);
    }

    /** جانبُ الحساب من نوعه في أودو، أو null: ليس إيراداً ولا مصروفَ تشغيل */
    public static function side(?string $odooKind): ?string
    {
        foreach (self::SIDES as $side => $s) if (\App\Support\Metrics\Books\AccountKinds::place($odooKind) === $s[0]) return $side;

        return null;
    }

    public static function stated(string $side, ?string $odooKind): ?string
    {
        return self::STATED[$side][$odooKind ?? ''] ?? null;
    }

    /** نوعٌ تشير إليه كلمةٌ في اسم الحساب — اقتراحٌ لا حكم. واسمٌ يشير إلى نوعين لا يُقترح له @return array{0: string, 1: string}|null [النوع، الكلمة] */
    public static function hinted(string $side, string $name): ?array
    {
        $text = mb_strtolower(hub_ar_norm($name));
        $found = [];
        foreach (self::KINDS[$side] as $kind => [, , $words]) foreach ($words as $w) if (str_contains($text, $w)) { $found[$kind] = $w; break; }

        return count($found) === 1 ? [(string) array_key_first($found), (string) reset($found)] : null;
    }
}
