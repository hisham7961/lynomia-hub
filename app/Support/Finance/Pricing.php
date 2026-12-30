<?php

namespace App\Support\Finance;

use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الباقات والتسعير — من جدولٍ مسطّح إلى **قرارِ تسعير**.
 *
 * الوحدة تحمل منذ البداية كل ما يلزم قراراً حقيقياً: سعرٌ وتكلفةُ وحدةٍ وسعرٌ
 * سابق وتاريخُ تغييرٍ وحدودٌ ومزايا وسوقٌ مستهدف — وبجانبها المنافسون بأسعارهم
 * ومددِ تجاربهم. ثم تُعرض كلها **صفوفاً في جدول** فلا يظهر أن باقةً تُباع تحت
 * تكلفتها، ولا أن سعراً لم يُمسّ منذ سنتين، ولا أين نقف من السوق.
 *
 * هنا تُقرأ معاً: بطاقاتٌ لكل خدمة، وهامشٌ لكل باقة، ومقارنةٌ بالمنافس على
 * الخدمة نفسها، وتاريخُ آخر تغييرٍ واتجاهُه — ثم **ما يستحق قراراً اليوم**.
 */
class Pricing
{
    public const TTL = 600;

    /**
     * قارئٌ محروس: الشاشة تُفتح بصلاحية «الباقات» وكانت تقرأ الخدمات والمنافسين
     * والتطبيقات خاماً — فيرى صاحبُ الباقات تكلفةَ الخدمات وميزةَ المنافسين
     * وإن حُجبت عنه في وحداتها.
     */
    protected static function live(string $t)
    {
        $module = ['pricing_plans' => 'plans', 'services' => 'services',
                   'competitors' => 'competitors', 'applications' => 'apps'][$t] ?? null;
        if ($module) return hub_read($module);

        return DB::table($t)->when(\App\Support\Platform\SchemaCache::hasColumn($t, 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'));
    }

    /** التكلفة والهامش حقولٌ قد تُحجب — والباقة تُعرض بلاهما لا بهما مكشوفَين */
    public static function seesCost(): bool
    {
        return ! hub_masked('services', 'cost') && ! hub_masked('plans', 'unitCost');
    }

    /** الكتالوج: خدمةٌ ← باقاتها ← منافسوها، مع الشعار والهامش */
    public static function catalog(): array
    {
        if (! self::live('pricing_plans')) return [];

        // والحقلُ المحجوبُ يسقط من الصفّ عند القراءة، فلا يبلغ بطاقةً ولا هامشاً ولا ملاحظة
        $plans = FieldMask::rows('plans', self::live('pricing_plans')->get());
        if ($plans->isEmpty()) return [];

        $services = self::live('services')
            ? FieldMask::rows('services', self::live('services')->get(['id', 'name', 'kind', 'price', 'cost', 'currency', 'cycle', 'project_id', 'status']))->keyBy('id')
            : collect();

        // شعار المنتج: تطبيقُ المشروع نفسه — فالباقة تُعرض بوجهٍ يعرفه العميل
        $logos = [];
        if (self::live('applications')) {
            foreach (FieldMask::rows('apps', self::live('applications')->whereNotNull('logo_id')
                ->get(['project_id', 'logo_id', 'name'])) as $a) {
                if ($a->project_id && $a->logo_id && ! isset($logos[$a->project_id])) {
                    $logos[$a->project_id] = ['logo' => $a->logo_id, 'app' => $a->name];
                }
            }
        }

        $rivals = self::live('competitors')
            ? FieldMask::rows('competitors', self::live('competitors')->whereNotNull('service_id')
                ->get(['id', 'name', 'service_id', 'price_from', 'price_to', 'currency', 'billing',
                       'free_tier', 'trial_days', 'our_edge', 'their_edge', 'positioning']))
                ->groupBy('service_id')
            : collect();
        // نطاقُ السوق داخل عملةٍ واحدة: بلا رؤيةِ العملة لا يُقارَن سعرٌ بسعر
        $noBand = FieldMask::hidden('competitors', ['priceFrom', 'priceTo', 'currency']) || FieldMask::hidden('plans', 'currency');

        $out = [];
        foreach ($plans->groupBy('service_id') as $sid => $group) {
            $svc = $services[$sid] ?? null;
            $pid = $svc->project_id ?? null;

            $rows = $group->map(fn ($p) => self::plan($p))
                ->sortBy(fn ($p) => $p['free'] ? -1 : ($p['price'] ?? INF))->values()->all();

            $comp = collect($rivals[$sid] ?? [])->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name,
                'from' => $c->price_from !== null ? (float) $c->price_from : null,
                'to' => $c->price_to !== null ? (float) $c->price_to : null,
                'currency' => $c->currency, 'billing' => $c->billing,
                'free' => (bool) $c->free_tier, 'trial' => $c->trial_days,
                'ourEdge' => $c->our_edge, 'theirEdge' => $c->their_edge, 'pos' => $c->positioning,
            ])->values()->all();

            $paid = collect($rows)->filter(fn ($r) => ! $r['free'] && $r['price'] !== null);
            // عملةُ باقتنا الأدنى — بها يُقاس نطاقُ السوق وبها تُكتب أرقامُ الملاحظة
            $entryPlan = $paid->sortBy('price')->first();
            $entryCur = $entryPlan['currency'] ?? null;

            $out[] = [
                'serviceId' => $sid,
                'service'   => $svc->name ?? (FieldMask::hidden('plans', 'serviceId') ? 'باقاتٌ خدمتُها محجوبة عن دورك' : 'باقاتٌ بلا خدمة'),
                'kind'      => $svc->kind ?? null,
                'status'    => $svc->status ?? null,
                // **باقةٌ بلا خدمةٍ مرئية**: حُذفت، أو خارج نطاق القارئ، أو
                // `service_id` يشير إلى ما لم يعد موجوداً. بقيّةُ الحقول تُقرأ
                // بـ`??` وهذا كان يُقرأ خاماً — و«قراءةُ خاصيةٍ على null» تحذيرٌ
                // يحوّله Laravel إلى استثناء، **فيسقط الكتالوج كلُّه بصفٍّ واحد**.
                'opex'      => ($svc?->cost ?? null) !== null && self::seesCost() ? (float) $svc->cost : null,
                'opexCur'   => $svc->currency ?? null,
                'projectId' => $pid,
                'logo'      => $logos[$pid]['logo'] ?? null,
                'appName'   => $logos[$pid]['app'] ?? null,
                'plans'     => $rows,
                'rivals'    => $comp,
                'entry'     => $paid->min('price'),
                'entryCur'  => $entryCur,
                'top'       => $paid->max('price'),
                'market'    => self::marketBand($noBand ? [] : $comp, $entryCur),
            ];
        }

        usort($out, fn ($a, $b) => count($b['plans']) <=> count($a['plans']));

        return $out;
    }

