<?php

namespace App\Support\Ai\Ask\Specialists;

use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Verify\Text;

/**
 * **أيُّ الأدوات يلزم هذا السؤال؟** (C-022) — كلماتٌ معلنةٌ تُسقط من الأدوات ما ليس من مجاله، بلا نموذج.
 *
 * - **يضيّق ولا يوسّع**: يعود بما يُسقط، والباقي كما أذن به الحارسُ لصاحب السؤال.
 * - سؤالٌ في مجالين تبقى له أدواتُهما، وما لم يُعرف مجالُه تبقى له الأدواتُ كلُّها.
 * - كلمةٌ تحتمل أكثرَ من معنى (`SHARED`) تزيد مجالاً ولا تضيّق وحدَها: «تقرير» قد يكون تقريرَ موظفٍ أو تقريراً عن الشركة.
 * - أداةٌ لا مجالَ معلناً لها هنا (العامّةُ، و«صندوقُه»، وكلُّ أداةٍ تُضاف بعد اليوم) لا تُسقط أبداً.
 *
 * الكلمةُ جذعٌ في أوّل الكلمة بعد أدواتها (و، ف، ب، ل، ال) أو حرفِ المضارعة: «مبيع» تعرف «والمبيعات»،
 * و«سدد» تعرف «يسددوا». و`$` في آخرها: الكلمةُ وحدَها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Agents/TaskClassifier.php و AgentRegistry.php
 */
