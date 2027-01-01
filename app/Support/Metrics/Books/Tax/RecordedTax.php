<?php

namespace App\Support\Metrics\Books\Tax;

use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncCursor;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * **الضريبةُ كما سُجّلت في الدفاتر، بمجموعاتها** — مجموعُ سطور الضريبة التي رحّلها أودو. لا تُطبَّق نسبة، ولا يُقال ما
 * يطلبه القانون: هذا ما كُتب. ومستندٌ تخالف ضريبتُه سطورَه يُسمّى بفرقه، ولا يُصحَّح هنا ولا هناك.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Reporting/Statements/RecordedTax.php و Domain/Tax/TaxConsistency.php
 */
final class RecordedTax
{
    public const FEATURE = 'books.recorded_tax';

    /** نسخةُ قراءة الدفتر التي جاءت فيها حقولُ الضريبة */
    private const SINCE_VERSION = 2;
    public const SHEET = 'recorded_tax';
    public const NAMED = 20;
    /** بادئةُ القسم في رابط سطوره */
    public const OPEN = 'tax:';

    private const SIDE = "case when l.move_type like 'out_%' then 'sale' when l.move_type like 'in_%' then 'purchase' else 'other' end";

    /** الجانبُ ⇒ [عنوانُه، مجموعُه] */
    private const SIDES = [
        'sale' => ['ضريبةُ المبيعات المسجَّلة', 'مجموعُ ضريبة المبيعات المسجَّلة'],
        'purchase' => ['ضريبةُ المشتريات المسجَّلة', 'مجموعُ ضريبة المشتريات المسجَّلة'],
        'other' => ['سطورُ ضريبةٍ في قيودٍ أخرى', 'مجموعُها، دائنٌ ناقص مدين'],
    ];

    public static function on(Books $b): bool
    {
        return $b->taxes && CompanyFeatures::onlyEnabled(self::FEATURE, [$b->companyId]) !== [];
    }

    /** @return array<string, mixed> بشكل `Statements` نفسِه */
    public static function of(Books $b, DateRange $range): array
    {
        if (! self::on($b)) throw new \InvalidArgumentException('الضريبةُ المسجَّلةُ ليست لهذا القارئ في هذه الشركة');   // الأبوابُ تسأل قبلُ
        $w = $b->during('books', $range);
        $out = $b->frame(self::SHEET, $w) + ['columns' => ['amount' => 'المبلغ'], 'figures' => null, 'gaps' => [], 'lines' => []];
        if ($w->stop !== null) return $out;
        if (! self::read($b)) return ['state' => Unavailable::NEVER_SYNCED, 'reason' => 'لم يُعَد استيرادُ الدفتر بأسماء الضرائب بعد، فالرقمُ مجهولٌ لا صفر'] + $out;

        if (! self::named($b)) return ['state' => Unavailable::NEVER_SYNCED, 'reason' => 'على الفواتير ضريبة، ولم يُرسل أودو اسمَها على سطور الدفتر. الرقمُ مجهولٌ لا صفر'] + $out;

        [$from, $to] = [$w->range->from(), $w->range->to()];
        /** @var array<string, array<string, array{0: BigDecimal, 1: int}>> $by */
        $by = [];
        foreach ($b->ledger->sources as $s) {
            $side = self::SIDE;
            // المجموعةُ برقمها في حسابها، واسمُها يُعرض: مجموعتان باسمٍ واحدٍ في اتصالَين سطرٌ واحد
            foreach (self::taxed($s)->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($to))->groupBy(DB::raw($side), 'l.tax_group_odoo_id')->orderBy('l.tax_group_odoo_id')
                ->selectRaw("{$side} as side, l.tax_group_odoo_id as grp, max(l.tax_group_name) as name, count(*) as n, sum(" . Ledger::exactly('l.credit - l.debit') . ') as amount')->get() as $r) {
                $v = Ledger::decimal($r->amount);
                $name = $r->grp === null ? '' : (string) ($r->name ?? "مجموعة {$r->grp}");
                [$had, $n] = $by[(string) $r->side][$name] ?? [BigDecimal::zero(), 0];
                $by[(string) $r->side][$name] = [$had->plus($r->side === 'purchase' ? $v->negated() : $v), $n + (int) $r->n];
            }
        }

