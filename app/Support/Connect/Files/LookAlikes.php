<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Shapes\MadeKey;

/**
 * أيُّ متشابهاتٍ بلا رقمٍ هي هذه؟ بالرصيد المكتوب بجانب كلٍّ منها.
 *
 * التي تقوم بالرصيد نفسِه هي هي. وحيث عاد الرصيدُ إلى ما كان فقامت به اثنتان تُعرف بجارتها: ما وقف بجانبها في ملفٍّ سابقٍ يقف
 * بجانبها هنا. وإلا أُخذت أولاهما وقيل إنّه لا يُعرف. ومن المراجعة الثانية لملفّات المصادر، وليس في الأصل.
 *
 * @phpstan-type Line array{made: string, balance: string, day: string}
 * @phpstan-type Settled array{key: string, isApart: bool, isProven: bool}
 * @phpstan-type Places array{balances: array<string, list<int>>, open: list<int>, gone: list<int>, others: int, next: int}
 */
final class LookAlikes
{
    /** ما له أكثرُ من كذا مكاناً يبقى محفوظاً بين صفحةٍ وصفحة، والباقي يُسأل عنه مع صفحته */
    private const KEPT = 8;

    /** @var array<string, true> ما قامت به أسطرُ الملفّ، علاماتٍ قصيرة */
    private array $used = [];

    /** @var array<string, Places> ما لم يأخذه الملفُّ بعدُ من أماكن كلٍّ منها */
    private array $places = [];

    /** @var array<string, array{left: int, rows: int, day: string}> متشابهاتٌ برصيدٍ واحد: كم بقي منها لم يقله الملفّ، وكم سطراً لا يُعرف أيُّها هو */
    private array $unsure = [];

    /** @var array<string, array<int, list<int>>> أين قيلت: الاستيرادُ وسطورُه */
    private array $told = [];

    private ?string $last = null;

    /** إلى أين تمضي سطورُ الملفّات السابقة حين يمضي هذا: نزولاً أو صعوداً */
    private int $way = 0;

    /** @var array<string, int> أسطرٌ برصيد ما قاله ملفٌّ ينتهي حيث يبدأ هذا، ولا يقول طرفاهما أهي هي، بيومها */
    private array $maybe = [];

    /** @var array<int, int>|null ملفّاتٌ سابقةٌ يقف فيها كلُّ ما مضى من هذا متتابعاً، وأين بلغ في كلٍّ منها. وnull قبل أوّل سطر */
    private ?array $within = null;

    private int $rows = 0;

    private readonly Ceiling $ceiling;

    /**
     * @param  array<array-key, string>  $taken  أرقامٌ قالها ملفٌّ يليه هذا أو يسبقه، فليست له
     * @param  array<array-key, string>  $doubted  أرقامٌ لا يُعرف أهي له أم لذاك
     */
    public function __construct(private readonly ConnectSource $source, private readonly Stands $stands, private readonly array $taken, private readonly array $doubted = [])
    {
        $this->ceiling = new Ceiling;
    }

    /**
     * @param  array<int, Line>  $lines  أسطرُ صفحةٍ بترتيبها
     * @return array<int, Settled>
     */
    public function settle(array $lines): array
    {
        if ($lines === []) return [];
        $this->load(array_values(array_unique(array_column($lines, 'made'))));
        $this->hearWhereTheyStood($lines);

        $settled = [];
        [$all, $ats] = [array_values($lines), array_keys($lines)];
        foreach ($all as $nth => $line) {
            $this->ceiling->step();
            $settled[$ats[$nth]] = $its = $this->placeOf($line, $all[$nth + 1] ?? null);
            $this->used[self::mark($its['key'])] = true;
            $this->last = $its['key'];
        }
        if ($this->doubted !== []) $this->goesOnWithin(array_values($settled), $all);
        $this->places = array_filter($this->places, static fn (array $one): bool => $one['next'] > self::KEPT);
        $this->told = [];

        return $settled;
    }