    /** باقةٌ واحدة بهامشها وتاريخ سعرها */
    protected static function plan($p): array
    {
        $price = $p->price !== null ? (float) $p->price : null;
        $cost  = $p->unit_cost !== null && self::seesCost() ? (float) $p->unit_cost : null;
        $free  = (bool) ($p->free_tier ?? false);

        $margin = ($price !== null && $cost !== null && $price > 0)
            ? (int) round(($price - $cost) / $price * 100) : null;

        $prev = $p->prev_price !== null ? (float) $p->prev_price : null;
        $changed = $p->price_changed_at ?: null;
        $dir = ($prev !== null && $price !== null)
            ? ($price > $prev ? 'up' : ($price < $prev ? 'down' : 'same')) : null;

        return [
            'id' => $p->id, 'name' => $p->name, 'price' => $price, 'currency' => $p->currency,
            'cycle' => $p->cycle, 'market' => $p->market, 'free' => $free,
            'limits' => self::lines($p->limits), 'features' => self::lines($p->features),
            'addons' => $p->addons, 'discounts' => $p->discounts,
            'cost' => $cost, 'margin' => $margin,
            'belowCost' => $price !== null && $cost !== null && ! $free && $price < $cost,
            'prev' => $prev, 'dir' => $dir, 'changedAt' => $changed,
            'staleDays' => $changed ? (int) \Illuminate\Support\Carbon::parse($changed)->diffInDays(now()) : null,
            'from' => $p->effective_from, 'status' => $p->status,
        ];
    }

    /** الحدود والمزايا نصٌّ حرّ — تُقسَّم أسطراً لتُعرض قائمةً لا فقرةً */
    protected static function lines(?string $v): array
    {
        $v = trim((string) $v);
        if ($v === '') return [];

        return collect(preg_split('/[\r\n·;،]+/u', $v))
            ->map(fn ($x) => trim((string) $x, " \t-•*"))->filter()->take(12)->values()->all();
    }

