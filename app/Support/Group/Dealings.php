<?php

namespace App\Support\Group;

use App\Models\Group\Arrangement;
use App\Models\User;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Money\CurrencyCode;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/CrossBorder/IntercompanyMatching.php
 *
 * **ما تقوله الدفاترُ عن تعاملِ شركةٍ مع أخواتها، بجانب ما كُتب من اتفاقات.** إيرادُ المقدِّم من دفتره ومصروفُ المتلقّي من
 * دفتره، كلٌّ بعملته بلا ترجمة. وما لا يُعرف (دفترٌ لا يُقرأ، أو جهةُ اتصالٍ لم تُعرف) مجهولٌ بسببه لا صفر.
 */
final class Dealings
{
    /** لماذا لا تُعرض أرقامُ الدفاتر لهذا القارئ؟ */
    public static function denied(User $u): ?string
    {
        return MirrorScope::deniedArea(Books::AREA, $u) ?? (hub_can($u, 'fin', 'v') ? null : 'لا تملك رؤيةَ المستندات الماليّة');
    }

    /**
     * @param  list<string>  $companies  ما يصل إليه القارئ
     * @param  Collection<int, Arrangement>  $arrangements  اتفاقاتُ `$company` القائمةُ
     * @return array{notes: array<string, list<string>>, pairs: list<array<string, mixed>>, taxes: bool} و`taxes`: أيرى الأرصدة؟
     */
    public static function of(User $u, string $company, array $companies, Collection $arrangements, string $from, string $to): array
    {
        $open = self::denied($u) === null ? MirrorScope::areaCompanies(Books::AREA, $u, $companies) : [];
        $who = Contacts::of($companies);
        $live = $arrangements->filter(fn (object $x) => $x instanceof Arrangement && $x->withdrawn_at === null && $x->from() <= $to && ($x->to() === null || $x->to() >= $from));
        /** @var array<string, Books> $books */
        $books = $said = $notes = $missing = [];
        $taxes = Books::seesTax($u);
        $book = function (string $c) use (&$books, &$said, &$notes, &$missing, $open, $who, $from, $to): void {
            if (isset($books[$c]) || isset($notes[$c]) || ! in_array($c, $open, true)) return;
            $m = new MemberBooks($c, $from, $to);
            if ($m->stops !== []) $notes[$c] = $m->stops;
            if ($m->missing !== null) $missing[$c] = $m->missing;   // لم يصل كلُّه: مجهولٌ لا صفر
            else {
                $books[$c] = $m->books;
                $said[$c] = self::by($m->books, array_diff_key($who, [$c => 1]), $from, $to);
            }
        };
        $book($company);
        // الطرفُ الآخر: من له اتفاقٌ معها، أو جهةُ اتصالٍ في دفتر أحدهما
        $others = [];
        foreach ($companies as $c) {
            if ($c === $company) continue;
            $has = $live->contains(fn (object $x) => $x instanceof Arrangement && in_array($c, [(string) $x->provider_id, (string) $x->receiver_id], true));
            if (! $has && ! isset($said[$company][$c]) && $who[$company] === []) continue;
            $book($c);
            if ($has || isset($said[$company][$c]) || isset($said[$c][$company])) $others[] = $c;
        }
        $pairs = [];
        foreach ($others as $c) foreach ([[$company, $c], [$c, $company]] as [$a, $b]) {
            $under = $live->filter(fn (object $x) => $x instanceof Arrangement && (string) $x->provider_id === $a && (string) $x->receiver_id === $b)->values();
            $row = self::pair($a, $b, $under, $books, $said, $who, $open, $missing, $taxes, $from, $to, Arrangements::seesAmount($u));
            if ($row !== null) $pairs[] = $row;
        }

        return ['notes' => $notes, 'pairs' => $pairs, 'taxes' => $taxes];
    }

