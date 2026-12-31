<?php

namespace App\Support\Fabric\Identity;

/**
 * أسماءٌ تتشابه، بمقدار ما تشترك فيه من ثلاثيّات الحروف (كما في `pg_trgm`): المشتركُ على مجموعِ ما في الاثنين.
 *
 * لا يُقارَن اسمٌ بكلِّ اسم: ما بلغ شبهُه الحدَّ يشترك حتماً في ثلاثيّةٍ من أندر ثلاثيّاته، فيُبحث عنه بها وحدها.
 */
final class Alike
{
    /** @var array<string, list<int>> الثلاثيّةُ ⇒ من فيه، بمكانه */
    private array $in = [];

    /** @var list<array<string, true>> */
    private array $signs = [];

    /** @param  list<string>  $names  مطبَّعةً (`Plain::name`) */
    public function __construct(array $names)
    {
        foreach (array_values($names) as $at => $name) {
            $this->signs[$at] = self::signs($name);
            foreach ($this->signs[$at] as $sign => $_) $this->in[$sign][] = $at;
        }
    }

    /**
     * أشبهُها به، الأشبهُ أوّلاً.
     *
     * @param  callable(int): bool  $may  أيُسأل عن هذا أصلاً؟
     * @return array<int, float> المكانُ ⇒ الشبه
     */
    public function to(string $name, float $least, int $most, callable $may): array
    {
        $its = self::signs($name);
        if ($its === []) return [];
        $rare = [];
        foreach ($its as $sign => $_) $rare[$sign] = count($this->in[$sign] ?? []);
        asort($rare);
        // من كلِّ ن ثلاثيّةٍ لا بدّ من ⌈الحدّ×ن⌉ مشتركة: فواحدةٌ على الأقلّ من الباقي وواحدةٍ معه
        $seen = [];
        foreach (array_slice(array_keys($rare), 0, count($its) - (int) ceil($least * count($its)) + 1) as $sign) foreach ($this->in[$sign] ?? [] as $at) $seen[$at] = true;
        $found = [];
        foreach ($seen as $at => $_) {
            $shared = count(array_intersect_key($its, $this->signs[$at]));
            $alike = $shared / (count($its) + count($this->signs[$at]) - $shared);
            if ($alike >= $least && $may($at)) $found[$at] = $alike;
        }
        // المتساوون بترتيب ورودهم
        uksort($found, static fn (int $a, int $b): int => $found[$b] <=> $found[$a] ?: $a <=> $b);

        return array_slice($found, 0, $most, true);
    }

    /** @return array<string, true> */
    private static function signs(string $name): array
    {
        $signs = [];
        foreach (explode(' ', $name) as $word) {
            if ($word === '') continue;
            $letters = [' ', ' ', ...mb_str_split($word), ' '];
            for ($i = 0, $last = count($letters) - 2; $i < $last; $i++) $signs[$letters[$i] . $letters[$i + 1] . $letters[$i + 2]] = true;
        }

        return $signs;
    }
}
