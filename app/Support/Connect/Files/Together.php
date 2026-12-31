<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;

/**
 * **ما لا يُسترجع استيرادٌ إلا معه، بأقلِّ ما يكفي.** يبقى بعده ملفّان يقولان مثلَ ما فيه ولا يُعرف أيَّ متشابهاتها يقولان. ومتى بقي منهما
 * واحدٌ عُرف كم يبقى، فذهابُ أيٍّ منهما يكفي: ذاك قرارُ شخص، فتُعرض عليه الطرقُ كلُّها. وما يذهب معه يُسأل عنه كذلك، فقد يجرّ غيرَه.
 *
 * @see Stands::alike()
 *
 * @phpstan-import-type Alike from Stands
 */
final class Together
{
    /** أكثرُ ما يُعرض منها، وأكثرُ ما يُجرَّب لأجلها */
    private const MOST_WAYS = 12;

    private const MOST_TRIED = 500;

    /** أكثرُ ما يُحفظ من أسماء ما اختُلف فيه. وما زاد يُعدّ ممّا لا خلافَ فيه: يُقال أكثرُ ممّا يذهب ولا يُقال أقلّ */
    private const MOST_NAMED = 500;

    /** @var array<int, list<Alike>> */
    private array $alike = [];

    /** @var array<string, true> */
    private array $disputed = [];

    /** @param  ?int  $most  ملفٌّ أكبرُ من هذا لا يُنظر فيه الآن، بل حين يُحمل العمل */
    public function __construct(private readonly Stands $stands, private readonly ConnectSource $source, private readonly ConnectImport $import, private readonly ?int $most = null) {}

    /** أيُعرف ما يبقى متى ذهبت هذه معه؟ @param  list<int>  $with */
    public function isEnough(array $with): bool
    {
        return $this->open($with) === null;
    }

    /**
     * كلُّ ما يكفي ولا يزيد، والأقلُّ أوّلاً. وما بدأ ذهابُه معه لا يُختار، ولا يُذكر فيها.
     *
     * @param  list<int>  $begun
     * @return array{only_with: list<int>, ways: list<list<int>>, alike: list<string>}
     */
    public function ways(array $begun = []): array
    {
        [$ways, $tried, $waits] = [[], [], [self::inOrder($begun)]];
        for ($at = 0; $waits !== [] && $at < self::MOST_TRIED && count($ways) < self::MOST_WAYS && ! Ceiling::isOver(); $at++) {
            // الأقلُّ أوّلاً: لا يُعرض ما فيه طريقٌ أقصرُ منه
            usort($waits, static fn (array $one, array $other): int => count($one) <=> count($other));
            $with = array_shift($waits);
            if (array_filter($ways, static fn (array $one): bool => array_diff($one, $with) === []) !== []) continue;
            if (($open = $this->open($with)) === null) {
                $ways[] = $with;

                continue;
            }
            $left = self::left($open, $with);
            foreach ([array_intersect($open['vague'], $left), ...array_map(static fn (int $kept): array => array_diff($left, [$kept]), array_reverse($left))] as $more) {
                $next = self::inOrder([...$with, ...$more]);
                if (isset($tried[$name = implode(',', $next)])) continue;
                $tried[$name] = true;
                $waits[] = $next;
            }
        }
        if ($ways === []) $ways = [$this->all(self::inOrder($begun))];
        $ways = array_values(array_filter(array_map(static fn (array $one): array => array_values(array_diff($one, $begun)), $ways)));

        return ['only_with' => $ways[0] ?? [], 'ways' => $ways, 'alike' => array_map(strval(...), array_slice(array_keys($this->disputed), 0, self::MOST_NAMED))];
    }

    /** أيبقى بعد هذه ملفّان يقولانها ولا يُعرف أيَّها يقول أحدُهما؟ @param  Alike  $one @param  list<int>  $gone */
    public static function isOpen(array $one, array $gone): bool
    {
        $left = self::left($one, $gone);

        return count($left) > 1 && array_intersect($left, $one['vague']) !== [];
    }

    /** ما يكفي وإن زاد: كلُّ ما لا يُعرف أيَّها يقول. حيث طال البحثُ عمّا هو أقلّ @param  list<int>  $with @return list<int> */
    private function all(array $with): array
    {
        while (($open = $this->open($with)) !== null) $with = self::inOrder([...$with, ...array_intersect($open['vague'], self::left($open, $with))]);

        return $with;
    }

    /** @param  list<int>  $with @return ?Alike أوّلُ ما لا يُعرف كم يبقى منه */
    private function open(array $with): ?array
    {
        $first = null;
        foreach ([(int) $this->import->id, ...$with] as $id) foreach ($this->of($id) as $one) {
            if (! self::isOpen($one, $with)) continue;
            $first ??= $one;
            foreach ($one['made'] as $made) $this->disputed[$made] = true;
        }

        return $first;
    }

    /** @return list<Alike> وما يقوله الملفّاتُ أنفسُها يُنظر فيه مرّة */
    private function of(int $id): array
    {
        if (isset($this->alike[$id])) return $this->alike[$id];
        $import = $id === (int) $this->import->id ? $this->import : ConnectImport::where('connect_source_id', $this->source->id)->where('company_id', $this->source->company_id)->find($id);
        $all = [];
        if ($import !== null && ($this->most === null || $import->rows_read <= $this->most)) foreach ($this->stands->alike($this->source, $import, (int) $this->import->id) as $page) {
            foreach ($page as $one) {
                $name = implode(',', $one['says']) . '|' . implode(',', $one['vague']);
                $all[$name] = ['made' => array_slice([...$all[$name]['made'] ?? [], ...$one['made']], 0, self::MOST_NAMED)] + $one;
            }
            if (Ceiling::isOver()) break;
        }

        return $this->alike[$id] = array_values($all);
    }

    /** @param  Alike  $one @param  list<int>  $gone @return list<int> */
    private static function left(array $one, array $gone): array
    {
        return array_values(array_diff($one['says'], $gone));
    }

    /** @param  array<int>  $ids @return list<int> */
    private static function inOrder(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }
}
