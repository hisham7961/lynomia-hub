<?php

namespace App\Support\Sources;

use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\Mirror\OdooSyncReject;
use App\Support\Sources\Odoo\ReadModels;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **هل يُعتمد على رقمٍ من المرآة؟** يُسأل قبل كلِّ رقم: ما لم يكتمل أوّلُ استيراده مجهولٌ لا صفر.
 *
 *  - `none`: لا شركةَ مصدرٍ.
 *  - `never`: لم يكتمل أوّلُ استيرادٍ في أحد الحسابات (أو أُعيد من أوّله) ⇒ لا رقم.
 *  - `stale`: اكتمل ثم مضى أكثرُ من `STALE_HOURS` بلا دورةٍ كاملة ⇒ الرقمُ صحيحٌ حتى `complete_through` لا بعده.
 *  - `ok`.
 *
 * و`unmatched` فوق الحال: تطابقُ الأرقام مع أودو (`<الكيان>#ids`) رُفض، فقد يكون عندنا ما حُذف هناك. الرقمُ يُعرض بسببه
 * مكتوباً، ولا يُحكم به ولا يُنبَّه.
 *
 * وعند أكثرَ من مصدرٍ يحكم أسوأُها: `complete_through` أقدمُها، و`first_completed_at` آخرُها.
 */
final class MirrorFreshness
{
    public const STALE_HOURS = 6;

    /** المجموعةُ ⇒ كياناتُها، وأوّلُها صاحبُ يوم البداية. ومفتاحا المؤشّرين مرادفان للمبيعات */
    private const GROUPS = [
        'orders' => ['orders', 'order_lines'], 'sales.confirmed' => ['orders', 'order_lines'],
        'invoices' => ['invoices', 'invoice_lines'], 'sales.invoiced' => ['invoices', 'invoice_lines'],
        'books' => ['ledger', 'accounts'], 'aging' => ['ledger', 'accounts', 'reconciles'], 'payments' => ['payments'],
        'stock' => ['stock'], 'purchases' => ['purchases', 'purchase_lines'], 'customers' => ['partners'], 'products' => ['products'],
    ];

    /** يومُ المستند وما يدخل رقماً من أحواله. والمخزونُ لقطةٌ بلا تاريخ: لا بدايةَ له */
    private const DAYS = [
        'orders' => ['order_day', [['state' => 'sale'], ['state' => 'done']]],
        'invoices' => ['invoice_day', [['state' => 'posted', 'move_type' => 'out_invoice'], ['state' => 'posted', 'move_type' => 'out_refund']]],
        'ledger' => ['entry_day', [['state' => 'posted']]],
        'payments' => ['paid_day', [['state' => 'posted'], ['state' => 'in_process'], ['state' => 'paid']]],
        'purchases' => ['order_day', [['state' => 'purchase'], ['state' => 'done']]],
    ];

