<?php

namespace App\Support\Sources\Odoo;

use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncReject;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Ledger;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **ما يُقابَل كما هو الآن**: المتبقّي لنا وعلينا، وكميّاتُ المخزون، وعددُ الأصناف والعملاء. لا يحفظ أودو لأيٍّ منها تاريخاً يُسأل عنه،
 * فالرقمان كما هما ساعةَ المقارنة.
 *
 * والمتبقّي يُجمع من السطور المفتوحة وحدَها. وقد تبدّله تسويةٌ لم تمسّ وقتَ تعديل السطر، فإن اختلف سُئل عن تسوياته.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Reconciliation/FinancialReconciler.php (receivables وpayables وinventoryQuantity)
 */
final class StandingCheck
{
    private const PAGE = 5000;
    private const SOME = 500;

    /** بعد آخر يومٍ يُكتب في دفتر: السطورُ كلُّها والتسوياتُ كلُّها */
    private const ANY_DAY = '9999-12-30';

    /** ما كُتب في أودو منذ هذه اللحظة لم يكن على الاستيراد أن يعرفه */
    private readonly string $since;

    /** @param list<string> $unswept كياناتٌ رُفض تطابقُ محذوفها: زيادتُها عندنا لا تُستدرك وحدَها */
    public function __construct(private readonly OdooReader $reader, private readonly OdooCompany $company, string $through, private readonly array $unswept, private readonly float $deadline)
    {
        $this->since = CarbonImmutable::parse($through, 'UTC')->subMinutes(MirrorSync::OVERLAP_MINUTES)->format('Y-m-d H:i:s');
    }

    /** @return array<string, mixed> صفُّ `odoo_checks` بلا مفتاحه */
    public function of(string $measure): array
    {
        return match ($measure) {
            'stock' => $this->stock(),
            'products', 'partners' => $this->names($measure),
            default => $this->residual($measure),
        };
    }

    /* ───────────── لنا وعلينا ───────────── */

    /** @return array<string, mixed> */
    private function residual(string $side): array
    {
        $accounts = (new Ledger(collect([$this->company])))->idsOf($this->company, [Aging::SIDES[$side]]);
        // نوعُ الحساب بأسماء ١٦ فما فوق، وقبلها غرضُه
        $type = $this->reader->has('accounts', 'account_type') ? ['account_id.account_type', '=', Aging::SIDES[$side]] : ['account_id.internal_type', '=', $side];
        $where = [['parent_state', '=', 'posted'], $type, ['amount_residual', '!=', 0]];
        [$count, $sum] = $this->total('residuals', $where, 'amount_residual');
        if ($side === 'payable') $sum = $sum->negated();   // ما علينا دائن: يُكتب موجباً كما في شاشة الذمم
        $open = Aging::open($this->company, $accounts, self::ANY_DAY, $side === 'receivable');
        $ours = (clone $open)->selectRaw('count(*) as n, sum(r.rest) as rest')->first();
        $totals = [['key' => (string) $this->company->currency_code, 'source' => OdooValue::plain($sum), 'mirror' => OdooValue::plain($mine = Ledger::decimal($ours->rest ?? null))]];
        $same = $count === (int) ($ours->n ?? 0) && SourceCheck::close((string) $sum, (string) $mine);

        return ($same ? ['status' => 'agrees'] : $this->whyResidual($side, $where, $open, $accounts)) + ['source_count' => $count, 'mirror_count' => (int) ($ours->n ?? 0), 'totals' => $totals];
    }

