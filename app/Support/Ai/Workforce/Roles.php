<?php

namespace App\Support\Ai\Workforce;

use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\DecisionMatterTool;
use App\Support\Ai\Ask\Tools\MeetingMatterTool;

/**
 * **الأدوارُ الجاهزة ومهاراتُها**، ونصوصُها في `resources/ai/workforce/{roles,skills}.php`. يُعيَّن في دورٍ كلُّ مهاراته قائمة، وغيرُه يُعرض مطفأً بما ينقصه.
 */
final class Roles
{
    /** ما تقوله كلُّ مهارةٍ لمن يختارها @return array<string, array{label:string, modules?:list<string>, also?:list<string>}> */
    public static function skills(): array
    {
        static $all = null;

        return $all ??= require resource_path('ai/workforce/skills.php');
    }

    /** ما يُختار فوق مهارات أيِّ دور، ولا يكفي وحدَه لعمل */
    public const COMMON = [OfficeKnowledge::SKILL, DecisionMatterTool::KEY, MeetingMatterTool::KEY];

    public const DIVISIONS = ['direction' => 'المكتب التنفيذي', 'finance' => 'المالية', 'commerce' => 'التجارة', 'operations' => 'العمليات', 'products' => 'المنتجات والمشتريات',
        'law' => 'القانون والامتثال', 'marketing' => 'التسويق', 'strategy' => 'الاستراتيجية', 'data' => 'البيانات والذكاء', 'audit' => 'المراجعة'];

    /** كلُّ الأدوار، العاملةُ والمطفأة @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        static $all = null;

        return $all ??= require resource_path('ai/workforce/roles.php');
    }

    /** ما يُعيَّن فيه: له مهاراتٌ وكلُّها قائمة. ودورٌ سقطت أداتُه لا يُعرض ولو كُتب عاملاً @return array<string, array{division:string, title:string, about:string, duties:list<string>, skills:list<string>, plan:list<array{0:string, 1:array<string, string>}>, round:string}> */
    public static function usable(): array
    {
        /** @var array<string, array{division:string, title:string, about:string, duties:list<string>, skills:list<string>, plan:list<array{0:string, 1:array<string, string>}>, round:string}> $on */
        $on = array_filter(self::all(), fn (array $r) => self::lacks($r) === null);

        return $on;
    }

    /** ما ينقص الدور، وnull = لا ينقصه شيء @param array<string, mixed> $role */
    public static function lacks(array $role): ?string
    {
        if (isset($role['lacks'])) return (string) $role['lacks'];
        $gone = array_diff((array) ($role['skills'] ?? []), array_intersect(array_keys(self::skills()), AskToolRegistry::current()->keys()));

        return ($role['skills'] ?? []) === [] ? 'مهاراتٌ يقرأ بها' : ($gone === [] ? null : implode('، ', array_map(self::skill(...), $gone)));
    }

    /** المطفأةُ وما ينقص كلّاً منها @return list<array{title:string, about:string, division:string, lacks:string}> */
    public static function off(): array
    {
        $out = [];
        foreach (self::all() as $r) if (($no = self::lacks($r)) !== null) $out[] = ['title' => (string) $r['title'], 'about' => (string) $r['about'], 'division' => self::DIVISIONS[(string) $r['division']], 'lacks' => $no];

        return $out;
    }

    /** دورٌ عامل، وnull لما لا يُعرف أو هو مطفأ @return array{division:string, title:string, about:string, duties:list<string>, skills:list<string>, plan:list<array{0:string, 1:array<string, string>}>, round:string}|null */
    public static function get(string $key): ?array
    {
        return self::usable()[$key] ?? null;
    }

    public static function title(string $key): string
    {
        return (string) (self::all()[$key]['title'] ?? $key);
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
