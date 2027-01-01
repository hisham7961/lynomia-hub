<?php

namespace App\Support\Insights\Strategy\Flow;

use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\User;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\Planning\Settling;
use App\Support\Sources\MirrorFreshness;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **من الأمر إلى القبض، ومن الشراء إلى السداد** — أيّامُ ما بين الخطوات لأوامر آخر سنة.
 *
 * الفاتورةُ تُنسب إلى أمرها بالرابط الذي كتبه أودو على بندها وحدَه: لا باسمٍ ولا بمبلغٍ ولا بمصدرٍ مكتوب. وما لا رابطَ له يُعدّ
 * ويُقال. وما لم ينتهِ يدخل بما مضى عليه ({@see Settling})، فلا تبدو الأيّامُ أقصرَ مما هي.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Operations/Cases/{OrderInTheBooks,ProcureToPay,InTheBooks}.php
 *        (وهناك الرابطُ نصُّ `invoice_origin`، والتسليمُ خطوةٌ: ولا يُستورد هنا يومُه)
 *
 * @phpstan-type Step array{name: string, done: int, waiting: int, half: ?int, most: ?int}
 * @phpstan-type Flow array{key: string, name: string, state: string, reason: ?string, from: ?string, as_of: ?string, orders: int, billed: int, steps: list<Step>, documents: int, linked: int, unlinked: int, stray: int, cancelled: int, outside: int, notes: list<string>}
 */
final class OrderFlows
{
    public const SALE = 'sale';
    public const BUY = 'buy';

    /** لكلِّ طريق: اسمُه وخطوتاه، ومن أين تأتي أوامرُه وبنودُها، ومؤشّرُ رابطها ونسختُه، وجانبُ الذمم */
    private const WAYS = [
        self::SALE => ['name' => 'من أمر البيع إلى القبض', 'steps' => ['من الأمر إلى أوّل فاتورة', 'من الفاتورة إلى سدادها'], 'area' => null, 'fresh' => ['orders', 'invoices', 'aging'],
            'orders' => 'odoo_sales_orders', 'lines' => 'odoo_sales_order_lines', 'of' => 'order_id', 'states' => ['sale', 'done'], 'entity' => 'invoice_lines', 'version' => 2, 'side' => 'receivable', 'up' => 'debit',
            'own' => 'debit_line_odoo_id', 'other' => 'credit_line_odoo_id', 'refund' => 'out_refund', 'app' => 'المبيعات'],
        self::BUY => ['name' => 'من أمر الشراء إلى السداد', 'steps' => ['من الأمر إلى أوّل فاتورة مورّد', 'من فاتورة المورّد إلى سدادها'], 'area' => 'purchases', 'fresh' => ['purchases', 'aging'],
            'orders' => 'odoo_purchase_orders', 'lines' => 'odoo_purchase_order_lines', 'of' => 'purchase_id', 'states' => ['purchase', 'done'], 'entity' => 'ledger', 'version' => 3, 'side' => 'payable', 'up' => 'credit',
            'own' => 'credit_line_odoo_id', 'other' => 'debit_line_odoo_id', 'refund' => 'in_refund', 'app' => 'المشتريات'],
    ];

    private const LOOK_BACK_DAYS = 365;
    private const KEEP_MINUTES = 30;
    private const CHUNK = 500;

    /** ما يقرؤه هذا الحسابُ من الطريقين في هذه الشركة. ومن لا يقرأ دفاترَها لا يُقال له إن هنا شيئاً @return list<Flow> */
    public static function of(User $u, string $companyId): array
    {
        if (! hub_has_col('odoo_invoice_lines', 'sale_line_odoo_ids')) return [];
        $sources = MirrorScope::areaSources('books', $u, [$companyId]);
        if ($sources->isEmpty()) return [];
        $out = [];
        foreach (self::WAYS as $key => $way) {
            if ($way['area'] !== null && MirrorScope::areaCompanies($way['area'], $u, [$companyId]) === []) continue;
            $out[] = self::one($key, $sources);
        }

        return $out;
    }