final class AskSpecialists
{
    public const DOMAINS = [
        'money' => ['label' => 'المال والمبيعات والعملاء',
            'tools' => ['hub_sales_change', 'hub_books_profit', 'hub_books_debts', 'hub_customers_stopped', 'hub_data_quality'],
            'modules' => ['fin', 'accounts2', 'entries', 'clients', 'engagements', 'banks', 'quotes', 'changeorders', 'budgets', 'costc', 'recur', 'payroll', 'subs', 'suppliers', 'purchases', 'products', 'services', 'plans'],
            'words' => ['مبيع', 'بيع', 'بعنا', 'باع', 'ايراد', 'الدخل', 'دخلنا', 'ربح', 'ارباح', 'رابح', 'مربح', 'خسر', 'خسار', 'خسائر', 'خاسر', 'هامش', 'تكاليف', 'كلف', 'مصروف', 'مصاريف', 'نفق', 'انفاق', 'صرف', 'فاتور', 'فواتير', 'فوتر', 'مفوتر',
                'ذمم', 'ذمه', 'ديون', 'مديون', 'مدينون', 'مدينين', 'دائن', 'تحصيل', 'محصل', 'نقد', 'سيول', 'دفع', 'مدفوع', 'سدد', 'سداد', 'رصيد', 'ارصد', 'دفتر', 'دفاتر', 'محاسب', 'ميزاني', 'موازن', 'مالي', 'مال$', 'اموال', 'فلوس', 'ضريب', 'ضرائب', 'زكا',
                'كم علي', 'كم لنا', 'كم عند', 'كم له', 'عميل', 'عملاء', 'عملائ', 'عملاؤ', 'زبون', 'زبائن', 'منتج', 'مورد', 'مشتري', 'شراء', 'شرائ', 'شتر', 'متجر', 'متاجر', 'قنوات', 'قناه', 'سعر', 'اسعار', 'خصم', 'خصوم', 'مندوب', 'عمول', 'تدفق', 'راتب', 'رواتب', 'دينار', 'ريال', 'درهم', 'دولار']],
        'stock' => ['label' => 'المخزون',
            'tools' => ['hub_stock_cover', 'hub_data_quality'],
            'modules' => ['stock', 'stockmv', 'products', 'purchases', 'suppliers'],
            'words' => ['مخزون', 'مخزن', 'مخازن', 'مستودع', 'بضاع', 'بضائع', 'صنف', 'اصناف', 'نفد', 'نفاد', 'كميه', 'كميات', 'جرد', 'راكد', 'رواكد', 'توريد', 'شحن', 'متوفر', 'منتج', 'مورد', 'مشتري', 'شراء', 'شرائ', 'شتر']],
        'plan' => ['label' => 'الخطة والأهداف',
            'tools' => ['hub_plan_standing', 'hub_plan_late', 'hub_recovery_plans', 'hub_data_quality'],
            'modules' => ['okrs', 'krs', 'feats'],
            'words' => ['خطه', 'خطت', 'خطط', 'استراتيج', 'هدف', 'اهداف', 'ستهدف', 'مستهدف', 'مبادر', 'نتائج رئيسي', 'النتائج الرئيسي', 'okr', 'kpi']],
        'people' => ['label' => 'الموظفون والتقارير اليومية',
            'tools' => ['hub_report_compliance'],
            'modules' => ['hr', 'leaves', 'attend', 'payroll', 'recruit', 'hrlog', 'updates', 'skills', 'users'],
            'words' => ['موظف', 'فريق', 'كادر', 'زميل', 'زملا', 'سلم', 'اجاز', 'غياب', 'غائب', 'غاب', 'حضور', 'حضر', 'دوام', 'راتب', 'رواتب', 'توظيف', 'مرشح', 'مقابله', 'مقابلات', 'تدريب', 'مهاره', 'مهارات', 'استقال', 'موارد البشري']],
        'duties' => ['label' => 'العقود والالتزامات والمخاطر',
            'tools' => ['hub_duties_late', 'hub_top_risks', 'hub_recovery_plans'],
            'modules' => ['contracts', 'obligations', 'compliance', 'policies', 'policyacks', 'issues', 'ip'],
            'words' => ['عقد', 'عقود', 'تعاقد', 'متعاقد', 'التزامات', 'الزام', 'ترخيص', 'تراخيص', 'رخصه', 'رخصت', 'الرخص$', 'مرخص', 'تجديد', 'جدد', 'نته', 'انتهاء', 'منته', 'شهاد', 'امتثال', 'متثل', 'ممتثل', 'نظامي', 'قانون', 'محام', 'قضي', 'قضايا', 'غرامه', 'غرامات',
                'مخاطر', 'خطر', 'خطور', 'تهديد', 'هدد', 'التعرض', 'ضوابط', 'حوكم', 'سياس', 'تعاف', 'طوارئ', 'استمراري', 'كارث', 'كوارث', 'ازمه', 'ازمات', 'تمرين', 'تمارين', 'اقرار', 'توقيع', 'اتفاق', 'سجل تجاري', 'السجل التجاري']],
        'tech' => ['label' => 'التقنية',
            'tools' => ['hub_recovery_plans'],
            'modules' => ['apps', 'code', 'websites', 'domains', 'servers', 'accounts', 'emails', 'dbs', 'apis', 'endpoints', 'stations', 'incidents', 'deploys', 'restores', 'changes', 'deps', 'vault'],
            'words' => ['خادم', 'خوادم', 'سيرفر', 'دومين', 'استضاف', 'احتياطي', 'ثغر', 'حادث', 'حوادث', 'عطل', 'اعطال', 'معطل', 'متعطل', 'اصدار', 'برمج', 'شيفر', 'تكامل', 'هجوم', 'هجمات', 'اختراق', 'مخترق', 'امني', 'الامن$', 'شبك', 'قاعده البيانات', 'قواعد البيانات', 'انقطاع', 'نقطع', 'api', 'ssl']],
        'work' => ['label' => 'المشاريع والمهام',
            'tools' => [],
            'modules' => ['projects', 'tasks', 'meetings', 'decisions', 'tickets', 'requests', 'approvals'],
            'words' => ['مشروع', 'مشاريع', 'مهام', 'مهمات', 'مرحله', 'مراحل', 'سبرنت', 'تذكره', 'تذاكر', 'جتماع', 'محضر', 'محاضر', 'قرار', 'عائق', 'عوائق']],
    ];

    /** كلماتٌ تحتمل أكثرَ من معنى: مجالاتُها تُزاد إن عُرف مجالٌ بغيرها، ولا تضيّق وحدَها */
    private const SHARED = [
        'money' => ['طلب', 'مستحق', 'حقق', 'نمو$', 'نموا$', 'نمونا', 'نما$', 'نمت$', 'اداء', 'سوق', 'نتيج', 'نتائج', 'مؤشر', 'بقي', 'متبقي', 'توقف', 'متوقف', 'كميه', 'كميات', 'حساب', 'اشتراك'],
        'stock' => ['طلب', 'بقي', 'متبقي', 'تغطيه', 'صلاحي', 'تسليم'],
        'plan' => ['حقق', 'نمو$', 'نموا$', 'نمونا', 'نما$', 'نمت$', 'اداء', 'سوق', 'نتيج', 'نتائج', 'مؤشر', 'مخطط', 'رؤيه', 'رؤيت', 'تقدم', 'انجز', 'انجاز', 'بقي', 'متبقي', 'توقف', 'متوقف'],
        'people' => ['تقرير', 'تقارير', 'تسليم', 'تقييم', 'شخص', 'اشخاص', 'اداء', 'انجز', 'انجاز', 'التزام', 'لتزم', 'ملتزم'],
        'duties' => ['التزام', 'لتزم', 'ملتزم', 'مستحق', 'مشكل', 'مشاكل', 'حادث', 'حوادث', 'بند$', 'بنود', 'موقع', 'اشتراك', 'صلاحي', 'تامين', 'وزار', 'بلديه', 'بقي', 'متبقي'],
        'tech' => ['حساب', 'اشتراك', 'صلاحي', 'نطاق', 'موقع', 'مواقع', 'تطبيق', 'نشر', 'نسخ', 'كود', 'مشكل', 'مشاكل', 'توقف', 'متوقف'],
        'work' => ['طلب', 'مستحق', 'مشكل', 'مشاكل', 'تقدم', 'انجز', 'انجاز', 'تسليم', 'بقي', 'متبقي'],
    ];

