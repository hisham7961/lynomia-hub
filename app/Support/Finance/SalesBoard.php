<?php

namespace App\Support\Finance;

use App\Models\Quote;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * لوحةُ العروض والفرص (CPQ د)، لا مبيعاتٌ منفّذة: تلك من أودو في `CompanySalesController` — أرقامٌ ذاتُ معنًى تجاريّ لا زخرفة.
 *
 * **لا محرّكَ عملات في النظام**، فكلُّ مبلغٍ يُجمَّع **مجمَّعاً بالعملة** (لا خلطَ
 * جنيهٍ بدولار)، وتُوسَم «مختلطة» عند تعدّدها. القيمُ من `quotes` القائمة و`clients`
 * (خطّ الأنابيب) — بلا جدولٍ جديد. تُقرأ منطَّقةً بنطاق المستخدم وصلاحيته.
 *
 * وما اشتُقّ من حقلٍ محجوبٍ عن القارئ محجوبٌ معه، ويقول `see` أيُّ أرقامِ اللوحة له.
 */
class SalesBoard
{
    /** حالاتٌ مقبولة/مربوحة */
    protected const ACCEPTED = ['مقبول', 'محوّل'];
    /** حالاتٌ مرسَلةٌ للعميل (قيد التفاوض) */
    protected const SENT = ['مُرسل', 'قيد التفاوض', 'اطُّلع عليه', 'طُلب تعديل'];
    /** حالاتٌ داخليةٌ قبل الإرسال */
    protected const DRAFT = ['مسودة', 'مراجعة داخلية', 'معتمد'];
    /** حالاتٌ خاسرة/منتهية */
    protected const LOST = ['مرفوض', 'منتهي', 'ملغى'];

    public static function data(): array
    {
        return hub_screen('sales.reach', 120, function () {
            $see = self::sees();
            $q = fn () => hub_scope(Quote::whereNull('deleted_at'), 'quotes');
            $rows = (clone $q())->get([
                'id', 'status', 'total', 'cost', 'discount', 'mrr', 'arr', 'currency',
                'owner_id', 'sent_at', 'accepted_at', 'valid', 'meta',
            ]);

            $accepted = $rows->whereIn('status', self::ACCEPTED);
            $sent = $rows->whereIn('status', self::SENT);
            $draft = $rows->whereIn('status', self::DRAFT);
            $lost = $rows->whereIn('status', self::LOST);

            // معدّلُ الفوز: مقبول ÷ (مقبول + خاسر) — على المحسوم فقط
            $decided = $accepted->count() + $lost->count();
            $winRate = $decided > 0 ? (int) round($accepted->count() * 100 / $decided) : null;

            // تحويلُ العرض إلى مشروع: كم من المقبول صار مشروعاً فعلاً
            $converted = $accepted->filter(fn ($r) => ! empty(((array) $r->meta)['project_id']))->count();
            $convRate = $accepted->count() > 0 ? (int) round($converted * 100 / $accepted->count()) : null;

            // متوسّطُ الهامش والخصم على المقبول (الهامش داخليّ)
            $marg = ! $see['margin'] ? collect() : $accepted->map(fn ($r) => (float) $r->total > 0 ? round(((float) $r->total - (float) $r->cost) / (float) $r->total * 100, 1) : null)
                ->filter(fn ($m) => $m !== null);
            $avgMargin = $marg->isNotEmpty() ? round($marg->avg(), 1) : null;
            $discs = ! $see['discount'] ? collect() : $accepted->map(fn ($r) => (float) $r->total + (float) $r->discount > 0
                ? round((float) $r->discount / ((float) $r->total + (float) $r->discount) * 100, 1) : 0.0);
            $avgDisc = $discs->isNotEmpty() ? round($discs->avg(), 1) : null;

            // متوسّطُ أيام القبول (من الإرسال للقبول)
            $days = $accepted->filter(fn ($r) => $r->sent_at && $r->accepted_at)
                ->map(fn ($r) => \Illuminate\Support\Carbon::parse($r->sent_at)->diffInDays(\Illuminate\Support\Carbon::parse($r->accepted_at)));
            $avgDays = $days->isNotEmpty() ? (int) round($days->avg()) : null;

            // ينتهي قريباً: عروضٌ مفتوحةٌ صلاحيتُها خلال ٧ أيام
            $openStatuses = array_merge(self::SENT, self::DRAFT);
            $expiring = $rows->whereIn('status', $openStatuses)->filter(function ($r) {
                if (! $r->valid) return false;
                $d = \Illuminate\Support\Carbon::parse($r->valid);

                return $d->gte(now()->startOfDay()) && $d->lte(now()->addDays(7)->endOfDay());
            })->count();

            // كم بلغ كلَّ خطوة، لا كم يقف عندها: المقبولُ أُرسل، والمرفوضُ رآه العميل، وما انتهى أو أُلغي أُرسل إن خُتم إرسالُه
            $reached = $rows->filter(fn ($r) => $r->sent_at !== null || in_array($r->status, [...self::SENT, ...self::ACCEPTED, 'مرفوض'], true));
            $built = $accepted->filter(fn ($r) => ! empty(((array) $r->meta)['project_id']));
            $reach = [];
            foreach (['made' => ['كُتبت', $rows], 'sent' => ['أُرسلت إلى العميل', $reached], 'accepted' => ['قُبلت', $accepted], 'built' => ['صارت مشروعاً', $built]] as $k => [$name, $of]) {
                $reach[] = ['key' => $k, 'name' => $name, 'value' => $of->count(), 'money' => $see['total'] ? self::byCur($of) : null];
            }

            return [
                'see' => $see, 'reach' => $reach,
                'counts' => [
                    'draft' => $draft->count(), 'sent' => $sent->count(),
                    'accepted' => $accepted->count(), 'lost' => $lost->count(),
                    'expiring' => $expiring,
                ],
                'valueByCur' => $see['total'] ? [
                    'draft' => self::byCur($draft), 'sent' => self::byCur($sent), 'accepted' => self::byCur($accepted),
                ] : ['draft' => null, 'sent' => null, 'accepted' => null],
                'recurringByCur' => $see['recurring'] ? [
                    'mrr' => self::byCur($accepted, 'mrr'), 'arr' => self::byCur($accepted, 'arr'),
                ] : ['mrr' => null, 'arr' => null],
                'winRate' => $winRate, 'convRate' => $convRate, 'converted' => $converted,
                'avgMargin' => $avgMargin, 'avgDisc' => $avgDisc, 'avgDays' => $avgDays,
                'byOwner' => $see['owners'] ? self::byOwner($accepted, $see['total']) : [],
                'lostReasons' => $see['reasons'] ? self::lostReasons() : [],
                'pipeline' => $see['pipeline'] ? self::pipeline($see) : [],
            ];
        }, ['quotes', 'clients']);
    }

