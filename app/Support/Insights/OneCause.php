<?php

namespace App\Support\Insights;

use Illuminate\Support\Str;

/**
 * **سببٌ واحدٌ يُقال مرّةً واحدة.**
 *
 * كلُّ مركزٍ يقول ما وجده: سلسلةُ التدقيق إذا انكسرت قالها التحقّقُ، وقالها مكوّنُ الأمن في الصحّة، وقالتها نتيجةٌ في
 * مركز الأمن. فما سمّى الشيءَ نفسَه يصير سطراً واحداً بشدّة أشدِّهم، ومن قاله معه مذكورٌ تحته برابطه.
 *
 * ولا يُجمع إلا ما يسمّي الشيءَ نفسَه: شيئان وقعا معاً، أو في سجلٍّ واحد، شيئان.
 */
final class OneCause
{
    /** ما يقوله مركزان بمفتاحين: المفتاحُ ⇒ السبب، و`*` معرّفُ السجلّ. وما يتوقّف على الحال يقوله منتِجُه في `causes` */
    private const ABOUT = [
        'sec.finding:audit_chain' => 'audit.chain',
        'fin.overdue:*' => 'fin:*:due',
        'expiry:fin:*:due' => 'fin:*:due',
        'expiry:compliance:*:due' => 'compliance:*:due',
        'expiry:obligations:*:due' => 'obligations:*:due',
        'okr.*' => 'okrs:*:due',
        'expiry:okrs:*:due' => 'okrs:*:due',
    ];

    /**
     * سطرٌ لكلِّ سبب، بترتيب أوّلِ من قاله.
     *
     * @param  list<array<string, mixed>>  $signals
     * @return list<array<string, mixed>>
     */
    public static function together(array $signals): array
    {
        return array_map(self::matter(...), self::groups($signals));
    }

    /**
     * @param  list<array<string, mixed>>  $signals
     * @return list<non-empty-list<array<string, mixed>>>
     */
    public static function groups(array $signals): array
    {
        $signals = array_values($signals);
        $group = array_keys($signals);
        $join = function (int $one, int $other) use (&$group): void {
            [$from, $to] = [max($group[$one], $group[$other]), min($group[$one], $group[$other])];
            foreach ($group as $i => $g) if ($g === $from) $group[$i] = $to;
        };

        $first = [];
        foreach ($signals as $i => $s) foreach (self::causes($s) as $cause) $join($i, $first[$cause] ??= $i);

        // تنبيهُ العدد («٣ أخطاءٍ حرجة») يعدّ ما قيل مفصَّلاً: يُذكر تحت أشدِّه، ولا يجمع بين ما يعدّه
        foreach ($signals as $i => $s) {
            if (($s['counts'] ?? '') === '') continue;
            $its = array_filter($signals, fn ($t) => array_filter(self::causes($t), fn ($c) => str_starts_with($c, $s['counts'])) !== []);
            uasort($its, fn ($a, $b) => self::rank($b) <=> self::rank($a));
            if ($its !== []) $join($i, (int) array_key_first($its));
        }

        $out = [];
        foreach ($signals as $i => $s) $out[$group[$i]][] = $s;

        return array_values($out);
    }

    /** ما يقوله هذا السطر، ومفتاحُه أوّلُه @return list<string> */
    public static function causes(array $s): array
    {
        $key = (string) ($s['key'] ?? '');
        $out = $key === '' ? [] : [$key];
        foreach (self::ABOUT as $says => $cause) {
            if (! Str::is($says, $key)) continue;
            [$before, $after] = [...explode('*', $says, 2), ''];
            $out[] = str_replace('*', substr($key, strlen($before), strlen($key) - strlen($before) - strlen($after)), $cause);
        }

        return array_values(array_unique([...$out, ...array_map('strval', (array) ($s['causes'] ?? []))]));
    }

    /** ما يقوله سوى اسمه: «المجدولات» تقول أيَّها وقف. وفارغٌ لمن لا شيءَ وراءه @return list<string> */
    public static function says(array $s): array
    {
        return array_values(array_diff(self::causes($s), [(string) ($s['key'] ?? '')]));
    }

    /**
     * ما لم تقله الصفحةُ بعد: تُسقط ما قالته في موضعٍ آخر منها.
     *
     * @param  list<array<string, mixed>>  $matters
     * @param  list<string>  $told  أسبابٌ، و`*` ما كان
     * @return list<array<string, mixed>>
     */
    public static function besides(array $matters, array $told): array
    {
        return array_values(array_filter($matters, fn ($m) => array_filter([$m, ...($m['also'] ?? [])],
            fn ($s) => array_filter(self::causes($s), fn ($c) => Str::is($told, $c)) !== []) === []));
    }

    /**
     * السطرُ الواحد: أولى من يقوله بالكلام، بشدّة أشدِّهم، ومعه `also` (الباقون) و`types` (أنواعُهم كلُّهم).
     *
     * @param  non-empty-list<array<string, mixed>>  $its
     * @return array<string, mixed>
     */
    public static function matter(array $its): array
    {
        $order = array_keys($its);
        usort($order, fn ($a, $b) => [self::knowsLess($its[$a]), -self::rank($its[$a]), empty($its[$a]['fix']), $a]
            <=> [self::knowsLess($its[$b]), -self::rank($its[$b]), empty($its[$b]['fix']), $b]);
        $lead = $its[$order[0]];
        foreach ($its as $s) if (self::rank($s) > self::rank($lead)) $lead['sev'] = $s['sev'];

        return ['also' => array_map(fn ($i) => $its[$i], array_slice($order, 1)),
            'types' => array_values(array_unique(array_filter(array_map(fn ($s) => $s['type'] ?? null, $its))))] + $lead;
    }

    /** لا يتصدّر وعند غيره أكثر: التنبيهُ ينقل ما وجده غيرُه، ورادارُ المواعيد لا يعرف إلا التاريخ */
    private static function knowsLess(array $s): int
    {
        return self::passesOn($s) ? 2 : (int) str_starts_with((string) ($s['key'] ?? ''), 'expiry:');
    }

    /** ينقل ما وجده غيرُه: تنبيهُ مركز التنبيهات */
    public static function passesOn(array $s): bool
    {
        return ($s['type'] ?? '') === 'alert';
    }

    public static function rank(array $s): int
    {
        return ActionCenter::RANK[$s['sev'] ?? ''] ?? 0;
    }
}