    /**
     * @param  Collection<int, OdooCompany>  $sources  من `MirrorScope` حصراً
     * @param  string  $entityGroup  `orders` · `invoices` · `books` · `aging` · `payments` · `stock` · `purchases` · `customers` · `products` (أو `sales.confirmed` · `sales.invoiced`)
     * @return array{state: string, complete_through: ?CarbonImmutable, first_completed_at: ?CarbonImmutable, since_day: ?string, held: int, absent: list<string>, unmatched: ?string}
     *         الوقتان بتوقيت المنشأة. و`since_day` أوّلُ يومٍ له مستندٌ يدخل المؤشّر: ما قبله «غيرُ متاح».
     *         و`held` صفوفٌ وصلت ولم تُحفظ بعد: الرقمُ ينقصها. و`absent` أسماءُ ما ليس مثبّتاً في المصدر.
     */
    public static function for(Collection $sources, string $entityGroup): array
    {
        $entities = self::entities($entityGroup);
        $none = ['state' => 'none', 'complete_through' => null, 'first_completed_at' => null, 'since_day' => null, 'held' => 0, 'absent' => [], 'unmatched' => null];
        if ($sources->isEmpty()) return $none;

        $conns = $sources->pluck('connection_id')->unique()->values()->all();
        $held = OdooSyncReject::query()->whereIn('connection_id', $conns)->whereIn('entity', $entities)
            ->where(fn ($q) => $q->whereNull('odoo_company_id')->orWhereIn('odoo_company_id', $sources->pluck('id')->all()))->count();
        // للمجالات مؤشّرٌ لكلِّ شركة (`ledger@3`)، وللمبيعات مؤشّرٌ للحساب كلِّه
        $keys = [];
        foreach ($sources as $s) foreach ($entities as $e) $keys[] = [$s->connection_id, $e, $e . '@' . $s->odoo_id];
        $rows = OdooSyncCursor::query()->whereIn('connection_id', $conns)->whereIn('entity', array_unique(array_merge(array_column($keys, 1), array_column($keys, 2))))
            ->get(['connection_id', 'entity', 'complete_through_utc', 'first_completed_at', 'absent_at'])->keyBy(fn ($c) => $c->connection_id . '|' . $c->entity);
        $cursors = array_map(fn (array $k) => $rows["{$k[0]}|{$k[2]}"] ?? $rows["{$k[0]}|{$k[1]}"] ?? null, $keys);
        $absent = [];
        foreach ($cursors as $i => $c) if ($c?->absent_at !== null) $absent[$keys[$i][1]] = ReadModels::spec($keys[$i][1])['label'];
        $none = ['held' => $held, 'absent' => array_values($absent)] + $none;
        $ids = OdooSyncCursor::query()->whereIn('connection_id', $conns)->whereIn('entity', array_map(fn (string $k) => $k . '#ids', array_unique(array_merge(array_column($keys, 1), array_column($keys, 2)))))
            ->where('failures', '>', 0)->orderBy('entity')->orderBy('connection_id')->get(['connection_id', 'entity', 'last_error'])->keyBy(fn ($c) => $c->connection_id . '|' . $c->entity);
        foreach ($keys as $k) {
            $bad = $ids["{$k[0]}|{$k[2]}#ids"] ?? $ids["{$k[0]}|{$k[1]}#ids"] ?? null;
            if ($bad !== null) $none['unmatched'] ??= ReadModels::spec($k[1])['label'] . ': ' . rtrim((string) $bad->last_error, '. ');
        }
        foreach ($cursors as $c) if ($c === null || $c->first_completed_at === null || $c->complete_through_utc === null) return ['state' => 'never'] + $none;

        $tz = (string) config('app.timezone');
        $through = CarbonImmutable::parse((string) min(array_map(fn ($c) => (string) $c->complete_through_utc, $cursors)), 'UTC')->setTimezone($tz);

        return [
            'state' => $through->lt(CarbonImmutable::now($tz)->subHours(self::STALE_HOURS)) ? 'stale' : 'ok',
            'complete_through' => $through,
            'first_completed_at' => CarbonImmutable::parse((string) max(array_map(fn ($c) => (string) $c->first_completed_at, $cursors)), $tz),
            'since_day' => self::since($sources->pluck('id')->all(), $entities[0]),
        ] + $none;
    }

    /** الجملةُ التي تُكتب بجانب الرقم حين يُرفض التطابق @return list<string> */
    public static function unmatchedNote(?string $why): array
    {
        return $why === null ? [] : ["رُفضت مطابقةُ ما عندنا بما في أودو، فقد يدخل في الرقم ما حُذف هناك. {$why}."];
    }

    /** كياناتُ مجموعة @return list<string> */
    public static function entities(string $group): array
    {
        return self::GROUPS[$group] ?? throw new \InvalidArgumentException("مجموعةٌ غيرُ معروفة: {$group}");
    }

    /** @param list<string> $companyIds */
    private static function since(array $companyIds, string $entity): ?string
    {
        if (! isset(self::DAYS[$entity])) return null;
        [$col, $kinds] = self::DAYS[$entity];
        $days = [];
        // قيمةٌ واحدةٌ لكلِّ (شركة، حالة) من رأس الفهرس، لا مسحٌ لكلِّ المستندات قبل كلِّ رقم
        foreach ($companyIds as $id) {
            foreach ($kinds as $is) {
                $days[] = DB::table(ReadModels::spec($entity)['table'])->where('odoo_company_id', $id)->where($is)->whereNull('removed_at')
                    ->whereNotNull($col)->orderBy($col)->limit(1)->value($col);
            }
        }
        $days = array_filter($days);

        return $days === [] ? null : substr((string) min($days), 0, 10);
    }
}
