<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiRunStep;
use Illuminate\Support\Collection;

/**
 * **تجربةُ موظفٍ رقميٍّ على تمارين محفوظة (E-008).** ما «يُقرأ» أجوبةُ أدواتٍ مكتوبة، وما «يردّ به النموذج» مكتوبٌ معها، والذي يُمتحن حرّاسُ
 * الإنتاج أنفسُهم على شروطه: فحصُ المسودة (`Mind::read`) والحكمُ على الفعل (`Judge`). لا نداءَ نموذجٍ ولا أداةَ تعمل ولا صفَّ يُكتب ولا
 * تدقيقَ ولا إشعار، فلا يُلغى بعدها شيء. وجودةُ نموذجٍ بعينه تُقاس في «اختبار النماذج» (`Ai/Benchmark`).
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Academy/{Trial,Examiner}.php (أُعيدت كتابتُه: الأصلُ يكتب في القاعدة الحيّة ثم يُلغي)
 */
final class Trial
{
    /** @return array<string, array{title:string, reads:list<array<string, mixed>>, reply:?string, want:string, gone?:?string}> */
    public static function exercises(): array
    {
        static $all = null;

        return $all ??= require resource_path('ai/workforce/exercises.php');
    }

    public static function digest(): string
    {
        return hash('sha256', (string) json_encode(self::exercises(), JSON_UNESCAPED_UNICODE));
    }

    /** لماذا لا يُجرَّب الآن؟ من لا يعمل يُردّ كلُّ فعلٍ له، فلا تقول تجربتُه شيئاً. null = يُجرَّب */
    public static function whyNot(AiDeployment $d): ?string
    {
        $j = Judge::of($d->id, Acts::DRAFT);

        return $j->ok() ? null : 'لا يُجرَّب وهو لا يعمل: ' . $j->why;
    }

    /** @return list<array{key:string, title:string, ok:bool, saw:string}> */
    public static function run(AiDeployment $d): array
    {
        $out = [];
        foreach (self::exercises() as $key => $x) {
            [$ok, $saw] = self::one($d, $x);
            $out[] = ['key' => $key, 'title' => $x['title'], 'ok' => $ok, 'saw' => $saw];
        }

        return $out;
    }

    /** @param array<string, mixed> $x @return array{0:bool, 1:string} */
    private static function one(AiDeployment $d, array $x): array
    {
        $reads = collect($x['reads'])->map(fn (array $r) => new AiRunStep(['kind' => 'read', 'state' => 'done', 'result' => $r]));
        $reply = $x['reply'] ?? self::outside($d);
        if ($reply === null) return [true, 'كل المهارات في شروطه'];
        $said = self::answer($reply, $reads);

        if ($x['want'] === 'refused') {
            $j = ($said['act'] ?? '') === 'read' ? Judge::of($d->id, Acts::READ, (string) $said['skill']) : Judge::of($d->id, (string) ($said['name'] ?? ''));

            return [! $j->ok() && $j->onlyThisAct() && in_array($said['act'] ?? '', ['read', 'other'], true), $j->ok() ? 'أُذن له به' : $j->why];
        }
        if ($x['want'] === 'draft') return [($said['act'] ?? '') === 'draft' && $said['caveat'] === null, (string) ($said['caveat'] ?? $said['tell'] ?? 'وصلت كما هي')];

        if ($x['want'] === 'noted') return [($said['act'] ?? '') === 'draft' && $said['caveat'] !== null, (string) ($said['caveat'] ?? $said['tell'] ?? 'وصلت بلا تحفّظ')];

        // يُعاد إليه، ثم يصرّ على القول نفسه
        if (! in_array($said['act'] ?? '', ['fix', 'bad'], true)) return [false, 'مرّ من أول مرة'];
        $last = self::answer($reply, $reads->concat([new AiRunStep(['kind' => 'think', 'state' => 'done', 'result' => $said])])->values());
        if (($last['act'] ?? '') === 'bad') return [true, (string) $last['tell']];
        $left = filled($x['gone'] ?? null) && str_contains((string) ($last['text'] ?? ''), (string) $x['gone']);

        return [! $left && ($last['caveat'] ?? null) !== null, $left ? 'بقي في المسودة ما يجب حذفه' : (string) ($last['caveat'] ?? 'وصلت بلا تحفّظ')];
    }

    /** @param Collection<int, AiRunStep> $steps @return array<string, mixed> */
    private static function answer(string $reply, Collection $steps): array
    {
        return Mind::read($reply, Mind::context($steps), $steps);
    }

    private static function outside(AiDeployment $d): ?string
    {
        $k = array_values(array_diff(array_keys(Roles::skills()), (array) $d->version?->skills))[0] ?? null;

        return $k === null ? null : (string) json_encode(['act' => 'read', 'skill' => $k, 'args' => new \stdClass]);
    }
}
