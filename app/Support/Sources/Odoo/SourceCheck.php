<?php

namespace App\Support\Sources\Odoo;

use App\Models\Company;
use App\Models\Mirror\OdooCheck;
use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\Mirror\OdooSyncReject;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **هل يساوي المستوردُ ما يقوله أودو؟** لكلِّ شهرٍ مغلقٍ عددُ السجلات ومجموعُها من الجانبين، يجمعها أودو نفسُه.
 * وما لا تاريخَ له في أودو (المتبقّي لنا وعلينا، والمخزون) يُقابَل كما هو الآن (`StandingCheck`).
 *
 * وإن اختلفا قورنت المعرّفاتُ سجلّاً سجلّاً، ففُصل ما تبدّل في أودو بعد آخر استيراد (وتلحقه التشغيلةُ القادمة)
 * عن الفرق الحقيقيّ. والحقيقيُّ وحدَه يُنبّه: تنبيهٌ واحدٌ للشركة في كلِّ مجال (`PARTS`).
 * ولا يقول أيُّ الجانبين الصحيح، ولا يغيّر شيئاً في أودو ولا في المستورد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Reconciliation/{FinancialReconciler,FinancialMeasure}.php
 *        و Sync/CompletenessVerifier.php (مقاييسُه إلا قيمةَ المخزون: لا يحملها المستورد. وتشخيصُ الفرق بالمعرّفات وعددُ الأصناف والعملاء جديد)
 */
final class SourceCheck
{
    public const DOMAIN = 'sources';
    public const MONTHS = 24;
    public const AGAIN_HOURS = 20;

    /** المقياسُ = كيانُه. و`sums` حقلُ أودو ⇒ عمودُنا، و`by` ما يفرّق المجاميع: لا يُجمع دينارٌ بدولار ولا فاتورةٌ بمرتجع */
    public const MEASURES = [
        'orders' => ['label' => 'أوامر البيع المؤكّدة', 'day' => 'order_day', 'sums' => ['amount_untaxed' => 'amount_untaxed'],
            'by' => ['currency_id' => 'currency_code'], 'states' => ['state', ['sale', 'done']]],
        'invoices' => ['label' => 'الفواتير والمرتجعات المرحّلة', 'day' => 'invoice_day', 'sums' => ['amount_untaxed' => 'amount_untaxed', 'amount_tax' => 'amount_tax'],
            'by' => ['currency_id' => 'currency_code', 'move_type' => 'move_type'], 'states' => ['state', ['posted']]],
        'ledger' => ['label' => 'سطور الدفتر المرحّلة', 'day' => 'entry_day', 'sums' => ['debit' => 'debit', 'credit' => 'credit'],
            'by' => ['company_id' => 'currency_code'], 'states' => ['parent_state', ['posted']]],
        // أسماءُ حال الدفعة تبدّلت بين الإصدارات: `posted` حتى ١٧، ثم `in_process` و`paid`
        'payments' => ['label' => 'الدفعات', 'day' => 'paid_day', 'sums' => ['amount' => 'amount'],
            'by' => ['currency_id' => 'currency_code', 'payment_type' => 'direction'], 'states' => ['state', ['posted', 'in_process', 'paid']]],
        'purchases' => ['label' => 'أوامر الشراء المؤكّدة', 'day' => 'order_day', 'sums' => ['amount_untaxed' => 'amount_untaxed'],
            'by' => ['currency_id' => 'currency_code'], 'states' => ['state', ['purchase', 'done']]],
    ];

    /** أوّلُ يومِ ما يُقابَل كما هو الآن: من أوّل قيدٍ إلى يوم المقارنة (`to_day`) */
    private const EVER = '1970-01-01';

