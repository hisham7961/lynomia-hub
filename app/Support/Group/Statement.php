<?php

namespace App\Support\Group;

use App\Models\Group\CompanyGroup;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** من يقرأ قوائمَ المجموعة، وكيف تُعرض: قائمةُ الدخل والميزانية بأعمدة شركاتها */
final class Statement
{
    public const OUT = 'out';

    public const ENTRIES = 'entries';

    /** أطولُ فترةٍ بالأشهر */
    private const MONTHS = 12;

    /** لماذا لا يقرأ أرقامَها من يرى المجموعة؟ القوائمُ كلُّ حسابات الأعضاء، فيلزمها ما يلزم الميزانية */
    public static function denied(?User $u): ?string
    {
        return Groups::denied($u) ?? MirrorScope::deniedArea(Books::AREA, $u) ?? match (true) {
            ! Books::seesCash($u) => 'رصيدُ البنوك محجوبٌ عن دورك، وهو في القوائم',
            ! Books::seesTax($u) => 'مبالغُ الضريبة محجوبةٌ عن دورك، وهي في القوائم',
            default => null,
        };
    }

    /** أتُقرأ له الآن دفاترُ هذه الشركات كلِّها؟ ما جُمِّد لا يُفتح بعد أن أُغلق ما تحته @param list<string> $companies */
    public static function readsAll(User $u, array $companies): bool
    {
        return self::denied($u) === null && array_diff($companies, Groups::reach($u)) === [] && array_diff($companies, MirrorScope::areaCompanies(Books::AREA, $u, $companies)) === [];
    }

    /**
     * الفترةُ بأشهرٍ كاملةٍ انتهت. وما لا يصحّ منها يعود إلى الشهر الماضي.
     *
     * @return array{0: string, 1: string}
     */
    public static function period(string $from, string $to): array
    {
        $last = CarbonImmutable::now()->startOfMonth()->subDay();
        $month = fn (string $v) => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v) === 1 ? CarbonImmutable::parse("$v-01", config('app.timezone')) : null;
        $b = $month($to)?->endOfMonth() ?? $last;
        if ($b->toDateString() > $last->toDateString()) $b = $last;
        $a = $month($from) ?? $b->startOfMonth();
        if ($a->greaterThan($b) || $a->addMonthsNoOverflow(self::MONTHS)->lessThanOrEqualTo($b)) $a = $b->startOfMonth();