    /** @param \Illuminate\Support\Collection<int, OdooCompany> $sources @return Flow */
    private static function one(string $key, \Illuminate\Support\Collection $sources): array
    {
        $way = self::WAYS[$key];
        $none = ['key' => $key, 'name' => $way['name'], 'state' => 'unavailable', 'reason' => null, 'from' => null, 'as_of' => null, 'orders' => 0, 'billed' => 0, 'steps' => [], 'documents' => 0, 'linked' => 0, 'unlinked' => 0, 'stray' => 0, 'cancelled' => 0, 'outside' => 0, 'notes' => []];
        [$why, $asOf, $notes] = self::ready($way, $sources);
        if ($why !== null) return ['reason' => $why] + $none;

        $from = CarbonImmutable::parse($asOf, 'UTC')->subDays(self::LOOK_BACK_DAYS)->toDateString();
        $sum = ['orders' => 0, 'billed' => 0, 'documents' => 0, 'linked' => 0, 'stray' => 0, 'cancelled' => 0, 'outside' => 0, 'credited' => 0];
        $days = [[[], []], [[], []]];
        foreach ($sources as $s) {
            $got = self::kept($key, $s, $from, $asOf);
            foreach ($sum as $k => $n) $sum[$k] = $n + $got['sum'][$k];
            foreach ($got['days'] as $step => $pair) foreach ($pair as $i => $by) foreach ($by as $d => $n) $days[$step][$i][$d] = ($days[$step][$i][$d] ?? 0) + $n;
        }
        $steps = [];
        foreach ($days as $i => [$done, $open]) {
            $habit = new Settling(['' => $done, 'age' => $done], ['age' => $open]);
            $steps[] = ['name' => $way['steps'][$i], 'done' => array_sum($done), 'waiting' => array_sum($open), 'half' => $habit->lag(), 'most' => $habit->lag(80)];
        }
        if ($sum['cancelled'] > 0) $notes[] = "فواتيرُ أُلغي أمرُها في أودو، عددُها {$sum['cancelled']}. لا تدخل الأيامَ أعلاه.";
        if ($sum['outside'] > 0) $notes[] = "فواتيرُ أمرُها أقدمُ من سنة، أو لم يُؤكَّد، أو حُذف، عددُها {$sum['outside']}. لا تدخل الأيامَ أعلاه.";
        if ($sum['credited'] > 0) $notes[] = "فواتيرُ أُلغيت كلُّها بإشعارٍ دائن لم تُعدَّ مسدَّدة ولا منتظرة، عددُها {$sum['credited']}.";

        return ['state' => 'ok', 'from' => $from, 'as_of' => $asOf, 'orders' => $sum['orders'], 'billed' => $sum['billed'], 'steps' => $steps,
            'documents' => $sum['documents'], 'linked' => $sum['linked'], 'unlinked' => $sum['documents'] - $sum['linked'], 'stray' => $sum['stray'], 'cancelled' => $sum['cancelled'], 'outside' => $sum['outside'], 'notes' => $notes] + $none;
    }

    /**
     * أيُعرف الجواب؟ اكتمل استيرادُ ما يلزمه، وقُرئت الروابطُ كلُّها، وقال أودو حقلَها.
     *
     * @param  array<string, mixed>  $way
     * @param  \Illuminate\Support\Collection<int, OdooCompany>  $sources
     * @return array{0: ?string, 1: string, 2: list<string>}
     */
    private static function ready(array $way, \Illuminate\Support\Collection $sources): array
    {
        $asOf = CarbonImmutable::now((string) config('app.timezone'))->subDay()->toDateString();
        $notes = [];
        foreach ($way['fresh'] as $group) {
            $f = MirrorFreshness::for($sources, $group);
            if ($f['absent'] !== []) return ['غيرُ مثبّتٍ في أودو: ' . implode('، ', $f['absent']), $asOf, []];
            if ($f['complete_through'] === null) return ['لم يكتمل استيرادُ ' . ['orders' => 'الأوامر', 'invoices' => 'الفواتير', 'aging' => 'الدفاتر', 'purchases' => 'المشتريات'][$group] . ' بعد', $asOf, []];
            $asOf = min($asOf, $f['complete_through']->toDateString());
            if ($f['held'] > 0) $notes[] = "صفوفٌ وصلت من المصدر ولم تُحفظ بعد ({$f['held']})، فالعددُ قد ينقصها.";
            array_push($notes, ...MirrorFreshness::unmatchedNote($f['unmatched']));
        }
        foreach ($sources as $s) {
            $c = OdooSyncCursor::query()->where('connection_id', $s->connection_id)->whereIn('entity', [$way['entity'] . '@' . $s->odoo_id, $way['entity']])->orderByDesc('entity')->first();
            if ($c?->lacks !== null) return ["لا يقول أودو أيُّ أمرٍ وراء الفاتورة: تطبيقُ {$way['app']} غيرُ مثبّت، أو لا يرى مستخدمُ القراءة هذا الرابط", $asOf, []];
            if (! $c instanceof OdooSyncCursor || ! $c->readAt($way['version'])) return ['يُعاد استيرادُ الفواتير مرّةً واحدةً ليُعرف الأمرُ وراء كلٍّ منها، ولم يكتمل بعد', $asOf, []];
        }

        return [null, $asOf, array_values(array_unique($notes))];
    }