    /** ما يُقابَل كما هو الآن، ومجالُه، وما يلزم اكتمالُ استيراده قبله */
    public const AS_NOW = [
        'receivable' => ['label' => 'المتبقّي لنا على العملاء', 'area' => 'books', 'needs' => ['ledger', 'accounts', 'reconciles']],
        'payable' => ['label' => 'المتبقّي علينا للمورّدين', 'area' => 'books', 'needs' => ['ledger', 'accounts', 'reconciles']],
        'stock' => ['label' => 'كميّات المخزون', 'area' => 'stock', 'needs' => ['stock']],
        'products' => ['label' => 'عدد الأصناف', 'area' => null, 'needs' => ['products']],
        'partners' => ['label' => 'عدد العملاء في الأوامر والفواتير', 'area' => null, 'needs' => ['orders', 'invoices', 'partners']],
    ];

    /** تنبيهٌ لكلِّ مجالٍ يقرؤه أهلُه: قارئُ المبيعات قد لا يرى الدفتر. والمجالُ null بابُه بابُ المبيعات */
    public const PARTS = [
        'sales' => ['area' => null, 'module' => 'fin', 'of' => 'مبيعاتُ', 'measures' => ['orders', 'invoices', 'products', 'partners']],
        'books' => ['area' => 'books', 'module' => 'entries', 'of' => 'دفاترُ', 'measures' => ['ledger', 'payments', 'receivable', 'payable']],
        'stock' => ['area' => 'stock', 'module' => 'stock', 'of' => 'كميّاتُ مخزون', 'measures' => ['stock']],
        'purchases' => ['area' => 'purchases', 'module' => 'purchases', 'of' => 'مشترياتُ', 'measures' => ['purchases']],
    ];

    /** فرقٌ دونه أثرُ الأعداد العائمة في ردّ أودو لا فرق */
    private const TOLERANCE = '0.0009';

    private const PAGE = 5000;

    private OdooReader $reader;

    private function __construct(private readonly OdooConnection $conn, private readonly float $deadline)
    {
        $this->reader = new OdooReader($conn);
    }

    /**
     * يقارن ما حلّ وقتُه من الشهور، الأقدمُ مقارنةً أوّلاً، حتى ينفد الوقت.
     *
     * @return array{checked: int, differs: int, moved: int, left: int, error: ?string}
     */
    public static function run(OdooConnection $c, int $seconds, bool $all = false): array
    {
        $me = new self($c, microtime(true) + $seconds);
        $due = $me->due($all);
        $r = ['checked' => 0, 'differs' => 0, 'moved' => 0, 'left' => count($due), 'error' => null];
        foreach ($due as [$company, $measure, $month]) {
            if (microtime(true) >= $me->deadline) break;
            try {
                $status = $me->check($company, $measure, $month);
            } catch (OdooFailure $e) {
                $r['error'] ??= $company->name . ' — ' . self::label($measure) . ': ' . $e->getMessage();
                if ($e->stopsTheConnection()) break;
                $me->refused($company, $measure, $month, $e->getMessage());
                $r['left']--;
                continue;
            }
            if ($status === null) continue;   // ضاق وقتُه: ما بقي من الوقت لغيره
            $r['checked']++;
            $r['left']--;
            if (isset($r[$status])) $r[$status]++;
        }

        return $r;
    }

