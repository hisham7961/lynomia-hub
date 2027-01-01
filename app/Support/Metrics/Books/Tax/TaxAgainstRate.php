<?php

namespace App\Support\Metrics\Books\Tax;

use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncCursor;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Choices\Confirmed;
use App\Support\Metrics\Books\Choices\TaxKinds;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\DateRange;
use App\Support\Money\CurrencyCode;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * **ما سُجّل لكلِّ ضريبة بجانب ما تقوله نسبتُها** — المسجَّلُ من سطور الدفتر، والأساسُ ما كتبه أودو على السطر نفسِه، والنسبةُ نسبتُها
 * في أودو اليوم. الفرقُ يُعرض ولا يُصحَّح، ولا يُعدّ خطأً: نسبةٌ تبدّلت بعد الفاتورة تُحدثه.
 *
 * ولا يُقابَل ما لا يثبت: المبلغُ الثابت، ومجموعةُ الضرائب، والتكليفُ العكسيّ (سطراه يتقاصّان)، وما لم يقل أودو أساسَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Tax/TaxRate.php
 */
final class TaxAgainstRate
{
    /** أساسُ الضريبة يُقرأ مع نسخة الدفتر هذه */
    private const SINCE_VERSION = 3;

    /** @return array<string, array{recorded: string, count: int, expected: ?string, difference: ?string, off: int, why: ?string}>|null «شركةُ المصدر:الرقم» ⇒ ما سُجّل. null = لا يُقرأ */
    public static function of(Books $b, DateRange $range): ?array
    {
        $w = $b->during('books', $range);
        if (! $b->taxes || $w->stop !== null || ! RecordedTax::read($b)) return null;
        $said = Confirmed::of($b, TaxKinds::class);
        $taxes = Confirmed::subjects($b, TaxKinds::class);
        $unit = BigDecimal::ofUnscaledValue(1, CurrencyCode::decimals($b->currency));
        $out = [];
        foreach ($b->ledger->sources as $s) {
            $based = self::based($s);
            foreach (self::moves($s, $w->range->from(), $w->range->to()) as $r) {
                $key = "{$s->id}:{$r->tax}";
                $out[$key] ??= ['recorded' => BigDecimal::zero(), 'count' => 0, 'expected' => BigDecimal::zero(), 'against' => BigDecimal::zero(), 'off' => 0, 'why' => self::why($taxes[$key] ?? null, (string) ($said[$key]->choice ?? ''), $based)];
                $amount = Ledger::decimal($r->amount);
                if ((string) $r->side === 'purchase') $amount = $amount->negated();
                $out[$key]['recorded'] = $out[$key]['recorded']->plus($amount);
                $out[$key]['count']++;
                if ($out[$key]['why'] !== null) continue;
                if ((int) $r->untold > 0) {
                    $out[$key]['why'] = 'لم يكتب أودو أساسَها على كلِّ سطورها';
                    continue;
                }
                $should = self::due(Ledger::decimal($r->base)->abs(), $taxes[$key], $unit->getScale());
                $diff = $amount->abs()->minus($should)->abs();
                $out[$key]['expected'] = $out[$key]['expected']->plus($amount->isNegative() ? $should->negated() : $should);
                $out[$key]['against'] = $out[$key]['against']->plus($amount);
                // أودو يقرّب كلَّ بندٍ وحدَه: نصفُ أصغر وحدةٍ لكلِّ سطرٍ في القيد، ولا أقلَّ من وحدة
                $slack = $unit->multipliedBy(max(1, intdiv((int) $r->lines + 1, 2)));
                if ($diff->isGreaterThan($slack)) $out[$key]['off']++;
            }
        }

        return array_map(fn (array $x) => ['recorded' => $b->text($x['recorded']), 'count' => $x['count'], 'expected' => $x['why'] === null ? $b->text($x['expected']) : null,
            'difference' => $x['why'] === null ? $b->text($x['against']->minus($x['expected'])) : null, 'off' => $x['why'] === null ? $x['off'] : 0, 'why' => $x['why']], $out);
    }