        $lines = $sum = [];
        foreach (self::SIDES as $side => [$heading, $total]) {
            $sum[$side] = BigDecimal::zero();
            if ($side === 'other' && ! isset($by[$side])) continue;
            $lines[] = self::line("heading:{$side}", 'heading', $heading);
            $of = $by[$side] ?? [];
            uksort($of, fn ($x, $y) => [$x === '', (string) $x] <=> [$y === '', (string) $y]);
            foreach ($of as $name => [$v, $n]) {
                $sum[$side] = $sum[$side]->plus($v);
                $lines[] = self::line("group:{$side}:" . self::mark((string) $name), 'account', $name === '' ? 'بلا مجموعةٍ في أودو' : (string) $name, $b->text($v), Counted::of($n, 'entry_line'), ['section' => self::OPEN . "{$side}:" . self::mark((string) $name), 'from' => $from, 'to' => $to]);
            }
            $lines[] = self::line("total:{$side}", 'total', $total, $b->text($sum[$side]), null, $of === [] ? null : ['section' => self::OPEN . $side, 'from' => $from, 'to' => $to]);
        }

        array_push($lines, ...self::left($b, $to));

        ['asked' => $asked, 'off' => $off, 'rows' => $rows] = self::differences($b, $from, $to);
        $gaps = [];
        if ($rows !== []) {
            $lines[] = self::line('heading:differs', 'heading', 'مستنداتٌ لا توافق ضريبتُها سطورَ قيدها');
            foreach ($rows as $r) $lines[] = ['amounts' => []] + self::line('doc:' . $r['id'], 'gap', $r['name'], null, $r['said']);   // مبلغاه بعملته في وصفه، لا في عمود عملة الدفاتر
            $gaps[] = ['code' => 'tax_differs', 'amount' => null, 'open' => null, 'text' => 'مستنداتٌ ضريبتُها غيرُ ما في سطور قيدها، عددُها ' . $off . ' من ' . $asked . '. تُصحَّح في أودو لا هنا.'];
        }