    /** @param list<int> $accounts @return array<string, mixed> */
    private function whyResidual(string $side, array $where, \Illuminate\Database\Query\Builder $open, array $accounts): array
    {
        $there = $this->pages('residuals', $where, ['amount_residual']);
        if ($there === null) return self::outOfTime();
        $sign = $side === 'receivable' ? 1 : -1;
        $theirs = array_map(fn (array $r) => BigDecimal::of(OdooValue::decimal($r['amount_residual'] ?? null) ?? '0')->multipliedBy($sign), $there);
        $here = $open->orderBy('line')->pluck('rest', 'line')->map(fn ($v) => Ledger::decimal($v))->all();
        $odd = [];
        foreach ($theirs + $here as $id => $_) if (! SourceCheck::close((string) ($theirs[$id] ?? '0'), (string) ($here[$id] ?? '0'))) $odd[] = $id;

        [$ours, $found, $late] = [[], [], []];
        foreach (array_chunk($odd, self::SOME) as $ids) {
            if ($this->late()) return self::outOfTime();
            $ours += array_flip(DB::table('odoo_ledger_lines')->where('connection_id', $this->company->connection_id)->where('odoo_company_id', $this->company->id)->whereIn('odoo_id', $ids)
                ->whereNull('removed_at')->where('state', 'posted')->whereIn('account_odoo_id', $accounts)->pluck('odoo_id')->map('intval')->all());
            foreach ($this->reader->pick('residuals', [['id', 'in', $ids]], ['write_date', 'move_id', 'parent_state'], 0, count($ids)) as $r) $found[$r['id']] = $r;
            $late += $this->rematched($ids);
        }
        $late += $this->movedSince($found);

        $n = ['missing' => 0, 'extra' => 0, 'changed' => 0];
        foreach ($odd as $id) {
            $gone = ! isset($found[$id]);
            if (isset($late[$id]) || $gone && ! in_array('ledger', $this->unswept, true)) continue;
            $n[match (true) { ! isset($ours[$id]) => 'missing', $gone || ($found[$id]['parent_state'] ?? null) !== 'posted' => 'extra', default => 'changed' }]++;
        }

        return self::verdict($n, $this->held('ledger', array_diff($odd, array_keys($ours))) + $this->held('reconciles'));
    }

    /**
     * سطورٌ تبدّلت تسويتُها بعد آخر استيراد: تسويةٌ جديدةٌ في أودو، أو مفكوكةٌ يخرجها التطابقُ القادم.
     *
     * @param  list<int>  $lines
     * @return array<int, true>
     */
    private function rematched(array $lines): array
    {
        $late = $there = [];
        $ends = ['debit_move_id', 'credit_move_id'];
        foreach ($ends as $of) {
            for ($after = 0; ; $after = end($page)['id']) {
                $page = $this->reader->pick('reconciles', [[$of, 'in', $lines]], ['write_date', ...$ends], $after, self::PAGE);
                foreach ($page as $r) {
                    $there[$r['id']] = true;
                    if ((string) MirrorMapper::at($r['write_date'] ?? null) < $this->since) continue;
                    foreach ($ends as $end) $late[(int) OdooValue::id($r[$end] ?? null)] = true;
                }
                if (count($page) < self::PAGE) break;
            }
        }
        if (in_array('reconciles', $this->unswept, true)) return $late;
        foreach (['debit_line_odoo_id', 'credit_line_odoo_id'] as $end) {
            foreach (DB::table('odoo_reconciles')->where('connection_id', $this->company->connection_id)->where('odoo_company_id', $this->company->id)->whereNull('removed_at')
                ->whereIn($end, $lines)->orderBy('odoo_id')->pluck($end, 'odoo_id') as $id => $line) {
                if (! isset($there[(int) $id])) $late[(int) $line] = true;
            }
        }

        return $late;
    }

    /** كُتب السطرُ أو قيدُه بعد آخر استيراد @param array<int, array<string, mixed>> $lines @return array<int, true> */
    private function movedSince(array $lines): array
    {
        $late = $moves = [];
        foreach ($lines as $id => $r) {
            if ((string) MirrorMapper::at($r['write_date'] ?? null) >= $this->since) $late[$id] = true;
            else $moves[(int) OdooValue::id($r['move_id'] ?? null)][] = $id;
        }
        foreach (array_chunk(array_keys($moves), self::SOME) as $ids) {
            foreach ($this->reader->pick('ledger_moves', [['id', 'in', $ids]], ['write_date'], 0, count($ids)) as $m) {
                if ((string) MirrorMapper::at($m['write_date'] ?? null) >= $this->since) foreach ($moves[$m['id']] as $id) $late[$id] = true;
            }
        }

        return $late;
    }