    /** أعدادٌ وأيّامٌ مجموعة لا صفٌّ لكلِّ أمر، تُحفظ حتى يتقدّم الاستيراد @return array{sum: array<string, int>, days: array<int, array<int, array<int, int>>>} */
    private static function kept(string $key, OdooCompany $s, string $from, string $asOf): array
    {
        $through = OdooSyncCursor::query()->where('connection_id', $s->connection_id)->orderBy('entity')->pluck('complete_through_utc', 'entity')->all();

        return Cache::remember('flows:orders:2:' . sha1(json_encode([$key, $s->id, $from, $asOf, $through])), now()->addMinutes(self::KEEP_MINUTES), fn () => self::counted($key, $s, $from, $asOf));
    }

    /** @return array{sum: array<string, int>, days: array<int, array<int, array<int, int>>>} */
    private static function counted(string $key, OdooCompany $s, string $from, string $asOf): array
    {
        $way = self::WAYS[$key];
        $placed = [];
        foreach (DB::table($way['orders'])->where('odoo_company_id', $s->id)->whereIn('state', $way['states'])->whereNull('removed_at')->where('order_day', '>=', $from)->where('order_day', '<', Ledger::after($asOf))
            ->orderBy('odoo_id')->select(['odoo_id', 'order_day'])->cursor() as $o) $placed[(int) $o->odoo_id] = substr((string) $o->order_day, 0, 10);

        $first = $bills = $reached = $other = [];
        foreach (self::pairs($key, $s, $from, $asOf) as [$order, $bill, $day]) {
            $reached[$bill] = true;
            if (! isset($placed[$order])) {
                $other[$bill][$order] = true;
                continue;
            }
            $bills[$bill] = $day;
            if (! isset($first[$order]) || $day < $first[$order]) $first[$order] = $day;
        }
        $days = [[[], []], [[], []]];
        $put = function (int $step, int $i, string $a, string $b) use (&$days) {
            $d = max(0, Settling::days($a, $b));
            $days[$step][$i][$d] = ($days[$step][$i][$d] ?? 0) + 1;
        };
        foreach ($placed as $order => $day) isset($first[$order]) ? $put(0, 0, $day, $first[$order]) : $put(0, 1, $day, $asOf);
        $credited = 0;
        foreach (self::settled($way, $s, $bills, $asOf) as $bill => $paid) {
            if ($paid === '') $credited++;
            else $paid === null ? $put(1, 1, $bills[$bill], $asOf) : $put(1, 0, $bills[$bill], $paid);
        }
        $left = self::left($way, $s, array_diff_key($other, $bills));
        [$documents, $linked] = self::documents($key, $s, $from, $asOf);

        return ['sum' => ['orders' => count($placed), 'billed' => count($first), 'documents' => $documents, 'linked' => $linked, 'stray' => max(0, $linked - count($reached))] + $left + ['credited' => $credited], 'days' => $days];
    }

