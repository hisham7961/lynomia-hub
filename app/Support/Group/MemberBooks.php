<?php

namespace App\Support\Group;

use App\Support\Finance\Closing\PeriodLock;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Sources\MirrorFreshness;
use Brick\Math\BigDecimal;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/Working/{CompanyFigures,Coverage}.php
 *
 * **دفترُ عضوٍ في فترة، وكلُّ ما يمنع أن يدخل القوائم.** لا يُقرأ بعضُه بصمت: ما نقص منه يُسمّى فتبقى قوائمُ المجموعة ناقصة.
 * بلا مستخدم: من يعرض ناتجَه يسأل قبلَه `Statement::denied`.
 */
final class MemberBooks
{
    public const UNBALANCED = 'دفترُها غيرُ متوازن: مدينُه لا يساوي دائنَه';

    /** @var list<string> لماذا لا تدخل دفاترُها */
    public array $stops = [];

    /** لماذا لا يُعرف رقمٌ من دفترها أصلاً: لم يصل كلُّه. وما لم يُقفل بعدُ أو لم يتوازن يُقرأ ويُقال */
    public ?string $missing = null;

    /** @var array<string, array{code: ?string, name: string, kind: ?string, opening: BigDecimal, movement: BigDecimal}> */
    public array $accounts = [];

    public readonly Books $books;

    public readonly ?string $closed;

    public function __construct(public readonly string $companyId, public readonly string $from, public readonly string $to)
    {
        $this->books = $b = Books::forCompany($companyId);
        $this->closed = PeriodLock::through($companyId);
        $range = DateRange::of($from, $to, 'days');
        $w = $b->during(Books::AREA, $range);
        if ($w->stop !== null) {
            $this->stops[] = $this->missing = Unavailable::text($w->stop, $w->detail);

            return;
        }
        if (! $w->whole) $this->stops[] = 'المستوردُ من دفترها لا يصل إلى آخر الفترة';
        if ($w->held > 0) $this->stops[] = 'في دفترها صفوفٌ وصلت ولم تُحفظ بعد';
        if (MirrorFreshness::for($b->sources, Books::AREA)['unmatched'] !== null) $this->stops[] = 'رُفضت مطابقةُ دفترها بما في أودو';
        $this->missing = $this->stops[0] ?? null;
        if ($this->closed === null || $this->closed < $to) $this->stops[] = $this->closed === null ? 'دفاترُها لم تُقفل بعد' : "دفاترُها مقفلةٌ حتى {$this->closed} وحدَه";
        $sum = BigDecimal::zero();
        foreach ($b->ledger->accounts($from, $to) as $a) {
            if ($a->isEmpty()) continue;
            $this->accounts[$a->key] = ['code' => $a->code, 'name' => $a->name, 'kind' => $a->kind, 'opening' => $a->opening, 'movement' => $a->movement()];
            if ($a->kind !== AccountKinds::OFF_BALANCE) $sum = $sum->plus($a->closing());
        }
        if (! $sum->isZero()) $this->stops[] = self::UNBALANCED;
        if (collect(Statements::profit($b, $range)['gaps'])->contains(fn (array $g) => $g['code'] === 'closing_entry' && str_contains((string) $g['text'], 'هذه الفترة'))) $this->stops[] = 'في دفترها قيدٌ نقل نتيجةَ الفترة إلى حقوق الملكيّة، فإيرادُها ومصروفُها فيه ناقصان';
    }

    public function currency(): ?string
    {
        return $this->books->stop === null ? $this->books->currency : null;
    }

    /** بصمةُ ما قُرئ: تتبدّل بتبدّل أيّ حسابٍ فيها */
    public function print(): string
    {
        $rows = array_map(fn (array $a) => [$a['kind'], self::plain($a['opening']), self::plain($a['movement'])], $this->accounts);
        ksort($rows);

        return hash('sha256', (string) json_encode([$this->currency(), $rows], JSON_THROW_ON_ERROR));
    }

