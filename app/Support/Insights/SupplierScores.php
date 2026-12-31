<?php

namespace App\Support\Insights;

use App\Support\Finance\Currency;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * بطاقة أداء الموردين من سجل المشتريات الفعلي: عدد الأوامر، الإنفاق،
 * نسبة الالتزام بالمواعيد (الأوامر المستلمة التي بلغت حالتها في موعدها أو قبله)،
 * المرتجعات والإلغاءات، الأوامر المفتوحة، وغير المسدَّد — مع التقييم اليدوي للجودة.
 *
 * **ولكلِّ قارئٍ حسابُه:** الموردون والمشترياتُ في نطاقه، وبلا `purchases:v` لا رقمَ من المشتريات.
 * والمشتقُّ من حقلٍ محجوبٍ محجوبٌ معه (`see`)، حتى ترتيبُ القائمة. والإنفاقُ بعملته: لا تُجمَع عملتان
 * إلا بسعرٍ مسجَّل، وإلا عُرضت كلُّ عملةٍ وحدَها (`money`) وبقي `spend` فارغاً لا رقماً مخلوطاً.
 *
 * ملاحظة صدق: «التسليم في الموعد» يقيس تاريخَ الاستلام المختوم، وما سبق وجودَه يُقدَّر بآخر تحديثٍ للأمر.
 */
final class SupplierScores
{
    private const TTL = 300;

    public static function all(bool $fresh = false): array
    {
        return hub_cached(hub_scope_key('sup:scores') . hub_data_stamp(['suppliers', 'purchases', 'currency_rates']), self::TTL, $fresh, fn () => self::build());
    }

    private static function build(): array
    {
        $buys = self::reads('purchases');
        $may = fn (string|array $keys) => $buys !== null && ! FieldMask::hidden('purchases', ['supplierId', ...(array) $keys]);
        $see = ['buys' => $buys !== null, 'orders' => $may([]), 'spend' => $may(['amount', 'currency']), 'state' => $may('status'),
                'time' => $may(['status', 'due', 'receivedAt']), 'unpaid' => $may(['status', 'payState'])];

        $suppliers = FieldMask::rows('suppliers', self::reads('suppliers')?->orderBy('name')->orderBy('id')->get(['id', 'name', 'cat', 'rating']) ?? collect());
        $buys = $see['orders']
            ? $buys->whereNotNull('supplier_id')->orderBy('id')->get(['supplier_id', 'amount', 'currency', 'date', 'created_at', 'status', 'pay_state', 'due', 'received_at', 'updated_at'])->groupBy('supplier_id')
            : collect();
        // عملةٌ واحدةٌ في كلِّ ما اشتُري: يُجمَع بها كما هو. وأكثرُ من عملةٍ: بعملةِ الأساس حين تكفي الأسعارُ المسجَّلة
        $one = $buys->only($suppliers->pluck('id')->all())->flatten(1)->map(fn ($p) => Currency::canon($p->currency))->unique()->count() < 2;

        $rows = $suppliers->map(fn ($s) => self::card($s, $buys[$s->id] ?? collect(), $see, $one))->all();
        // الأكثر إنفاقاً أولاً (حيث القرار أهم) — ومن لا يرى الإنفاقَ لا يدلّه عليه الترتيب
        if ($see['spend']) usort($rows, fn ($a, $b) => $b['spend'] <=> $a['spend'] ?: $b['orders'] <=> $a['orders']);

        $money = [];
        foreach ($rows as $r) foreach ($r['money'] as $c => $v) $money[$c] = round(($money[$c] ?? 0) + $v, 3);
        $known = $see['spend'] && ! in_array(null, array_column($rows, 'spend'), true);

        return ['rows' => $rows, 'see' => $see, 'cur' => $one ? (string) (array_key_first($money) ?? Currency::canon(null)) : Currency::base(), 'converted' => ! $one && $known, 'totals' => [
            'suppliers' => count($rows),
            'spend' => $known ? round((float) array_sum(array_column($rows, 'spend')), 2) : null,
            'money' => $money,
            'atRisk' => $see['time'] ? count(array_filter($rows, fn ($r) => $r['score'] !== null && $r['score'] < 50)) : null,
            // بلا درجة = لا تسليم بعد (سواء بلا أوامر أو أوامر مفتوحة/مسودّات فقط)
            'noHistory' => $see['time'] ? count(array_filter($rows, fn ($r) => $r['score'] === null)) : null,
        ]];
    }