    /* ───────────── المخزون ───────────── */

    /** @return array<string, mixed> */
    private function stock(): array
    {
        [$count, $sum] = $this->total('stock', [], 'quantity');
        $ours = fn () => DB::table('odoo_stock_levels')->where('odoo_company_id', $this->company->id)->whereNull('removed_at');
        $mine = $ours()->selectRaw('count(*) as n, sum(' . Ledger::exactly('quantity') . ') as q')->first();
        $q = Ledger::decimal($mine->q ?? null);
        $row = ['source_count' => $count, 'mirror_count' => (int) ($mine->n ?? 0), 'totals' => [['key' => 'quantity', 'source' => OdooValue::plain($sum), 'mirror' => OdooValue::plain($q)]]];
        if ($count === $row['mirror_count'] && SourceCheck::close((string) $sum, (string) $q)) return ['status' => 'agrees'] + $row;

        $there = $this->pages('stock', [], ['quantity', 'write_date']);
        if ($there === null) return self::outOfTime() + $row;
        $here = $ours()->orderBy('odoo_id')->pluck('quantity', 'odoo_id')->map(fn ($v) => OdooValue::decimal($v) ?? '0')->all();
        $n = ['missing' => 0, 'extra' => 0, 'changed' => 0];
        $missing = [];
        foreach ($there as $id => $r) {
            if ((string) MirrorMapper::at($r['write_date'] ?? null) >= $this->since) continue;
            if (! isset($here[$id])) $missing[] = $id;
            elseif (! SourceCheck::close(OdooValue::decimal($r['quantity'] ?? null) ?? '0', $here[$id])) $n['changed']++;
        }
        $n['missing'] = count($missing);
        if (in_array('stock', $this->unswept, true)) $n['extra'] = count(array_diff_key($here, $there));   // وإلا أخرجه التطابقُ القادم

        return self::verdict($n, $this->held('stock', $missing)) + $row;
    }

    /* ───────────── الأصناف والعملاء ───────────── */

    /**
     * الأصنافُ كلُّها، ومن العملاء من ذكره أمرٌ أو فاتورةٌ لهذه الشركة: غيرُهم لا يُستورد. وما حُذف في أودو يبقى عندنا
     * اسمُه لما بيع قبلُ، فلا يُعدّ زيادة.
     *
     * @return array<string, mixed>
     */
    private function names(string $entity): array
    {
        $ours = fn () => ($entity === 'products' ? DB::table('odoo_products') : DB::table('odoo_partners'))->where('connection_id', $this->company->connection_id)->whereNull('removed_at');
        $asked = $entity === 'products' ? [null] : array_chunk($this->named(), self::PAGE);
        $n = [0, 0];
        $missing = 0;
        $newer = false;
        foreach ($asked as $ids) {
            if ($this->late()) return self::outOfTime();
            $where = $ids === null ? [] : [['id', 'in', $ids]];
            $here = fn () => $ours()->when($ids !== null, fn ($q) => $q->whereIn('odoo_id', $ids));
            $there = $this->reader->count($entity, $where);
            $mine = $here()->count();
            if ($there !== $mine) {
                $rows = $this->pages($entity, $where, ['write_date']);
                if ($rows === null) return self::outOfTime();
                $known = array_flip($here()->pluck('odoo_id')->map('intval')->all());
                $lost = array_diff_key($rows, $known);
                [$there, $mine] = [count($rows), count($rows) - count($lost)];
                foreach ($lost as $r) (string) MirrorMapper::at($r['write_date'] ?? null) >= $this->since ? $newer = true : $missing++;
            }
            $n = [$n[0] + $there, $n[1] + $mine];
        }

        return ($missing > 0 || $newer ? self::verdict(['missing' => $missing, 'extra' => 0, 'changed' => 0], $missing > 0 ? min($missing, $this->heldBack($entity)) : 0) : ['status' => 'agrees'])
            + ['source_count' => $n[0], 'mirror_count' => $n[1], 'totals' => [['key' => 'quantity', 'source' => (string) $n[0], 'mirror' => (string) $n[1]]]];
    }

