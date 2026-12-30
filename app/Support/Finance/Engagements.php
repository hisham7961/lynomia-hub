<?php

namespace App\Support\Finance;

use App\Models\Client;
use App\Models\Engagement;
use App\Support\Insights\ProjectEconomics;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **ربحيةُ الارتباط وصحةُ العميل — أرقامٌ من مصادرها لا من خانة تُملأ.**
 *
 * إيرادُ الارتباط من مدفوعات مستنداته المالية على مشاريعه، وتكلفتُه من محرّك
 * ربحية المشروع القائم (`hub_project_pl`: ساعاتُ الفريق والسيرفرات والأدوات
 * والمشتريات) — لا رقمَ ربحٍ يُكتب باليد ثم يَعِد بما لا تشهد به الدفاتر.
 * وصحةُ العميل إشارةٌ مركّبة تُسمّي أسبابَها — لا درجةٌ سحرية تقرر وحدها.
 */
class Engagements
{
    public const TTL = 300;

    /**
     * ربحيةُ ارتباط: تجميعُ ربحية مشاريعه + مشترياتُ عميله المفوترة وغير المفوترة.
     *
     * **كلُّ عملةٍ وحدَها.** مشروعٌ بالدينار ومشروعٌ بالدولار كانا يُجمعان رقماً واحداً و`mixed=false`
     * (كلٌّ منهما غيرُ مخلوطٍ في نفسِه)، فيُطبع ربحٌ وهامشٌ لا عملةَ لهما. فالآن يُجمَع من **دفتر**
     * كلِّ مشروعٍ بعملاته: عملةٌ واحدةٌ ⇒ الأرقامُ كما كانت؛ وأكثرُ من واحدة ⇒ لا إيرادَ ولا تكلفةَ
     * ولا ربحَ ولا هامشَ مجموعاً (`null`)، بل `byCurrency`. و`mixed` ترتفع كذلك حين تكون مشترياتُ
     * العميل خارج مشاريعه بعملةٍ غير عملتِها.
     *
     * **وما حُجب عن القارئ لا يدخل** (`$sees` من `sees()`): كان وحدَه يقول إنّ في المشاريع عملةً ثانية.
     *
     * @param array<string, bool> $sees الفارغُ: كلُّ شيء
     * @return array<string, mixed>
     */
    public static function pl(Engagement $e, array $sees = []): array
    {
        $projects = $e->projects()->whereNull('deleted_at')->pluck('id');
        $own = Currency::canon($e->currency);

        $books = [];
        $row = ['revenue' => 0.0, 'collected' => 0.0, 'cost' => 0.0, 'extraBillable' => 0.0, 'extraUnbilled' => 0.0];
        $add = function (string $cur, string $side, float $v) use (&$books, $row, $sees): void {
            if ($v == 0.0 || ! ($sees[str_starts_with($side, 'extra') ? 'extra' : $side] ?? true)) return;     // صفرٌ بعملةٍ أخرى لا يُخالط
            $books[$cur] ??= $row;
            $books[$cur][$side] = round($books[$cur][$side] + $v, 3);
        };

        $hours = 0.0;
        $converted = false;
        foreach ($projects as $pid) {
            $pl = $sees ? ProjectEconomics::plFor((string) $pid, $sees) : hub_project_pl($pid);
            $converted = $converted || ! empty($pl['converted']);
            $hours += (float) ($pl['hours']['logged'] ?? 0);
            // نتيجةٌ مخبّأةٌ من قبل هذا الإصدار بلا دفتر (خمسُ دقائق بعد النشر): مجموعُها بعملتِها
            $ledger = $pl['ledger'] ?? [Currency::canon($pl['currency'] ?? null, $own) => [
                'revenue' => $pl['revenue']['invoiced'] ?? 0, 'collected' => $pl['revenue']['collected'] ?? 0, 'cost' => $pl['cost']['total'] ?? 0]];
            foreach ($ledger as $cur => $l) {
                foreach (['revenue', 'collected', 'cost'] as $side) $add((string) $cur, $side, (float) $l[$side]);
            }
        }
        $curs = array_keys($books);                         // عملاتُ الربح نفسِه — قبل مشترياتٍ لا تدخله

        // مشترياتٌ لصالح العميل خارج مشاريع الارتباط (استضافةٌ عامة مثلاً):
        // المفوترةُ منها بمبلغها للعميل، وغيرُ المفوترة تكلفةٌ صامتة تُسمّى
        if ($e->client_id && Schema::hasTable('purchases')) {
            $rows = DB::table('purchases')->whereNull('deleted_at')
                ->where('client_id', $e->client_id)
                ->when($projects->isNotEmpty(), fn ($q) => $q->whereNotIn('project_id', $projects))
                ->whereNotIn('status', ['ملغى', 'مرتجع'])
                ->orderBy('id')
                ->get(['amount', 'billable', 'markup', 'charge', 'currency']);
            foreach ($rows as $r) {
                $r->billable ? $add(Currency::canon($r->currency), 'extraBillable', self::charge($r))
                    : $add(Currency::canon($r->currency), 'extraUnbilled', (float) ($r->amount ?? 0));
            }
        }
        ksort($books);

        $one = count($curs) <= 1;
        $cur = $curs[0] ?? $own;
        $t = $books[$cur] ?? $row;
        $profit = round($t['revenue'] - $t['cost'], 3);
        // ومجموعُ المشتريات الجانبيّة يُقال رقماً حين تتّحد عملتُه وحدَها
        $extra = fn (string $side) => count($x = array_filter(array_column($books, $side), fn ($v) => $v != 0.0)) > 1 ? null : (float) (array_values($x)[0] ?? 0.0);

        return [
            'currency' => $one ? $cur : null,
            'revenue' => $one ? $t['revenue'] : null,
            'collected' => $one ? $t['collected'] : null,
            'cost' => $one ? $t['cost'] : null,
            'profit' => $one ? $profit : null,
            'margin' => $one && $t['revenue'] > 0 ? round($profit / $t['revenue'] * 100, 1) : null,
            'hours' => round($hours, 1),
            'contract' => (float) ($e->revenue ?? 0),       // القيمة التعاقدية للمقارنة
            'contractCurrency' => $own,
            'projects' => $projects->count(),
            'extraBillable' => $extra('extraBillable'),
            'extraUnbilled' => $extra('extraUnbilled'),
            'mixed' => count($books) > 1,
            'converted' => $converted,          // في السطر ما حُوِّل بسعرٍ مسجَّل — يُعلَن
            'byCurrency' => array_map(fn ($b) => $b + ['net' => round($b['revenue'] - $b['cost'], 3)], $books),
        ];
    }

