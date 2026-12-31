<?php

namespace App\Support\Reports;

use App\Models\User;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Insights\Commerce\StockScreen;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Tax\RecordedTax;
use App\Support\Metrics\Books\Kinds\GivenKinds;
use App\Support\Metrics\Commerce\OrderMargins;
use App\Support\Metrics\Commerce\PerRequest;
use App\Support\Sources\MirrorScope;

/**
use App\Support\Platform\CompanyFeatures;
 * **كلُّ تقارير Hub في كتالوجٍ واحد** — القائمُ بمساره وحارسه، وما يُقرأ من أودو بمحرّكه.
 *
 * لا صلاحيةَ جديدةَ هنا: التقريرُ يظهر لمن تفتح له شاشتُه، وغيرُه لا يُذكر له اسمُه (`find` تعيد null للمجهول والمحجوب سواءً).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Reporting/Definition/ReportCatalogue.php
 */
final class ReportCatalogue
{
    public const GROUPS = ['money' => 'المال والدفاتر', 'sales' => 'المبيعات والعملاء', 'stock' => 'المخزون والموردون', 'work' => 'العمل والفريق'];

    /** شاشاتٌ قائمة، بمفتاحها في `hub_top_links`: الاسمُ والمسارُ والحارسُ من هناك ⇒ [القسم، السؤال، المصدر، كلماتُ البحث] */
    private const SCREENS = [
        'finrep' => ['money', 'كم دخل وكم صُرف وكم الصافي من مستندات Hub؟', 'مستنداتُ Hub الماليّة', ['إيرادات', 'مصروفات', 'صافي', 'فواتير', 'ملخص شهري', 'finance']],
        'costs' => ['money', 'أيُّ مشروعٍ يربح وأيُّها يخسر؟', 'المشاريع وساعاتها ومصروفاتها', ['ربحية المشاريع', 'هامش', 'تكلفة', 'profitability']],
        'svccosts' => ['money', 'كم تكلّفنا كلُّ خدمة؟', 'الاشتراكات والخدمات', ['خدمات', 'اشتراكات', 'استضافة']],
        'sales' => ['sales', 'أين تقف فرصُ البيع وعروضُه؟', 'العروض والفرص في Hub', ['فرص', 'عروض', 'pipeline']],
        'supscores' => ['stock', 'أيُّ الموردين أفضل؟', 'أوامرُ الشراء في Hub', ['موردون', 'تقييم', 'suppliers']],
        'kpis' => ['work', 'هل بلغنا أهدافَ المؤشّرات؟', 'باني المؤشّرات', ['هدف', 'مؤشرات', 'targets', 'kpi']],
        'okrb' => ['work', 'كم أنجزنا من أهداف الربع؟', 'الأهداف ونتائجها', ['أهداف', 'نتائج', 'okr']],
        'perf' => ['work', 'كيف يسير العملُ في الفريق كلِّه؟', 'المهام والمشاريع', ['أداء', 'إنجاز', 'performance']],
        'capacity' => ['work', 'من فوق طاقته ومن له متّسع؟', 'المهام والحضور', ['قدرات', 'طاقة', 'موارد', 'capacity']],
        'delivery' => ['work', 'ماذا سُلّم وما الذي يتأخّر؟', 'الميزات والنشر والطلبات', ['تسليم', 'نشر', 'delivery']],
        'attmonth' => ['work', 'كم حضر كلُّ موظّفٍ هذا الشهر؟', 'سجلُّ الحضور', ['حضور', 'غياب', 'رواتب', 'attendance']],
        'reportsc' => ['work', 'من كتب تقريرَه اليوميّ ومن لم يكتب؟', 'التقاريرُ اليوميّة', ['تقارير يومية', 'التزام']],
        'reportsp' => ['work', 'ماذا جرى في كلِّ مشروعٍ بحسب تقارير أهله؟', 'التقاريرُ اليوميّة', ['مشاريع', 'ملخص مشروع']],
        'perfai' => ['work', 'كيف كان أداءُ كلِّ موظّف؟', 'التقاريرُ والمهام', ['أداء الموظفين', 'تقييم']],
        'support' => ['work', 'كم تذكرةً تنتظر، وكم تأخّر الردّ؟', 'تذاكرُ الدعم', ['تذاكر', 'دعم', 'support']],
    ];

