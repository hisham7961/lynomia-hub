<?php

namespace App\Support\Sources;

use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\Mirror\OdooSyncReject;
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
 * وعند أكثرَ من مصدرٍ يحكم أسوأُها: `complete_through` أقدمُها، و`first_completed_at` آخرُها.
 */
final class MirrorFreshness
{
    public const STALE_HOURS = 6;

    /** المجموعةُ ⇒ كياناتُها. ومفتاحا المؤشّرين مرادفان لها */
    private const GROUPS = [
        'orders' => ['orders', 'order_lines'], 'sales.confirmed' => ['orders', 'order_lines'],
        'invoices' => ['invoices', 'invoice_lines'], 'sales.invoiced' => ['invoices', 'invoice_lines'],
        'books' => ['ledger', 'accounts'], 'aging' => ['ledger', 'accounts', 'reconciles'], 'payments' => ['payments'],
    ];

    /** أوّلُ كيانٍ في المجموعة ⇒ جدولُه وعمودُ يومه وما يدخل الرقمَ من صفوفه */
    private const FIRST_DAY = [
        'orders' => ['odoo_sales_orders', 'order_day', [['state' => 'sale'], ['state' => 'done']]],
        'invoices' => ['odoo_invoices', 'invoice_day', [['state' => 'posted', 'move_type' => 'out_invoice'], ['state' => 'posted', 'move_type' => 'out_refund']]],
        'ledger' => ['odoo_ledger_lines', 'entry_day', [['state' => 'posted']]],
        'payments' => ['odoo_payments', 'paid_day', [['state' => 'posted'], ['state' => 'paid'], ['state' => 'in_process'], ['state' => 'reconciled']]],
    ];

    /**
     * @param  Collection<int, OdooCompany>  $sources  من `MirrorScope` حصراً
     * @param  string  $entityGroup  مفتاحٌ من `GROUPS`: `orders` · `invoices` · `books` · `aging` · `payments`
     * @return array{state: string, complete_through: ?CarbonImmutable, first_completed_at: ?CarbonImmutable, since_day: ?string, held: int}
     *         الوقتان بتوقيت المنشأة. و`since_day` أوّلُ يومٍ له مستندٌ يدخل المؤشّر: ما قبله «غيرُ متاح».
     *         و`held` صفوفٌ وصلت ولم تُحفظ بعد: الرقمُ ينقصها.
     */
    public static function for(Collection $sources, string $entityGroup): array
    {
        $entities = self::GROUPS[$entityGroup] ?? throw new \InvalidArgumentException("مجموعةٌ غيرُ معروفة: {$entityGroup}");
        $none = ['state' => 'none', 'complete_through' => null, 'first_completed_at' => null, 'since_day' => null, 'held' => 0];
        if ($sources->isEmpty()) return $none;

        $conns = $sources->pluck('connection_id')->unique()->values()->all();
        $held = OdooSyncReject::query()->whereIn('connection_id', $conns)->whereIn('entity', $entities)->count();
        $cursors = OdooSyncCursor::query()->whereIn('connection_id', $conns)->whereIn('entity', $entities)
            ->whereNotNull('first_completed_at')->whereNotNull('complete_through_utc')->get(['complete_through_utc', 'first_completed_at']);
        if ($cursors->count() < count($conns) * count($entities)) return ['state' => 'never', 'held' => $held] + $none;

        $tz = (string) config('app.timezone');
        $through = CarbonImmutable::parse((string) $cursors->min('complete_through_utc'), 'UTC')->setTimezone($tz);

        return [
            'state' => $through->lt(CarbonImmutable::now($tz)->subHours(self::STALE_HOURS)) ? 'stale' : 'ok',
            'complete_through' => $through,
            'first_completed_at' => CarbonImmutable::parse((string) $cursors->max('first_completed_at'), $tz),
            'since_day' => self::since($sources->pluck('id')->all(), $entities[0]),
            'held' => $held,
        ];
    }

    /** @param list<string> $companyIds */
    private static function since(array $companyIds, string $entity): ?string
    {
        [$table, $col, $kinds] = self::FIRST_DAY[$entity];
        $days = [];
        // قيمةٌ واحدةٌ لكلِّ (شركة، حالة) من رأس الفهرس، لا مسحٌ لكلِّ المستندات قبل كلِّ رقم
        foreach ($companyIds as $id) {
            foreach ($kinds as $is) {
                $days[] = DB::table($table)->where('odoo_company_id', $id)->where($is)->whereNull('removed_at')
                    ->whereNotNull($col)->orderBy($col)->limit(1)->value($col);
            }
        }
        $days = array_filter($days);

        return $days === [] ? null : substr((string) min($days), 0, 10);
    }
}
