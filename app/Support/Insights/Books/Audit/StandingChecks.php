<?php

namespace App\Support\Insights\Books\Audit;

use App\Support\Insights\Books\BooksWatch;
use App\Support\Metrics\Books\AccountKinds;

/**
 * ما يرصده `BooksWatch` كلَّ صباح، بقاعدته هو وعتبته: هنا يُعدَّد حساباً حساباً ويُقال فيه قرار، وهناك يُنبَّه إليه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/Checks/{UnreconciledItems,CashBalances}.php
 */
final class StandingChecks
{
    public static function overdue(AuditScope $a): AuditAnswer
    {
        $x = BooksWatch::late($a->b, $a->to);
        if ($x === null) return AuditAnswer::skipped('aging_differs', 'أعمارُ الذمم لا تطابق حساباتِها، فلا يُحكم بها');
        if ($x === false) return AuditAnswer::of(0, []);
        if ($x['pct']->isLessThan(BooksWatch::threshold())) return AuditAnswer::of(1, []);

        return AuditAnswer::of(1, [AuditScope::row('above_threshold', $a->b->sources->firstOrFail(), 'company', 'receivable', 'ذمم العملاء', $a->to, $x['late'], $a->b->currency, [
            AuditScope::fact('نسبتُه من المستحقّ لنا', $x['pct'] . '%'), AuditScope::fact('العتبة', BooksWatch::threshold() . '%'), AuditScope::money('المستحقُّ لنا', $x['owed'], $a->b->currency)],
            // تتبدّل النسبةُ كلَّ يوم: ما قُبل عند عُشرٍ يعود حين يبلغ العُشرَ الذي يليه
            ['identity' => 'receivable', 'state' => 'tenth:' . intdiv($x['pct']->toScale(0, \Brick\Math\RoundingMode::Down)->toInt(), 10)])]);
    }

    public static function suspense(AuditScope $a): AuditAnswer
    {
        ['rows' => $found, 'unknown' => $unknown] = BooksWatch::suspended($a->b, $a->to);
        $rows = [];
        foreach ($found as $x) {
            $s = $a->b->sources->firstWhere('id', $x['source']);
            if ($s === null) continue;
            $name = $a->b->ledger->account($x['source'], $x['account']);
            $rows[] = AuditScope::row('left_open', $s, 'account', $x['account'], trim(($name['code'] ?? '') . ' ' . $name['name']), $a->to, $x['rest']->abs(), $a->b->currency, [
                AuditScope::fact('بنودٌ مفتوحة', $x['n']), ...($x['guessed'] ? [AuditScope::fact('عُرف وسيطاً', 'بأن فيه ما طوبق، لا من إعداده في أودو')] : [])],
                ['open' => ['account' => $x['source'] . ':' . $x['account'], 'to' => $a->to], 'state' => $x['n'] . '|' . $x['last']]);
        }

        return AuditAnswer::of(1, $rows, AuditAnswer::note($unknown, 'بنودٌ مفتوحةٌ لا يُعرف أمعلَّقةٌ هي، عددُها {n}: دفترُ يوميّتها أو حالُ حسابها لم يصلنا.'));
    }

    public static function cash(AuditScope $a): AuditAnswer
    {
        $below = BooksWatch::belowZero($a->b, $a->to);
        if ($below === null) return AuditAnswer::of(0, []);
        $rows = [];
        foreach ($below as $x) {
            [$source, $id] = explode(':', $x->key, 2);
            $s = $a->b->sources->firstWhere('id', $source);
            if ($s === null) continue;
            $rows[] = AuditScope::row('below_zero', $s, 'account', $id, trim(($x->code ?? '') . ' ' . $x->name), $a->to, $x->closing(), $a->b->currency, [], ['open' => ['account' => $x->key, 'to' => $a->to], 'state' => 'below']);
        }
        $n = 0;
        foreach ($a->b->ledger->accounts($a->to, $a->to) as $x) $n += (int) ($x->kind === AccountKinds::CASH);

        return AuditAnswer::of($n, $rows);
    }
}
