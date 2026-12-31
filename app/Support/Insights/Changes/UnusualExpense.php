<?php

namespace App\Support\Insights\Changes;

use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\DateRange;
use App\Support\Platform\Counted;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * **حسابُ مصروفٍ خرج في شهرٍ عمّا اعتاده** — كلُّ حسابٍ مقابل نفسِه في الأشهر التي قبله.
 *
 *  - شهرٌ كاملٌ لا يومٌ: الرواتبُ والإيجارُ تُرحَّل مرّةً في الشهر.
 *  - بلا الإهلاك (توزيعٌ لما اشتُري قديماً) ولا تكلفةِ المبيعات (تلك في الهامش): فلا يُقال السببُ الواحدُ مرّتين.
 *  - الارتفاعُ وحدَه: الانخفاضُ قد يكون فاتورةً لم تُقيَّد بعد، لا توفيراً.
 *  - وما يأتي كلَّ سنةٍ في شهره ليس غيرَ معتاد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Insights/Detectors/UnusualExpense.php وInsights/Watch/MonthByMonth.php
 */
final class UnusualExpense
{
    public const KINDS = ['expense', 'expense_other'];

    /** كم شهراً قبله يُقرأ */
    private const BACK = 12;

    private const MOST = 5;

    /** أقلُّ ما تبلغه الزيادةُ من مصروف الشهر كي تُقال (٪) */
    public static function least(): int
    {
        return max(1, min(100, (int) setting('changes.expense_least_pct', '5')));
    }

    public static function rule(): string
    {
        return 'كلُّ حسابِ مصروفٍ في آخر شهرٍ استقرّت قيودُه مقابل ما اعتاده في الأشهر الاثني عشر التي قبله. يُلاحظ ما علا كثيراً عن المعتاد وبلغت زيادتُه ' . self::least()
            . '% من مصروف الشهر. ولا يدخل الإهلاكُ ولا تكلفةُ المبيعات، ولا حسابٌ لا يتحرّك في أكثر الأشهر.';
    }

    public static function read(ChangeScope $s): ChangeAnswer
    {
        $b = $s->books();
        $month = ChangeScope::settledMonth();
        $w = $b->during('books', $month);
        if ($w->stop !== null) return ChangeAnswer::unavailable($w->stop, $w->detail, $month);
        if (! $w->whole) return ChangeAnswer::unknown('لم يكتمل استيرادُ الشهر بعد', $month, null, $w->notes);

        $first = $month->start->subMonthsNoOverflow(self::BACK);
        $since = $b->since('books');
        if ($since !== null && $since > $first->toDateString()) {   // الشهرُ الذي بدأ فيه الاستيرادُ ناقص
            $day = CarbonImmutable::parse($since, 'UTC');
            $first = $day->day === 1 ? $day : $day->startOfMonth()->addMonthNoOverflow();
        }
        $months = [];
        for ($m = $first; $m->toDateString() < $month->from(); $m = $m->addMonthNoOverflow()) $months[] = $m->format('Y-m');
        if (count($months) < Outlier::LEAST) {
            return ChangeAnswer::unknown('المستوردُ قبله أقلُّ من ' . Outlier::LEAST . ' أشهرٍ كاملة، فلا يُعرف ما المعتاد', $month, null, $w->notes);
        }
        $against = DateRange::of($first->toDateString(), $month->start->subDay()->toDateString(), 'days');
        $ym = substr($month->from(), 0, 7);
        $spent = self::spent($b, $first->toDateString(), $month->to());
        $all = array_reduce($spent, fn (BigDecimal $c, array $of) => $c->plus($of[$ym] ?? 0), BigDecimal::zero());
        $least = $all->multipliedBy(self::least())->dividedBy(100, 6, RoundingMode::HalfUp);

        $odd = [];
        foreach ($spent as $key => $of) {
            $now = $of[$ym] ?? BigDecimal::zero();
            $before = array_map(fn (string $m) => $of[$m] ?? BigDecimal::zero(), $months);
            $over = $now->minus($usual = Outlier::median($before));
            if (! $over->isPositive() || $over->isLessThan($least) || ! Outlier::isHigh($now, $before) || self::yearly($now, $of, $month)) continue;
            $odd[$key] = [$now, $usual, $over];
        }
        uasort($odd, fn (array $x, array $y) => $y[2]->compareTo($x[2]));
        $notes = $w->notes;
        if (($more = count($odd) - self::MOST) > 0) $notes[] = "وحساباتٌ أخرى أقلُّ منها زيادةً، عددُها {$more}. كلُّها في قائمة الدخل.";

        $out = [];
        foreach (array_slice($odd, 0, self::MOST, true) as $key => [$now, $usual, $over]) $out[] = self::told($s, $b, $key, $month, $against, count($months), $now, $usual, $over);

        return ChangeAnswer::found($out, $month, $against, $notes, $w->held === 0);
    }