    /** @return array<string, ReportDefinition> ما يُشغَّل من هنا */
    private static function runnable(): array
    {
        static $all = null;
        if ($all !== null) return $all;
        $money = ['company', 'period', 'compare'];
        $list = [
            new ReportDefinition('profit', 'قائمة الدخل', 'كم ربحنا في الدفاتر، وما الذي أكل الإيراد؟', 'دفاترُ أودو المرحّلة', 'money', 'companybooks.statement', 'books', $money, 'entries', ['ربح', 'خسارة', 'دخل', 'أرباح وخسائر', 'إيراد', 'مصروفات', 'profit', 'income statement', 'p&l']),
            new ReportDefinition('expense_kinds', 'المصروفات بأنواعها', 'فيمَ صُرف المال، وكم منه لم يُصنَّف؟', 'دفاترُ أودو المرحّلة وتصنيفُ حساباتها', 'money', 'companybooks.statement', 'books', $money, 'entries', ['مصروفات', 'أنواع', 'تصنيف', 'إيجار', 'رواتب', 'تسويق', 'expenses by kind', 'expense category'], feature: GivenKinds::FEATURE),
            new ReportDefinition('income_kinds', 'الإيرادات بأنواعها', 'ممَّ جاء الإيراد، وكم منه لم يُصنَّف؟', 'دفاترُ أودو المرحّلة وتصنيفُ حساباتها', 'money', 'companybooks.statement', 'books', $money, 'entries', ['إيرادات', 'أنواع', 'تصنيف', 'خدمات', 'اشتراكات', 'revenue by kind'], feature: GivenKinds::FEATURE),
            new ReportDefinition(RecordedTax::SHEET, 'الضريبة المسجَّلة', 'كم ضريبةً سُجّلت في الدفاتر، ولأيِّ مجموعة؟', 'سطورُ الضريبة المرحّلة في دفتر أودو', 'money', 'companybooks.statement', 'books', ['company', 'period'], 'entries', ['ضريبة', 'ضرائب', 'القيمة المضافة', 'مجموعات الضريبة', 'vat', 'tax'], feature: RecordedTax::FEATURE),
            new ReportDefinition('balance', 'الميزانية العموميّة', 'ما للشركة وما عليها في نهاية يوم؟', 'دفاترُ أودو المرحّلة', 'money', 'companybooks.statement', 'books', ['company', 'period'], 'entries', ['ميزانية', 'أصول', 'التزامات', 'حقوق الملكية', 'balance sheet'], cash: true, atDay: true),
            new ReportDefinition('trial', 'ميزان المراجعة', 'ما رصيدُ كلِّ حسابٍ وما تحرّك فيه؟', 'دفاترُ أودو المرحّلة', 'money', 'companybooks.statement', 'books', ['company', 'period'], 'entries', ['ميزان', 'حسابات', 'مدين', 'دائن', 'trial balance'], cash: true),
            new ReportDefinition('cashflow', 'حركة النقد', 'ما الذي زاد النقدَ وما الذي نقّصه؟', 'دفاترُ أودو المرحّلة', 'money', 'companybooks.statement', 'books', ['company', 'period'], 'entries', ['تدفقات نقدية', 'سيولة', 'نقد', 'cash flow'], cash: true),
            new ReportDefinition('receivable', 'أعمار ما لنا', 'من لم يسدّد لنا، ومنذ متى؟', 'دفاترُ أودو المرحّلة', 'money', 'companybooks.aging', 'books', ['company', 'period'], 'entries', ['ذمم', 'أعمار', 'أعمار الديون', 'مديونية', 'متأخرات', 'ديون', 'مدين', 'aging', 'receivables'], atDay: true),
            new ReportDefinition('payable', 'أعمار ما علينا', 'لمن ندفع، وما الذي تأخّر؟', 'دفاترُ أودو المرحّلة', 'money', 'companybooks.aging', 'books', ['company', 'period'], 'entries', ['ذمم', 'أعمار', 'موردون', 'مستحقات', 'ندين', 'payables'], atDay: true),
            new ReportDefinition('receipts', 'التحصيل من العملاء', 'كم قبضنا، ومتى؟', 'دفعاتُ أودو', 'money', 'companybooks.receipts', 'books', $money, 'entries', ['تحصيل', 'مقبوضات', 'دفعات', 'قبض', 'collections', 'receipts']),
            new ReportDefinition('cash', 'النقد في الدفتر', 'كم في الصندوق والبنوك دفتريّاً؟', 'دفاترُ أودو المرحّلة', 'money', 'companybooks.index', 'books', ['company', 'period'], 'entries', ['بنوك', 'صندوق', 'رصيد', 'سيولة', 'cash'], cash: true, atDay: true),
            new ReportDefinition('sales_confirmed', 'المبيعات المؤكدة', 'كم بعنا، وما الذي صنع الفرق؟', 'أوامرُ البيع في أودو', 'sales', 'companysales.index', 'sales', [...$money, 'by'], 'fin', ['مبيعات', 'بيع', 'أوامر', 'منتجات', 'قناة', 'sales']),
            new ReportDefinition('sales_invoiced', 'صافي المبيعات المفوترة', 'كم فوترنا بعد المرتجعات؟', 'فواتيرُ أودو', 'sales', 'companysales.index', 'sales', [...$money, 'by'], 'fin', ['مبيعات', 'فواتير', 'مرتجعات', 'invoiced']),
            new ReportDefinition('classes', 'الأصناف بحصّتها من المبيعات', 'أيُّ الأصناف يصنع المبيعات؟', 'أوامرُ البيع في أودو', 'sales', 'companysales.classes', 'sales', ['company'], 'fin', ['أصناف', 'منتجات', 'الأكثر مبيعا', 'abc']),
            new ReportDefinition('customers', 'شرائح العملاء', 'من عملاؤنا، وكم يشتري كلُّ نوعٍ منهم؟', 'أوامرُ البيع في أودو', 'sales', 'companycustomers.index', 'sales', ['company'], 'fin', ['عملاء', 'شرائح', 'rfm', 'customers']),
            new ReportDefinition('lapsed', 'عملاء توقّفوا عن الشراء', 'من نخسره من العملاء المنتظمين؟', 'أوامرُ البيع في أودو', 'sales', 'companycustomers.index', 'sales', ['company'], 'fin', ['عملاء', 'توقفوا', 'خسارة العملاء', 'churn'], names: true),
            new ReportDefinition('stock', 'تغطية المخزون', 'ماذا سينفد، ومتى؟', 'مخزونُ أودو ومشترياته', 'stock', 'companystock.index', 'stock', ['company', 'state'], 'stock', ['مخزون', 'نفاد', 'كميات', 'إعادة طلب', 'stock']),
        ];

            new ReportDefinition('order_margin', 'هامش أوامر البيع', 'كم بقي من كلِّ أمرٍ بعد تكلفته، وأيُّها ناقصُ التكلفة؟', 'أوامرُ البيع في أودو وتكلفةُ بنودها', 'sales', 'pricing', 'sales', ['company', 'period'], 'fin', ['هامش', 'ربح الطلب', 'تكلفة', 'خسارة', 'margin'], feature: OrderMargins::FEATURE),
        return $all = array_combine(array_map(fn (ReportDefinition $d) => $d->key, $list), $list);
    }