    /**
     * ما في دفترٍ واحدٍ عن كلِّ شركةٍ أخرى، بسؤالٍ واحدٍ لكلِّ حسابِ أودو.
     *
     * @param  array<string, array<string, list<int>>>  $who
     * @return array<string, array{income: BigDecimal, expense: BigDecimal, owed: BigDecimal}>
     */
    private static function by(Books $b, array $who, string $from, string $to): array
    {
        $out = [];
        $one = Ledger::exactly('l.debit - l.credit');
        foreach ($b->sources as $s) {
            $is = [];
            foreach ($who as $c => $of) foreach ($of[(string) $s->connection_id] ?? [] as $p) $is[$p][] = $c;
            foreach (array_chunk(array_keys($is), 500) as $some) {
                foreach (Ledger::posted($s)->whereIn('l.partner_odoo_id', $some)->where('l.entry_day', '<', Ledger::after($to))->groupBy('l.partner_odoo_id', 'l.account_odoo_id')->orderBy('l.partner_odoo_id')->orderBy('l.account_odoo_id')
                    ->selectRaw("l.partner_odoo_id as partner, l.account_odoo_id as account, sum({$one}) as closing, sum(case when l.entry_day >= ? then {$one} end) as movement", [$from])->get() as $r) {
                    $kind = $b->ledger->kindOf($s->id . ':' . (int) $r->account);
                    $place = AccountKinds::place($kind);
                    foreach ($is[(int) $r->partner] as $c) {
                        $x = $out[$c] ?? ['income' => BigDecimal::zero(), 'expense' => BigDecimal::zero(), 'owed' => BigDecimal::zero()];
                        // الذممُ وحدَها: أرصدةُ البنوك والضريبة لها حجبُها
                        if (in_array($kind, [AccountKinds::RECEIVABLE, AccountKinds::PAYABLE], true)) $x['owed'] = $x['owed']->plus(Ledger::decimal($r->closing));
                        elseif ($place === 'income') $x['income'] = $x['income']->minus(Ledger::decimal($r->movement ?? 0));
                        elseif (AccountKinds::isResult($kind)) $x['expense'] = $x['expense']->plus(Ledger::decimal($r->movement ?? 0));
                        $out[$c] = $x;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, Arrangement>  $under
     * @param  array<string, Books>  $books
     * @param  array<string, array<string, array{income: BigDecimal, expense: BigDecimal, owed: BigDecimal}>>  $said
     * @param  array<string, array<string, list<int>>>  $who
     * @param  list<string>  $open
     * @param  array<string, string>  $missing
     * @param  bool  $taxes  الذمّةُ فيها الضريبة: من حُجبت عنه طرح الإيرادَ منها فعرفها، فلا يُعرض له الرصيدُ ولا فرقُه ولا لمن هو
     * @return array<string, mixed>|null
     */
    private static function pair(string $a, string $b, Collection $under, array $books, array $said, array $who, array $open, array $missing, bool $taxes, string $from, string $to, bool $amounts): ?array
    {
        $side = function (string $mine, string $other, string $what) use ($books, $said, $who, $open, $missing, $taxes): array {
            $why = match (true) {
                ! in_array($mine, $open, true) => 'لا تُقرأ دفاترُها لك',
                $what === 'owed' && ! $taxes => 'فيه ضريبةٌ محجوبةٌ عن دورك',
                isset($missing[$mine]) => $missing[$mine],
                ! isset($books[$mine]) => 'دفترُها لا يُقرأ الآن',
                array_intersect_key($who[$other], $books[$mine]->sources->keyBy('connection_id')->all()) === [] => 'لم تُعرف جهةُ اتصال الأخرى في دفترها',
                default => null,
            };
            $v = $why === null ? ($said[$mine][$other][$what] ?? BigDecimal::zero()) : null;

            return ['amount' => $v, 'currency' => $why === null ? $books[$mine]->currency : null, 'why' => $why];
        };
        [$in, $out] = [$side($a, $b, 'income'), $side($b, $a, 'expense')];
        [$owed, $owes] = [$side($a, $b, 'owed'), $side($b, $a, 'owed')];
        $quiet = fn (array $x) => $x['amount'] === null || $x['amount']->isZero();
        // الرصيدُ لمن له: يُذكر في صفِّ المقدِّم وحدَه
        $hers = $owed['amount']?->isPositive() || $owes['amount']?->isNegative();
        if ($under->isEmpty() && $quiet($in) && $quiet($out) && ! $hers) return null;
        $gap = fn (array $x, array $y, bool $opposite) => $x['amount'] === null || $y['amount'] === null || $x['currency'] !== $y['currency'] ? null : $x['amount']->plus($opposite ? $y['amount'] : $y['amount']->negated());
        $says = [];
        if ($under->isEmpty()) $says[] = ['bad', 'تعاملٌ في الدفاتر بلا اتفاقٍ مكتوب'];
        elseif ($in['amount'] !== null && $out['amount'] !== null && $quiet($in) && $quiet($out)) $says[] = ['note', 'اتفاقٌ لا أثرَ له في إيراد الدفترين في هذه الفترة'];
        $diff = $gap($in, $out, false);
        if ($diff !== null && ! $diff->isZero()) $says[] = ['bad', 'الدفتران لا يتّفقان: الفرق ' . self::say($diff->abs(), (string) $in['currency'])];
        if ($in['currency'] !== null && $out['currency'] !== null && $in['currency'] !== $out['currency']) $says[] = ['note', 'الدفتران بعملتين، فلا يُطرح أحدُهما من الآخر'];
        if ($amounts && ($e = self::expected($under, $from, $to)) !== null && $in['amount'] !== null) {
            if (is_string($e)) $says[] = ['note', $e];
            elseif ($e['currency'] !== $in['currency']) $says[] = ['note', 'مبلغُ الاتفاق بعملةٍ غيرِ عملة الدفتر، فلا يُقارن'];
            elseif (! $e['amount']->isEqualTo($in['amount'])) $says[] = ['bad', 'المتّفقُ عليه للفترة ' . self::say($e['amount'], $e['currency']) . '، وفي دفتر من يقدّم ' . self::say($in['amount'], $e['currency'])];
            else $says[] = ['ok', 'إيرادُ من يقدّم هو المتّفقُ عليه للفترة'];
        }
        $owedGap = $gap($owed, $owes, true);
        if ($hers && $owedGap !== null && ! $owedGap->isZero()) $says[] = ['bad', 'رصيدُ كلٍّ منهما عند الأخرى لا يتّفق: الفرق ' . self::say($owedGap->abs(), (string) $owed['currency'])];

        return ['provider' => $a, 'receiver' => $b, 'arrangements' => $under->pluck('title', 'id')->all(), 'income' => $in, 'expense' => $out, 'owed' => $hers ? $owed : null, 'says' => $says];
    }

    /**
     * المتّفقُ عليه للفترة، أو لماذا لا يُحسب. ولا شيءَ يُقال إن لم يُكتب مبلغ.
     *
     * @param  Collection<int, Arrangement>  $under
     * @return array{amount: BigDecimal, currency: string}|string|null
     */
    private static function expected(Collection $under, string $from, string $to): array|string|null
    {
        if ($under->isEmpty() || $under->every(fn (object $x) => $x->amount === null)) return null;
        $sum = BigDecimal::zero();
        $currency = null;
        foreach ($under as $x) {
            if (! $x instanceof Arrangement) continue;
            if ($x->amount === null || $x->kind === 'loan') return 'من الاتفاقات ما لا مبلغَ دوريَّ له، فلا يُقارن إيرادُ الفترة به';
            $months = $x->per === 'once' ? null : self::months(max($from, $x->from()), min($to, $x->to() ?? $to));
            if ($months === null || ($x->per === 'year' && $months !== 12)) return 'مدّةُ الاتفاق في هذه الفترة لا تقع على ' . ($x->per === 'year' ? 'سنةٍ كاملة' : 'أشهرٍ كاملة') . '، فلا يُقارن';
            if ($currency !== null && $currency !== $x->currency) return 'الاتفاقاتُ بعملتين، فلا تُجمع';
            $currency = (string) $x->currency;
            $sum = $sum->plus(BigDecimal::of($x->amount)->multipliedBy($x->per === 'year' ? 1 : $months));
        }

        return $currency === null ? null : ['amount' => $sum, 'currency' => $currency];
    }

    /** أشهرٌ كاملة، أو null */
    private static function months(string $from, string $to): ?int
    {
        [$a, $b] = [CarbonImmutable::parse($from), CarbonImmutable::parse($to)];
        if ($a->day !== 1 || ! $b->isSameDay($b->endOfMonth())) return null;

        return ($b->year - $a->year) * 12 + $b->month - $a->month + 1;
    }

    public static function say(BigDecimal $v, string $currency): string
    {
        return Statement::money((string) $v->toScale(CurrencyCode::decimals($currency), RoundingMode::HALF_UP)) . ' ' . CurrencyCode::label($currency);
    }
}
