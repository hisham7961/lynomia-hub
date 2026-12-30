<?php

namespace App\Support\Reports\Charts;

use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\DateRange;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;

/**
 * **رسومُ المال من القائمة نفسِها** — كلُّ رسمٍ يجيب سؤالاً، ومبالغُه سطورُ القائمة لا حسابٌ ثانٍ، ومعه حكمٌ: أيبلغ رقمَ القائمة؟
 *
 *  - الدخل: النهرُ (من أين جاء وأين ذهب)، وما أكل الإيراد، والجسرُ من ربح فترةٍ إلى ربح التي بعدها.
 *  - حركةُ النقد: الجسرُ من رصيدٍ إلى رصيد. والميزانية: الجانبان.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/components/current/{river,falls}.js وdocs/design/CHARTS.md
 */
final class MoneyCharts
{
    /** ما يُسمّى بعينه، وما بعده يُجمع في «غير ذلك» بمبلغه */
    public const NAMED = 5;

    /** @param array<string, mixed> $s ناتجُ `Statements` @return list<array<string, mixed>> */
    public static function of(array $s): array
    {
        if (($s['figures'] ?? null) === null) return [];

        return match ($s['kind']) {
            'profit' => array_values(array_filter([self::river($s), self::falls($s), self::profitBridge($s)])),
            'cashflow' => [self::cashBridge($s)],
            'balance' => [self::sides($s)],
            default => [],
        };
    }

    /**
     * كلُّ إيرادٍ رافد، وكلُّ مصروفٍ فرع. وحسابٌ جاء بعكس اتّجاهه (مردودُ مبيعاتٍ، أو مصروفٌ رُدّ) يُرسم في الجهة التي صار إليها.
     * والخسارةُ رافدٌ اسمُه «لم يغطّه الإيراد»: صُرف ما لم يدخل.
     *
     * @param array<string, mixed> $s @return array<string, mixed>|null
     */
    private static function river(array $s): ?array
    {
        $in = $out = [];
        foreach (self::accounts($s, 'income') as $x) $x['v']->isNegative() ? $out[] = $x : $in[] = $x;
        foreach (['cost_of_sales', 'operating_expenses'] as $k) foreach (self::accounts($s, $k) as $x) $x['v']->isNegative() ? $in[] = $x : $out[] = $x;
        if ($in === []) return null;
        $abs = fn (array $rows) => array_map(fn (array $x) => ['v' => $x['v']->abs()] + $x, $rows);
        [$in, $out] = [self::top($abs($in), 4), self::top($abs($out), self::NAMED)];
        $net = BigDecimal::of($s['figures']['net']);
        $node = fn (array $x, string $kind) => ['key' => $x['key'], 'label' => $x['label'], 'value' => (string) $x['v'], 'kind' => $kind, 'open' => $x['open']];
        $sources = array_map(fn ($x) => $node($x, 'in'), $in);
        $branches = array_map(fn ($x) => $node($x, 'out'), $out);
        if ($s['figures']['cost_of_sales'] === null) $branches[] = ['key' => 'no_cost', 'label' => 'تكلفةُ المبيعات غيرُ مرحّلة', 'value' => null, 'kind' => 'unknown', 'open' => null];
        if ($net->isNegative()) {
            $sources[] = ['key' => 'loss', 'label' => 'لم يغطّه الإيراد (الخسارة)', 'value' => (string) $net->abs(), 'kind' => 'loss', 'open' => null];
        } else {
            array_unshift($branches, ['key' => 'net', 'label' => 'بقي ربحاً', 'value' => (string) $net, 'kind' => 'net', 'open' => null]);
        }
        $sum = fn (array $rows) => array_reduce($rows, fn (BigDecimal $c, array $x) => $x['value'] === null ? $c : $c->plus($x['value']), BigDecimal::zero());
        $lost = $sum($sources)->minus($sum($branches));

        return ['type' => 'river', 'key' => 'river', 'question' => 'من أين جاء المالُ وأين ذهب؟', 'sources' => $sources, 'branches' => $branches, 'total' => (string) $sum($sources),
            'verdict' => ['agrees' => $lost->isZero(), 'difference' => $lost->isZero() ? null : (string) $lost,
                'text' => $lost->isZero() ? 'ما دخل يساوي ما خرج وما بقي تماماً.' : 'ما دخل لا يساوي ما خرج وما بقي، والفرقُ ' . self::said($s)($lost) . '.']];
    }

    /** @param array<string, mixed> $s @return array<string, mixed>|null */
    private static function falls(array $s): ?array
    {
        $income = BigDecimal::of($s['figures']['income']);
        if (! $income->isPositive()) return null;
        $steps = [self::total('income', 'إيراد الدفاتر', $s['figures']['income'], self::line($s, 'total:income')['open'] ?? null)];
        $steps[] = $s['figures']['cost_of_sales'] === null
            ? ['key' => 'no_cost', 'label' => 'تكلفة المبيعات', 'kind' => 'unknown', 'value' => null, 'note' => 'لا تكلفةَ مرحّلةً في هذه الفترة']
            : self::move('cost_of_sales', 'تكلفة المبيعات', BigDecimal::of($s['figures']['cost_of_sales'])->negated(), self::line($s, 'total:cost_of_sales')['open'] ?? null);
        foreach (self::top(self::accounts($s, 'operating_expenses'), self::NAMED) as $x) $steps[] = self::move($x['key'], $x['label'], $x['v']->negated(), $x['open']);
        $steps[] = self::total('net', str_starts_with($s['figures']['net'], '-') ? 'الخسارة' : 'الربح في الدفاتر', $s['figures']['net']);

        return Walk::of('falls', 'ما الذي أكل الإيراد؟', $steps, self::said($s));
    }

