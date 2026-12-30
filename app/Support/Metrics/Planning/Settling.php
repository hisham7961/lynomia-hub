<?php

namespace App\Support\Metrics\Planning;

use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **متى تُسدَّد الفاتورةُ فعلاً** — من تسويات آخر سنتين، لا من شرط الدفع.
 *
 * السدادُ يومُ آخرِ تسويةٍ أغلقت السطر. وما أُغلق كلُّه بإشعارٍ دائنٍ لم يُدفع فلا يدخل. والفاتورةُ المفتوحةُ تدخل بما مضى عليها: لو
 * أُسقطت لبدا العميلُ الذي لا يدفع سريعَ السداد. فالسؤالُ دائماً: من بلغ تأخّرُه هذا الحدَّ، كم انتظر بعده؟
 *
 * وللطرف عادتُه متى سدّد خمسَ فواتير، وإلا فعادةُ الشركة متى بلغت عشراً، وإلا فلا يُقدَّر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Receivables/PaymentBehaviour.php (وهناك المسدَّدُ وحدَه)
 */
final class Settling
{
    public const PARTY_MIN = 5;
    public const COMPANY_MIN = 10;

    private const LOOK_BACK_DAYS = 730;
    private const KEEP_MINUTES = 60;

    /** @var array<string, list<array{0: int, 1: float}>> المفتاحُ ⇒ [يومٌ، نسبةُ من لم يُسدّد حتى نهايته] */
    private array $curves = [];

    /**
     * @param  array<string, array<int, int>>  $paid  المفتاحُ ⇒ التأخّرُ ⇒ كم سُدّد عنده. و`''` الشركةُ كلُّها، و`age` من يوم الفاتورة لا من استحقاقها
     * @param  array<string, array<int, int>>  $open
     */
    public function __construct(private readonly array $paid, private readonly array $open)
    {
    }

    /** @param list<array{key: string, entry: string, due: string}> $lines السطورُ المفتوحةُ الموجبة */
    public static function read(Books $b, string $side, string $asOf, array $lines): self
    {
        $paid = $open = [];
        foreach ($b->ledger->sources as $s) {
            $accounts = $b->ledger->idsOf($s, [Aging::SIDES[$side]]);
            if ($accounts === []) continue;
            [$own, $other, $up] = $side === 'receivable' ? ['debit_line_odoo_id', 'credit_line_odoo_id', 'debit'] : ['credit_line_odoo_id', 'debit_line_odoo_id', 'credit'];
            $from = CarbonImmutable::parse($asOf, 'UTC')->subDays(self::LOOK_BACK_DAYS)->toDateString();
            $amount = Ledger::exactly('r.amount');
            $whole = Ledger::exactly("l.{$up}");
            $matched = fn () => DB::table('odoo_reconciles as r')->where('r.connection_id', $s->connection_id)->whereNull('r.removed_at')->where('r.day', '<', Ledger::after($asOf))->groupBy("r.{$own}");
            // الإشعاراتُ تُبلغ بفهرسها، فلا يُقرأ صفُّ كلِّ دفعةٍ ليُعرف نوعُها
            $credited = $matched()->join('odoo_ledger_lines as c', fn ($j) => $j->on('c.connection_id', '=', 'r.connection_id')->on('c.odoo_id', '=', "r.{$other}"))->whereIn('c.move_type', ['out_refund', 'in_refund'])
                ->selectRaw("r.{$own} as line, sum({$amount}) as amount");
            $q = Ledger::posted($s)->whereIn('l.account_odoo_id', $accounts)->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($asOf))->where("l.{$up}", '>', 0)
                ->joinSub($matched()->selectRaw("r.{$own} as line, sum({$amount}) as amount, max(r.day) as paid_on"), 'p', 'p.line', '=', 'l.odoo_id')
                ->leftJoinSub($credited, 'f', 'f.line', '=', 'l.odoo_id')
                ->whereRaw("p.amount >= {$whole}")->whereRaw('p.amount > coalesce(f.amount, 0)')
                ->groupByRaw('l.partner_odoo_id, l.entry_day, coalesce(l.due_day, l.entry_day), p.paid_on')->orderBy('l.partner_odoo_id')->orderBy('l.entry_day')->orderByRaw('coalesce(l.due_day, l.entry_day)')->orderBy('p.paid_on')
                ->selectRaw('l.partner_odoo_id as partner, l.entry_day as entry_on, coalesce(l.due_day, l.entry_day) as due_on, p.paid_on as paid_on, count(*) as n');
            $key = 'planning:settling:' . sha1(implode('|', [$s->id, $side, $asOf, (string) $b->at('aging', $asOf)->through, implode(',', $accounts),
                DB::table('odoo_reconciles')->where('connection_id', $s->connection_id)->where('odoo_company_id', $s->id)->whereNull('removed_at')->count()]));
            // المحفوظُ أعدادٌ وأيّامٌ مجموعة، لا صفٌّ لكلِّ فاتورة
            $sums = Cache::remember($key, now()->addMinutes(self::KEEP_MINUTES), function () use ($q) {
                $out = ['late' => [], 'age' => []];
                foreach ($q->get() as $r) {
                    $p = (int) $r->partner;
                    $late = self::days((string) $r->due_on, (string) $r->paid_on);
                    $age = max(0, self::days((string) $r->entry_on, (string) $r->paid_on));
                    $out['late'][$p][$late] = ($out['late'][$p][$late] ?? 0) + (int) $r->n;
                    $out['age'][$age] = ($out['age'][$age] ?? 0) + (int) $r->n;
                }

                return $out;
            });
            foreach ($sums['late'] as $p => $by) foreach ($by as $late => $n) foreach (['', "{$s->id}:{$p}"] as $k) $paid[$k][$late] = ($paid[$k][$late] ?? 0) + $n;
            foreach ($sums['age'] as $age => $n) $paid['age'][$age] = ($paid['age'][$age] ?? 0) + $n;
        }
        foreach ($lines as $l) {
            $late = self::days($l['due'], $asOf);
            foreach (['', $l['key']] as $k) $open[$k][$late] = ($open[$k][$late] ?? 0) + 1;
            $age = max(0, self::days($l['entry'], $asOf));
            $open['age'][$age] = ($open['age'][$age] ?? 0) + 1;
        }

