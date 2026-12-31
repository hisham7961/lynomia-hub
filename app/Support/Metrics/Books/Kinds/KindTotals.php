<?php

namespace App\Support\Metrics\Books\Kinds;

use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use Brick\Math\BigDecimal;

/**
 * **المصروفاتُ (أو الإيراداتُ) بأنواعها** — سطورُ قائمة الدخل نفسُها مرتّبةً بما قيل في كلِّ حساب، فمجموعُها مجموعُ القسم
 * هناك إلى الفلس: لا يُجمع الدفترُ ثانيةً. وما لم يُقل فيه شيءٌ قسمٌ وحدَه باسمه ومبلغه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Business/ExpenseClassification.php (`forCompany`)
 */
final class KindTotals
{
    /** اسمُ القائمة ⇒ جانبُها */
    public const SHEETS = ['expense_kinds' => 'expense', 'income_kinds' => 'income'];

    /** @return array<string, mixed> بشكل `Statements` نفسِه */
    public static function of(Books $b, string $sheet, DateRange $range, string $mode = DateRange::PREVIOUS): array
    {
        $side = self::SHEETS[$sheet];
        [$section, $label, , $loose] = KindList::SIDES[$side];
        $p = Statements::profit($b, $range, $mode);
        $out = ['kind' => $sheet, 'label' => $label, 'definition' => 'سطورُ ' . ($side === 'expense' ? 'المصروفات' : 'الإيرادات') . ' من قائمة الدخل، مجموعةً بالنوع الذي صُنّف به كلُّ حساب. والحسابُ الذي لم يُصنَّف يظهر وحدَه ولا يُحمل على غيره.'
            . ($side === 'expense' ? ' وتكلفةُ المبيعات قسمٌ آخرُ في قائمة الدخل ولا تدخل هنا.' : '')] + $p;
        if ($p['state'] !== 'ok') return ['figures' => null, 'gaps' => [], 'lines' => []] + $out;

        $given = GivenKinds::of($b);
        $by = $total = [];
        $at = null;
        foreach ($p['lines'] as $l) {
            if ($l['level'] === 'heading') $at = $l['key'];
            if ($l['key'] === "total:{$section}") $total = $l;
            if ($at !== "heading:{$section}" || $l['level'] !== 'account') continue;
            $key = substr((string) $l['key'], strlen('account:'));
            $by[$given->kind($side, $key, $b->ledger->kindOf($key))[0] ?? ''][] = $l;
        }

        $compared = ($total['amounts']['previous'] ?? null) !== null;
        $sum = function (array $rows, string $col) use ($b, $compared): ?string {
            if ($col === 'previous' && ! $compared) return null;

            return $b->text(array_reduce($rows, fn (BigDecimal $s, array $l) => $s->plus($l['amounts'][$col] ?? '0'), BigDecimal::zero()));
        };
        $lines = [];
        foreach (KindList::names($side) + ['' => $loose] as $kind => $name) {
            $rows = $by[$kind] ?? [];
            if ($rows === []) continue;
            $k = $kind === '' ? 'unclassified' : $kind;
            array_push($lines, ['key' => "heading:{$k}", 'level' => 'heading', 'label' => $name, 'code' => null, 'note' => null, 'amounts' => [], 'open' => null], ...$rows);
            $lines[] = ['key' => "kind:{$k}", 'level' => 'total', 'label' => 'مجموع ' . $name, 'code' => null, 'note' => null, 'amounts' => ['amount' => $sum($rows, 'amount'), 'previous' => $sum($rows, 'previous')], 'open' => null];
        }
        $lines[] = $total;

        $open = $by[''] ?? [];
        $gaps = $p['gaps'];
        if ($open !== []) {
            $n = count($open);
            $gaps[] = ['code' => 'unclassified', 'amount' => $sum($open, 'amount'), 'open' => null, 'text' => ($n === 1 ? 'حسابٌ واحدٌ لم يُصنَّف' : "حساباتٌ لم تُصنَّف، عددُها {$n}") . '، ومجموعُها ' . $b->said(BigDecimal::of((string) $sum($open, 'amount'))) . '. تظهر وحدَها حتى يقول أحدٌ نوعَها.'];
        }

        return ['figures' => ['total' => $total['amounts']['amount'], 'unclassified' => $sum($open, 'amount'), 'accounts' => count($open),
            'previous' => $compared ? ['total' => $total['amounts']['previous'], 'unclassified' => $sum($open, 'previous')] : null]
            + $b->change(BigDecimal::of($total['amounts']['amount']), $compared ? BigDecimal::of($total['amounts']['previous']) : null), 'gaps' => $gaps, 'lines' => $lines] + $out;
    }
}