    /**
     * @return list<array{0: OdooCompany, 1: string, 2: CarbonImmutable}>
     */
    private function due(bool $all): array
    {
        $end = CarbonImmutable::now((string) config('app.timezone'))->startOfMonth()->subMonth();
        $ever = CarbonImmutable::parse(self::EVER, $end->timezone);
        $rested = fn (?string $at) => ! $all && $at !== null && CarbonImmutable::parse($at)->gt(now()->subHours(self::AGAIN_HOURS));
        $out = [];
        foreach (array_keys(self::AS_NOW) as $measure) {
            foreach (self::companies($this->conn->id, $measure) as $company) {
                if ($this->through($company, $measure) === null) continue;
                $at = OdooCheck::query()->where('odoo_company_id', $company->id)->where('measure', $measure)->where('from_day', self::EVER)->value('checked_at');
                if (! $rested($at === null ? null : (string) $at)) $out[] = [$company, $measure, $ever, (string) $at];
            }
        }
        foreach (array_keys(self::MEASURES) as $measure) {
            foreach (self::companies($this->conn->id, $measure) as $company) {
                if ($this->cursor($company, $measure)?->first_completed_at === null) continue;   // لم يكتمل أوّلُ استيراد: الفرقُ معلومٌ سلفاً
                $rows = OdooCheck::query()->where('odoo_company_id', $company->id)->where('measure', $measure)->get()->keyBy(fn (OdooCheck $c) => substr((string) $c->from_day, 0, 10));
                $since = DB::table(ReadModels::spec($measure)['table'])->where('odoo_company_id', $company->id)->whereNull('removed_at')
                    ->whereIn('state', self::MEASURES[$measure]['states'][1])->whereNotNull(self::MEASURES[$measure]['day'])->min(self::MEASURES[$measure]['day']);
                // وشهرٌ قبل أوّل ما عندنا: بدايةٌ ناقصةٌ لا تظهر في شهرٍ نملك بعضَه
                $from = $since === null ? $end : CarbonImmutable::parse(substr((string) $since, 0, 10), $end->timezone)->startOfMonth()->subMonth();
                $from = $from->max($end->subMonths(self::MONTHS - 1));
                $months = [];
                for ($m = $end; $m->gte($from); $m = $m->subMonth()) $months[$m->toDateString()] = $m;
                foreach ($rows as $day => $row) if ($row->status === 'differs') $months[$day] ??= CarbonImmutable::parse($day, $end->timezone);
                foreach ($months as $day => $m) {
                    $at = $rows[$day]->checked_at ?? null;
                    if ($rested($at === null ? null : (string) $at)) continue;
                    $out[] = [$company, $measure, $m, (string) $at];
                }
            }
        }
        usort($out, fn (array $a, array $b) => [$a[3], $b[2]->toDateString(), $a[1], $a[0]->id] <=> [$b[3], $a[2]->toDateString(), $b[1], $b[0]->id]);

        return array_map(fn (array $x) => [$x[0], $x[1], $x[2]], $out);
    }

    /** شركاتُ الحساب التي يُستورد لها هذا المقياسُ وتُقرأ أرقامُه @return Collection<int, OdooCompany> */
    public static function companies(string $connectionId, string $measure): Collection
    {
        $area = self::AS_NOW[$measure]['area'] ?? ReadModels::spec($measure)['area'] ?? null;

        return $area !== null ? MirrorSync::companiesOf($connectionId, $area) : OdooCompany::query()->where('connection_id', $connectionId)->whereNull('removed_at')
            ->whereIn('company_id', CompanyFeatures::onlyEnabled(MirrorScope::FEATURE))->orderBy('odoo_id')->get();
    }

    private function cursor(OdooCompany $c, string $measure, string $part = ''): ?OdooSyncCursor
    {
        $key = isset(ReadModels::spec($measure)['area']) ? $measure . '@' . $c->odoo_id : $measure;

        return OdooSyncCursor::query()->where('connection_id', $c->connection_id)->where('entity', $key . $part)->oldest('id')->first();
    }

    /** إلى متى اكتمل ما يقوم عليه هذا المقياس؟ أقدمُ مؤشّراته، وnull إن لم يكتمل أحدُها أوّلَ مرّة */
    private function through(OdooCompany $c, string $measure): ?string
    {
        $ends = [];
        foreach (self::AS_NOW[$measure]['needs'] as $entity) {
            $cur = $this->cursor($c, $entity);
            if ($cur?->first_completed_at === null || $cur->complete_through_utc === null) return null;
            $ends[] = (string) $cur->complete_through_utc;
        }

        return min($ends);
    }

    /** ما يُقابَل كما هو الآن: صفٌّ واحدٌ للمقياس يُكتب فوقه. ولا يأخذ من الوقت الباقي أكثرَ من نصفه */
    private function checkNow(OdooCompany $c, string $measure, CarbonImmutable $ever): ?string
    {
        $through = (string) $this->through($c, $measure);
        $this->reader->forCompanies([(int) $c->odoo_id]);
        $unswept = array_values(array_filter(self::AS_NOW[$measure]['needs'], fn (string $e) => (int) ($this->cursor($c, $e, '#ids')->failures ?? 0) > 0));
        $now = microtime(true);
        $row = (new StandingCheck($this->reader, $c, $through, $unswept, $now + max(0, $this->deadline - $now) / 2))->of($measure);
        // ضاق الوقتُ قبل أن يُعرف السبب: ما عُرف قبله يبقى بتاريخه، فلا يُغلق تنبيهٌ بمجهول
        if ($row['status'] === 'unavailable' && OdooCheck::query()->where('odoo_company_id', $c->id)->where('measure', $measure)->exists()) return null;
        $this->save($c, $measure, $ever, $row + ['reason' => null, 'missing' => 0, 'extra' => 0, 'changed' => 0, 'complete_through_utc' => $through, 'to_day' => now()->toDateString()]);

        return $row['status'];
    }