    /** ما يفتحه هذا القارئ الآن @return array<string, ReportDefinition> */
    public static function visible(User $u): array
    {
        $out = self::runnableFor($u);
        foreach (hub_top_links($u) as $l) {
            if (! isset(self::SCREENS[$l['key']])) continue;
            [$group, $question, $source, $words] = self::SCREENS[$l['key']];
            $out[$l['key']] = new ReportDefinition($l['key'], trim((string) preg_replace('/^[^\p{L}]+/u', '', $l['label'])), $question, $source, $group, $l['route'], words: $words);
        }

        return $out;
    }

    /** أيفتح له شيءٌ منه؟ لشريط التنقّل في كلِّ صفحة: الشاشاتُ أوّلاً لأنها بلا قراءةِ شركات */
    public static function any(User $u): bool
    {
        foreach (hub_top_links($u) as $l) if (isset(self::SCREENS[$l['key']])) return true;

        return self::runnableFor($u) !== [];
    }

    /** ما يُشغَّل لهذا القارئ وحدَه، بلا الشاشات @return array<string, ReportDefinition> */
    public static function runnableFor(User $u): array
    {
        // شركاتُ كلِّ مجالٍ مرّةً لا لكلِّ تقرير
        $has = $out = [];
        foreach (self::runnable() as $k => $d) {
            $has[$d->area . $d->feature] ??= self::hasCompany($u, $d);
            if ($has[$d->area . $d->feature] && self::shows($u, $d)) $out[$k] = $d;
        }

        return $out;
    }

    /**
     * كلُّ تقريرٍ يُشغَّل له ⇒ شركاتُه بأسمائها، مرّةً في الطلب: الإشعاراتُ والمحفوظاتُ والملفّاتُ تسأل عن كلِّ صفٍّ فيها.
     * لعرض الأسماء وحدَه: ما يُفتح أو يُرسل أو يُسلَّم يسأل `find` والقاعدةَ لحظتَه.
     *
     * @return array<string, array<string, string>>
     */
    public static function readable(User $u): array
    {
        return PerRequest::once("reports:{$u->id}:" . md5((string) json_encode([$u->role, $u->companies])), function () use ($u) {
            $of = $out = [];
            foreach (self::runnable() as $k => $d) {
                if (self::shows($u, $d) && ($of[$d->area . $d->feature] ??= self::companies($u, $d)) !== []) $out[$k] = $of[$d->area . $d->feature];
            }

            return $out;
        });
    }