    /** أيُّ أرقامِ اللوحة لا يكشف محجوباً عن هذا القارئ؟ @return array<string, bool> */
    private static function sees(): array
    {
        $q = fn (string ...$keys) => ! FieldMask::hidden('quotes', array_values($keys));
        $c = fn (string ...$keys) => ! FieldMask::hidden('clients', array_values($keys));

        return [
            'stage' => $q('status'), 'expiring' => $q('status', 'valid'), 'total' => $q('status', 'total', 'currency'),
            // والمتكرّرُ يُحسب من بنود العرض
            'recurring' => $q('status', 'total', 'amount', 'items', 'currency'),
            'margin' => $q('status', 'total', 'cost'), 'discount' => $q('status', 'total', 'discount'), 'owners' => $q('status', 'ownerId'),
            'pipeline' => $c('stage'), 'value' => $c('stage', 'value'), 'weighted' => $c('stage', 'value', 'prob'), 'reasons' => $c('stage', 'lostReason'),
        ];
    }

    /** مجموعُ حقلٍ مجمَّعاً بالعملة (افتراضاً total) */
    protected static function byCur($rows, string $field = 'total'): array
    {
        $out = [];
        foreach ($rows as $r) {
            $cur = Currency::label($r->currency, (string) setting('app.currency', 'د.ك'));
            $out[$cur] = round(($out[$cur] ?? 0) + (float) $r->{$field}, 3);
        }
        arsort($out);

        return $out;
    }