    /** @return array<string, int> أسطرٌ لا يُعرف أيُّ القائمات برصيدها هي، بيومها. وحيث قال الملفُّ كلَّ القائمات لا فرق */
    public function unsure(): array
    {
        $days = [];
        foreach ($this->unsure as $one) if ($one['left'] > 0 && $one['rows'] > 0) $days[$one['day']] = ($days[$one['day']] ?? 0) + $one['rows'];
        // ملفٌّ كلُّه متتابعٌ في ملفٍّ سابقٍ بأرصدته هو بعضُه. وما زاد عليه سطراً، أو كان سطراً وحيداً، فقد يكون ممّا يليه
        if ($this->rows < 2 || ($this->within ?? []) === []) foreach ($this->maybe as $day => $many) $days[$day] = max($days[$day] ?? 0, $many);

        return $days;
    }

    /**
     * @param  list<Settled>  $settled
     * @param  list<Line>  $lines
     */
    private function goesOnWithin(array $settled, array $lines): void
    {
        $told = $this->within === [] ? [] : $this->stands->linesOf($this->source, array_column($settled, 'key'), $this->ceiling);
        foreach ($settled as $at => $its) {
            $this->rows++;
            if ($its['isProven'] && isset($this->doubted[$its['key']])) $this->maybe[$lines[$at]['day']] = ($this->maybe[$lines[$at]['day']] ?? 0) + 1;
            $here = $its['isProven'] ? array_map(static fn (array $one): int => $one[0], $told[$its['key']] ?? []) : [];
            $this->within = $this->within === null ? $here : array_filter($here, fn (int $line, int $import): bool => isset($this->within[$import]) && abs($line - $this->within[$import]) === 1, ARRAY_FILTER_USE_BOTH);
        }
    }

    /**
     * @param  Line  $line
     * @param  ?Line  $next
     * @return Settled
     */
    private function placeOf(array $line, ?array $next): array
    {
        $its = &$this->places[$line['made']];
        $same = $its['balances'][$line['balance']] ?? [];
        if ($same !== []) {
            $at = count($same) === 1 ? 0 : $this->whichOf($line, $same, $next);
            $place = $same[$at];
            array_splice($its['balances'][$line['balance']], $at, 1);
            $its['others']--;
            $group = "{$line['made']}|{$line['balance']}";
            if (isset($this->unsure[$group])) $this->unsure[$group]['left']--;
            $key = MadeKey::placed($line['made'], $place);
            // الرصيدُ يقول إنّها هي، وطرفا الملفّين يقولان إنّ هذا يمضي من حيث انتهى ذاك
            if (isset($this->taken[$key])) $this->unsure["{$group}|"] = ['left' => 1, 'rows' => ($this->unsure["{$group}|"]['rows'] ?? 0) + 1, 'day' => $line['day']];

            return ['key' => $key, 'isApart' => false, 'isProven' => true];
        }
        if ($its['open'] !== []) return ['key' => MadeKey::placed($line['made'], array_shift($its['open'])), 'isApart' => false, 'isProven' => false];

        $place = $its['gone'] === [] ? $its['next']++ : array_shift($its['gone']);

        return ['key' => MadeKey::placed($line['made'], $place), 'isApart' => $its['others'] > 0, 'isProven' => false];
    }

    /**
     * @param  Line  $line
     * @param  list<int>  $same
     * @param  ?Line  $next
     */
    private function whichOf(array $line, array $same, ?array $next): int
    {
        $group = "{$line['made']}|{$line['balance']}";
        $this->unsure[$group] ??= ['left' => count($same), 'rows' => 0, 'day' => $line['day']];

        $steps = $this->last === null ? [] : $this->besides($line['made'], $same, [$this->last]);
        // جارتاها كلتاهما تشبهها: التي تمضي في الاتّجاه الذي مضى فيه ما قبلها
        if (count($steps) > 1 && $this->way !== 0) $steps = array_filter($steps, fn (int $way): bool => $way === $this->way);
        if (count($steps) === 1) {
            $this->way = (int) current($steps);

            return (int) key($steps);
        }
        if ($next !== null) {
            $steps = $this->besides($line['made'], $same, array_map(static fn (int $one): string => MadeKey::placed($next['made'], $one), $this->places[$next['made']]['balances'][$next['balance']] ?? []));
            if (count($steps) === 1) return (int) key($steps);
        }
        $this->unsure[$group]['rows']++;

        return 0;
    }