    /** ما يراه القارئُ من ربحيّة ارتباط: `ProjectEconomics::sees`، ومعها رابطُ المشاريع به وقيمتُه ومشترياتُ عميله @return array<string, bool> */
    public static function sees($user = null): array
    {
        $s = ProjectEconomics::sees($user);
        if (FieldMask::hidden('projects', 'engagementId', $user)) $s = array_map(fn () => false, $s);

        return $s + ['contract' => ! FieldMask::hidden('engagements', ['revenue', 'currency'], $user),
            'extra' => ! FieldMask::hidden('engagements', 'clientId', $user) && ! FieldMask::hidden('projects', 'engagementId', $user)
                && ! FieldMask::hidden('purchases', ['amount', 'currency', 'billable', 'clientId', 'projectId', 'status'], $user)];
    }

    /** مبلغُ فوترة الشراء: اليدويُّ يغلب، وإلا الإجمالي مضروباً بالهامش */
    public static function charge(object $p): float
    {
        if (($p->charge ?? null) !== null && (float) $p->charge > 0) return (float) $p->charge;
        $amount = (float) ($p->amount ?? 0);
        $markup = (float) ($p->markup ?? 0);

        return round($amount * (1 + max(0, $markup) / 100), 3);
    }

    /** ما تُحسب منه صحةُ العميل: إشارةٌ حُجب أصلُها تُسقَط، ولا يُقال للقارئ «أخضر» وهو لا يرى */
    private const HEALTH_FROM = [
        'tickets' => ['priority', 'status', 'clientId'],
        'fin' => ['kind', 'state', 'due', 'total', 'paid', 'clientId'],
        'projects' => ['status', 'launchExp', 'clientId'],
        'engagements' => ['status', 'renewal', 'clientId'],
    ];

