<?php

namespace App\Support\Ai\Workforce;

/**
 * **الأدوارُ الجاهزة** — كلُّ دورٍ هنا يعمل اليوم بأدوات «اسأل Hub» القائمة. دورٌ بلا أدواته لا يُكتب هنا ولا يُعرض.
 * الأصل: premier-dash bcbd06372 backend/resources/workforce/roles/{commerce,finance,operations}.php
 */
final class Roles
{
    /** ما تقوله كلُّ مهارةٍ لمن يختارها، والوحداتُ التي يلزم المسؤولَ رؤيتُها */
    public const SKILLS = [
        'hub_sales_change' => ['label' => 'مقارنة المبيعات بين فترتين', 'modules' => ['fin']],
        'hub_customers_stopped' => ['label' => 'من توقّف عن الشراء من العملاء', 'modules' => ['fin', 'clients']],
        'hub_books_debts' => ['label' => 'الذمم المفتوحة وأعمارها', 'modules' => ['fin', 'entries', 'accounts2', 'clients']],
        'hub_stock_cover' => ['label' => 'ما سينفد من المخزون ومتى', 'modules' => ['fin', 'stock', 'purchases']],
        'hub_law_entities' => ['label' => 'ما ينقص الملفَّ القانوني', 'modules' => ['companies']],
        'hub_duties_late' => ['label' => 'الالتزامات المتأخرة والقريبة', 'modules' => ['compliance']],
        'hub_law_filings' => ['label' => 'التقديمات وإيصالاتها', 'modules' => ['compliance']],
        'hub_law_verdicts' => ['label' => 'ما تقوله القواعد المعتمدة', 'modules' => ['companies']],
        'hub_law_changes' => ['label' => 'النصوص الرسمية التي تغيّرت', 'modules' => ['companies']],
    ];

    /** `plan`: قراءاتٌ يبدأ بها كلَّ جولة قبل أيِّ نداءٍ مدفوع */
    public const ALL = [
        'sales_follower' => [
            'title' => 'متابع مبيعات', 'about' => 'يبيّن ما تغيّر في المبيعات وأين، ومن توقّف عن الشراء من العملاء.',
            'duties' => ['قارن المبيعات بالفترة السابقة وقل ما أثّر فيها بدءاً بالأكبر', 'سمِّ العملاء الذين توقّفوا عن الشراء ومنذ متى', 'قل ما لم يُقَس سببه ولا تخمّنه'],
            'skills' => ['hub_sales_change', 'hub_customers_stopped'], 'plan' => [['hub_sales_change', []], ['hub_customers_stopped', []]], 'round' => 'متابعة المبيعات والعملاء المتوقّفين',
        ],
        'receivables_follower' => [
            'title' => 'متابع ذمم', 'about' => 'يبيّن من عليه ماذا ومنذ متى، وبأي ترتيب يُطالَب به.',
            'duties' => ['رتّب المتأخرين حسب المبلغ والعمر', 'قل كم من المجموع متأخر وكم لم يحن', 'اكتب صيغة تذكير يرسلها زميل إن أراد، ولا ترسل شيئاً'],
            'skills' => ['hub_books_debts'], 'plan' => [['hub_books_debts', ['side' => 'receivable']]], 'round' => 'متابعة الذمم المتأخرة',
        ],
        'stock_watcher' => [
            'title' => 'مراقب مخزون', 'about' => 'يراقب ما يوشك على النفاد ومتى ينفد وما طُلب منه.',
            'duties' => ['احصر ما سينفد مع تاريخه، الأعجل أولاً', 'قل ما وصل طلبه إلى المورّد وما لم يُطلب', 'سمِّ ما لا يُعرف عنه ما يكفي للحكم'],
            'skills' => ['hub_stock_cover'], 'plan' => [['hub_stock_cover', []]], 'round' => 'مراجعة ما سينفد من المخزون',
        ],
        // الأصل: backend/app/Domain/Legal/Officer: يُعدّ ولا يقدّم ولا يوقّع ولا يعتمد ولا يغيّر قاعدة (`Acts::NEVER`)
        'legal_officer' => [
            'title' => 'مسؤول المتابعة القانونية', 'about' => 'يبيّن ما ينقص الملفَّ القانوني، وما قرب موعده، وما تغيّر من النصوص الرسمية. ليس محامياً، ولا يقدّم شيئاً إلى جهة.',
            'duties' => ['ابدأ بما فات موعده ثم ما قرب', 'سمِّ ما ينقص الملف بنداً بنداً', 'اذكر مع كل حكم قاعدته ونسختها ومصدرها، وما لا قاعدة معتمدة له فقل «لا نعرف»', 'سمِّ النص الذي تغيّر ومن يراجعه ولا تفسّر أثره', 'اكتب صيغة رسالة يرسلها زميل إن أراد، ولا ترسل ولا تقدّم شيئاً'],
            'skills' => ['hub_duties_late', 'hub_law_filings', 'hub_law_entities', 'hub_law_verdicts', 'hub_law_changes'],
            'plan' => [['hub_duties_late', []], ['hub_law_filings', []], ['hub_law_entities', []], ['hub_law_verdicts', []], ['hub_law_changes', []]], 'round' => 'متابعة الملف القانوني ومواعيده',
        ],
    ];

    /** @return array{title:string, about:string, duties:list<string>, skills:list<string>, plan:list<array{0:string, 1:array<string, string>}>, round:string}|null */
    public static function get(string $key): ?array
    {
        return self::ALL[$key] ?? null;
    }

    public static function title(string $key): string
    {
        return self::ALL[$key]['title'] ?? $key;
    }

    public static function skill(string $key): string
    {
        return self::SKILLS[$key]['label'] ?? $key;
    }

    /** @param list<string> $skills @return list<string> */
    public static function modules(array $skills): array
    {
        $out = [];
        foreach ($skills as $s) array_push($out, ...(self::SKILLS[$s]['modules'] ?? []));

        return array_values(array_unique($out));
    }
}