    /**
     * فواتيرُ لها أمرٌ عندنا ليس ممّا يُعدّ: أُلغيت أوامرُها كلُّها، أو هي خارجَ المدّة أو لم تُؤكَّد.
     *
     * @param  array<string, mixed>  $way
     * @param  array<int, array<int, true>>  $bills  الفاتورةُ ⇒ أوامرُها
     * @return array{cancelled: int, outside: int}
     */
    private static function left(array $way, OdooCompany $s, array $bills): array
    {
        $gone = $orders = [];
        foreach ($bills as $of) $orders += $of;
        foreach (array_chunk(array_keys($orders), self::CHUNK) as $ids) {
            foreach (DB::table($way['orders'])->where('odoo_company_id', $s->id)->whereIn('odoo_id', $ids)->where('state', 'cancel')->orderBy('odoo_id')->pluck('odoo_id') as $id) $gone[(int) $id] = true;
        }
        $cancelled = count(array_filter($bills, fn (array $of) => array_diff_key($of, $gone) === []));

        return ['cancelled' => $cancelled, 'outside' => count($bills) - $cancelled];
    }

    /** الأمرُ وفاتورتُه ويومُها، بالرابط وحدَه. والأمرُ من هذه الشركة وحدَها @return iterable<array{0: int, 1: int, 2: string}> */
    private static function pairs(string $key, OdooCompany $s, string $from, string $asOf): iterable
    {
        $way = self::WAYS[$key];
        $through = fn (Builder $q, string $ref) => $q->join($way['lines'] . ' as k', fn ($j) => $j->on('k.connection_id', '=', 'l.connection_id')->on('k.odoo_id', '=', $ref))
            ->join($way['orders'] . ' as o', 'o.id', '=', 'k.' . $way['of'])->where('o.odoo_company_id', $s->id);
        [$bill, $day] = $key === self::SALE ? ['i.odoo_id', 'i.invoice_day'] : ['l.move_odoo_id', 'l.entry_day'];
        $ref = $key === self::SALE ? 'l.sale_line_odoo_id' : 'l.purchase_line_odoo_id';
        foreach ($through(self::lines($key, $s, $from, $asOf), $ref)->groupByRaw("o.odoo_id, {$bill}")->orderBy('o.odoo_id')->orderBy($bill)
            ->selectRaw("o.odoo_id as placed, {$bill} as bill, min({$day}) as billed_on")->cursor() as $r) yield [(int) $r->placed, (int) $r->bill, substr((string) $r->billed_on, 0, 10)];
        if ($key !== self::SALE) return;
        // بندٌ وراءه أكثرُ من سطر أمر: قليلٌ، فتُقرأ أرقامُه ثم أوامرُها
        $many = [];
        foreach (self::lines($key, $s, $from, $asOf)->whereNull('l.sale_line_odoo_id')->where('l.sale_line_odoo_ids', '<>', '')->orderBy('l.odoo_id')->select(['l.sale_line_odoo_ids', 'i.odoo_id', 'i.invoice_day'])->cursor() as $r) {
            foreach (explode(',', (string) $r->sale_line_odoo_ids) as $id) $many[(int) $id][(int) $r->odoo_id] = substr((string) $r->invoice_day, 0, 10);
        }
        foreach (array_chunk(array_keys($many), self::CHUNK) as $ids) {
            foreach (DB::table($way['lines'] . ' as k')->join($way['orders'] . ' as o', 'o.id', '=', 'k.' . $way['of'])->where('k.connection_id', $s->connection_id)->where('o.odoo_company_id', $s->id)
                ->whereIn('k.odoo_id', $ids)->orderBy('k.odoo_id')->get(['k.odoo_id as line', 'o.odoo_id as placed']) as $r) {
                foreach ($many[(int) $r->line] as $bill => $day) yield [(int) $r->placed, $bill, $day];
            }
        }
    }