    /** مجموعُ المسجَّل لكلِّ تصنيفٍ معتمد، وما لم يُصنَّف وحدَه @param array<string, array<string, mixed>> $of من `of` @return array<string, string> */
    public static function byKind(Books $b, array $of): array
    {
        $said = Confirmed::of($b, TaxKinds::class);
        $sum = [];
        foreach ($of as $key => $x) {
            $kind = (string) ($said[$key]->choice ?? Confirmed::NONE);
            $sum[$kind] = ($sum[$kind] ?? BigDecimal::zero())->plus($x['recorded']);
        }

        return array_map(fn (BigDecimal $v) => $b->text($v), $sum);
    }

    private static function why(?object $tax, string $kind, bool $based): ?string
    {
        return match (true) {
            $tax === null => 'حُذفت من أودو أو لم تُستورد، فلا تُعرف نسبتُها',
            $kind === 'reverse_charge' => 'تكليفٌ عكسيّ: سطراه يتقاصّان',
            in_array($tax->side ?? null, ['sale', 'purchase'], true) === false => 'لا جانبَ لها في أودو',
            TaxKinds::proven($tax) === TaxKinds::RATED, TaxKinds::proven($tax) === TaxKinds::ZERO => $based ? null : 'لم يُعَد استيرادُ الدفتر بأساس الضريبة بعد',
            default => 'بلا نسبة في أودو: ' . TaxKinds::SAID[TaxKinds::proven($tax)],
        };
    }

    /** ‏`division` نسبةٌ من السعر شاملاً الضريبة: ١٠٪ منه هي ١١٫١١٪ من الأساس */
    private static function due(BigDecimal $base, object $tax, int $scale): BigDecimal
    {
        $rate = BigDecimal::of((string) $tax->rate);
        $of = $tax->shape === 'division' ? BigDecimal::of(100)->minus($rate) : BigDecimal::of(100);

        return $of->isPositive() ? $base->multipliedBy($rate)->dividedBy($of, $scale, RoundingMode::HALF_UP) : BigDecimal::zero();
    }

    private static function based(OdooCompany $s): bool
    {
        if (! hub_has_col('odoo_ledger_lines', 'tax_base')) return false;

        $c = OdooSyncCursor::query()->where('connection_id', $s->connection_id)->whereIn('entity', ['ledger@' . $s->odoo_id, 'ledger'])->orderByDesc('entity')->first();

        return $c instanceof OdooSyncCursor && $c->readAt(self::SINCE_VERSION);
    }

    /**
     * ضريبةٌ في قيد: مجموعُ سطورها، وأساسُها. والضريبةُ الموزَّعةُ على حصصٍ تحمل كلُّ حصّةٍ منها الأساسَ كلَّه، فيؤخذ أكبرُها لا مجموعُها.
     *
     * @return iterable<object>
     */
    private static function moves(OdooCompany $s, string $from, string $to): iterable
    {
        $has = hub_has_col('odoo_ledger_lines', 'tax_base');
        $side = "case when l.move_type like 'out_%' then 'sale' when l.move_type like 'in_%' then 'purchase' else 'other' end";
        $share = Ledger::posted($s)->whereNotNull('l.tax_odoo_id')->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($to))->whereRaw("{$side} <> 'other'")
            ->groupByRaw('l.tax_odoo_id, l.move_odoo_id, l.move_type' . ($has ? ', l.tax_share_odoo_id' : ''))
            ->selectRaw("l.tax_odoo_id as tax, l.move_odoo_id as move, l.move_type as type, {$side} as side, sum(" . Ledger::exactly('l.credit - l.debit') . ') as amount, count(*) as n, '
                . ($has ? 'sum(' . Ledger::exactly('l.tax_base') . ') as base, sum(case when l.tax_base is null then 1 else 0 end) as untold' : '0 as base, 1 as untold'));
        $whole = DB::query()->fromSub($share, 'p')->groupByRaw('p.tax, p.move, p.type, p.side')->orderBy('p.tax')->orderBy('p.move')
            ->selectRaw('p.tax, p.move, p.side, sum(p.amount) as amount, max(abs(p.base)) as base, sum(p.untold) as untold');
        $lines = Ledger::posted($s)->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($to))->whereIn('l.move_odoo_id', fn ($q) => $q->fromSub($share, 'm')->select('m.move'))->groupBy('l.move_odoo_id')
            ->selectRaw('l.move_odoo_id as move, count(*) as n')->pluck('n', 'move');
        foreach ($whole->cursor() as $r) yield (object) ((array) $r + ['lines' => (int) ($lines[$r->move] ?? 1)]);
    }
}