    /** @param array<string, bool> $see */
    private static function card(object $s, Collection $po, array $see, bool $one): array
    {
        $received = $po->where('status', 'مستلم');
        // المرتجعات مسؤولية المورد؛ الإلغاء غالباً قرارنا فلا يُحتسب ضده
        $returned = $po->where('status', 'مرتجع')->count();
        $unpaid = $po->filter(fn ($p) => ! in_array($p->pay_state, ['مدفوع', 'مسدد'], true)
            && in_array($p->status, ['مستلم', 'أُرسل للمورد', 'معتمد'], true))->count();

        // الالتزام بالموعد: تاريخ الاستلام الصريح (يُختم عند إجراء الاستلام) هو
        // القياس — وآخر التحديث بديلٌ تقديري للأوامر السابقة لوجود العمود
        $withDue = $received->filter(fn ($p) => filled($p->due));
        $onTime = $withDue->filter(fn ($p) => Carbon::parse($p->received_at ?? $p->updated_at)->startOfDay()->lte(Carbon::parse($p->due)->startOfDay()))->count();
        $onTimeRate = $see['time'] && $withDue->count() ? (int) round($onTime / $withDue->count() * 100) : null;

        // قاعدة نسبة المرتجعات: الأوامر **المسلَّمة فعلاً** (مستلمة + مرتجعة) لا كل
        // الأوامر بما فيها المسودّات — ولا درجة لمن لم يُسلَّم منه شيء بعد
        $delivered = $received->count() + $returned;
        $state = fn (int $n) => $see['state'] ? $n : null;

        $money = [];
        foreach ($see['spend'] ? $po : [] as $p) $money[$c = Currency::canon($p->currency)] = ($money[$c] ?? 0.0) + (float) $p->amount;
        $spend = $one ? (float) array_sum($money)
            : hub_money_base_total($po->map(fn ($p) => ['amount' => $p->amount, 'currency' => $p->currency, 'date' => $p->date ?: $p->created_at]), 'amount', 'currency', 'date');

        return [
            'id' => $s->id, 'name' => $s->name, 'cat' => $s->cat,
            // نجمات التقييم اليدوي: عدّ ⭐ في نص التقييم
            'stars' => substr_count((string) $s->rating, '⭐') ?: null, 'ratingLabel' => (string) $s->rating,
            'orders' => $see['orders'] ? $po->count() : null, 'spend' => $see['spend'] ? $spend : null, 'money' => $money,
            'received' => $state($received->count()), 'returned' => $state($returned), 'cancelled' => $state($po->where('status', 'ملغى')->count()),
            'open' => $state($po->whereIn('status', ['معتمد', 'أُرسل للمورد', 'بانتظار الاعتماد'])->count()),
            'unpaid' => $see['unpaid'] ? $unpaid : null, 'delivered' => $state($delivered),
            'onTimeRate' => $onTimeRate, 'onTimeBase' => $see['time'] ? $withDue->count() : null,
            'score' => $see['time'] ? hub_supplier_score_calc($onTimeRate, $delivered, $returned) : null,
        ];
    }

    /** جدولُ الوحدة بصلاحية القارئ ونطاقه؛ وبلا مستخدمٍ (طرفيّةٌ ومهمّةٌ مجدولة) كلُّه */
    private static function reads(string $module): ?\Illuminate\Contracts\Database\Query\Builder
    {
        return auth()->check() ? hub_read($module) : DB::table((string) hub_mod($module)['table'])->whereNull('deleted_at');
    }
}