    /**
     * أيُّها وقف بجانب واحدةٍ من هذه في ملفٍّ سابق، وفي أيِّ جهةٍ منها.
     *
     * @param  list<int>  $same
     * @param  list<string>  $keys
     * @return array<int, int>
     */
    private function besides(string $made, array $same, array $keys): array
    {
        $around = [];
        foreach ($keys as $key) foreach ($this->told[$key] ?? [] as $import => $lines) foreach ($lines as $line) $around += ["{$import}:" . ($line + 1) => 1, "{$import}:" . ($line - 1) => -1];

        $found = [];
        foreach ($same as $at => $place) {
            $this->ceiling->step();
            foreach ($this->told[MadeKey::placed($made, $place)] ?? [] as $import => $lines) foreach ($lines as $line) if (isset($around["{$import}:{$line}"])) $found[$at] = $around["{$import}:{$line}"];
        }

        return $found;
    }

    /**
     * سطورُ ما يحتمل اثنتين وما يجاوره، تُسأل كلُّها معاً.
     *
     * @param  array<int, Line>  $lines
     */
    private function hearWhereTheyStood(array $lines): void
    {
        $lines = array_values($lines);
        $isWanted = [];
        foreach ($lines as $at => $line) if (count($this->places[$line['made']]['balances'][$line['balance']] ?? []) > 1) $isWanted += [$at - 1 => true, $at => true, $at + 1 => true];
        if ($isWanted === []) return;

        $keys = $this->last === null ? [] : [$this->last => true];
        foreach (array_keys($isWanted) as $at) {
            if (! isset($lines[$at])) continue;
            foreach ($this->places[$lines[$at]['made']]['balances'][$lines[$at]['balance']] ?? [] as $place) $keys[MadeKey::placed($lines[$at]['made'], $place)] = true;
            foreach ($this->places[$lines[$at]['made']]['open'] as $place) $keys[MadeKey::placed($lines[$at]['made'], $place)] = true;
        }
        $this->told = $this->stands->linesOf($this->source, array_map(strval(...), array_keys($keys)), $this->ceiling);
    }

    /** @param  list<string>  $made */
    private function load(array $made): void
    {
        $asked = array_values(array_filter($made, fn (string $one): bool => ! isset($this->places[$one])));
        foreach ($asked as $one) $this->places[$one] = ['balances' => [], 'open' => [], 'gone' => [], 'others' => 0, 'next' => 1];

        // أكثرُها واحدةٌ لا مثيلَ لها. وما كثرت مثيلاتُه يُسأل عن أربعة أضعاف ما سُئل، فلا يُسأل عن كلٍّ وحدَها
        for ($from = 1, $to = 2; $asked !== []; $from = $to + 1, $to *= 4) {
            $rest = [];
            foreach (array_chunk($asked, max(1, intdiv(1_000, $to - $from + 1))) as $some) {
                $this->ceiling->time();
                $keys = [];
                foreach ($some as $one) for ($place = $from; $place <= $to; $place++) $keys[] = MadeKey::placed($one, $place);
                $stands = $this->stands->among($this->source, 'movements', $keys, $this->ceiling);
                foreach ($some as $one) {
                    for ($place = $from; $place <= $to && isset($stands[MadeKey::placed($one, $place)]); $place++) $this->stood($one, $place, $stands[MadeKey::placed($one, $place)]);
                    $this->places[$one]['next'] = $place;
                    if ($place > $to) $rest[] = $one;
                }
            }
            $asked = $rest;
        }
        foreach ($made as $one) while (isset($this->used[self::mark(MadeKey::placed($one, $this->places[$one]['next']))])) $this->places[$one]['next']++;
    }

    /** @param  array{gone: bool, balance: ?string}  $its */
    private function stood(string $made, int $place, array $its): void
    {
        $this->ceiling->step();
        $key = MadeKey::placed($made, $place);
        if (isset($this->used[self::mark($key)])) return;

        $all = &$this->places[$made];
        if ($its['gone']) {
            $all['gone'][] = $place;
        } elseif ($its['balance'] === null && isset($this->taken[$key])) {
            $all['others']++;
        } elseif ($its['balance'] === null) {
            $all['open'][] = $place;
        } else {
            $all['balances'][Stands::plain($its['balance'])][] = $place;
            $all['others']++;
        }
    }

    private static function mark(string $key): string
    {
        return hash('xxh128', $key, true);
    }
}