    /**
     * أعلى المسؤولين بقيمة المقبول وعدده.
     *
     * **والمجموعُ يمرّ بمحرّكِ الصرف** (v2.542): بائعٌ له صفقةٌ بالدولارِ وأخرى
     * بالدينار كان يُجمَع له رقمٌ لا يُمثّل شيئاً ثمّ يُوسَم «مخلوط» — ويُرتَّب
     * به بين زملائه. فإن سجّل المالكُ سعرَ الزوجِ صار الرقمُ محوَّلاً بعملةِ
     * الأساسِ ومُعلَناً `converted`، **وصحَّ الترتيبُ تبعاً له**. وبلا سعرٍ
     * يبقى الخامُ ويبقى العلمُ كما كانا حرفاً بحرف.
     *
     * والتاريخُ `accepted_at` لا اليوم: صفقةُ يناير بسعرِ يناير.
     */
    protected static function byOwner($accepted, bool $seesTotal = true): array
    {
        $g = $accepted->groupBy('owner_id')->map(function ($rows) use ($seesTotal) {
            $m = hub_money_sum($rows, 'total', 'currency', 'accepted_at');

            return ['count' => $rows->count(), 'value' => $seesTotal ? $m['total'] : null,
                    'cur' => $m['cur'], 'mixed' => $m['mixed'],
                    'converted' => $m['converted'], 'missing' => $m['missing']];
        })->sortByDesc($seesTotal ? 'value' : 'count')->take(10);
        $names = hub_ref_labels('users', $g->keys()->filter()->values()->all());

        return $g->map(fn ($v, $k) => $v + ['name' => $names[$k] ?? '—'])->values()->all();
    }

    /** أسبابُ الخسارة من خطّ أنابيب العملاء (stage=خسارة) */
    protected static function lostReasons(): array
    {
        if (! Schema::hasTable('clients')) return [];
        try {
            return hub_scope(DB::table('clients')->whereNull('deleted_at'), 'clients')
                ->where('stage', 'خسارة')->whereNotNull('lost_reason')
                ->select('lost_reason', DB::raw('COUNT(*) as n'))
                ->groupBy('lost_reason')->orderByDesc('n')->limit(8)
                ->get()->map(fn ($r) => ['reason' => $r->lost_reason, 'n' => (int) $r->n])->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * تنبّؤُ خطّ الأنابيب (مرجَّح): مراحلُ العميل المفتوحة × احتمالِ الإغلاق.
     * القيمُ بلا عملةٍ صريحةٍ تُنسَب للعملة الافتراضية (لا محرّك تحويل).
     */
    protected static function pipeline(array $see = ['value' => true, 'weighted' => true]): array
    {
        if (! Schema::hasTable('clients')) return ['weighted' => 0, 'open' => 0];
        $open = ['عميل محتمل', 'تم التواصل', 'عرض سعر', 'تفاوض'];
        $rows = hub_scope(DB::table('clients')->whereNull('deleted_at'), 'clients')
            ->whereIn('stage', $open)->get(['value', 'prob', 'stage']);
        $weighted = round($rows->sum(fn ($r) => (float) $r->value * (float) ($r->prob ?: 0) / 100), 3);
        $raw = round($rows->sum(fn ($r) => (float) $r->value), 3);

        /*
         * **«٠» تعني «لم يُقَس» لا «صفرٌ متوقَّع»** (مجلس الخبراء · PROD-09).
         *
         * طبعت اللوحةُ **«التنبّؤ المرجَّح = 0.000»** بجانب خطِّ أنابيبَ خامٍ قدرُه
         * ٢٥١٬٠٠٠ — والسببُ أنّ **لا صفقةَ واحدةً تحمل احتمالَ إغلاق**. فالرقمُ
         * ليس تنبّؤاً بصفرٍ بل **غيابَ مُدخَل**، والفرقُ أنّ الأوّلَ قرارٌ والثاني
         * نقصُ بيانات. والمنتجُ يعرف الصوابَ ويستعمل «—» في مواضعَ أخرى.
         *
         * **ولا يُخفى شيء:** الرقمُ الخامُ باقٍ، والعدُّ باقٍ، والحقلُ باقٍ — وإنّما
         * يُعلَن أنّ المرجَّحَ لم يُقَس بعد، فيُرسَل البائعُ إلى **حقلِ الاحتمال**.
         */
        $hasProb = $rows->contains(fn ($r) => (float) ($r->prob ?? 0) > 0);

        return ['weighted' => $see['weighted'] ? $weighted : null, 'raw' => $see['value'] ? $raw : null, 'open' => $rows->count(),
                'weighted_measured' => $hasProb,
                'cur' => (string) setting('app.currency', 'د.ك')];
    }
}