    /**
     * نطاق السوق من أسعار المنافسين — أدنى وأعلى ووسيط، **داخل عملةٍ واحدة**.
     *
     * كان النطاق يُبنى من أسعار كل المنافسين بلا نظرٍ إلى `currency` (وهي عمودٌ
     * مقروءٌ فعلاً ومُمرَّرٌ في `$comp`)، ثم تقارن `insights()` باقتَنا بالدينار
     * بأدنى منافسٍ بالدولار وتُفتي بـ«مالٌ متروك على الطاولة». لا محرّكَ تحويلٍ
     * في النظام، والمقارنةُ الصامتة عبر العملات أسوأ من غيابها: فالنطاقُ يُحسب
     * لعملة باقتنا وحدها، ويُترك `byCurrency` لمن أراد عرضَ البقية.
     */
    protected static function marketBand(array $rivals, ?string $currency = null): array
    {
        $default = (string) setting('app.currency', 'د.ك');
        $cur = filled($currency) ? (string) $currency : $default;

        $vals = []; $counts = [];
        foreach ($rivals as $r) {
            $c = filled($r['currency'] ?? null) ? (string) $r['currency'] : $default;
            $counts[$c] = ($counts[$c] ?? 0) + 1;
            foreach ([$r['from'] ?? null, $r['to'] ?? null] as $v) {
                if ($v !== null) $vals[$c][] = (float) $v;
            }
        }

        $band = function (string $c) use ($vals, $counts) {
            $v = collect($vals[$c] ?? [])->sort()->values();

            return $v->isEmpty()
                ? ['currency' => $c, 'min' => null, 'max' => null, 'mid' => null, 'n' => $counts[$c] ?? 0]
                : ['currency' => $c, 'min' => (float) $v->first(), 'max' => (float) $v->last(),
                   'mid' => (float) $v->median(), 'n' => $counts[$c] ?? 0];
        };

        $mine = $band($cur);
        $mine['byCurrency'] = collect(array_keys($counts))->map($band)->values()->all();
        // `n` هنا عددُ المنافسين **القابلين للمقارنة**: صفرٌ يعني «لا نطاق» فتصمت
        // `insights()` بدل أن تفتي بمقارنةٍ عبر عملات
        $mine['others'] = max(0, count($rivals) - ($counts[$cur] ?? 0));

        return $mine;
    }