        return ['figures' => array_map(fn (BigDecimal $v) => $b->text($v), $sum) + ['documents' => $asked, 'differ' => $off], 'gaps' => $gaps, 'lines' => $lines] + $out;
    }

    /**
     * ما بقي في حسابات الضريبة في آخر يوم: ما سُجّل ناقصاً ما سُدّد أو قُوصّ، دائنٌ ناقص مدين. والحسابُ ما حمل سطرَ ضريبةٍ يوماً،
     * ورصيدُه كلُّه كما في الدفتر.
     *
     * @return list<array<string, mixed>>
     */
    private static function left(Books $b, string $to): array
    {
        if ($b->at('books', $to)->stop !== null) return [];
        if (! $b->cash) return [self::line('heading:left', 'heading', 'ما بقي في حسابات الضريبة محجوبٌ كرصيد البنوك')];
        $lines = [];
        $all = BigDecimal::zero();
        foreach ($b->ledger->sources as $s) {
            $of = self::taxed($s)->where('l.entry_day', '<', Ledger::after($to))->whereNotNull('l.account_odoo_id')->distinct()->pluck('l.account_odoo_id')->all();
            // ضريبةٌ مُحمَّلةٌ على مصروفٍ ليست ديناً: حساباتُ النتيجة لا رصيدَ يبقى فيها
            $of = array_values(array_filter($of, fn ($id) => ! AccountKinds::isResult($b->ledger->account((string) $s->id, (int) $id)['kind'])));
            foreach (Ledger::posted($s)->whereIn('l.account_odoo_id', $of)->where('l.entry_day', '<', Ledger::after($to))->groupBy('l.account_odoo_id')->orderBy('l.account_odoo_id')
                ->selectRaw('l.account_odoo_id as id, sum(' . Ledger::exactly('l.credit - l.debit') . ') as amount')->get() as $r) {
                $a = $b->ledger->account((string) $s->id, (int) $r->id);
                $all = $all->plus($v = Ledger::decimal($r->amount));
                $lines[] = ['code' => $a['code'] ?? null] + self::line("left:{$s->id}:{$r->id}", 'account', (string) $a['name'], $b->text($v), null, ['account' => "{$s->id}:{$r->id}", 'to' => $to]);
            }
        }

        return $lines === [] ? [] : [self::line('heading:left', 'heading', "ما بقي في حسابات الضريبة حتى {$to}"), ...$lines, self::line('total:left', 'total', 'مجموعُ ما بقي، والموجبُ علينا', $b->text($all))];
    }

    /** أقُرئت سطورُ الدفتر كلُّها بحقول الضريبة؟ إعادةُ قراءةٍ لم تنتهِ تعطي بعضَ الضريبة، وبعضُها رقمٌ كاذب */
    public static function read(Books $b): bool
    {
        if (! hub_has_col('odoo_ledger_lines', 'tax_odoo_id')) return false;
        foreach ($b->ledger->sources as $s) {
            $c = OdooSyncCursor::query()->where('connection_id', $s->connection_id)->whereIn('entity', ['ledger@' . $s->odoo_id, 'ledger'])->orderByDesc('entity')->first();
            if (! $c instanceof OdooSyncCursor || ! $c->readAt(self::SINCE_VERSION)) return false;
        }

        return true;
    }

    /** أتُعرف سطورُ الضريبة؟ قُرئت، وما عليه ضريبةٌ من الفواتير له سطرٌ باسمها */
    public static function named(Books $b): bool
    {
        if (! self::read($b)) return false;
        foreach ($b->ledger->sources as $s) {
            if (! self::taxed($s)->exists() && DB::table('odoo_invoices')->where('odoo_company_id', $s->id)->where('state', 'posted')->whereNull('removed_at')->where('amount_tax', '<>', 0)->exists()) return false;
        }

        return true;
    }

    private static function mark(string $group): string
    {
        return substr(sha1($group), 0, 12);
    }

    /**
     * سطورُ جانبٍ (`tax:sale`) أو مجموعةٍ فيه (`tax:sale:<علامة>`) بالشروط التي جمعتها.
     *
     * @throws \InvalidArgumentException لمفتاحٍ لا يُعرف، ولمن لا يرى الضريبةَ المسجَّلة
     */
    public static function narrow(Books $b, OdooCompany $s, Builder $q, string $section, string $from, string $to): void
    {
        [$side, $mark] = self::opened($b, $section);
        $q->whereNotNull('l.tax_odoo_id')->whereRaw(self::SIDE . ' = ?', [$side]);
        if ($mark === null) return;
        $of = self::taxed($s)->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($to))->whereRaw(self::SIDE . ' = ?', [$side])
            ->groupBy('l.tax_group_odoo_id')->orderBy('l.tax_group_odoo_id')->selectRaw('l.tax_group_odoo_id as grp, max(l.tax_group_name) as name')->get()
            ->filter(fn (object $r) => self::mark($r->grp === null ? '' : (string) ($r->name ?? "مجموعة {$r->grp}")) === $mark)->pluck('grp');
        $q->where(fn ($w) => $w->whereIn('l.tax_group_odoo_id', $of->filter(fn ($g) => $g !== null)->values()->all())->when($of->contains(null), fn ($n) => $n->orWhereNull('l.tax_group_odoo_id')));
    }

    /**
     * أوراء هذا الرابط ضريبةٌ تُعرف؟ قبل أن تُقرأ حقولُها، وبعد أن يتبدّل اسمُ المجموعة في أودو، مجموعُ سطوره مجهولٌ لا صفر.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function gone(Books $b, string $section, string $from, string $to): ?array
    {
        if (! self::named($b)) return [Unavailable::NEVER_SYNCED, 'لم يُعَد استيرادُ الدفتر بأسماء الضرائب بعد'];
        if (self::opened($b, $section)[1] === null) return null;
        foreach ($b->ledger->sources as $s) {
            $q = self::taxed($s)->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($to));
            self::narrow($b, $s, $q, $section, $from, $to);
            if ($q->exists()) return null;
        }

        return [Unavailable::LINK_STALE, 'لا مجموعةَ ضرائبَ بهذا الاسم في هذه الفترة اليوم'];
    }

    /** @return array{0: string, 1: ?string} الجانبُ وعلامةُ المجموعة @throws \InvalidArgumentException */
    public static function opened(Books $b, string $section): array
    {
        if (preg_match('/^' . self::OPEN . '(sale|purchase|other)(?::([0-9a-f]{12}))?$/', $section, $m) !== 1 || ! self::on($b)) throw new \InvalidArgumentException('قسمٌ غيرُ معروف');

        return [$m[1], $m[2] ?? null];
    }

    public static function heading(string $side): string
    {
        return self::SIDES[$side][0];
    }

    private static function taxed(OdooCompany $s): Builder
    {
        return Ledger::posted($s)->whereNotNull('l.tax_odoo_id');
    }

    /**
     * ضريبةُ رأس المستند مقابلَ سطور الضريبة في قيده، بعملة المستند. يُسمح بأصغر وحدةٍ لكلِّ سطر: أودو يقرّب كلَّ سطر.
     *
     * @return array{asked: int, off: int, rows: list<array{id: string, name: string, said: string}>}
     */
    private static function differences(Books $b, string $from, string $to): array
    {
        $asked = $off = 0;
        $rows = [];
        foreach ($b->ledger->sources as $s) {
            $docs = DB::table('odoo_invoices as i')->where('i.odoo_company_id', $s->id)->where('i.state', 'posted')->whereNull('i.removed_at')->where('i.invoice_day', '>=', $from)->where('i.invoice_day', '<', Ledger::after($to));
            $asked += (clone $docs)->count();
            // للمستند موجبٌ في نوعيه: البيعُ دائنٌ ومرتجعُه مدين، والشراءُ عكسُه
            $sums = self::taxed($s)->groupBy('l.move_odoo_id')->selectRaw('l.move_odoo_id as move, count(*) as n, sum(' . Ledger::exactly('coalesce(l.document_amount, l.debit - l.credit)') . ') as tax')
                ->whereIn('l.move_odoo_id', (clone $docs)->select('i.odoo_id'));
            $signed = "case when i.move_type in ('out_invoice', 'out_receipt', 'in_refund') then -coalesce(t.tax, 0) else coalesce(t.tax, 0) end";
            $differ = $docs->leftJoinSub($sums, 't', 't.move', '=', 'i.odoo_id')->whereRaw('abs((' . $signed . ') - ' . Ledger::exactly('i.amount_tax') . ') > ' . Ledger::exactly('0.001') . ' * coalesce(t.n, 0)');
            foreach ($differ->orderByDesc('i.invoice_day')->orderByDesc('i.odoo_id')->selectRaw('i.odoo_id, i.name, i.currency_code, i.amount_tax, t.n, ' . $signed . ' as tax')->cursor() as $r) {
                $gap = Ledger::decimal($r->tax)->minus((string) $r->amount_tax)->abs();
                if ($gap->isLessThanOrEqualTo(BigDecimal::ofUnscaledValue(1, CurrencyCode::decimals((string) $r->currency_code))->multipliedBy((int) $r->n))) continue;
                $off++;
                if (count($rows) >= self::NAMED) continue;
                $said = fn (mixed $v) => Money::of($v, (string) $r->currency_code)->forHumans() . ' ' . CurrencyCode::label((string) $r->currency_code);
                $rows[] = ['id' => (string) $r->odoo_id, 'name' => (string) ($r->name ?: "مستند {$r->odoo_id}"), 'said' => 'في المستند ' . $said((string) $r->amount_tax) . '، وفي قيده ' . ($r->n === null ? 'لا سطرَ ضريبة' : $said(Ledger::decimal($r->tax))) . '، والفرقُ ' . $said($gap)];
            }
        }

        return ['asked' => $asked, 'off' => $off, 'rows' => $rows];
    }

    /** @param ?array<string, string> $open @return array<string, mixed> */
    private static function line(string $key, string $level, string $label, ?string $amount = null, ?string $note = null, ?array $open = null): array
    {
        return ['key' => $key, 'level' => $level, 'label' => $label, 'code' => null, 'note' => $note, 'amounts' => $level === 'heading' ? [] : ['amount' => $amount], 'open' => $open];
    }
}
