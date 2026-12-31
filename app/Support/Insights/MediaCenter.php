<?php

namespace App\Support\Insights;

use App\Support\Finance\Currency;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * مركز الإعلام والفعاليات — الظهورُ أثرٌ لا أرشيف.
 *
 * الوحدتان تسجّلان كل ما يلزم: وصولُ كل ظهورٍ وأثرُه ولغتُه والمتحدث باسمنا،
 * وميزانيةُ كل حدثٍ وتكلفتُه الفعلية وعملاؤه المحتملون وعائده — ثم تُعرضان
 * صفوفاً. فلا يُرى **نموّ الوصول** شهراً بعد شهر، ولا أن ظهوراً سلبياً لم
 * يُردّ عليه، ولا أن معرضاً تجاوز ميزانيته ولم تُسجَّل نتائجه، ولا أن صوتاً
 * واحداً يتحدث باسم المنشأة كلها.
 *
 * وكل ما هنا مقروءٌ من تلك الحقول — لا تكامل ولا تخمين.
 *
 * **والمحجوبُ عن القارئ يسقط من الصفّ عند القراءة**، فلا يبلغ مجموعاً ولا نموّاً ولا ملاحظةً ولا
 * ترتيباً. وما غاب للحجب `null` يقوله القالبُ محجوباً، ولا يُحسَب «غير مسجَّل».
 */
class MediaCenter
{
    public const TTL = 600;