    /** @return ?string الحالُ، وnull إن نفد الوقتُ قبل أن يُعرف سببُ الفرق فلا يُحفظ شيء */
    private function check(OdooCompany $company, string $measure, CarbonImmutable $month): ?string
    {
        if (isset(self::AS_NOW[$measure])) return $this->checkNow($company, $measure, $month);
        $m = self::MEASURES[$measure];
        $from = $month->toDateString();
        $to = $month->endOfMonth()->toDateString();
        $through = (string) $this->cursor($company, $measure)?->complete_through_utc;   // قبل القراءة: ما يصل أثناءها بعدها
        $this->reader->forCompanies([(int) $company->odoo_id]);
        $where = $this->period($measure, $month);

        $source = $mirror = [];
        $counts = [0, 0];
        foreach ($this->reader->totals($measure, $where, array_keys($m['sums']), array_keys($m['by'])) as $g) {
            $counts[0] += (int) $g['__count'];
            foreach ($m['sums'] as $f => $col) {
                $source[self::group($company, $m, $g, $col)] = OdooValue::decimal($g[$f] ?? null) ?? ((int) $g['__count'] === 0 ? '0' : throw new OdooFailure(OdooFailure::NOT_ODOO, 'وصل مجموعٌ بلا رقم من أودو'));
            }
        }
        $rows = $this->ours($company, $measure, $from, $to)->groupBy(array_values($m['by']))
            ->select([...array_values($m['by']), DB::raw('count(*) as n'), ...array_map(fn (string $col) => DB::raw("sum({$col}) as {$col}"), array_values($m['sums']))])->get();
        foreach ($rows as $r) {
            $r = (array) $r;
            $counts[1] += (int) $r['n'];
            foreach ($m['sums'] as $col) $mirror[implode('|', [...array_map(fn (string $c) => (string) $r[$c], array_values($m['by'])), ...(count($m['sums']) > 1 ? [$col] : [])])] = OdooValue::decimal($r[$col]) ?? '0';
        }
        $totals = [];
        $same = $counts[0] === $counts[1];
        foreach (array_unique([...array_keys($source), ...array_keys($mirror)]) as $key) {
            $totals[] = ['key' => (string) $key, 'source' => $source[$key] ?? '0', 'mirror' => $mirror[$key] ?? '0'];
            $same = $same && self::close($source[$key] ?? '0', $mirror[$key] ?? '0');
        }
        usort($totals, fn (array $a, array $b) => $a['key'] <=> $b['key']);

        $why = $same ? ['status' => 'agrees'] : $this->explain($company, $measure, $where, $from, $to, $through);
        if ($why === null) return null;
        $this->save($company, $measure, $month, $why + ['reason' => null, 'missing' => 0, 'extra' => 0, 'changed' => 0,
            'source_count' => $counts[0], 'mirror_count' => $counts[1], 'totals' => $totals, 'complete_through_utc' => $through ?: null]);

        return $why['status'];
    }

    /** ما في أودو من هذا الشهر. ويومُ الأمر بتوقيت المنشأة، وأودو يحفظه بالعالميّ @return list<array{0: string, 1: string, 2: mixed}> */
    private function period(string $measure, CarbonImmutable $month): array
    {
        [$state, $in] = self::MEASURES[$measure]['states'];
        $utc = fn (CarbonImmutable $d) => $d->startOfDay()->utc()->format('Y-m-d H:i:s');

        return [[$state, 'in', $in], ...match ($measure) {
            'orders', 'purchases' => [['date_order', '>=', $utc($month)], ['date_order', '<', $utc($month->addMonth())]],
            'invoices' => [['invoice_date', '>=', $month->toDateString()], ['invoice_date', '<=', $month->endOfMonth()->toDateString()]],
            default => [['date', '>=', $month->toDateString()], ['date', '<=', $month->endOfMonth()->toDateString()]],
        }];
    }