        return new self($paid, $open);
    }

    public function settled(string $key = ''): int
    {
        return array_sum($this->paid[$key] ?? []);
    }

    public function isMeasured(): bool
    {
        return $this->settled() >= self::COMPANY_MIN;
    }

    /**
     * كم يوماً آخر ينتظر من بلغ تأخّرُه `$late` حتى يُسدّد نصفُهم (أو ربعُهم، أو ثلاثةُ أرباعهم). null = لا يُقدَّر: إمّا لا عادةَ
     * مقيسة، وإمّا لم يُسدَّد من قبلُ ما بلغ هذا التأخّر.
     */
    public function wait(string $party, int $late, int $percent = 50): ?int
    {
        foreach ($this->settled($party) >= self::PARTY_MIN ? [$party, ''] : [''] as $key) {
            if ($key === '' && ! $this->isMeasured()) return null;
            if (($t = $this->after($key, $late, $percent)) !== null) return $t - $late;
        }

        return null;
    }

    /** من يوم الفاتورة إلى سدادها، لفاتورةٍ لم تصدر بعد */
    public function lag(int $percent = 50): ?int
    {
        return $this->isMeasured() ? $this->after('age', -1, $percent) : null;
    }

    private function after(string $key, int $at, int $percent): ?int
    {
        $curve = $this->curve($key);
        $now = 1.0;
        foreach ($curve as [$t, $left]) {
            if ($t > $at) break;
            $now = $left;
        }
        foreach ($curve as [$t, $left]) if ($t > $at && $left <= $now * (1 - $percent / 100) + 1e-9) return $t;

        return null;
    }

    /** نسبةُ من لم يُسدّد حتى نهاية كلِّ يومٍ من التأخّر، والمفتوحُ يُحسب بين المنتظرين إلى ما بلغه (Kaplan–Meier) @return list<array{0: int, 1: float}> */
    private function curve(string $key): array
    {
        return $this->curves[$key] ??= (function () use ($key) {
            $paid = $this->paid[$key] ?? [];
            $open = $this->open[$key] ?? [];
            $waiting = array_sum($paid) + array_sum($open);
            $days = array_keys($paid + $open);
            sort($days);
            $left = 1.0;
            $out = [];
            foreach ($days as $d) {
                if (isset($paid[$d])) $out[] = [$d, $left *= 1 - $paid[$d] / $waiting];
                $waiting -= ($paid[$d] ?? 0) + ($open[$d] ?? 0);
            }

            return $out;
        })();
    }

    public static function days(string $from, string $to): int
    {
        return (int) round((strtotime(substr($to, 0, 10) . ' UTC') - strtotime(substr($from, 0, 10) . ' UTC')) / 86400);
    }

    /** كم مرّةً يخرج مصروفٌ شهريٌّ يبدأ من الغد حتى نهاية هذا الشهر؟ */
    public static function monthsUntil(string $day, string $lastMonth): int
    {
        $first = CarbonImmutable::parse($day, 'UTC')->addDay();
        for ($n = 0; $first->addMonthsNoOverflow($n)->format('Y-m') <= $lastMonth; $n++);

        return $n;
    }
}