    public static function plain(BigDecimal $v): string
    {
        return (string) $v->toScale(6);
    }

    /**
     * ما كُسب وصُرف شهراً شهراً، لتبقى لكلِّ شهرٍ ترجمتُه. و`$cuts` أيّامٌ تُقطع عندها: القطعةُ صفرٌ قبل أوّلها، وواحدٌ منه إلى الثاني…
     *
     * @param  list<string>  $keys  حساباتُ الإيراد والمصروف
     * @param  list<string>  $cuts  بترتيبها
     * @return list<array{key: string, month: string, piece: int, amount: BigDecimal}>
     */
    public function results(array $keys, array $cuts): array
    {
        $out = $ids = [];
        foreach ($keys as $key) {
            [$source, $id] = explode(':', $key, 2);
            $ids[$source][] = (int) $id;
        }
        $piece = 'case ' . implode(' ', array_map(fn (int $n) => 'when l.entry_day < ? then ' . $n, array_keys($cuts))) . ' else ' . count($cuts) . ' end';
        $one = Ledger::exactly('l.debit - l.credit');
        foreach ($this->books->sources as $s) {
            if (! isset($ids[(string) $s->id])) continue;
            // سطرٌ بلا حسابٍ رقمُه صفر
            $of = fn ($q) => $q->whereIn('l.account_odoo_id', $ids[(string) $s->id])->when(in_array(0, $ids[(string) $s->id], true), fn ($w) => $w->orWhereNull('l.account_odoo_id'));
            foreach (Ledger::posted($s)->where($of)->where('l.entry_day', '<', Ledger::after($this->to))->selectRaw("l.account_odoo_id as account, substr(l.entry_day, 1, 7) as ym, {$piece} as piece, sum({$one}) as amount", $cuts)
                ->groupBy('account', 'ym', 'piece')->orderBy('ym')->orderBy('piece')->orderBy('account')->get() as $r) {
                $out[] = ['key' => $s->id . ':' . (int) $r->account, 'month' => (string) $r->ym, 'piece' => (int) $r->piece, 'amount' => Ledger::decimal($r->amount)];
            }
        }

        return $out;
    }

    /**
     * ما بينها وبين جهاتِ اتصالٍ بعينها: رصيدُ آخر الفترة، وما تحرّك فيها من `$since` شهراً شهراً.
     *
     * @param  array<string, list<int>>  $partners  حسابُ أودو ⇒ أرقامُ الجهات
     * @return array<string, array{kind: ?string, closing: BigDecimal, months: array<string, BigDecimal>}> الحسابُ ⇒ مبالغُه
     */
    public function with(array $partners, string $since): array
    {
        $out = [];
        $one = Ledger::exactly('l.debit - l.credit');
        foreach ($this->books->sources as $s) {
            $ids = $partners[(string) $s->connection_id] ?? [];
            if ($ids === []) continue;
            foreach (Ledger::posted($s)->where('l.connection_id', $s->connection_id)->whereIn('l.partner_odoo_id', $ids)->where('l.entry_day', '<', Ledger::after($this->to))->groupBy('account', 'ym')->orderBy('account')->orderBy('ym')
                ->selectRaw("l.account_odoo_id as account, substr(l.entry_day, 1, 7) as ym, sum({$one}) as closing, sum(case when l.entry_day >= ? then {$one} end) as movement", [$since])->get() as $r) {
                $key = $s->id . ':' . (int) $r->account;
                $out[$key] ??= ['kind' => $this->books->ledger->kindOf($key), 'closing' => BigDecimal::zero(), 'months' => []];
                $out[$key]['closing'] = $out[$key]['closing']->plus(Ledger::decimal($r->closing));
                if ((string) $r->ym >= substr($since, 0, 7)) $out[$key]['months'][(string) $r->ym] = Ledger::decimal($r->movement);
            }
        }

        return $out;
    }
}