    /** مصروفُ كلِّ حسابٍ في كلِّ شهر @return array<string, array<string, BigDecimal>> بمفتاح الحساب ثم بالشهر */
    private static function spent(Books $b, string $from, string $to): array
    {
        $out = [];
        [$debit, $credit] = [Ledger::exactly('l.debit'), Ledger::exactly('l.credit')];
        foreach ($b->sources as $s) {
            $ids = $b->ledger->idsOf($s, self::KINDS);
            if ($ids === []) continue;
            $rows = Ledger::posted($s)->whereIn('l.account_odoo_id', $ids)->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($to))
                ->groupBy('acc', 'ym')->orderBy('acc')->orderBy('ym')->selectRaw("l.account_odoo_id as acc, substr(l.entry_day, 1, 7) as ym, sum({$debit}) as debit, sum({$credit}) as credit")->get();
            foreach ($rows as $r) $out[$s->id . ':' . (int) $r->acc][(string) $r->ym] = Ledger::decimal($r->debit)->minus(Ledger::decimal($r->credit));
        }

        return $out;
    }

    /** أتى مثلُه في الشهر نفسِه من العام الماضي؟ مكافأةُ آخر السنة وتجديدُ التأمين يأتيان كلَّ سنة @param array<string, BigDecimal> $of */
    private static function yearly(BigDecimal $now, array $of, DateRange $month): bool
    {
        $then = $of[$month->start->subYearNoOverflow()->format('Y-m')] ?? null;

        return $then !== null && $then->multipliedBy(3)->isGreaterThanOrEqualTo($now->multipliedBy(2));
    }

    private static function told(ChangeScope $s, Books $b, string $key, DateRange $month, DateRange $against, int $n, BigDecimal $now, BigDecimal $usual, BigDecimal $over): Change
    {
        [$source, $id] = explode(':', $key, 2);
        $a = $b->ledger->account($source, (int) $id);
        $name = trim(($a['code'] ?? '') . ' ' . $a['name']);
        $pct = $over->multipliedBy(100)->dividedBy($usual, 0, RoundingMode::HalfUp);
        $money = fn (string $label, BigDecimal $v) => ['label' => $label, 'type' => 'money', 'value' => $b->text($v), 'currency' => $b->currency];

        return new Change('expense', substr($month->from(), 0, 7) . ':' . $key, "مصروفٌ غيرُ معتادٍ في دفاتر {$s->name()}: «{$name}»",
            "زاد بين {$month->from()} و{$month->to()} بنسبة {$pct}% على المعتاد فيه، والمعتادُ وسيطُ " . Counted::of($n, 'month') . ' قبله. افتح سطورَه لترى ما قُيّد فيه: قد يكون فاتورةً عن أشهر، أو قيداً على حسابٍ غير حسابه.',
            'medium', $over, [$money('مصروف الشهر', $now), $money('المعتاد في الشهر', $usual), $money('الزيادة عليه', $over)],
            Books::NAMES['profit'][0] . ' من دفاتر أودو المستوردة', $month, $against,
            route('companybooks.lines', ['company' => $s->companyId, 'account' => $key, 'from' => $month->from(), 'to' => $month->to()], false), 'سطور الحساب');
    }
}
