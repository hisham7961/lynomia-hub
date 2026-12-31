<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Access\CompanyAuthority;
use App\Support\Finance\Currency;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * مركز التشغيل اليومي — «ماذا يحتاجني اليوم؟» في شاشة واحدة.
 * كل بطاقة تعرض ما يستوجب فعلاً لا مجرد عدّاد، وتُخفى إن كانت فارغة
 * حتى لا تغرق الصفحة الحقيقي في الصفري.
 */
class MorningController extends Controller
{
    public function index()
    {
        $u = auth()->user();
        $cards = [];
        // المحجوبُ عن القارئ: قيمتُه تسقط من الصفّ، وبطاقةٌ أساسُها حقلٌ محجوبٌ («تجاوزت موعدها»)
        // لا تُعرَض — ظهورُ السجلّ فيها يقول القيمة — ويُذكر اسمُها. ولا يُرتَّب بها ما يُسرَد.
        // وما أُسند إلى القارئ أو ينتظر حسمَه هو يبقى: عملُه لا يضيع لأنّ الحالةَ محجوبةٌ عن دوره.
        $hid = fn (string $m, string|array $k) => FieldMask::hidden($m, $k, $u);
        $masked = [];
        $may = function (string $title, string $m, array $keys) use (&$masked, $hid, $u): bool {
            if (! hub_can($u, $m, 'v')) return false;
            if (! $hid($m, $keys)) return true;
            $masked[] = $title;

            return false;
        };
        $when = fn (string $m, string $k, $v, string $pre = 'الموعد ') => $hid($m, $k) ? $pre . FieldMask::TEXT : ($v ? $pre . substr((string) $v, 0, 10) : '');
        $line = fn (...$bits) => implode(' · ', array_filter($bits, fn ($x) => trim((string) $x) !== ''));

        /**
         * **الشارةُ تعدّ المشكلةَ لا مساحةَ العرض** (W-1 · الطور ١٦٧).
         *
         * كلُّ بطاقةٍ تقصّ صفوفَها إلى سقفٍ للعرض، وكانت الشارةُ تعدّ **المقصوصَ**
         * فتُقرأ ستَّ عشرةَ مهمّةً متأخّرةً «٨». والخطأُ في اتّجاهِ التهوينِ دائماً:
         * كلّما ازدادت المتأخّراتُ ثبتت الشارةُ على سقفِها، فيعمى المؤشّرُ كلّما
         * ازدادت الحاجةُ إليه.
         *
         * فصار `$n` **العددَ الحقيقيَّ** يُمرَّر صراحةً، ويبقى المسرودُ مقصوصاً
         * كما هو و«عرض الكل ←» في مكانه — صدقٌ في العدّاد لا إغراقٌ للصفحة.
         * ومن لم يُمرّر عدّاداً يبقى على العدِّ القديم (لا كسرَ لبطاقةٍ قائمة).
         */
        $add = function (string $ico, string $title, string $why, $rows, ?string $link = null, ?int $n = null) use (&$cards) {
            $rows = collect($rows);
            if ($rows->isEmpty()) return;
            $cards[] = ['ico' => $ico, 'title' => $title, 'why' => $why, 'rows' => $rows,
                        'link' => $link, 'n' => max($n ?? $rows->count(), $rows->count())];
        };

        // ── مهامي ──
        // **ما أُسند إليك أوّلاً** (طلبُ المالك): كانت الصفحةُ تعرض «متأخّراتِ» الجميع ولا
        // بطاقةَ لمهامّ القارئ نفسِه — فالمهمّةُ تُرسَل للموظّف ولا يجدها في مركزه اليوميّ.
        // المفتوحةُ المُسنَدةُ إليه أو التي يشارك فيها، الأقربُ موعداً أوّلاً، والنطاقُ
        // (`hub_scope`) يطبّق حصرَ المهامّ الخاصّة فلا يظهر هنا إلا ما له.
        if (hub_can($u, 'tasks', 'v') && Schema::hasTable('tasks')) {
            $uid = (string) $u->id;
            $myQ = hub_scope(DB::table('tasks')->whereNull('deleted_at'), 'tasks')
                ->where(fn ($w) => $w->where('assignee_id', $uid)->orWhere('parts', 'like', '%' . $uid . '%'))
                ->whereNotIn('status', ['منجزة', 'مكتملة', 'ملغاة']);
            $myN = (clone $myQ)->count();
            $my = FieldMask::rows('tasks', $myQ->when(! $hid('tasks', 'due'), fn ($q) => $q->orderByRaw('due IS NULL, due'))
                ->orderByDesc('created_at')->orderByDesc('id')->limit(10)
                ->get(['id', 'title', 'due', 'status', 'priority', 'progress', 'private']));
            $today = today()->toDateString();
            $add('📌', 'مهامي', 'ما أُسند إليك أو تشارك فيه ولم يُغلق بعد',
                $my->map(fn ($r) => [
                    't' => ($r->private ? '🔒 ' : '') . $r->title,
                    's' => $line($r->status, $r->priority, $r->progress !== null ? (int) $r->progress . '٪' : '', $when('tasks', 'due', $r->due)),
                    'u' => route('m.show', ['tasks', $r->id]),
                    'tone' => $r->due && substr((string) $r->due, 0, 10) < $today ? 'bad' : ($r->status === 'جديدة' ? 'wn' : ''),
                ]),
                route('m.index', ['tasks', 'f' => ['assigneeId' => $uid]]), $myN);
        }

        // ── متابعاتي ── التزاماتٌ قلتُها في تقاريري وحلّ موعدُها (المتابِع — FollowUp)
        $fu = \App\Support\Ai\FollowUp\FollowUp::mine($u)
            ->filter(fn (\App\Models\AiCommitment $c) => $c->due_on !== null && $c->due_on->lte(today()) && \App\Support\Ai\FollowUp\CommitmentsElsewhere::reads($u, $c));
        if ($fu->isNotEmpty()) {
            $add('🔁', 'متابعاتي', 'وعدتَ بها أو أُسندت إليك وحلّ موعدُها — ردّ بنقرة',
                $fu->take(8)->map(fn (\App\Models\AiCommitment $c): array => ['t' => (string) $c->what,
                    's' => \App\Support\Ai\FollowUp\CommitmentsElsewhere::how($c) . ' ' . $c->said_on?->toDateString() . ' · الموعد ' . $c->due_on?->toDateString(),
                    'u' => route('followups.mine'), 'tone' => $c->status === 'escalated' ? 'bad' : 'wn']),
                route('followups.mine'), $fu->count());
        }

        // ── اقتراحاتُ الذكاء بانتظار قرارك ── (ما تملك تعديلَه وحدَه — ProposalService::openFor)
        $props = \App\Support\Ai\Proposals\ProposalService::openFor($u, null, null, 200);
        if ($props->isNotEmpty()) {
            $pt = \App\Support\Ai\Proposals\ProposalService::titles($props->take(8));
            $add('💡', 'اقتراحات الذكاء بانتظارك', 'تغييراتٌ مقترحةٌ بدليلها — لا يتغيّر شيءٌ حتى تعتمدها',
                $props->take(8)->map(fn ($p) => [
                    't' => \App\Support\Ai\Proposals\ProposalService::label($p->kind) . ' · ' . ($pt[$p->module . ':' . $p->record_id] ?? ''),
                    's' => ($act = \App\Support\Ai\Proposals\ProposalService::action($p->kind))?->summary($p)
                        ?? (($p->current_value !== '' && $p->current_value !== null ? $p->current_value : '—') . ' ← ' . $p->proposed_value),
                    'u' => $act?->url($p) ?? route('m.show', [$p->module, $p->record_id]), 'tone' => 'wn']),
                route('ai.proposals'), $props->count());
        }

        // ── قرارات تنتظرك ──
        // **«تنتظر حسمك» تعني حسمَك أنت.** كان الشرطُ `approvals:v` وحدَها، فكلُّ
        // من يرى الموافقاتِ يُقال له إنّ عمليّاتٍ موقوفةٌ على اعتماده — ولو كانت
        // تنتظر غيرَه، ولو لم يكن معتمِداً. `hub_approvals_awaiting` هي التعريفُ
        // الواحدُ الذي يطابقه حارسُ الحسم (المراجعةُ الشاملة · الطبقة ٢ · L2-02).
        if (hub_can($u, 'approvals', 'v') && (hub_approver($u) || CompanyAuthority::approver($u))) {
            $apQ = hub_approvals_awaiting($u);
            if (! hub_approver($u)) $apQ->whereIn('id', CompanyAuthority::awaiting($u));
            $apN = (clone $apQ)->count();
            $ap = $apQ->when(! $hid('approvals', 'due'), fn ($q) => $q->orderBy('due'))->orderBy('created_at')->orderBy('id')->limit(8)->get(['id', 'title', 'due']);
            $add('✋', 'قرارات تنتظر حسمك', 'عمليات موقوفة لن تُنفَّذ قبل اعتمادك',
                $ap->map(fn ($r) => ['t' => $r->title, 's' => $when('approvals', 'due', $r->due),
                                     'u' => route('m.show', ['approvals', $r->id]), 'tone' => 'wn']),
                route('m.index', 'approvals'), $apN);
        }

        // ── طلبات داخلية بانتظار تقييم ──
        if (Schema::hasTable('internal_requests') && $may('طلبات داخلية بلا قرار', 'requests', ['status'])) {
            $rqQ = hub_scope(DB::table('internal_requests')->whereNull('deleted_at'), 'requests')
                ->whereIn('status', ['جديد', 'قيد التقييم', 'بانتظار الاعتماد'])
                ;
            $rqN = (clone $rqQ)->count();
            $rq = FieldMask::rows('requests', $rqQ->orderByDesc('created_at')->limit(6)->get(['id', 'title', 'prio_req', 'status']));
            $add('📨', 'طلبات داخلية بلا قرار', 'طلبات فريقك واقفة عند التقييم',
                $rq->map(fn ($r) => ['t' => $r->title, 's' => trim(($r->prio_req ?: '') . ' · ' . $r->status, ' ·'),
                                     'u' => route('m.show', ['requests', $r->id]), 'tone' => 'wn']),
                route('m.index', 'requests'), $rqN);
        }

        // ── حوادث تقنية مفتوحة ──
        if (Schema::hasTable('incidents') && $may('حوادث تقنية مفتوحة', 'incidents', ['status'])) {
            $incQ = hub_scope(DB::table('incidents')->whereNull('deleted_at'), 'incidents')
                ->whereNotIn('status', ['مغلق بتقرير', 'مُستعاد']);
            $incN = (clone $incQ)->count();
            $inc = FieldMask::rows('incidents', $incQ->when(! $hid('incidents', 'startedAt'), fn ($q) => $q->orderByDesc('started_at'))
                ->orderByDesc('created_at')->orderBy('id')->limit(6)->get(['id', 'title', 'severity', 'status']));
            $add('🚨', 'حوادث تقنية مفتوحة', 'خدمات متأثرة الآن',
                $inc->map(fn ($r) => ['t' => $r->title, 's' => trim(($r->severity ?: '') . ' · ' . $r->status, ' ·'),
                                      'u' => route('m.show', ['incidents', $r->id]), 'tone' => 'bad']),
                route('m.index', 'incidents'), $incN);
        }

        // ── تذاكر تجاوزت الـ SLA ──
        if ($may('تذاكر تجاوزت الاتفاقية', 'tickets', ['status', 'priority'])) {
            $late = collect();
            $open = hub_scope(\App\Models\Ticket::query(), 'tickets')
                        ->whereNull('deleted_at')
                        ->whereNotIn('status', ['تم الحل', 'مغلقة'])->limit(80)->get();

            /**
             * **أوّلُ ردٍّ يُحمَّل دفعةً واحدة** — لا استعلاماً لكلِّ تذكرة.
             *
             * `hub_sla($t)` بلا وسيطٍ ثانٍ تسأل القاعدةَ عن أوّلِ ردٍّ **لكلِّ**
             * تذكرة، فكلفةُ هذه الصفحةِ كانت تنمو خطّيّاً بعددِ التذاكرِ المفتوحة
             * — وهي أوّلُ ما يفتحه كلُّ موظّفٍ كلَّ صباح، أسوأُ موضعٍ لنمطٍ يكبر.
             * والمخرجُ موجودٌ في الدالّةِ نفسِها منذ البداية (`$firstReply` مُمرَّراً)
             * ويستعمله `ExecutionStats` فعلاً؛ هذه الصفحةُ وحدَها لم تستعمله.
             */
            $firsts = $open->isEmpty() ? collect() : DB::table('comments')
                ->where('module', 'tickets')->whereIn('record_id', $open->pluck('id'))
                ->whereNull('deleted_at')
                ->where(fn ($q) => $q->where('internal', false)->orWhereNull('internal'))
                ->select('record_id', DB::raw('MIN(created_at) as at'))->groupBy('record_id')
                ->pluck('at', 'record_id');

            foreach ($open as $t) {
                $sla = hub_sla($t, $firsts[(string) $t->id] ?? null);
                $miss = array_filter(['أول رد' => ! empty($sla['respLate']), 'الحل' => ! empty($sla['resLate'])]);
                if ($miss) {
                    $late->push(['t' => $t->subject,
                                 's' => 'تجاوزت ' . implode(' و', array_keys($miss)) . ' · ' . ($sla['policy'] ?? ''),
                                 'u' => route('m.show', ['tickets', $t->id]), 'tone' => 'bad']);
                }
            }
            // حدٌّ باقٍ يُقال: لا يُفحَص إلّا أوّلُ ٨٠ تذكرةٍ مفتوحة،
            // فالعدّادُ صادقٌ حتى هذا السقفِ لا مطلقاً.
            $add('⏰', 'تذاكر تجاوزت الاتفاقية', 'وعدٌ للعميل تأخر عن موعده',
                $late->take(8), route('support'), $late->count());
        }

        /*
         * ── تذاكر جديدة بلا مسؤول ── (v2.544 · L2-06)
         *
         * كان أوّلُ ما يُخبر المنشأةَ عن بلاغِ عميلٍ هو «⏰ تذاكر تجاوزت
         * الاتفاقية» — أي **بعد إخلافِ الوعد**. جولةُ التسليم أثبتته: عميلٌ فتح
         * تذكرةً من البوّابة، فلم يُشعَر أحدٌ (صفرُ إشعارات) ولم تظهر في صباحِ
         * أحد. فالنظامُ يقيس الإخفاقَ ولا يُعلن الالتزام.
         *
         * وشرطُ العرضِ هو شرطُ الباب: من يملك `tickets:v` في نطاقه لا غير.
         */
        if ($may('تذاكر جديدة بلا مسؤول', 'tickets', ['status', 'assigneeId'])) {
            $newQ = hub_scope(DB::table('tickets')->whereNull('deleted_at'), 'tickets')
                ->whereNull('assignee_id')
                ->whereIn('status', (array) config('hub.tickets.fresh', ['جديدة', 'جديد', 'مفتوحة']));
            $newN = (clone $newQ)->count();
            $new = FieldMask::rows('tickets', $newQ->orderByDesc('created_at')->orderBy('id')->limit(8)
                ->get(['id', 'subject', 'priority', 'created_at']));
            $add('📥', 'تذاكر جديدة بلا مسؤول', 'بلاغُ عميلٍ وصل ولم يُسنَد بعد',
                $new->map(fn ($r) => ['t' => $r->subject,
                    's' => trim(($r->priority ? 'أولوية ' . $r->priority : '')),
                    'u' => route('m.show', ['tickets', $r->id]), 'tone' => 'wn']),
                route('support'), $newN);
        }

        // ── مهام متأخرة ──
        // كل بندٍ في هذه الصفحة يفحص صلاحية وحدته، وهذا وحده كان يكتفي بالنطاق:
        // فمن لا يرى المهام أصلاً كان يقرأ عناوينها في ملخّص صباحه
        $tkQ = $may('مهام تجاوزت موعدها', 'tasks', ['due', 'status'])
            ? hub_scope(DB::table('tasks')->whereNull('deleted_at'), 'tasks')
            ->whereNotNull('due')->whereDate('due', '<', today())
            ->whereNotIn('status', ['منجزة', 'مكتملة', 'ملغاة'])
            : null;
        $tkN = $tkQ ? (clone $tkQ)->count() : 0;
        $tk = $tkQ ? $tkQ->orderBy('due')->limit(8)->get(['id', 'title', 'due']) : collect();
        $add('🔥', 'مهام تجاوزت موعدها', 'التزامات مضى وقتها ولم تُغلق',
            $tk->map(fn ($r) => ['t' => $r->title, 's' => 'كان ' . substr((string) $r->due, 0, 10),
                                 'u' => route('m.show', ['tasks', $r->id]), 'tone' => 'bad']),
            route('m.index', 'tasks'), $tkN);

        // ── مستحقات مالية ──
        // «لم تُسدَّد بالكامل» تقولها الحالةُ أو المبلغان: لمن يرى أحدَهما
        if ($may('مستحقات خلال أسبوع', 'fin', $hid('fin', 'state') ? ['due', 'total', 'paid'] : ['due'])) {
            $noSum = $hid('fin', ['total', 'paid', 'currency']);
            $dueQ = hub_scope(DB::table('fin_documents')->whereNull('deleted_at'), 'fin')
                ->whereNotNull('due')->whereDate('due', '<=', today()->addDays(7))
                ->whereRaw('COALESCE(paid,0) < COALESCE(total,0)');
            $dueN = (clone $dueQ)->count();
            $due = FieldMask::rows('fin', $dueQ->orderBy('due')->orderBy('id')->limit(8)->get(['id', 'doc_no', 'partner', 'total', 'paid', 'currency', 'due']));
            $add('💸', 'مستحقات خلال أسبوع', 'فواتير لم تُسدَّد بالكامل وموعدها قريب',
                $due->map(fn ($r) => ['t' => trim(($r->doc_no ?: '') . ' — ' . ($r->partner ?: ''), ' —'),
                                      's' => ($noSum ? 'المتبقّي ' . FieldMask::TEXT : 'متبقٍ ' . number_format((float) $r->total - (float) $r->paid, 2) . ' ' . Currency::canon($r->currency))
                                          . ' · ' . substr((string) $r->due, 0, 10),
                                      'u' => route('m.show', ['fin', $r->id]),
                                      'tone' => $r->due < today()->toDateString() ? 'bad' : 'wn']),
                route('m.index', 'fin'), $dueN);
        }

        // ── ينتهي قريباً ──
        /*
         * **لافتةٌ تقول نافذتَها** (W-3 · الطور ١٦٧). كانت هذه البطاقةُ تقول
         * «ينتهي قريباً» **وشارةُ الشريطِ إلى جانبِها تقول الكلمتَين نفسَهما** —
         * وخلفَهما نافذتان: هذه نافذةُ الرادارِ كلُّها (`hub_radar_window()`)،
         * وتلك متأخّرٌ أو خلال ٧ أيام (`hub_expiry_count()`). ولا رقمَ منهما
         * خاطئ؛ الكلمةُ وحدَها هي التي كذبت. ومن يرى ٥٥ و٥٠ متلاصقَين لا
         * يستنتج نافذتَين بل يستنتج عطباً — وهو ما حذّر منه `AlertController`
         * يومَ PROD-05: «تناقضُ شاشتين أسوأُ من صمتِهما».
         *
         * فالعنوانُ يصرّح بنافذتِه (كبطاقةِ «مستحقات خلال أسبوع» فوقَها)،
         * وسطرُ «لماذا» يُسمّي الرقمَ الأصغرَ **وصاحبَه** فلا يُترك التوفيقُ
         * بين الرقمَين للقارئ. ويُقرأ الأصغرُ من `hub_expiry_count()` نفسِها —
         * تعريفٌ واحدٌ لسؤالٍ واحد، لا نسخةٌ ثانيةٌ من الترشيحِ هنا.
         *
         * **وحدٌّ متبقٍّ مكتوب:** `hub_expiry()` تقصّ عند ٢٠٠ صفٍّ بعد الترتيب
         * بالأقربِ انتهاءً، فما جاوز المئتَين يُقرأ «٢٠٠».
         */
        $expAll  = collect(hub_expiry());
        $expWeek = hub_expiry_count();
        $exp = $expAll->take(8)
            ->map(fn ($e) => [
                't' => $e['name'] ?? '—',
                's' => trim(($e['mlabel'] ?? '') . ' · ' . ($e['flabel'] ?? '') . ' ' . ($e['date'] ?? '')
                       . (isset($e['days']) ? ($e['days'] < 0 ? ' (انتهى منذ ' . abs($e['days']) . ' يوماً)'
                                                              : ' (بعد ' . $e['days'] . ' يوماً)') : ''), ' ·'),
                'u' => isset($e['module'], $e['id']) ? hub_expiry_url($e) : null,
                'tone' => (($e['days'] ?? 99) < 0) ? 'bad' : 'wn']);
        if (\App\Support\Insights\ExpiryRadar::withheld($u)) $masked[] = 'بعض المواعيد القريبة';
        $add('⏳', 'ينتهي خلال ' . hub_radar_window() . ' يوماً',
            'رخص ودومينات وشهادات على وشك الانتهاء — منها ' . $expWeek
            . ' متأخّرٌ أو ينتهي خلال ٧ أيام، وهو ما تعدّه شارةُ الشريط الجانبيّ',
            $exp, route('alerts'), $expAll->count());

        // ── غياب اليوم ──
        if ($may('غائبون اليوم', 'leaves', ['from', 'to', 'empId', 'status'])) {
            $lvQ = hub_scope(DB::table('leave_requests')->whereNull('deleted_at'), 'leaves')->where('status', 'معتمد')
                // مدىً لا دالّةً على العمود (#33/§٥). **ولا `orWhereNull` هنا عمداً**:
                // هذا القارئُ يعدّ من لهم تاريخُ عودةٍ معلوم، والمفتوحُ بلا نهايةٍ
                // كان خارجَه قبلَ التحويلِ وبعدَه — التحويلُ لا يغيّر صفّاً.
                ->tap(fn ($q) => \App\Support\Platform\DayRange::upto($q, 'date_from', today()))
                ->tap(fn ($q) => \App\Support\Platform\DayRange::since($q, 'date_to', today()));
            $lvN = (clone $lvQ)->count();
            $lv = FieldMask::rows('leaves', $lvQ->orderBy('id')->limit(8)->get(['id', 'emp_id', 'type']));
            $names = hub_ref_labels('hr', $lv->pluck('emp_id')->all());
            $add('🏝️', 'غائبون اليوم', 'من لن تجده على رأس العمل',
                $lv->map(fn ($r) => ['t' => $names[$r->emp_id] ?? '—', 's' => $r->type ?: 'إجازة', 'u' => null, 'tone' => '']),
                route('m.index', 'leaves'), $lvN);
        }

        // ── تشغيلي وأمني (للمالك) ──
        if (hub_is_owner($u)) {
            $ops = collect();
            $bk = setting('heartbeat.backup');
            if (! $bk || \Illuminate\Support\Carbon::parse($bk)->lt(now()->subHours(26))) {
                $ops->push(['t' => 'النسخ الاحتياطي لم يعمل خلال ٢٦ ساعة',
                            's' => $bk ? 'آخر تشغيل ' . \Illuminate\Support\Carbon::parse($bk)->diffForHumans() : 'لم يعمل قط',
                            'u' => route('ops.index'), 'tone' => 'bad']);
            }
            // «اختبار استعادة النسخ» أُخرج من الواجهة بطلب المالك — لا تنبيه له.
            // (المسار والبيانات باقيان: لا حذف ولا هجرة مدمّرة.)
            // الأخطاء الجديدة بأسمائها لا بعددها: «٣ أخطاء بانتظار المعالجة» لا تقول
            // شيئاً — الرسالة والموضع والتكرار هي ما يُبنى عليه قرار.
            // (WP-3.4) من القارئ الواحد ErrorStats — كانت نسخةً من خمسٍ متباعدة.
            $newErrs = \App\Support\Ops\ErrorStats::topNew(4);
            foreach ($newErrs as $er) {
                $where = $er->file ? str_replace(base_path() . '/', '', $er->file) . ($er->line ? ':' . $er->line : '') : '';
                $ops->push([
                    't' => \Illuminate\Support\Str::limit($er->message, 80),
                    's' => trim(($er->count > 1 ? "تكرّر {$er->count} مرة · " : '')
                        . (\App\Support\Ops\ErrorTaxonomy::KINDS[$er->kind] ?? $er->kind))
                        . ($where ? ' · ' . $where : ''),
                    'u' => route('errors.show', $er->id),
                    'tone' => $er->kind === 'slow' ? 'wn' : 'bad',
                ]);
            }
            $fails = DB::table('audits')->where('action', 'دخول فاشل')
                ->where('created_at', '>=', now()->subDay())->count();
            if ($fails >= 5) {
                $ops->push(['t' => "{$fails} محاولة دخول فاشلة خلال ٢٤ ساعة", 's' => 'راجع مركز الأمان',
                            'u' => route('security.index'), 'tone' => 'bad']);
            }
            if (DB::table('outbox')->where('state', 'failed')->count()) {
                $ops->push(['t' => 'رسائل صادرة فاشلة في الطابور', 's' => 'تلجرام أو بريد لم يصل',
                            'u' => route('ops.index'), 'tone' => 'wn']);
            }
            $add('🖥️', 'تنبيهات تشغيلية وأمنية', 'ما يخص سلامة النظام نفسه', $ops, route('ops.index'));
        }

        // ── مشاريع متعثرة ──
        // النطاقُ كان مفروضاً والصلاحيةُ منسيّة — فمن لا يملك وحدةَ المشاريع
        // يقرأ أسماءَها وصحّتَها في ملخّص صباحه. الحارسُ على نمط بطاقة المهام.
        //
        // **والبطاقةُ تقود إلى بابٍ يُفتَح لقارئها** (محاكاةُ الشهر · M-F5): شرطُ
        // ظهورِها `projects:v`، وكلُّ روابطها كانت تقصد لوحةَ التكاليف التي تشترط
        // رايةَ `finAnalytics` — **شرطان من عالمَين**، و٢٧ من ٣٠ موظّفاً في المحاكاة
        // يحملون الأوّلَ دون الثاني. فحاملُ الرايةِ يبقى يُقاد إلى تحليلِ التكلفةِ
        // كما كان، ومن لا يحملها يُقاد إلى **سجلِّ المشروعِ نفسِه** — وفيه صحّتُه
        // التي استدعت البطاقةَ لأجلها. لا وجهةَ تُحذف؛ وجهةٌ تُصحَّح.
        $bad = collect();
        if ($may('مشاريع متعثرة', 'projects', ['status'])) {
            $toCosts = hub_can_org_analytics($u) && hub_monitor_group('finAnalytics', $u)
                && hub_can_project_finance($u);
            foreach (hub_scope(DB::table('projects')->whereNull('deleted_at'), 'projects')
                        ->whereNotIn('status', ['مكتمل', 'ملغى'])->limit(25)->get(['id', 'name']) as $p) {
                $h = hub_project_health_for($u, $p->id);
                if (($h['score'] ?? 100) < 55) {
                    $bad->push(['t' => FieldMask::title('projects', $p), 's' => 'صحة ' . $h['score'] . '٪ — ' . $h['label'],
                                'u' => $toCosts ? route('costs.index', ['p' => $p->id])
                                                : route('m.show', ['projects', $p->id]),
                                'tone' => 'bad']);
                }
            }
        }
        $add('📉', 'مشاريع متعثرة', 'صحتها دون ٥٥٪ حسب التأخير والميزانية والمهام والمخاطر',
            $bad->take(6), ($toCosts ?? false) ? route('costs.index') : route('m.index', 'projects'));

        return view('morning', ['cards' => $cards, 'masked' => $masked, 'when' => now()]);
    }
}
