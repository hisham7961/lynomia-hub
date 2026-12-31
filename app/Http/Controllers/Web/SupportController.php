<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;

/** لوحة الدعم — طابور التذاكر بمؤقتات SLA ومتوسطات الأداء */
class SupportController extends Controller
{
    protected array $closed = ['تم الحل', 'مغلقة'];

    public function index()
    {
        abort_unless(hub_can(auth()->user(), 'tickets', 'v'), 403);

        // الطابورُ «مفتوحة» والمتوسطاتُ «مغلقة»: من حُجبت عنه الحالةُ لا طابورَ له، ويُقال له ذلك
        if (FieldMask::hidden('tickets', 'status')) {
            return view('support.index', ['queue' => collect(), 'kpi' => null, 'noSla' => true]);
        }
        // والمهلةُ من الأولوية: من حُجبت عنه لا يقرؤها من موعدٍ ولا من ترتيب
        $noSla = FieldMask::hidden('tickets', 'priority');

        // التذاكر المفتوحة + أول رد لكل واحدة باستعلام واحد
        $openQ = fn () => hub_scope(Ticket::query()->whereNull('deleted_at'), 'tickets')
            // NULL NOT IN يُقيَّم «مجهولاً» لا «صحيحاً» على المحرّكين معاً، فتذكرةٌ
            // بلا حالة كانت تسقط من اللوحة صامتةً: لا أحد يردّ ولا شيء يقول لماذا (v2.324)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', $this->closed));

        /*
         * (WP-8.4) **العدّادُ يُعَدّ، والطابورُ يُعرَض.** كان «تذاكر مفتوحة»
         * يُقرأ من `$queue->count()` — أي من صفحةٍ محدودةٍ بستّين صفّاً: منشأةٌ
         * عليها ٢٣٠ تذكرةً مفتوحة تقرأ «٦٠» وتطمئنّ. والرقمُ الناقصُ الذي يبدو
         * كاملاً أخطرُ من الغائب لأنّ قارئَه لا يعرف أن يشكّ فيه. العدُّ الآن
         * `COUNT(*)` على المرشِّح نفسِه، والمعروضُ يُعلَن على حِدة (`shown`/`capped`).
         */
        $openTotal = (int) $openQ()->count();
        $open = $openQ()->orderBy('created_at')->orderBy('id')->limit(60)->get();

        $firstReplies = DB::table('comments')->where('module', 'tickets')
            ->whereIn('record_id', $open->pluck('id'))->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('internal', false)->orWhereNull('internal'))
            ->select('record_id', DB::raw('MIN(created_at) as at'))->groupBy('record_id')
            ->pluck('at', 'record_id');

        $queue = $open->map(function ($t) use ($firstReplies) {
            $t->sla = hub_sla($t, $firstReplies[$t->id] ?? null);
            return $t;
        })->when(! $noSla, fn ($c) => $c->sortBy(fn ($t) => $t->sla['resDue']))->values();

        $kpi = [
            'open'     => $openTotal,
            // ما يعرضه الطابور فعلاً — عدّادا التأخّر أدناه محسوبان على هذه
            // الصفحة وحدَها، فيُعلَن حجمُها بدل أن يُقرأ الجزءُ كأنه الكلّ
            'shown'    => $queue->count(),
            'capped'   => $openTotal > $queue->count(),
            'respLate' => $noSla ? null : $queue->filter(fn ($t) => $t->sla['respPending'] && $t->sla['respLate'])->count(),
            'resLate'  => $noSla ? null : $queue->filter(fn ($t) => $t->sla['resLate'])->count(),
        ];
        FieldMask::rows('tickets', $queue);

        // متوسطات آخر ٣٠ يوماً (المغلقة)
        $doneRows = hub_scope(Ticket::query()->whereNull('deleted_at'), 'tickets')
            ->whereIn('status', $this->closed)->where('created_at', '>=', now()->subDays(30))
            ->limit(300)->get();
        $doneReplies = DB::table('comments')->where('module', 'tickets')
            ->whereIn('record_id', $doneRows->pluck('id'))->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('internal', false)->orWhereNull('internal'))
            ->select('record_id', DB::raw('MIN(created_at) as at'))->groupBy('record_id')
            ->pluck('at', 'record_id');

        $respTimes = []; $resTimes = []; $met = 0;
        foreach ($doneRows as $t) {
            $s = hub_sla($t, $doneReplies[$t->id] ?? null);
            if ($s['respAt']) $respTimes[] = $s['respAt']->diffInMinutes($t->created_at);
            if ($s['resAt']) { $resTimes[] = $s['resAt']->diffInMinutes($t->created_at); if (! $s['resLate']) $met++; }
        }
        $kpi['avgResp'] = $respTimes ? round(abs(array_sum($respTimes) / count($respTimes)) / 60, 1) : null;
        $kpi['avgRes']  = $resTimes ? round(abs(array_sum($resTimes) / count($resTimes)) / 60, 1) : null;
        $kpi['slaPct']  = ! $noSla && count($resTimes) ? (int) round($met * 100 / count($resTimes)) : null;
        $kpi['done30']  = $doneRows->count();

        return view('support.index', compact('queue', 'kpi', 'noSla'));
    }
}
