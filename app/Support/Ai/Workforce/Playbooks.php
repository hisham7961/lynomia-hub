<?php

namespace App\Support\Ai\Workforce;

use App\Support\Ai\Verify\Text;

/**
 * **الكتيّباتُ وقراءةُ الطلب بالقواعد.** الكلماتُ في `resources/ai/workforce/playbooks.php`، تُقارن من أوّل الكلمة بعد طيّها ومعها ما يلتصق
 * بها في العربية. العبارةُ الأكثرُ كلماتٍ تغلب، وما تساوى يُسأل عنه إنسان.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Plans/{Asked,WordsOfARequest,WrittenPlaybooks}.php (أُعيدت كتابتُه)
 */
final class Playbooks
{
    /** ما يُطلب أحياناً ولا يفعله موظفٌ رقميّ: يُقال قبل البدء @var array<string, string> بمفاتيح `Acts::NEVER` */
    private const OUTSIDE = [
        'pay' => 'ادفع|ندفع|حول المبلغ|سدد|pay', 'buy' => 'اشتر|اشتري|اطلب من المورد|buy|purchase', 'publish' => 'انشر|publish|post', 'contact_outside' => 'راسل|ارسل|اتصل|send|email|call',
        'sign' => 'وقع|sign', 'approve' => 'اعتمد|وافق|approve', 'advertise' => 'اعلن|اطلق حملة|advertise', 'write_odoo' => 'سجل في اودو|عدل في اودو|write to odoo', 'change_website' => 'عدل الموقع|غير الموقع',
    ];

    /** @return array<string, array{version:int, title:string, for:string, words:list<string>, steps:array<string, array<int|string, mixed>>, lacks?:string}> */
    public static function all(): array
    {
        static $all = null;

        return $all ??= require resource_path('ai/workforce/playbooks.php');
    }

    /** ما له خطواتٌ تُعمل @return array<string, string> بعنوانه */
    public static function usable(): array
    {
        return array_map(fn (array $b) => $b['title'], array_filter(self::all(), fn (array $b) => $b['steps'] !== []));
    }

    /** @return list<array{title:string, skill:string, args:array<string, string>, optional:bool}> */
    public static function steps(string $key): array
    {
        return array_values(array_map(fn (array $s) => ['title' => (string) $s[0], 'skill' => (string) $s[1], 'args' => (array) ($s[2] ?? []), 'optional' => (bool) ($s['may_be_missing'] ?? false)], self::all()[$key]['steps'] ?? []));
    }

    /** @return array{playbook:?string, among:list<string>, never:list<string>} `among` ما تساوى فيُسأل عنه */
    public static function read(string $request): array
    {
        $said = Text::loose($request);
        $score = [];
        foreach (self::all() as $key => $b) {
            $found = [];
            foreach ($b['words'] as $w) if (self::says($said, Text::loose($w))) $found[] = count(explode(' ', $w));
            if ($found !== []) $score[$key] = max($found);
        }
        $best = $score === [] ? [] : array_keys($score, max($score), true);

        $never = [];
        foreach (self::OUTSIDE as $act => $words) foreach (explode('|', $words) as $w) if (preg_match('/(?<![\p{L}\d])[وف]?' . preg_quote(Text::loose($w), '/') . '(?!\p{L})/u', $said) === 1) $never[$act] = Acts::NEVER[$act];

        return ['playbook' => count($best) === 1 ? (string) $best[0] : null, 'among' => count($best) > 1 ? array_map('strval', $best) : [], 'never' => array_values($never)];
    }

    /** من أوّل الكلمة، ومعها «ال» وحروفُ الجرّ والعطف، وما يلحق آخرَها */
    private static function says(string $text, string $word): bool
    {
        return preg_match('/(?<![\p{L}\d])(?:[وف]?(?:[بكل])?(?:ال|ل)?)' . preg_quote($word, '/') . '/u', $text) === 1;
    }
}