    /**
     * صحةُ العميل: أخضر/أصفر/أحمر **بأسبابٍ مسمّاة** — تذاكرُ حرجة مفتوحة،
     * فواتيرُ متأخرة، مشاريعُ متعثرة، وتجديدٌ يقترب بلا حسم.
     *
     * @return array{tone: string, why: list<string>, hidden: bool} `hidden`: من حُجب عنه أصلُ
     *         إشارةٍ لا يُعطى لوناً — اللونُ من بعضِ الإشارات يقول «سليم» وقد لا يكون
     */
    public static function health(Client $c): array
    {
        return hub_screen('eng:health:' . $c->id, self::TTL, function () use ($c) {
            $why = [];
            $see = fn (string $m) => ! FieldMask::hidden($m, self::HEALTH_FROM[$m]);
            $hidden = (bool) array_filter(array_keys(self::HEALTH_FROM), fn ($m) => ! $see($m));

            if (Schema::hasTable('tickets') && $see('tickets')) {
                $n = DB::table('tickets')->whereNull('deleted_at')->where('client_id', $c->id)
                    ->whereIn('priority', ['عاجلة', 'عاجلة جداً'])
                    ->whereNotIn('status', ['تم الحل', 'مغلقة'])->count();
                if ($n) $why[] = ['w' => 2, 'txt' => $n . ' تذكرة عاجلة مفتوحة'];
            }

            if (Schema::hasTable('fin_documents') && $see('fin')) {
                // التعريفُ الموحَّد `hub_fin_outstanding` (يُضيف اشتراطَ المتبقّي الموجب
                // فلا تُعَدّ فاتورةٌ سُدِّدت بالكامل وإن لم تُوسَم «مدفوعة»).
                $n = hub_fin_outstanding(
                    DB::table('fin_documents')->whereNull('deleted_at')->where('client_id', $c->id)
                )->count();
                if ($n) $why[] = ['w' => 2, 'txt' => $n . ' فاتورة متأخرة السداد'];
            }

            if (Schema::hasTable('projects') && $see('projects')) {
                $n = DB::table('projects')->whereNull('deleted_at')->where('client_id', $c->id)
                    ->where('status', 'متوقف')->count();
                if ($n) $why[] = ['w' => 1, 'txt' => $n . ' مشروع متوقف'];
                $late = DB::table('projects')->whereNull('deleted_at')->where('client_id', $c->id)
                    ->whereNotIn('status', ['مكتمل', 'ملغى'])
                    ->whereNotNull('launch_exp')->where('launch_exp', '<', now()->toDateString())->count();
                if ($late) $why[] = ['w' => 1, 'txt' => $late . ' مشروع تجاوز موعد إطلاقه'];
            }

            if (Schema::hasTable('engagements') && $see('engagements')) {
                $n = DB::table('engagements')->whereNull('deleted_at')->where('client_id', $c->id)
                    ->whereNotIn('status', ['منتهٍ', 'ملغى'])
                    ->whereNotNull('renewal')
                    ->whereBetween('renewal', [now()->toDateString(), now()->addDays(30)->toDateString()])
                    ->count();
                if ($n) $why[] = ['w' => 1, 'txt' => $n . ' ارتباط يستحق التجديد خلال ٣٠ يوماً'];
            }

            $score = array_sum(array_column($why, 'w'));
            $tone = $score >= 3 ? 'أحمر' : ($score >= 1 ? 'أصفر' : 'أخضر');

            return ['tone' => $tone, 'why' => array_column($why, 'txt'), 'hidden' => $hidden];
        }, ['tickets', 'fin_documents', 'projects', 'engagements']);
    }
}