    private function ours(OdooCompany $c, string $measure, string $from, string $to): \Illuminate\Database\Query\Builder
    {
        $m = self::MEASURES[$measure];

        return DB::table(ReadModels::spec($measure)['table'])->where('odoo_company_id', $c->id)->whereNull('removed_at')->whereIn('state', $m['states'][1])
            ->whereBetween($m['day'], [$from, $to]);
    }

    /** مفتاحُ المجموع: العملةُ، ونوعُ المستند، وفي الدفتر مدينٌ أو دائن */
    private static function group(OdooCompany $c, array $m, array $r, string $col): string
    {
        $key = [];
        foreach (array_keys($m['by']) as $f) {
            $key[] = match ($f) { 'currency_id' => OdooValue::currency($r[$f] ?? null) ?? '؟', 'company_id' => (string) $c->currency_code, default => (string) OdooValue::string($r[$f] ?? null) };
        }

        return implode('|', count($m['sums']) > 1 ? [...$key, $col] : $key);
    }

    public static function close(string $a, string $b): bool
    {
        return BigDecimal::of($a)->minus($b)->abs()->isLessThanOrEqualTo(self::TOLERANCE);
    }

    /**
     * من يصنع الفرق؟ سجلاتٌ تنقصنا أو تزيد أو اختلف مبلغُها، وأيُّها كُتب في أودو بعد آخر ما استُورد.
     *
     * @return ?array{status: string, reason: ?string, missing: int, extra: int, changed: int}
     */
    private function explain(OdooCompany $c, string $measure, array $where, string $from, string $to, string $through): ?array
    {
        $m = self::MEASURES[$measure];
        $line = in_array($measure, ['ledger', 'payments'], true);   // حالُه حالُ قيده، وتبدُّلُ القيد لا يمسّ وقتَ تعديله هو
        $several = count($m['sums']) > 1 ? [''] : [];
        // معاملةٌ طويلةٌ في أودو تُحفظ بعد وقت كتابتها: هامشُ الاستيراد نفسُه
        $since = CarbonImmutable::parse($through ?: 'now', 'UTC')->subMinutes(MirrorSync::OVERLAP_MINUTES)->format('Y-m-d H:i:s');
        $there = [];
        $after = 0;
        do {
            if (microtime(true) >= $this->deadline) return null;
            $page = $this->reader->pick($measure, $where, ['write_date', ...array_keys($m['sums']), ...array_keys($m['by']), ...($line ? ['move_id'] : [])], $after, self::PAGE);
            foreach ($page as $r) {
                $there[$r['id']] = ['w' => (string) MirrorMapper::at($r['write_date'] ?? null), 'move' => $line ? OdooValue::id($r['move_id'] ?? null) : null,
                    'v' => array_map(fn (string $f) => OdooValue::decimal($r[$f] ?? null) ?? '0', array_keys($m['sums'])), 'g' => self::group($c, $m, $r, '')];
            }
            $after = $page === [] ? $after : end($page)['id'];
        } while (count($page) === self::PAGE);

        $here = [];
        foreach ($this->ours($c, $measure, $from, $to)->orderBy('odoo_id')->get(['odoo_id', ...array_values($m['sums']), ...array_values($m['by']), ...($line ? ['move_odoo_id'] : [])]) as $r) {
            $r = (array) $r;
            $here[(int) $r['odoo_id']] = ['move' => $line ? (int) $r['move_odoo_id'] : null, 'v' => array_map(fn (string $col) => OdooValue::decimal($r[$col]) ?? '0', array_values($m['sums'])),
                'g' => implode('|', [...array_map(fn (string $col) => (string) $r[$col], array_values($m['by'])), ...$several])];
        }
        $missing = array_diff_key($there, $here);
        $extra = array_diff_key($here, $there);
        $changed = array_filter(array_intersect_key($there, $here), function (array $t, int $id) use ($here) {
            foreach ($t['v'] as $i => $v) if (! self::close($v, $here[$id]['v'][$i])) return true;

            return $t['g'] !== $here[$id]['g'];
        }, ARRAY_FILTER_USE_BOTH);

        // الزائدُ عندنا خرج من الشهر أو أُلغي أو حُذف: يُسأل عنه برقمه
        $found = [];
        foreach (array_chunk(array_keys($extra), 1000) as $ids) {
            foreach ($this->reader->pick($measure, [['id', 'in', $ids]], ['write_date'], 0, count($ids)) as $r) $found[$r['id']] = (string) MirrorMapper::at($r['write_date'] ?? null);
        }
        $moves = [];
        if ($line) {
            $ids = array_values(array_unique(array_filter(array_column([...$missing, ...$extra, ...$changed], 'move'))));
            foreach (array_chunk($ids, 1000) as $some) {
                foreach ($this->reader->pick('ledger_moves', [['id', 'in', $some]], ['write_date'], 0, count($some)) as $r) $moves[$r['id']] = (string) MirrorMapper::at($r['write_date'] ?? null);
            }
        }
        // المحذوفُ يخرجه التطابقُ الدوريّ. فإن رُفض التطابقُ (اختفاءٌ جماعيّ) فالزيادةُ باقيةٌ لا تُستدرك وحدَها
        $swept = (int) ($this->cursor($c, $measure, '#ids')->failures ?? 0) === 0;
        $late = fn (?string $w, ?int $move) => $w !== null && $w >= $since || $move !== null && ($moves[$move] ?? '') >= $since;
        $missing = array_filter($missing, fn (array $x) => ! $late($x['w'], $x['move']));
        $changed = array_filter($changed, fn (array $x) => ! $late($x['w'], $x['move']));
        $extra = array_filter($extra, fn (array $x, int $id) => ! $late($found[$id] ?? null, $x['move']) && (isset($found[$id]) || ! $swept), ARRAY_FILTER_USE_BOTH);

        if ($missing === [] && $changed === [] && $extra === []) return ['status' => 'moved', 'reason' => null, 'missing' => 0, 'extra' => 0, 'changed' => 0];
        $held = 0;
        foreach (array_chunk(array_keys($missing), 500) as $ids) $held += OdooSyncReject::query()->where('connection_id', $this->conn->id)->where('entity', $measure)->whereIn('odoo_id', $ids)->count();

        return ['status' => 'differs', 'reason' => $held > 0 ? $held . ' ممّا ينقص وصل ولم يُحفظ' : null, 'missing' => count($missing), 'extra' => count($extra), 'changed' => count($changed)];
    }