    /** سؤالٌ عن الكلّ: لا يُضيَّق ولو سُمّي فيه مجال */
    private const WIDE = ['شامل', 'عموم', 'كل شيء', 'كل شي', 'غيره', 'غيرها', 'غير ذلك', 'بشكل عام', 'الوضع العام', 'نظره عامه', 'كل الاقسام', 'جميع الاقسام', 'كل ما'];

    /** سؤالُ عددٍ: يكفيه فهرسٌ وعدّان وجوابٌ وتصحيحُه */
    public const COUNT_STEPS = 5;

    private const COUNTS = '/(?<!\p{L})[وف]?(?:كم|عدد)(?!\p{L})/u';

    /** وما معه تعليلٌ أو مقارنةٌ ليس سؤالَ عدد */
    private const WHY = ['لماذا', 'ليش', 'سبب', 'اسباب', 'كيف', 'قارن', 'مقارن', 'حلل', 'تحليل', 'اقترح', 'اشرح', 'لخص', 'ملخص'];

    /**
     * ما يُسقط من أدوات هذا السؤال، وسقفُ خطواته.
     *
     * @param  list<string>  $earlier  أسئلةُ المحادثة قبله: تزيد المجالاتِ ولا تنقصها
     * @param  ?string  $module  وحدةُ السجلّ الذي يُسأل عنه
     * @return array{domains: list<string>, without: list<string>, steps: int}
     */
    public static function for(string $question, array $earlier = [], ?string $module = null): array
    {
        $all = ['domains' => [], 'without' => [], 'steps' => AskPolicy::maxModelSteps()];
        if ((string) setting('ask.narrow_tools', '1') !== '1') return $all;

        $text = Text::fold($question);
        $domains = self::has($text, self::WIDE) ? [] : self::named($text);
        if ($domains === []) return $all;
        foreach ($earlier as $e) $domains = [...$domains, ...self::named(Text::fold($e))];
        if ($module !== null) {
            $of = array_keys(array_filter(self::DOMAINS, fn (array $d) => in_array($module, $d['modules'], true)));
            if ($of === []) return $all;
            $domains = [...$domains, ...$of];
        }
        $domains = array_values(array_unique($domains));

        $tools = array_column(self::DOMAINS, 'tools');
        $keep = array_merge(...array_values(array_intersect_key(array_combine(array_keys(self::DOMAINS), $tools), array_flip($domains))));
        $count = preg_match(self::COUNTS, $text) === 1 && ! self::has($text, self::WHY);

        return ['domains' => $domains, 'without' => array_values(array_unique(array_diff(array_merge(...$tools), $keep))),
            'steps' => $count ? min(self::COUNT_STEPS, AskPolicy::maxModelSteps()) : AskPolicy::maxModelSteps()];
    }

    /** @return list<string> */
    private static function named(string $text): array
    {
        $sure = array_keys(array_filter(self::DOMAINS, fn (array $d) => self::has($text, $d['words'])));

        return $sure === [] ? [] : [...$sure, ...array_keys(array_filter(self::SHARED, fn (array $words) => self::has($text, $words)))];
    }

    /** @param list<string> $words */
    private static function has(string $text, array $words): bool
    {
        static $made = [];
        $re = $made[implode('|', $words)] ??= '/(?<!\p{L})(?:[وف]?(?:ال|لل|بال|كال|[بكل])?|[وف]?س?[يتنا])(?:'
            . implode('|', array_map(fn (string $w) => str_ends_with($w, '$') ? preg_quote(rtrim($w, '$'), '/') . '(?!\p{L})' : preg_quote($w, '/'), $words)) . ')/u';

        return preg_match($re, $text) === 1;
    }
}