        return [$a->toDateString(), $b->toDateString()];
    }

    public static function said(string $from, string $to): string
    {
        return substr($from, 0, 7) === substr($to, 0, 7) ? substr($from, 0, 7) : substr($from, 0, 7) . ' — ' . substr($to, 0, 7);
    }

    /**
     * القائمتان للعرض: ما طبيعتُه دائنٌ يُعرض موجباً، والمجاميعُ جمعُ ما فوقها.
     *
     * @param  array<string, mixed>  $c  ناتجُ `Consolidator`
     * @return array{columns: list<string>, income: list<array<string, mixed>>, balance: list<array<string, mixed>>}
     */
    public static function sheet(array $c, bool $owners): array
    {
        $columns = array_values(array_filter(array_map(fn (array $m) => $m['known'] ? (string) $m['company'] : null, $c['members'])));
        foreach ([self::OUT, self::ENTRIES] as $k) if (collect($c['lines'])->contains(fn (array $l) => isset($l['cells'][$k]))) $columns[] = $k;
        $whole = $c['problems'] === [];
        $zero = array_fill_keys($columns, BigDecimal::zero());
        $add = function (array $a, array $b, int $sign = 1): array {
            foreach ($b as $k => $v) $a[$k] = $a[$k]->plus($sign < 0 ? $v->negated() : $v);

            return $a;
        };
        $row = function (string $level, string $label, array $cells) use ($c, $whole): array {
            $total = array_reduce($cells, fn (BigDecimal $s, BigDecimal $v) => $s->plus($v), BigDecimal::zero());
            $say = fn (BigDecimal $v) => (string) $v->toScale($c['decimals']);

            return ['level' => $level, 'label' => $label, 'cells' => array_map($say, $cells), 'total' => $whole ? $say($total) : null];
        };
        $sum = $rows = [];
        foreach (GroupLines::PLACES as $place => $label) {
            $sum[$place] = $zero;
            $rows[$place] = [];
            foreach ($c['lines'] as $l) {
                if ($l['place'] !== $place) continue;
                $cells = $zero;
                foreach ($l['cells'] as $k => $v) if (isset($cells[$k])) $cells[$k] = in_array($place, ['liabilities', 'equity', 'income'], true) ? BigDecimal::of($v)->negated() : BigDecimal::of($v);
                $rows[$place][] = $row('line', $l['label'], $cells);
                $sum[$place] = $add($sum[$place], $cells);
            }
        }
        $profit = $add($add($sum['income'], $sum['cost_of_sales'], -1), $sum['operating_expenses'], -1);
        $minority = $owners ? $c['minority'] : null;
        $split = function (array $of, string $what) use ($minority, $c, $zero): array {
            if ($minority === null) return [];
            $total = array_reduce($of, fn (BigDecimal $s, BigDecimal $v) => $s->plus($v), BigDecimal::zero());
            $say = fn (string $label, BigDecimal $v) => ['level' => 'part', 'label' => $label, 'cells' => array_fill_keys(array_keys($zero), null), 'total' => (string) $v->toScale($c['decimals'])];

            return [$say('منه لملّاك الأمّ', $total->minus($minority[$what])), $say('ومنه لغير المسيطرين', BigDecimal::of($minority[$what]))];
        };
        $equity = $add($sum['equity'], $profit);
        $head = fn (string $label) => ['level' => 'heading', 'label' => $label, 'cells' => [], 'total' => null];

        return ['columns' => $columns,
            'income' => [$head('الإيرادات'), ...$rows['income'], $row('total', 'مجموعُ الإيرادات', $sum['income']), $head('التكلفة والمصروفات'), ...$rows['cost_of_sales'], ...$rows['operating_expenses'],
                $row('total', 'مجموعُ التكلفة والمصروفات', $add($sum['cost_of_sales'], $sum['operating_expenses'])), $row('total', 'ربحُ الفترة', $profit), ...$split($profit, 'profit')],
            'balance' => [$head('الأصول'), ...$rows['assets'], $row('total', 'مجموعُ الأصول', $sum['assets']), $head('الالتزامات'), ...$rows['liabilities'], $row('total', 'مجموعُ الالتزامات', $sum['liabilities']),
                $head('حقوقُ الملكيّة'), ...$rows['equity'], $row('line', 'ربحُ الفترة', $profit), $row('total', 'مجموعُ حقوق الملكيّة', $equity), ...$split($equity, 'equity'), $row('total', 'مجموعُ الالتزامات وحقوق الملكيّة', $add($sum['liabilities'], $equity))]];
    }

    public static function money(?string $v): string
    {
        return $v === null ? '—' : Money::group($v);
    }

    /** @return array<string, mixed>|null الإعدادُ والمضمونُ وبصمتُه، أو null لمجموعةٍ لم يُكتب إعدادُها */
    public static function live(CompanyGroup $g, string $from, string $to): ?array
    {
        $setup = Setups::current($g);

        return $setup === null ? null : self::pack(Consolidator::build($g, $setup, $from, $to));
    }

    /** @param array<string, mixed> $content @return array{content: array<string, mixed>, text: string, hash: string} */
    public static function pack(array $content): array
    {
        $text = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return ['content' => json_decode($text, true, 64, JSON_THROW_ON_ERROR), 'text' => $text, 'hash' => hash('sha256', $text)];
    }

    public static function currency(array $c): string
    {
        return CurrencyCode::label((string) $c['currency']);
    }

    /** @return array{0: string, 1: string} شهرا الفترة للروابط */
    public static function months(string $from, string $to): array
    {
        return [substr($from, 0, 7), substr($to, 0, 7)];
    }

}