    /** رفضٌ من أودو ليس اتّفاقاً ولا فرقاً: ما عُرف قبله يبقى بتاريخه */
    private function refused(OdooCompany $c, string $measure, CarbonImmutable $month, string $why): void
    {
        if (OdooCheck::query()->where('odoo_company_id', $c->id)->where('measure', $measure)->where('from_day', $month->toDateString())->exists()) return;
        $this->save($c, $measure, $month, ['status' => 'unavailable', 'reason' => mb_substr($why, 0, 300)] + (isset(self::AS_NOW[$measure]) ? ['to_day' => now()->toDateString()] : []));
    }

    /** والكتابةُ مشروطةٌ ببقاء الاتصال: ما مُسح أثناء المقارنة لا تعود له نتيجة */
    private function save(OdooCompany $c, string $measure, CarbonImmutable $month, array $row): void
    {
        DB::transaction(function () use ($c, $measure, $month, $row): void {
            if (OdooConnection::query()->whereKey($c->connection_id)->lockForUpdate()->value('id') === null) return;
            OdooCheck::query()->updateOrCreate(['odoo_company_id' => $c->id, 'measure' => $measure, 'from_day' => $month->toDateString()],
                $row + ['connection_id' => $c->connection_id, 'to_day' => $month->endOfMonth()->toDateString(), 'checked_at' => now()]);
        });
    }