    /**
     * ما يستحق قراراً اليوم — لا سرداً بل عملاً.
     *
     * كلٌّ منها سؤالٌ لا يجيبه جدولٌ مسطّح: أي باقةٍ تُباع تحت تكلفتها، وأي
     * سعرٍ لم يُمسّ منذ سنتين بينما تتحرّك التكاليف، وأين نقف من السوق.
     */
    public static function insights(?array $catalog = null): array
    {
        $cat = $catalog ?? self::catalog();
        $out = [];
        $seesFree = ! FieldMask::hidden('plans', 'freeTier');

        foreach ($cat as $s) {
            foreach ($s['plans'] as $p) {
                if ($p['belowCost']) {
                    $out[] = ['tone' => 'bad', 'icon' => '🩸', 'title' => 'تُباع تحت تكلفتها',
                        'what' => "{$s['service']} — {$p['name']}",
                        'why' => 'السعر ' . self::money($p['price'], $p['currency'])
                               . ' والتكلفة ' . self::money($p['cost'], $p['currency'])
                               . ' — كل اشتراكٍ جديدٍ يزيد الخسارة لا الإيراد.',
                        'id' => $p['id']];
                } elseif ($p['margin'] !== null && $p['margin'] < 20 && ! $p['free']) {
                    $out[] = ['tone' => 'wn', 'icon' => '📉', 'title' => 'هامشٌ رقيق',
                        'what' => "{$s['service']} — {$p['name']}",
                        'why' => "الهامش {$p['margin']}٪ فقط: أي ارتفاعٍ في التكلفة يقلبها خسارة.",
                        'id' => $p['id']];
                }

                if ($p['staleDays'] !== null && $p['staleDays'] > 730 && ! $p['free']) {
                    $out[] = ['tone' => 'wn', 'icon' => '🕰️', 'title' => 'سعرٌ لم يُمسّ منذ سنتين',
                        'what' => "{$s['service']} — {$p['name']}",
                        'why' => 'آخر تغييرٍ قبل ' . (int) round($p['staleDays'] / 365) . ' سنوات — والتكاليف لا تقف.',
                        'id' => $p['id']];
                }

                // «بلا تكلفة» نقصُ بيانات، لا ما حُجب عن القارئ
                if ($p['cost'] === null && ! $p['free'] && self::seesCost() && $seesFree) {
                    $out[] = ['tone' => 'wn', 'icon' => '❔', 'title' => 'باقةٌ بلا تكلفة وحدة',
                        'what' => "{$s['service']} — {$p['name']}",
                        'why' => 'بلا تكلفةٍ لا هامش، وبلا هامشٍ فالسعر تخمين.',
                        'id' => $p['id']];
                }
            }

            $band = $s['market'];
            // `min`/`max` صارا نطاقَ **عملة باقتنا** وحدها: منافسٌ بعملةٍ أخرى
            // يُترك خارج المقارنة (‏`others`) بدل أن يُقارَن عدديّاً بلا تحويل
            $bCur = $s['entryCur'] ?? null;
            if ($band['n'] && $s['entry'] !== null) {
                if ($band['min'] !== null && $s['entry'] < $band['min']) {
                    $out[] = ['tone' => 'wn', 'icon' => '🏷️', 'title' => 'أرخص من السوق كلّه',
                        'what' => $s['service'],
                        'why' => 'باقتنا الأدنى ' . self::money($s['entry'], $bCur)
                               . ' وأدنى منافسٍ ' . self::money($band['min'], $bCur)
                               . ' — إمّا ميزةٌ مقصودة أو مالٌ متروك على الطاولة.',
                        'id' => $s['serviceId']];
                }
                if ($band['max'] !== null && $s['entry'] > $band['max']) {
                    $out[] = ['tone' => 'wn', 'icon' => '🏔️', 'title' => 'أغلى من السوق كلّه',
                        'what' => $s['service'],
                        'why' => 'حتى باقتنا الأدنى فوق أعلى منافس — يلزمها مبرّرٌ ظاهرٌ للعميل.',
                        'id' => $s['serviceId']];
                }
            }

            $anyFree = collect($s['plans'])->contains(fn ($p) => $p['free']);
            $rivalsFree = collect($s['rivals'])->filter(fn ($r) => $r['free'] || $r['trial'])->count();
            if ($seesFree && ! $anyFree && $rivalsFree && $rivalsFree === count($s['rivals'])) {
                $out[] = ['tone' => 'wn', 'icon' => '🎁', 'title' => 'كل المنافسين يجرّبون ونحن لا',
                    'what' => $s['service'],
                    'why' => "{$rivalsFree} منافسين لديهم باقةٌ مجانية أو تجربة — والعميل يقارن قبل أن يدفع.",
                    'id' => $s['serviceId']];
            }

            if (! count($s['plans'])) {
                $out[] = ['tone' => 'wn', 'icon' => '📭', 'title' => 'خدمةٌ بلا باقات',
                    'what' => $s['service'], 'why' => 'تُباع بسعرٍ واحدٍ أو بالتفاوض — والتفاوض يُضيّع الهامش.',
                    'id' => $s['serviceId']];
            }
        }

        /*
         * خدماتٌ نشطة لا باقة لها إطلاقاً — لا تظهر في الكتالوج أصلاً.
         *
         * **وجودُ الجدول ليس صلاحيةَ قراءته**: `live()` تعيد `null` لمن لا يملك
         * الوحدة، و`null->whereNotNull()` خطأٌ قاتل. الكتالوج يحرس هذا وهذه
         * الفقرة لم تكن تحرسه — فالشاشة تنفتح لمن يملك كل شيء **وتنهار على من
         * يملك بعضه**، وهو الأغلب في منشأةٍ لها أدوار.
         */
        if (Schema::hasTable('services') && Schema::hasTable('pricing_plans')
            && ! FieldMask::hidden('plans', 'serviceId') && ! FieldMask::hidden('services', 'status')
            && self::live('services') && self::live('pricing_plans')) {
            $withPlans = self::live('pricing_plans')->whereNotNull('service_id')->pluck('service_id')->unique()->all();
            $naked = self::live('services')->whereNotIn('id', $withPlans ?: ['-'])
                ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['موقوفة', 'ملغاة', 'مؤرشفة']))
                ->limit(12)->get(['id', 'name']);
            foreach ($naked as $s) {
                $out[] = ['tone' => 'wn', 'icon' => '📭', 'title' => 'خدمةٌ نشطة بلا باقة',
                    'what' => $s->name, 'why' => 'لا سعرَ معلن، فكل بيعةٍ تفاوضٌ من الصفر.', 'id' => $s->id];
            }
        }

        usort($out, fn ($a, $b) => ['bad' => 0, 'wn' => 1][$a['tone']] <=> ['bad' => 0, 'wn' => 1][$b['tone']]);

        return $out;
    }

    protected static function money(?float $v, ?string $cur): string
    {
        if ($v === null) return '—';

        return number_format($v, $v == (int) $v ? 0 : 2) . ' ' . ($cur ?: (string) setting('app.currency', 'د.ك'));
    }

    public static function all(bool $fresh = false): array
    {
        // المفتاح ببصمة القارئ **وختم جداوله**: تعديلُ خدمةٍ أو باقةٍ أو منافسٍ
        // أو تطبيقٍ يُبطل الخبيئة فوراً لا بعد انقضاء المهلة (الختم يسبق المهلة).
        $key = hub_scope_key('pricing:all')
            . hub_data_stamp(['pricing_plans', 'services', 'competitors', 'applications']);

        return hub_cached($key, self::TTL, $fresh, function () {
            $cat = self::catalog();

            return ['catalog' => $cat, 'insights' => self::insights($cat), 'at' => now()->toDateTimeString()];
        });
    }
}
