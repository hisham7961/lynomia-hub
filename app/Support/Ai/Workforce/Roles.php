<?php

namespace App\Support\Ai\Workforce;

use App\Support\Ai\Ask\Tools\AskToolRegistry;

/**
 * **الأدوارُ الجاهزة** — كلُّ دورٍ هنا يعمل اليوم بأدوات «اسأل Hub» القائمة. دورٌ بلا أدواته لا يُكتب هنا ولا يُعرض.
 * الأصل: premier-dash bcbd06372 backend/resources/workforce/roles/{commerce,finance,operations}.php
 */
final class Roles
{
    /** ما تقوله كلُّ مهارةٍ لمن يختارها @return array<string, array{label:string, modules?:list<string>, also?:list<string>}> */
    public static function skills(): array
    {
        static $all = null;

        return $all ??= require resource_path('ai/workforce/skills.php');
    }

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
        return self::skills()[$key]['label'] ?? $key;
    }

    /** الوحداتُ التي يلزم المسؤولَ رؤيتُها: ما تطلبه الأداةُ نفسُها وما يلزم فوقه @param list<string> $skills @return list<string> */
    public static function modules(array $skills): array
    {
        $out = [];
        foreach ($skills as $s) array_push($out, ...AskToolRegistry::current()->modules($s), ...(self::skills()[$s]['modules'] ?? []));

        return array_values(array_unique($out));
    }

    /** ما تقرؤه هويّتُه إن رآه الشخصُ المسؤول: اللازمُ وما تفصّل به المهارة @param list<string> $skills @return list<string> */
    public static function reads(array $skills): array
    {
        $out = self::modules($skills);
        foreach ($skills as $s) array_push($out, ...(self::skills()[$s]['also'] ?? []));

        return array_values(array_unique($out));
    }
}