    /** تعريفُه بلا سؤالٍ عن القارئ: لقيدِ التدقيق ولمن سُئل عنه `readable` قبلُ */
    public static function definition(string $key): ?ReportDefinition
    {
        return self::runnable()[$key] ?? null;
    }

    /** تقريرٌ يُشغَّل، أو null: مجهولٌ أو محجوبٌ — لا يُقال أيُّهما */
    public static function find(User $u, string $key): ?ReportDefinition
    {
        $d = self::runnable()[$key] ?? null;

        return $d !== null && self::opens($u, $d) ? $d : null;
    }

    /** أفي كلامه موضوع؟ «تقارير» و«أريد تقريراً» سؤالٌ عن المركز كلِّه */
    public static function asks(string $text): bool
    {
        return self::words($text) !== [];
    }

    /** ما يطابق كلامَه، الأقربُ أوّلاً. وبلا موضوعٍ الكلّ @return list<ReportDefinition> */
    public static function search(User $u, string $text): array
    {
        $all = self::visible($u);
        $words = self::words($text);
        if ($words === []) return array_values($all);
        $score = [];
        foreach ($all as $k => $d) {
            $n = 0;
            foreach ($words as $w) {
                foreach ([[$d->title, 4], [implode(' ', $d->words), 3], [$d->question, 2], [$d->source, 1]] as [$in, $weight]) {
                    if (! str_contains(self::fold($in), $w)) continue;
                    $n += $weight;
                    break;
                }
            }
            if ($n > 0) $score[$k] = $n;
        }
        arsort($score);   // الفرزُ مستقرّ: المتساويان بترتيب الكتالوج

        return array_map(fn (string $k) => $all[$k], array_keys($score));
    }

    /** الشركاتُ التي يُقرأ لها هذا التقرير @return array<string, string> */
    public static function companies(User $u, ReportDefinition $d): array
    {
        $all = match ($d->area) {
            'books' => BooksScreen::companies($u),
            'stock' => StockScreen::companies($u),
            'sales' => SalesScreen::companies($u),
            default => [],
        };
    }

    private static function opens(User $u, ReportDefinition $d): bool
    {
        return self::shows($u, $d) && self::hasCompany($u, $d);
    }


        return $d->feature === null ? $all : array_intersect_key($all, array_flip(CompanyFeatures::onlyEnabled($d->feature, array_map('strval', array_keys($all)))));
    private static function hasCompany(User $u, ReportDefinition $d): bool
    {
        $all = $d->area === 'sales' ? MirrorScope::hubCompanies($u) : MirrorScope::areaCompanies((string) $d->area, $u);

        return ($d->feature === null ? $all : CompanyFeatures::onlyEnabled($d->feature, $all)) !== [];
    }

    /** ما يكشف رصيدَ البنوك أو التكلفةَ أو أسماءَ العملاء لا يُعرض على من حُجبا عنه */
    private static function shows(User $u, ReportDefinition $d): bool
    {
        if ($d->feature === RecordedTax::FEATURE && ! Books::seesTax($u)) return false;
        if ($d->feature === OrderMargins::FEATURE && OrderMargins::denied($u) !== null) return false;

        return (! $d->cash || Books::seesCash($u)) && (! $d->names || MirrorScope::seesCustomers($u));
    }

    private static function fold(string $s): string
    {
        return mb_strtolower(hub_ar_norm($s));
    }

    /** كلماتُ السؤال بلا أدواته ولا «ال» التعريف @return list<string> */
    private static function words(string $text): array
    {
        static $noise = null;
        $noise ??= array_map([self::class, 'fold'], ['تقرير', 'تقريرا', 'التقرير', 'تقارير', 'التقارير', 'أريد', 'اريد', 'اعرض', 'شغل', 'افتح', 'الذي', 'التي', 'ماذا', 'كيف', 'متى', 'أين', 'على', 'إلى', 'الى', 'عن', 'من', 'في', 'هذا', 'هذه', 'أي', 'كم', 'هل', 'يجيبني', 'شركة', 'الشركة', 'للشركة', 'الشهر', 'الماضي', 'report', 'the', 'for']);
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}&]+/u', self::fold($text)) ?: [] as $w) {
            if (mb_strlen($w) < 2 || in_array($w, $noise, true)) continue;
            $w = (string) preg_replace('/^(?:وال|بال|لل|ال)(?=\p{L}{3})/u', '', $w);
            $out[] = $w;
        }

        return array_values(array_unique($out));
    }
}