    /** بنودُ الفواتير المرحّلة في المدّة. وفواتيرُ المورّدين من سطور الدفتر، ويومُها يومُ القيد */
    private static function lines(string $key, OdooCompany $s, string $from, string $asOf): Builder
    {
        return $key === self::SALE
            ? DB::table('odoo_invoices as i')->join('odoo_invoice_lines as l', 'l.invoice_id', '=', 'i.id')->where('i.odoo_company_id', $s->id)->where('i.state', 'posted')->where('i.move_type', 'out_invoice')
                ->whereNull('i.removed_at')->whereNull('l.removed_at')->where('i.invoice_day', '>=', $from)->where('i.invoice_day', '<', Ledger::after($asOf))
            : Ledger::posted($s)->where('l.move_type', 'in_invoice')->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($asOf));
    }

    /** @return array{0: int, 1: int} كم فاتورةً في المدّة، وكم منها ربطه أودو بأمر */
    private static function documents(string $key, OdooCompany $s, string $from, string $asOf): array
    {
        if ($key === self::SALE) {
            return [DB::table('odoo_invoices')->where('odoo_company_id', $s->id)->where('state', 'posted')->where('move_type', 'out_invoice')->whereNull('removed_at')->where('invoice_day', '>=', $from)->where('invoice_day', '<', Ledger::after($asOf))->count(),
                self::lines($key, $s, $from, $asOf)->where('l.sale_line_odoo_ids', '<>', '')->distinct()->count('i.odoo_id')];
        }

        return [self::lines($key, $s, $from, $asOf)->distinct()->count('l.move_odoo_id'), self::lines($key, $s, $from, $asOf)->whereNotNull('l.purchase_line_odoo_id')->distinct()->count('l.move_odoo_id')];
    }

    /**
     * يومُ آخر تسويةٍ أغلقت ذمّةَ الفاتورة كلَّها. null = ما زالت تنتظر، و'' = أُغلقت بإشعارٍ دائنٍ وحدَه. وما لا ذمّةَ له في الدفتر لا يعود.
     *
     * @param  array<string, mixed>  $way
     * @param  array<int, string>  $bills
     * @return iterable<int, ?string>
     */
    private static function settled(array $way, OdooCompany $s, array $bills, string $asOf): iterable
    {
        $accounts = (new Ledger(collect([$s])))->idsOf($s, [Aging::SIDES[$way['side']]]);
        if ($accounts === []) return;
        $amount = Ledger::exactly('r.amount');
        foreach (array_chunk(array_keys($bills), self::CHUNK) as $some) {
            $lines = Ledger::posted($s)->whereIn('l.move_odoo_id', $some)->whereIn('l.account_odoo_id', $accounts)->where('l.' . $way['up'], '>', 0)->orderBy('l.odoo_id')
                ->selectRaw('l.odoo_id as line, l.move_odoo_id as bill, ' . Ledger::exactly('l.' . $way['up']) . ' as owed')->get();
            $paid = DB::table('odoo_reconciles as r')->leftJoin('odoo_ledger_lines as c', fn ($j) => $j->on('c.connection_id', '=', 'r.connection_id')->on('c.odoo_id', '=', 'r.' . $way['other']))
                ->where('r.connection_id', $s->connection_id)->where('r.odoo_company_id', $s->id)->whereNull('r.removed_at')->where('r.day', '<', Ledger::after($asOf))->whereIn('r.' . $way['own'], $lines->pluck('line')->all())
                ->groupBy('r.' . $way['own'])->orderBy('r.' . $way['own'])
                ->selectRaw("r.{$way['own']} as line, sum({$amount}) as got, max(r.day) as paid_on, sum(case when c.move_type = ? then {$amount} end) as credited", [$way['refund']])->get()->keyBy(fn (object $r) => (int) $r->line);
            $out = [];
            foreach ($lines as $l) {
                $r = $paid[(int) $l->line] ?? null;
                $owed = Ledger::decimal($l->owed);
                $was = $out[(int) $l->bill] ?? ['on' => '', 'open' => false];
                if ($r === null || Ledger::decimal($r->got)->isLessThan($owed)) $was['open'] = true;
                elseif (Ledger::decimal($r->credited)->isLessThan($owed)) $was['on'] = max($was['on'], substr((string) $r->paid_on, 0, 10));
                $out[(int) $l->bill] = $was;
            }
            foreach ($out as $bill => $x) yield $bill => $x['open'] ? null : $x['on'];
        }
    }
}