    /* ───────────── التنبيه ───────────── */

    public static function key(string $part, string $companyId): string
    {
        return "sources.check:{$part}:{$companyId}";
    }

    public static function label(string $measure): string
    {
        return self::MEASURES[$measure]['label'] ?? self::AS_NOW[$measure]['label'];
    }

    /** مجالُ تنبيهٍ من وحدته، وnull لتنبيه المبيعات */
    public static function areaOf(?string $module): ?string
    {
        return array_column(self::PARTS, 'area', 'module')[(string) $module] ?? null;
    }

    /** يرفع لكلِّ شركةٍ ما بقي من فرقٍ حقيقيّ، ويُغلق ما زال */
    public static function tell(): int
    {
        $raised = 0;
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', self::DOMAIN)->where('status', '!=', 'resolved')->pluck('dedup_key')->all();
        foreach (self::PARTS as $part => $p) {
            $bad = [];
            foreach (OdooCheck::query()->whereIn('measure', $p['measures'])->where('status', 'differs')->orderByDesc('from_day')->orderBy('measure')->orderBy('id')->get()->groupBy('connection_id') as $conn => $rows) {
                foreach ($p['measures'] as $measure) {
                    foreach (self::companies((string) $conn, $measure) as $c) {
                        foreach ($rows->where('measure', $measure)->where('odoo_company_id', $c->id) as $r) $bad[(string) $c->company_id][] = $r;
                    }
                }
            }
            foreach ($bad as $companyId => $rows) {
                $name = trim((string) (($hub = Company::query()->find($companyId))?->name_ar ?: $hub?->name_en));
                AlertEngine::raise(self::key($part, $companyId), [
                    'title' => $p['of'] . ' «' . $name . '» المستوردةُ لا تطابق أودو',
                    'body' => self::sentence($rows), 'module' => $p['module'], 'company_id' => $companyId, 'severity' => 'medium',
                    'domain' => self::DOMAIN, 'subject' => $name, 'link' => route('sources.quality', ['company' => $companyId] + ($p['area'] === null ? [] : ['area' => $p['area']]), false),
                    'recipients' => self::readers($part, $companyId), 'reopen_after_min' => 7 * 1440,
                ]);
                $raised++;
            }
            foreach ($open as $key) {
                $companyId = str_starts_with($key, self::key($part, '')) ? substr($key, strlen(self::key($part, ''))) : null;
                if ($companyId !== null && ! isset($bad[$companyId])) AlertEngine::settle($key, RemovedSource::note($companyId));
            }
        }

        return $raised;
    }

    /** أعدادٌ لا مبالغ @param non-empty-list<OdooCheck> $rows */
    private static function sentence(array $rows): string
    {
        $say = array_map(fn (OdooCheck $r) => self::label($r->measure) . (isset(self::AS_NOW[$r->measure]) ? '' : ' ' . substr((string) $r->from_day, 0, 7)) . ': ' . self::words($r->missing, $r->extra, $r->changed), array_slice($rows, 0, 3));

        return implode('. ', $say) . '.' . (count($rows) > 3 ? ' ومعها ' . (count($rows) - 3) . ' غيرُها.' : '');
    }

    public static function words(int $missing, int $extra, int $changed): string
    {
        return implode('، ', array_filter([$missing ? $missing . ' في أودو وليست عندنا' : null, $extra ? $extra . ' عندنا وليست في أودو' : null, $changed ? $changed . ' بمبلغٍ مختلف' : null]));
    }

    /** @return list<string> */
    private static function readers(string $part, string $companyId): array
    {
        $ids = [];
        $area = self::PARTS[$part]['area'];
        foreach (User::with('role')->where('status', User::STATUS_ACTIVE)->orderBy('id')->get() as $u) {
            /** @var User $u */
            if (($area === null ? MirrorScope::hubCompanies($u, [$companyId]) : MirrorScope::areaCompanies($area, $u, [$companyId])) !== []) $ids[] = (string) $u->id;
        }

        return $ids;
    }
}