    /** من ذكره أمرٌ أو فاتورةُ بيعٍ لهذه الشركة @return list<int> */
    private function named(): array
    {
        $of = fn (\Illuminate\Database\Query\Builder $q) => $q->where('odoo_company_id', $this->company->id)->whereNull('removed_at')->whereNotNull('partner_odoo_id')->distinct()->pluck('partner_odoo_id')->map('intval')->all();
        $ids = array_values(array_unique([...$of(DB::table('odoo_sales_orders')), ...$of(DB::table('odoo_invoices'))]));
        sort($ids);

        return $ids;
    }

    /** ما وصل من كيانٍ لا شركةَ له ولم يُحفظ */
    private function heldBack(string $entity): int
    {
        return OdooSyncReject::query()->where('connection_id', $this->company->connection_id)->where('entity', $entity)->count();
    }

    /* ───────────── مشترك ───────────── */

    /** @return array{0: int, 1: BigDecimal} العددُ والمجموعُ كما جمعهما أودو */
    private function total(string $entity, array $where, string $field): array
    {
        $n = 0;
        $sum = BigDecimal::zero();
        foreach ($this->reader->totals($entity, $where, [$field], ['company_id']) as $g) {
            $v = OdooValue::decimal($g[$field] ?? null);
            if ($v === null && (int) $g['__count'] > 0) throw new OdooFailure(OdooFailure::NOT_ODOO, 'وصل مجموعٌ بلا رقم من أودو');
            $n += (int) $g['__count'];
            $sum = $sum->plus($v ?? '0');
        }

        return [$n, $sum];
    }

    /** @param list<string> $fields @return ?array<int, array<string, mixed>> null = نفد الوقت */
    private function pages(string $entity, array $where, array $fields): ?array
    {
        $out = [];
        $after = 0;
        do {
            if ($this->late()) return null;
            $page = $this->reader->pick($entity, $where, $fields, $after, self::PAGE);
            foreach ($page as $r) $out[$r['id']] = $r;
            $after = $page === [] ? $after : end($page)['id'];
        } while (count($page) === self::PAGE);

        return $out;
    }

    private function late(): bool
    {
        return microtime(true) >= $this->deadline;
    }

    /** ما وصل ولم يُحفظ من هذه، أو من الكيان كلِّه لهذه الشركة @param list<int>|null $ids */
    private function held(string $entity, ?array $ids = null): int
    {
        $q = fn () => OdooSyncReject::query()->where('connection_id', $this->company->connection_id)->where('entity', $entity);
        if ($ids === null) return $q()->where('odoo_company_id', $this->company->id)->count();
        $n = 0;
        foreach (array_chunk($ids, self::SOME) as $some) $n += $q()->whereIn('odoo_id', $some)->count();

        return $n;
    }

    /** @param array{missing: int, extra: int, changed: int} $n @return array<string, mixed> */
    private static function verdict(array $n, int $held): array
    {
        if (array_sum($n) === 0) return ['status' => 'moved'] + $n;

        return ['status' => 'differs', 'reason' => $held > 0 ? $held . ' ممّا ينقص وصل ولم يُحفظ' : null] + $n;
    }

    /** @return array<string, mixed> */
    private static function outOfTime(): array
    {
        return ['status' => 'unavailable', 'reason' => 'اختلف المجموعان، ولم يتّسع الوقتُ لمعرفة سببه. تُعاد المقارنةُ في التشغيلة القادمة'];
    }
}