    /**
     * قارئٌ محروس: الشاشة تُفتح بصلاحية «الإعلام» **أو** «الأحداث»، فكان من
     * يملك إحداهما يقرأ الأخرى كاملةً. وكلٌّ الآن خلف وحدته ونطاقها.
     */
    protected static function live(string $t)
    {
        $module = ['media_items' => 'media', 'events' => 'events'][$t] ?? null;
        if ($module) return hub_read($module);

        return DB::table($t)->when(\App\Support\Platform\SchemaCache::hasColumn($t, 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'));
    }

    /** خطّ الزمن: وصولٌ وعددُ ظهوراتٍ لكل شهر — النموّ يُرى لا يُخمَّن */
    public static function timeline(int $months = 12): array
    {
        if (! self::live('media_items') || FieldMask::hidden('media', 'date')) return [];

        [$seesReach, $seesTone] = [! FieldMask::hidden('media', 'reach'), ! FieldMask::hidden('media', 'impact')];
        $from = now()->startOfMonth()->subMonths($months - 1);
        $rows = self::live('media_items')->whereNotNull('date')
            ->where('date', '>=', $from->toDateString())
            ->get(['date', 'reach', 'impact']);

        $out = [];
        for ($i = 0; $i < $months; $i++) {
            $m = $from->copy()->addMonths($i);
            $out[$m->format('Y-m')] = ['label' => $m->format('Y-m'), 'n' => 0, 'reach' => $seesReach ? 0 : null, 'neg' => 0];
        }
        foreach ($rows as $r) {
            $k = substr((string) $r->date, 0, 7);
            if (! isset($out[$k])) continue;
            $out[$k]['n']++;
            if ($seesReach) $out[$k]['reach'] += (int) ($r->reach ?? 0);
            if ($seesTone && self::isNegative($r->impact)) $out[$k]['neg']++;
        }

        // ارتفاعُ العمود رقمٌ مقروء: بلا رؤية «الوصول» يُرسم بعدد الظهورات
        $by = $seesReach ? 'reach' : 'n';
        $max = max(1, max(array_column($out, $by)));
        foreach ($out as &$m) $m['pct'] = (int) round($m[$by] / $max * 100);
        unset($m);

        return array_values($out);
    }

    protected static function isNegative(?string $impact): bool
    {
        return in_array(trim((string) $impact), ['سلبي', 'سلبية', 'negative'], true);
    }

    /** كتالوج الظهورات — بطاقاتٌ بصورتها ووصولها وأثرها */
    public static function catalogue(int $limit = 60): array
    {
        if (! self::live('media_items')) return [];

        $rows = FieldMask::rows('media', self::live('media_items')
            ->when(! FieldMask::hidden('media', 'date'), fn ($q) => $q->orderByDesc('date'))->orderByDesc('id')->limit($limit)
            ->get(['id', 'title', 'type', 'outlet', 'date', 'url', 'brand_id', 'speaker_id',
                   'lang', 'reach', 'impact', 'att_id', 'summary', 'status']));

        $brands = hub_ref_labels('brands', $rows->pluck('brand_id')->all());
        $people = DB::table('users')->whereNull('deleted_at')->pluck('name', 'id');

        return $rows->map(fn ($r) => [
            'id' => $r->id, 'title' => $r->title, 'type' => $r->type, 'outlet' => $r->outlet,
            'date' => $r->date, 'url' => $r->url, 'lang' => $r->lang,
            'brand' => $brands[$r->brand_id] ?? null,
            'speaker' => $people[$r->speaker_id] ?? null,
            'reach' => $r->reach !== null ? (int) $r->reach : null,
            'impact' => $r->impact, 'negative' => self::isNegative($r->impact),
            'photo' => $r->att_id, 'summary' => $r->summary, 'status' => $r->status,
        ])->all();
    }

    /** المنابر التي تنشر عنّا، وأصواتُنا التي تتحدث */
    public static function outletsAndVoices(): array
    {
        if (! self::live('media_items')) return ['outlets' => [], 'voices' => []];

        $rows = FieldMask::rows('media', self::live('media_items')->orderBy('id')->get(['outlet', 'speaker_id', 'reach', 'impact']));
        $reach = FieldMask::hidden('media', 'reach') ? fn ($g) => null : fn ($g) => (int) $g->sum(fn ($x) => (int) ($x->reach ?? 0));
        $people = DB::table('users')->whereNull('deleted_at')->pluck('name', 'id');

        $outlets = $rows->filter(fn ($r) => trim((string) $r->outlet) !== '')
            ->groupBy(fn ($r) => trim((string) $r->outlet))
            ->map(fn ($g, $k) => ['name' => $k, 'n' => $g->count(),
                                  'reach' => $reach($g),
                                  'neg' => $g->filter(fn ($x) => self::isNegative($x->impact))->count()])
            ->sortByDesc(FieldMask::hidden('media', 'reach') ? 'n' : 'reach')->values()->take(12)->all();

        $voices = $rows->filter(fn ($r) => (string) $r->speaker_id !== '')
            ->groupBy('speaker_id')
            ->map(fn ($g, $k) => ['name' => $people[$k] ?? '—', 'n' => $g->count(),
                                  'reach' => $reach($g)])
            ->sortByDesc('n')->values()->take(10)->all();

        return ['outlets' => $outlets, 'voices' => $voices];
    }

    /** الفعاليات: ما أنفقناه وما عاد — وكم كلّف العميل المحتمل الواحد */
    public static function events(): array
    {
        if (! self::live('events')) return [];

        $rows = FieldMask::rows('events', self::live('events')
            ->when(! FieldMask::hidden('events', 'dateStart'), fn ($q) => $q->orderByDesc('date_start'))->orderByDesc('id')
            ->get(['id', 'title', 'type', 'venue', 'date_start', 'date_end', 'brand_id', 'owner_id',
                   'budget', 'actual_cost', 'currency', 'goals', 'results', 'leads', 'roi', 'att_id', 'status']));

        $brands = hub_ref_labels('brands', $rows->pluck('brand_id')->all());
        $people = DB::table('users')->whereNull('deleted_at')->pluck('name', 'id');

        return $rows->map(function ($e) use ($brands, $people) {
            $budget = $e->budget !== null ? (float) $e->budget : null;
            $spent  = $e->actual_cost !== null ? (float) $e->actual_cost : null;
            $leads  = $e->leads !== null ? (int) $e->leads : null;
            $ended  = $e->date_end && Carbon::parse($e->date_end)->isPast();

            return [
                'id' => $e->id, 'title' => $e->title, 'type' => $e->type, 'venue' => $e->venue,
                'start' => $e->date_start, 'end' => $e->date_end, 'ended' => $ended,
                'brand' => $brands[$e->brand_id] ?? null, 'owner' => $people[$e->owner_id] ?? null,
                'budget' => $budget, 'spent' => $spent, 'currency' => $e->currency,
                'over' => $budget !== null && $spent !== null && $spent > $budget,
                'overPct' => ($budget && $spent) ? (int) round(($spent - $budget) / $budget * 100) : null,
                'leads' => $leads, 'roi' => $e->roi !== null ? (float) $e->roi : null,
                'perLead' => ($leads && $spent) ? round($spent / $leads, 2) : null,
                'goals' => $e->goals, 'results' => $e->results, 'photo' => $e->att_id, 'status' => $e->status,
            ];
        })->all();
    }

    /**
     * النبض: أرقامٌ تُقرأ في ثانية. والإنفاقُ بعملته: بأكثرَ من عملةٍ يُجمَع بأسعارِ الصرف المسجَّلة،
     * وإلا بقيت كلُّ عملةٍ وحدَها (`spendBy`) و`spend` فارغاً، ولا كلفةَ عميلٍ من عملتين.
     */
    public static function pulse(array $tl, array $ev): array
    {
        $m = fn (string ...$keys) => ! FieldMask::hidden('media', array_values($keys));
        $e = fn (string ...$keys) => ! FieldMask::hidden('events', array_values($keys));
        $spends = $e('actualCost', 'currency') ? hub_money_rows(array_filter($ev, fn ($x) => $x['spent'] !== null), 'spent', 'currency', 'start') : [];
        $by = [];
        foreach ($spends as $r) {
            $c = Currency::canon($r['currency']);
            $by[$c] = round(($by[$c] ?? 0) + $r['amount'], 3);
        }
        $spend = count($by) < 2 ? (float) array_sum($by) : hub_money_base_total($spends, 'amount', 'currency', 'date');
        $leads = collect($ev)->sum(fn ($x) => (int) ($x['leads'] ?? 0));

        // النموّ: نصف السنة الأخير مقابل الذي قبله
        $half = (int) floor(count($tl) / 2);
        $recent = collect($tl)->slice($half)->sum('reach');
        $before = collect($tl)->slice(0, $half)->sum('reach');
        $growth = $m('date', 'reach') && $before > 0 ? (int) round(($recent - $before) / $before * 100) : null;

        return ['reach' => $m('date', 'reach') ? collect($tl)->sum('reach') : null, 'items' => $m('date') ? collect($tl)->sum('n') : null,
                'neg' => $m('date', 'impact') ? collect($tl)->sum('neg') : null, 'growth' => $growth,
                'events' => count($ev), 'spend' => $e('actualCost', 'currency') ? $spend : null, 'spendBy' => $by,
                'spendCur' => count($by) < 2 ? (string) (array_key_first($by) ?? Currency::canon(null)) : Currency::base(), 'converted' => count($by) > 1 && $spend !== null,
                'leads' => $e('leads') ? $leads : null,
                'perLead' => $e('actualCost', 'currency', 'leads') && $leads && $spend !== null ? round($spend / $leads, 2) : null];
    }

    /** ما يستحق التفاتاً */
    public static function insights(array $tl, array $cat, array $ev, array $ov): array
    {
        $out = [];

        foreach ($cat as $m) {
            if ($m['negative']) {
                $out[] = ['tone' => 'bad', 'icon' => '📉', 'title' => 'ظهورٌ سلبي',
                    'what' => $m['title'], 'why' => ($m['outlet'] ? 'من ' . $m['outlet'] : 'منبرُه ' . FieldMask::text('media', 'outlet', 'غير مسمّى'))
                        . ($m['date'] ? ' بتاريخ ' . substr((string) $m['date'], 0, 10) : '') . ' — الردّ المتأخّر لا يُقرأ.'];
            }
        }

        $silent = collect($tl)->slice(-3)->filter(fn ($m) => $m['n'] === 0)->count();
        if ($silent >= 2) {
            $out[] = ['tone' => 'wn', 'icon' => '🔇', 'title' => 'صمتٌ إعلامي',
                'what' => "{$silent} من آخر ثلاثة أشهر بلا ظهورٍ واحد",
                'why' => 'الحضور الإعلامي يتآكل بالانقطاع لا بالخطأ.'];
        }

        // «غير مسجَّل» نقصُ بيانات، والمحجوبُ عن القارئ ليس منه
        $noReach = FieldMask::hidden('media', 'reach') ? 0 : collect($cat)->filter(fn ($m) => $m['reach'] === null)->count();
        if ($noReach) {
            $out[] = ['tone' => 'wn', 'icon' => '❔', 'title' => 'ظهوراتٌ بلا وصولٍ مسجَّل',
                'what' => "{$noReach} مادة", 'why' => 'بلا رقمٍ للوصول لا يُقاس أثرٌ ولا نموّ — والتقدير خيرٌ من الفراغ.'];
        }

        $voices = collect($ov['voices'] ?? []);
        if ($voices->count() === 1 && $voices->first()['n'] >= 3) {
            $out[] = ['tone' => 'wn', 'icon' => '🎙️', 'title' => 'صوتٌ واحد يتحدث باسمنا',
                'what' => $voices->first()['name'],
                'why' => 'كل الظهورات بمتحدثٍ واحد — خطرُ اعتمادٍ على شخص، وفرصةٌ ضائعة لبقية القيادات.'];
        }

        [$seesResults, $seesLeads] = [! FieldMask::hidden('events', 'results'), ! FieldMask::hidden('events', 'leads')];
        foreach ($ev as $e) {
            if ($e['over']) {
                $out[] = ['tone' => 'bad', 'icon' => '💸', 'title' => 'حدثٌ تجاوز ميزانيته',
                    'what' => $e['title'], 'why' => "أُنفق أكثر من المعتمد بـ{$e['overPct']}٪ — والتجاوز يتكرّر إن لم يُراجَع."];
            }
            if ($seesResults && $e['ended'] && blank($e['results'])) {
                $out[] = ['tone' => 'wn', 'icon' => '📝', 'title' => 'حدثٌ انتهى بلا نتائج مسجَّلة',
                    'what' => $e['title'], 'why' => 'بلا نتيجةٍ مكتوبة لا يُعرف إن كان يستحق التكرار — والذاكرة تخون بعد شهر.'];
            }
            if ($seesLeads && $e['ended'] && ($e['leads'] === null || $e['leads'] === 0) && $e['spent']) {
                $out[] = ['tone' => 'wn', 'icon' => '🎯', 'title' => 'إنفاقٌ بلا عميلٍ محتمل',
                    'what' => $e['title'], 'why' => 'أُنفق ولم يُسجَّل عميلٌ محتمل واحد — إمّا لم يُقَس أو لم يُجدِ.'];
            }
        }

        usort($out, fn ($a, $b) => ['bad' => 0, 'wn' => 1][$a['tone']] <=> ['bad' => 0, 'wn' => 1][$b['tone']]);

        return $out;
    }

    public static function all(bool $fresh = false): array
    {
        // المفتاح ببصمة القارئ **وختم جداوله**: مادةٌ إعلاميةٌ أو حدثٌ جديد يظهر
        // فوراً لا بعد انقضاء المهلة (الختم يسبق المهلة).
        $key = hub_scope_key('media:all') . hub_data_stamp(['media_items', 'events', 'users', 'currency_rates']);

        return hub_cached($key, self::TTL, $fresh, function () {
            $tl = self::timeline();
            $cat = self::catalogue();
            // الأعدادُ والإنفاقُ من الفعاليات كلِّها، والقائمةُ والملاحظاتُ من أحدثها
            $all = self::events();
            $ev = array_slice($all, 0, 40);
            $ov = self::outletsAndVoices();

            return ['timeline' => $tl, 'catalogue' => $cat, 'events' => $ev,
                    'outlets' => $ov['outlets'], 'voices' => $ov['voices'],
                    'may' => ['media' => self::live('media_items') !== null, 'events' => self::live('events') !== null],
                    'pulse' => self::pulse($tl, $all),
                    'insights' => self::insights($tl, $cat, $ev, $ov),
                    'at' => now()->toDateTimeString()];
        });
    }
}