    /** @param array<string, mixed> $s @return array<string, mixed>|null */
    private static function profitBridge(array $s): ?array
    {
        if (($was = $s['figures']['previous'] ?? null) === null) return null;
        $name = DateRange::MODES[$s['comparison']['mode']];
        $steps = [self::total('previous', 'ربحُ ' . ($s['comparison']['mode'] === DateRange::PREVIOUS ? 'الفترة السابقة' : 'الفترة نفسها من العام الماضي'), $was['net'])];
        $moved = [];
        foreach (AccountKinds::RESULT as $section => $_) {
            foreach (self::accounts($s, $section, true) as $x) if (! $x['v']->isZero()) $moved[] = ['v' => $section === 'income' ? $x['v'] : $x['v']->negated()] + $x;
        }
        foreach (self::top($moved, self::NAMED + 2) as $x) $steps[] = self::move($x['key'], $x['label'], $x['v'], $x['open']);
        $steps[] = self::total('net', 'ربحُ هذه الفترة', $s['figures']['net']);

        return Walk::of('bridge', "لماذا تغيّر الربحُ عن {$name}؟", $steps, self::said($s));
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private static function cashBridge(array $s): array
    {
        $steps = [self::total('opening', 'النقد أوّلَ الفترة', $s['figures']['opening'])];
        foreach ($s['lines'] as $l) {
            if (str_starts_with($l['key'], 'from:')) $steps[] = self::move($l['key'], $l['label'], BigDecimal::of($l['amounts']['amount']), $l['open']);
            if ($l['key'] === 'unexplained') $steps[] = ['kind' => 'gap'] + self::move($l['key'], $l['label'], BigDecimal::of($l['amounts']['amount']), null);
        }
        $steps[] = self::total('closing', 'النقد آخرَ الفترة', $s['figures']['closing'], self::line($s, 'closing')['open'] ?? null);

        return Walk::of('bridge', 'ما الذي نقل النقدَ من رصيدٍ إلى رصيد؟', $steps, self::said($s));
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private static function sides(array $s): array
    {
        $f = $s['figures'];

        return Walk::of('sides', 'ممَّ مُوّلت الأصول، وهل يتساوى الجانبان؟', [self::move('liabilities', 'الالتزامات', BigDecimal::of($f['liabilities'])), self::move('equity', 'حقوق الملكيّة', BigDecimal::of($f['equity'])),
            self::total('assets', 'الأصول', $f['assets'])], self::said($s));
    }

    /**
     * حساباتُ قسمٍ من سطور القائمة. و`$change` فرقُها عن المقابلة بدل مبلغها.
     *
     * @param  array<string, mixed>  $s
     * @return list<array{key: string, label: string, v: BigDecimal, open: ?array<string, string>}>
     */
    private static function accounts(array $s, string $section, bool $change = false): array
    {
        $out = [];
        $in = false;
        foreach ($s['lines'] as $l) {
            if ($l['level'] === 'heading') $in = $l['key'] === "heading:{$section}";
            if (! $in || $l['level'] !== 'account') continue;
            $v = BigDecimal::of($l['amounts']['amount'] ?? '0');
            $out[] = ['key' => $l['key'], 'label' => $l['label'], 'v' => $change ? $v->minus($l['amounts']['previous'] ?? '0') : $v, 'open' => $l['open']];
        }

        return $out;
    }

    /** الأكبرُ مقداراً أوّلاً، والبقيّةُ سطرٌ واحدٌ بمجموعها @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private static function top(array $rows, int $n): array
    {
        $rows = array_values(array_filter($rows, fn (array $x) => ! $x['v']->isZero()));
        usort($rows, fn (array $a, array $b) => $b['v']->abs()->compareTo($a['v']->abs()) ?: strcmp($a['key'], $b['key']));
        if (count($rows) <= $n + 1) return $rows;
        $rest = array_slice($rows, $n);

        return [...array_slice($rows, 0, $n), ['key' => 'other', 'label' => 'غير ذلك (' . count($rest) . ')', 'v' => array_reduce($rest, fn (BigDecimal $c, array $x) => $c->plus($x['v']), BigDecimal::zero()), 'open' => null]];
    }

    /** @param array<string, mixed> $s @return array<string, mixed>|null */
    private static function line(array $s, string $key): ?array
    {
        foreach ($s['lines'] as $l) if ($l['key'] === $key) return $l;

        return null;
    }

    /** @param array<string, string>|null $open @return array<string, mixed> */
    private static function total(string $key, string $label, string $v, ?array $open = null): array
    {
        return ['key' => $key, 'label' => $label, 'kind' => 'total', 'value' => $v, 'open' => $open];
    }

    /** @param array<string, string>|null $open @return array<string, mixed> */
    private static function move(string $key, string $label, BigDecimal $v, ?array $open = null): array
    {
        return ['key' => $key, 'label' => $label, 'kind' => $v->isNegative() ? 'down' : 'up', 'value' => (string) $v, 'open' => $open];
    }

    /** @param array<string, mixed> $s @return callable(BigDecimal): string */
    private static function said(array $s): callable
    {
        return fn (BigDecimal $v) => Money::of($v, (string) $s['currency'])->forHumans() . ' ' . CurrencyCode::label((string) $s['currency']);
    }
}
