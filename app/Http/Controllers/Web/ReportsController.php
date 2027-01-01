<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Access\RecordReads;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkUpdate;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Workforce\DailyWorkCompliance;
use App\Support\Workforce\DayMask;
use App\Support\Workforce\ReportReview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * **مركزُ التقارير اليوميّة — قراءةٌ ومراجعةٌ فوق WorkUpdate القائم (§17).**
 *
 * ليس محرّكَ تقاريرَ ثانياً: يقرأ بنودَ العمل والحضورَ والمشاريعَ والمهامَّ القائمةَ
 * عبر المُحلِّلِ المركزيّ `DailyWorkCompliance` (§101) — فيُجيب المدير: من حضر، من
 * كتب تقريراً، من حضر ولم يكتب، ماذا عمل كلٌّ، على أيّ مشروع، وما راجعه المدير (§129).
 *
 * كلُّ سطحٍ منطَّقٌ بالشركة (§80) والمشروع (§33)، وحسابُ العميل يُردّ ٤٠٤ (§79).
 */
class ReportsController extends Controller
{
    /** ما ينقله «حوّله إلى بلاغ» من التقرير إلى البلاغ */
    public const BLOCKER = ['problems', 'projectId', 'workDate'];

    /* ────────── الحرّاس ────────── */

    /** حسابُ العميلِ لا يرى أيَّ تقريرٍ داخليٍّ إطلاقاً (§79/§114) */
    protected function guardInternal(): void
    {
        abort_if(hub_is_client(auth()->user()), 404);
    }

    /** بوّابةُ رؤيةِ امتثالِ الحضورِ لكلِّ الموظّفين — HR/مالك (§34) */
    protected function guardTeam(): void
    {
        $this->guardInternal();
        abort_unless(hub_can(auth()->user(), 'hr', 'v'), 403);
    }

    /**
     * بوّابةُ الحضورِ الشهريّ (المحاسب §34): حضورٌ وانصرافٌ وأثرٌ محتسَبٌ للراتب — يكفيها
     * `attend:v` (يمنحها المالكُ للمحاسب) أو `hr:v`. لا محتوى تقاريرَ هنا (فصلُ النطاق).
     */
    protected function guardMonthly(): void
    {
        $this->guardInternal();
        abort_unless(hub_can(auth()->user(), 'attend', 'v') || hub_can(auth()->user(), 'hr', 'v'), 403);
    }

    /** موظّفو النطاق للحضور الشهريّ — عزلُ الشركة (المحاسبُ يرى شركتَه، والمالكُ الكلّ §80) */
    protected function monthlyEmployees()
    {
        $q = Employee::whereNull('deleted_at')->where('status', 'نشط');
        $cids = hub_company_ids(auth()->user());
        if ($cids !== null) $q->whereIn('company_id', $cids);
        return $q;
    }

    /* ═══════════ §17/§18 مركزُ التقارير — نظرةُ اليوم ═══════════ */

    public function index(Request $r)
    {
        $this->guardTeam();
        $date = $this->validDate($r->query('date')) ?: \App\Support\Platform\BusinessDate::today();

        $emps = hub_company_scope(hub_scope(Employee::query(), 'hr'), 'hr')
            ->whereNull('deleted_at')->where('status', 'نشط');
        // قسمٌ محجوبٌ لا يُرشَّح به: القائمةُ الناتجةُ تفضحه
        if (($dept = trim((string) $r->query('dept'))) && ! FieldMask::hidden('hr', 'dept')) $emps->where('dept', $dept);
        if (($eq = trim((string) $r->query('q'))) && ! FieldMask::hidden('hr', 'name')) $emps->where('name', 'like', '%' . $eq . '%');
        $emps = $emps->orderBy('name')->get(['id', 'name', 'dept', 'user_id']);

        $mask = new DayMask();
        $comp = $mask->cells(DailyWorkCompliance::resolveMany($emps, $date));
        FieldMask::rows('hr', $emps);

        // مرشّحُ الامتثال (اختياريّ) — ولا يُرشَّح بمحجوبٍ عن القارئ
        $filters = array_keys(array_filter(['reported' => 'report', 'missing' => 'verdict', 'pending' => 'verdict', 'absence' => 'verdict', 'present' => 'came'],
            fn ($part) => ! $mask->hides($part)));
        $filter = (string) $r->query('compliance', '');
        if ($filter !== '' && ! in_array($filter, $filters, true)) $filter = '';
        $rows = collect($comp)->values();
        if ($filter !== '') {
            $rows = $rows->filter(fn ($c) => match ($filter) {
                'reported' => $c['report_submitted'],
                'missing' => $c['state'] === DailyWorkCompliance::PRESENT_WITHOUT_REPORT,
                'pending' => $c['compliance'] === 'pending',
                'absence' => $c['effective'] === 'absent_due_to_missing_report',
                default => $c['checked_in'],     // present
            })->values();
        }

        // ملخّصُ التغطية (§35)
        $summary = [
            'expected' => $emps->count(),
            'reported' => collect($comp)->where('report_submitted', true)->count(),
            'missing'  => collect($comp)->filter(fn ($c) => $c['state'] === DailyWorkCompliance::PRESENT_WITHOUT_REPORT)->count(),
            'pending'  => collect($comp)->where('compliance', 'pending')->count(),
            'late'     => collect($comp)->where('late', true)->count(),
            'absence'  => collect($comp)->where('effective', 'absent_due_to_missing_report')->count(),
            'pending_review' => collect($comp)->sum(fn ($c) => $c['review']['pending']),
            'needs_revision' => collect($comp)->sum(fn ($c) => $c['review']['needs_revision']),
        ];
        // عددٌ بعضُه محجوبٌ محجوبٌ كلُّه: `null` لا صفر
        foreach (['reported' => 'report', 'pending_review' => 'report', 'needs_revision' => 'report', 'missing' => 'verdict', 'pending' => 'verdict', 'late' => 'verdict', 'absence' => 'verdict'] as $k => $part) {
            if ($mask->hides($part)) $summary[$k] = null;
        }
        $projLabels = hub_ref_labels('projects',
            collect($comp)->pluck('projects')->flatten(1)->filter()->unique()->values()->all());

        return view('reports.index', compact('date', 'rows', 'summary', 'projLabels', 'filters')
            + ['filter' => $filter, 'q' => $r->query('q'), 'dept' => $r->query('dept')]);
    }

    /* ═══════════ §68 التفصيلُ — يومٌ لموظّف ═══════════ */

    /** ما تعرضه شاشاتُ التقارير من بند العمل ومن سجلّ الحضور — لقيد القراءة (D-032) */
    private const ENTRY = ['workDate', 'projectId', 'taskId', 'hours', 'done', 'progress'];
    private const STAMPS = ['empId', 'date', 'in', 'out', 'hours', 'status'];

    public function day(Request $r)
    {
        $this->guardTeam();
        $emp = Employee::whereNull('deleted_at')->whereKey($r->query('emp'))->firstOrFail();
        // تنطيقُ الشركة: لا يُرى موظّفُ شركةٍ أخرى (§80/§115)
        abort_unless(hub_company_scope(hub_scope(Employee::query(), 'hr'), 'hr')
            ->whereKey($emp->id)->exists(), 404);

        $date = $this->validDate($r->query('date')) ?: \App\Support\Platform\BusinessDate::today();
        $mine = (string) $emp->user_id === (string) auth()->id();
        $mask = new DayMask();
        $c = $mask->cell(DailyWorkCompliance::resolve($emp, $date));

        // بنودُ اليوم — مع المشروع والمهمّة (§68 · بلا N+1). وسردُها بيومها يقول اليوم، فإن حُجب فلا تُسرد
        $entries = $emp->user_id && ($mine || ! $mask->hides('report'))
            ? WorkUpdate::with(['project:id,name', 'task:id,title,progress,est_h,act_h'])->where('created_by', $emp->user_id)
                ->tap(fn ($q) => $q->whereNull('deleted_at')->whereDate('work_date', $date)->orderBy('submitted_at')->orderBy('id'))->get()
            : collect();
        // نصُّ التقرير وأوقاتُ الدوام على الصفحة قراءةٌ لسجلّاتها
        RecordReads::saw('updates', $entries->pluck('id'), 'reports', [...self::ENTRY, 'doing', 'problems', 'next']);
        RecordReads::saw('attend', $c['attendances']->pluck('id'), 'reports', self::STAMPS);

        // ملاحظاتُ المدقّق على بنود اليوم — لمن يراجعها وحدَه، بالشروطِ الخمسةِ نفسِها (§٣.٤)
        $auditNotes = \App\Support\Ai\Auditor\AuditorSignals::notesFor(auth()->user(), $entries);
        // والمراجعةُ تُسأل عن البند كاملاً، ثم يُعرض بلا محجوبه
        $canReview = $entries->mapWithKeys(fn ($w) => [(string) $w->id => ReportReview::canReview(auth()->user(), $w)])->all();
        if (! $mine) self::veil($entries);

        return view('reports.day', compact('emp', 'date', 'c', 'entries', 'auditNotes', 'canReview', 'mine'));
    }

    /** بنودُ تقريرٍ بلا المحجوب عن القارئ: قيمُها، واسمُ مشروعها ومهمّتها وتقدّمُها */
    private static function veil(iterable $entries): void
    {
        [$noProject, $noTask] = [FieldMask::hidden('updates', 'projectId'), FieldMask::hidden('updates', 'taskId')];
        foreach (FieldMask::rows('updates', $entries) as $w) {
            $w->setRelation('project', $noProject ? null : FieldMask::rows('projects', $w->project));
            $w->setRelation('task', $noTask ? null : FieldMask::rows('tasks', $w->task));
        }
    }

    /* ═══════════ §31 مركزُ المراجعة — طابورُ التقارير ═══════════ */

    public function review(Request $r)
    {
        $this->guardInternal();
        abort_unless(ReportReview::canReviewAny(auth()->user()), 403);

        $status = in_array($r->query('status'), ['accepted', 'needs_revision'], true)
            ? $r->query('status') : 'pending';

        /*
         * «مشاريعي فقط» (الجولة 1 · F7): مديرُ مشاريعَ بلا hr:v كان يرى طابورَ
         * كلِّ مشاريعِ نطاقِه — ضجيجُ ما لا يخصّه فوق ما ينتظر قرارَه فعلاً
         * (وكيل المحاكاة 4). لغير HR/المالك الافتراضيُّ «مشاريعي»، والرقعةُ
         * الأوسع بنقرة (?scope=all).
         */
        $uu = auth()->user();
        $isWide = ReportReview::isWideReviewer($uu);
        $mineOnly = $r->query('scope') === 'mine' || (! $isWide && $r->query('scope') !== 'all');

        $q = ReportReview::reviewableQuery($uu, $mineOnly);
        if ($status === 'pending') {
            $q->where(fn ($w) => $w->whereNull('review_status')->orWhere('review_status', ReportReview::PENDING));
        } else {
            $q->where('review_status', $status);
        }
        // ولا ترشيحَ ولا ترتيبَ بمحجوب
        $noDay = FieldMask::hidden('updates', 'workDate');
        if (($pid = $r->query('project')) && ! FieldMask::hidden('updates', 'projectId')) $q->where('project_id', $pid);
        if (! $noDay && ($from = $this->validDate($r->query('from')))) $q->whereDate('work_date', '>=', $from);
        if (! $noDay && ($to = $this->validDate($r->query('to')))) $q->whereDate('work_date', '<=', $to);

        $items = $q->with(['project:id,name', 'task:id,title'])
            ->orderByDesc($noDay ? 'created_at' : 'work_date')->orderByDesc('id')->paginate(30)->withQueryString();

        RecordReads::saw('updates', $items->pluck('id'), 'reports', self::ENTRY);

        // كاتبو البنود (لأسماء الموظّفين) دفعةً — لا N+1
        $names = User::whereIn('id', $items->pluck('created_by')->filter()->unique())
            ->pluck('name', 'id');
        // القدرةُ والموظّفُ من البند كاملاً، ثم يُعرض بلا محجوبه. ورابطُ «اليوم كاملاً» يقول إنّ لكاتبه ملفّاً مربوطاً بحسابه
        $noLink = $noDay || FieldMask::hidden('hr', 'userId');
        $canAct = $items->mapWithKeys(fn ($w) => [(string) $w->id => ReportReview::canReview($uu, $w)])->all();
        $days = $items->mapWithKeys(fn ($w) => [(string) $w->id => ! $noLink && ($e = ReportReview::employeeOf($w))
            ? ['emp' => $e->id, 'date' => optional($w->work_date)->format('Y-m-d')] : null])->all();
        self::veil($items);

        return view('reports.review', compact('items', 'names', 'status', 'mineOnly', 'canAct', 'days'));
    }

    /**
     * **POST — «حوّله إلى بلاغ»: المعوّقُ يصير التزاماً** (قرارُ المالك · v2.558).
     *
     * القياسُ على شهرِ المحاكاة: **٤٧٣ تقريرَ عملٍ يذكر معوّقاً، مقابل ٦ بلاغاتٍ
     * متتبَّعةٍ في القاعدة كلِّها**. وبطاقةُ «حواجبُ مبلَّغة» كانت موعظةً لا
     * مقبِضاً — نصُّها «راجع المعوّقات مع الفريق» وفعلُها «افتح المشروع». فلا
     * مالكَ ولا موعدَ ولا حالةَ تُغلَق.
     *
     * **والتحويلُ يمرّ بالحرّاس القائمةِ لا بحارسٍ ثانٍ ينحرف:**
     *  ١) لا يُحوَّل ما لا يُقرأ: التقريرُ يُجلب بـ`hub_scope` على وحدتِه.
     *  ٢) ولا يكتب من لا يكتب: `issues:a` شرطٌ صريح.
     *  ٣) **ولا يُنشأ مرّتين**: مفتاحُ البلاغِ يُختَم في `meta.issue_id` على
     *     التقرير، فالنقرةُ الثانيةُ تفتح البلاغَ القائمَ ولا تُنشئ ثانياً —
     *     ولو ضغطه اثنان معاً.
     *  ٤) والمالكُ الافتراضيُّ مديرُ المشروع؛ فإن لم يكن فكاتبُ التقرير — ولا
     *     يُترك البلاغُ بلا صاحبٍ فيعود إلى ما هربنا منه.
     */
    public function blockerToIssue(Request $r, string $id)
    {
        $this->guardInternal();
        abort_unless(hub_can(auth()->user(), 'issues', 'a'), 403,
            'إنشاء البلاغات يحتاج صلاحية الإضافة على وحدة البلاغات');

        // البلاغُ يحمل نصَّ العائق ومشروعَه ويومَه، فلا يُنشئه من حُجب عنه واحدٌ منها
        abort_if(FieldMask::hidden('updates', self::BLOCKER), 403, 'تفاصيل العائق محجوبة عن دورك، فلا يُحوَّل إلى بلاغ من هنا');

        // لا يُحوَّل ما لا يُقرأ — تنطيقُ وحدةِ التقارير نفسُه
        $w = hub_scope(\Illuminate\Support\Facades\DB::table('work_updates')
                ->whereNull('deleted_at'), 'updates')
            ->where('id', $id)->first();
        abort_if(! $w, 404, 'التقرير غير موجود أو خارج نطاقك');

        $text = trim((string) ($w->problems ?? ''));
        abort_if($text === '', 422, 'هذا التقرير لا يذكر معوّقاً');

        // ولا يُنشأ مرّتين: البلاغُ المختومُ سابقاً يُفتَح ولا يُستنسخ
        $meta = is_array($w->meta) ? $w->meta : (json_decode((string) ($w->meta ?? '[]'), true) ?: []);
        $prev = (string) ($meta['issue_id'] ?? '');
        if ($prev !== '' && \Illuminate\Support\Facades\DB::table('issues')
                ->whereNull('deleted_at')->where('id', $prev)->exists()) {
            return redirect()->route('m.show', ['issues', $prev])
                ->with('ok', 'هذا المعوّق مُحوَّلٌ سلفاً — هذا بلاغُه');
        }

        \App\Support\Access\CompanyAuthority::touching('updates', $id);   // يُختم عليه خاماً أدناه، ويُسأل قبل أن يُنشأ البلاغ
        $days = max(1, (int) setting('issues.blocker_due_days', 7));
        $mgr  = $w->project_id
            ? \Illuminate\Support\Facades\DB::table('projects')->where('id', $w->project_id)->value('manager_id')
            : null;

        /*
         * **يُنشأ بالموديلِ لا بـ`DB::table`** — وهو فرقٌ ليس أسلوبيّاً.
         * `Issue` يحمل `Auditable` و`HasVersions`، والإدراجُ الخامُ لا يمرّ
         * بالموديلِ فيُسقطهما معاً بصمت: **لا أثرَ تدقيقٍ** يقول مَن حوّل هذا
         * المعوّقَ إلى التزام، و**لا لقطةَ في `record_versions`** — وهي عينُها
         * ما يُستَرجَع به سجلٌّ حُذف حذفاً قاسياً. والبلاغُ التزامٌ مُسائَلٌ
         * عنه، فأولى السجلّاتِ بأثرٍ لا أقلُّها.
         *
         * (وقِيس ما ليس عيباً كذلك: `version` له افتراضُ قاعدةٍ = ١ فلا يبقى
         * عدماً في الإدراجِ الخام — فلا يُدَّعى عليه ما ليس فيه.)
         */
        $issue = new \App\Models\Issue();
        // العنوانُ سطرُ المعوّقِ نفسُه مقصوصاً على عرضِ عمودِه — لا نصٌّ مخترَع
        $issue->title = hub_fit('معوّق: ' . $text, (int) (hub_col_num_max('issues', 'title') ?: 190)) ?: 'معوّق مبلَّغ';
        $issue->kind = 'مشكلة';
        $issue->project_id = $w->project_id;
        $issue->company_id = $w->company_id ?? null;
        $issue->severity = 'متوسطة';
        $issue->priority = 'متوسطة';
        $issue->status = 'مفتوحة';
        $issue->assignee_id = $mgr ?: ($w->created_by ?? null);
        $issue->found = $w->work_date ?? now()->toDateString();
        $issue->due = now()->addDays($days)->toDateString();
        // النصُّ كاملاً في «السبب» — العنوانُ يُقصّ والأصلُ لا يضيع
        $issue->cause = $text;
        $issue->meta = ['from_update' => (string) $w->id];
        /*
         * **والمُنشئُ يُختَم هنا صراحةً** — `created_by` في `$guarded`، ولا
         * يختمه إلّا `ModuleController::stampAuthor` على مسارِ النموذج، وهذا
         * مسارٌ آخر. وليس الأثرَ وحدَه ما يضيع لو تُرك: `hub_scope` يمنح محدودَ
         * النطاقِ رؤيةَ **ما أنشأه هو** بـ`orWhere('created_by', me)` — فبلاغٌ
         * بلا مُنشئٍ يختفي عن محوّلِه نفسِه لحظةَ إنشائِه.
         */
        $issue->created_by = (string) auth()->id();
        $issue->save();
        $issueId = (string) $issue->id;

        // الختمُ على التقرير: به تُمنَع الازدواجيّةُ ويُعرَف مصيرُ المعوّق
        $meta['issue_id'] = $issueId;
        \Illuminate\Support\Facades\DB::table('work_updates')->where('id', $w->id)
            ->update(['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

        return redirect()->route('m.show', ['issues', $issueId])
            ->with('ok', 'حُوّل المعوّق إلى بلاغ — مالكُه ' . ($mgr ? 'مديرُ المشروع' : 'كاتبُ التقرير')
                . ' وموعدُه بعد ' . $days . ' يوماً');
    }

    /** POST — قبول / طلب تنقيح / إعادة فتح (§27/§28) */
    public function reviewAct(Request $r, string $id)
    {
        $this->guardInternal();
        $w = WorkUpdate::whereNull('deleted_at')->whereKey($id)->firstOrFail();
        abort_unless(ReportReview::canReview(auth()->user(), $w), 403);

        $action = (string) $r->input('action');
        // الفعلُ والمسودةُ والحكمُ في `ReportReview::act` (يشترك فيه الجوال)
        $outcome = ReportReview::act($w, auth()->user(), $action, (string) $r->input('feedback', ''));

        if ($outcome === 'feedback_required') {
            return back()->with('err', 'طلبُ التنقيح يحتاج ملاحظةً للموظف — اكتب ما المطلوب تحسينُه.');
        }

        return back()->with('ok', match ($action) {
            'accept' => 'اعتُمد التقرير — أُشعر الموظف. القبولُ لا يمسّ الساعات.',
            'needs_revision' => 'طُلب التنقيح — أُشعر الموظف بملاحظتك.',
            'reopen' => 'أُعيد فتحُ التقرير للمراجعة.',
            default => 'لا إجراء.',
        });
    }

    /** POST — ختمُ الأثرِ الفعّالِ اليدويّ (§40/§90): غياب/معذور/حاضر بعد قبول متأخر */
    public function finalize(Request $r, string $id)
    {
        $this->guardInternal();
        abort_unless(hub_can(auth()->user(), 'hr', 'e') || auth()->user()->role?->is_owner, 403);
        $row = Attendance::whereNull('deleted_at')->whereKey($id)->firstOrFail();
        // تنطيقُ الدورِ الدائم (§80): كان `hub_company_scope` (فلترُ الجلسةِ للتركيز) يخلو
        // عند غياب شركةٍ نشطةٍ فيمرّ صفُّ أيِّ شركة — فمحرّرُ HR لشركةٍ يختمُ أثرَ أخرى (IDOR).
        // `hub_scope` عزلُ الدورِ الذي لا يُطفأ — نظيرُ day()/monthlyEmployee().
        abort_unless(hub_scope(Attendance::query(), 'attend')->whereKey($row->id)->exists(), 404);

        $outcome = (string) $r->input('outcome');
        $note = trim((string) $r->input('note', ''));
        if ($outcome === 'clear') {
            ReportReview::clearComplianceLock($row, auth()->user());
            return back()->with('ok', 'رُفع ختمُ الامتثال — عاد اليومُ للاشتقاق الحيّ.');
        }
        if ($note === '') return back()->with('err', 'الختمُ يحتاج سبباً موثّقاً (§90).');
        ReportReview::finalizeCompliance($row, auth()->user(), $outcome, $note);

        return back()->with('ok', 'خُتم الأثرُ الفعّال — بمن ومتى ولماذا، وختمُ الحضور/الانصراف كما هو.');
    }

    /* ═══════════ §22/§66 تقريري اليوم — الموظّف نفسُه ═══════════ */

    public function mine(Request $r)
    {
        $this->guardInternal();
        $u = auth()->user();
        $emp = \App\Support\Workforce\Workday::emp($u);
        // لا ملفَ موظّفٍ نشطٍ (كالمالك/الإدارة): لا نصفعُه بـ٤٠٣ — هذه الصفحةُ لتقريرِ
        // الموظّفِ الذاتيّ لا لحسابه. نوجّهه بلطفٍ إلى ما يخصُّه بحسب صلاحيّته (§66/§34).
        if (! $emp) {
            $msg = 'هذه الصفحةُ لتقريرِ العملِ اليوميِّ للموظّف، وحسابُك غيرُ مربوطٍ بملفِّ موظّفٍ نشط. '
                . 'لمتابعةِ تقاريرِ الفريق استخدم «مركز التقارير اليومية»، وللحضورِ الشهريِّ «الحضور الشهري».';
            if (hub_can($u, 'hr', 'v')) return redirect()->route('reports.index')->with('err', $msg);
            if (hub_can($u, 'attend', 'v')) return redirect()->route('reports.monthly')->with('err', $msg);

            return redirect()->route('dashboard')->with('err', $msg);
        }

        $date = $this->validDate($r->query('date')) ?: \App\Support\Platform\BusinessDate::today();
        $c = DailyWorkCompliance::resolve($emp, $date);
        $entries = WorkUpdate::with(['project:id,name', 'task:id,title'])
            ->whereNull('deleted_at')->where('created_by', auth()->id())
            ->whereDate('work_date', $date)->orderBy('submitted_at')->orderBy('id')->get();

        return view('reports.mine', compact('emp', 'date', 'c', 'entries'));
    }

    /* ═══════════ الحضورُ الشهريّ — سجلٌّ لكلِّ موظّفٍ + تصديرٌ للمحاسب ═══════════ */

    /** شبكةُ الحضورِ الشهريّة (كلُّ الموظّفين، شهرٌ واحد) — للمحاسب/الموارد البشرية */
    public function monthly(Request $r)
    {
        $this->guardMonthly();
        $month = \App\Support\Workforce\MonthlyAttendance::normMonth($r->query('month'));
        $emps = $this->monthlyEmployees()->orderBy('name')->limit(1000)->get(['id', 'name', 'dept', 'user_id', 'company_id']);
        $rows = $this->maskedTotals(\App\Support\Workforce\MonthlyAttendance::summary($emps, $month)['rows'], $mask = new DayMask());
        FieldMask::rows('hr', $emps);

        return view('reports.monthly', [
            'month' => $month, 'rows' => $rows, 'mask' => $mask,
            'days' => count(\App\Support\Workforce\MonthlyAttendance::daysOf($month)),
            'canExport' => true,
        ]);
    }

    /** عدّاداتُ الشهر لكلِّ موظّفٍ بلا المحجوب عن القارئ */
    private function maskedTotals(array $rows, DayMask $mask): array
    {
        return array_map(fn (array $r) => ['totals' => $mask->totals($r['totals'], $r['employee'])] + $r, $rows);
    }

    /** سجلُّ موظّفٍ واحدٍ يوماً بيوم في الشهر */
    public function monthlyEmployee(Request $r)
    {
        $this->guardMonthly();
        $emp = Employee::whereNull('deleted_at')->whereKey($r->query('emp'))->firstOrFail();
        abort_unless($this->monthlyEmployees()->whereKey($emp->id)->exists(), 404);
        $month = \App\Support\Workforce\MonthlyAttendance::normMonth($r->query('month'));

        $sheet = \App\Support\Workforce\MonthlyAttendance::sheet($emp, $month);
        RecordReads::saw('attend', array_column($sheet['days'], 'att_id'), 'reports', self::STAMPS);
        $mask = new DayMask();

        return view('reports.monthly-employee', ['days' => array_map(fn (array $d) => $mask->day($d, $emp), $sheet['days']),
            'totals' => $mask->totals($sheet['totals'], $emp)] + $sheet);
    }

    /**
     * تصديرُ الحضور والانصراف الشهريّ CSV — للمحاسب (BOM + تحييدُ حقنِ الصيغ §82).
     *
     * **وضعان، والقديمُ كما هو** (الجولة ٢ · G11 · الإضافةُ لا الكسر):
     *  · الافتراضيُّ `daily` — صفٌّ لكلِّ يومٍ مسجَّل، بأعمدتِه التسعةِ نفسِها حرفاً
     *    بحرف: عقدُ ملفٍّ قائمٍ لا يُكسَر على من بنى عليه.
     *  · `?mode=payroll` — **كشفُ الرواتب**: صفٌّ لكلِّ موظّفٍ في النطاق (لا لكلِّ
     *    ختم)، فمن لم يُختم له يومٌ واحدٌ لا يسقط من الملفّ كما كان يسقط اثنان
     *    وعشرون موظّفاً من اثنين وثلاثين — ومن يبني الخصوماتِ من الملفِّ كان
     *    يخصم صفراً من الغائبين كلِّهم. بمعرّفِ الموظّفِ وأيامِه وساعاتِه
     *    وشذوذاتِه ومجاميعِه، والراتبُ خلفَ `fieldsec` كما في كلِّ سطحٍ آخر.
     */
    public function monthlyExport(Request $r)
    {
        $this->guardMonthly();

        // Permissions 360 · 10.3 — حزامُ التصديرِ نفسُه الذي يلبسه `ModuleController::exportBelt`
        // (تجميدُ الطوارئ + حظرُ الليل + تصعيدُ الحجمِ الكبير + بصمةُ التدقيق) دون تغييرِ
        // سلطةِ العرض: بوّابةُ المحاسبِ (attend:v/hr:v) قرارٌ قائمٌ، والحزامُ ضوابطُ سحبِ
        // البياناتِ فوقَه.
        abort_if((string) setting('security.freeze_exports', '0') === '1', 423,
            'التصدير مجمَّدٌ الآن بمفتاح طوارئٍ أمنيّ — يُرفع من مركز الأمان');

        /*
         * (مجلسُ الخبراء · التحقّقُ الثامن) **الحزامُ الرابع — حظرُ الليل**: كان هذا
         * البابُ يعدّ ثلاثةَ أحزمةٍ ويسكتُ عن الرابع، فيُردُّ `m/hr/export` ٤٠٣ الساعةَ
         * الثالثةَ فجراً بينما يُسلَّمُ كشفُ الرواتبِ الشهريُّ — وفيه عمودُ «الراتب
         * الأساسي» — في اللحظةِ عينها. التعريفُ الآن واحدٌ (`hub_export_night`)،
         * والاستثناءُ هو استثناءُ الوحدات نفسُه: حاملُ `exportNight` على `attend`
         * أو `hr` (بوّابةُ العرضِ تقبلُ الاثنين فكذلك الاستثناء) يمرّ ويُوسَم.
         */
        $night = hub_export_night();
        if (hub_export_blocked_now(['attend', 'hr'])) {
            abort(403, 'نقل الملفات ممنوع خارج وقت العمل — يعود متاحاً مع بداية الدوام،'
                . ' أو يُمنح دورُك مفتاحَ «تصدير خارج الدوام» (exportNight) لإقفالٍ ليليٍّ مشروع');
        }

        $month = \App\Support\Workforce\MonthlyAttendance::normMonth($r->query('month'));
        $dates = \App\Support\Workforce\MonthlyAttendance::daysOf($month);
        $payroll = $r->query('mode') === 'payroll';

        // Permissions 360 · 17.3 — أعمدةُ الموظفِ تستشير نمطَ الحقل (نظيرَ CSV الوحدات):
        // دورٌ يحجب حقلاً في hr (قواعدُ الحقولِ أو fieldsec) لا يستلمه في هذا الملفِّ أيضاً.
        $u = auth()->user();
        $nameHidden = hub_field_mode($u, 'hr', 'name') === 'hide';
        $deptHidden = hub_field_mode($u, 'hr', 'dept') === 'hide';
        // الراتبُ حقلٌ حسّاسٌ خلفَ `fieldsec` (hub_field_sec): المحاسبُ بـ`attend:v`
        // وحدَه يرى الأيامَ والساعاتِ ولا يرى ديناراً — ولا يُقرأ العمودُ أصلاً لمن
        // لا يملكه، فلا يمرّ في الذاكرةِ ثم يُحجب على الورق.
        $salaryHidden = hub_field_mode($u, 'hr', 'salary') === 'hide';

        $cols = ['id', 'name', 'dept', 'user_id', 'company_id'];
        if ($payroll && ! $salaryHidden) $cols[] = 'salary';

        $empQ = $this->monthlyEmployees();
        if ($eid = $r->query('emp')) $empQ->whereKey($eid);   // تصديرُ موظّفٍ واحدٍ اختياريّ
        // ترتيبٌ حتميٌّ: الاسمُ ثم المعرّف — أسماءٌ متطابقةٌ كانت قرعةً بين المحرّكين
        $emps = $empQ->orderBy('name')->orderBy('id')->limit(1000)->get($cols);

        // عدُّ الصفوفِ المُصدَّرةِ فعلاً (نفسُ شرطِ البثِّ أدناه) — لعتبةِ التصعيدِ وبصمةِ التدقيق
        $mask = new DayMask();
        $range = $payroll ? [] : array_map(fn (array $days) => $mask->cells($days), \App\Support\Workforce\DailyWorkCompliance::resolveRange($emps, $dates));
        // صفٌّ لكلِّ يومٍ مسجَّل. ومن حُجب عنه الحضورُ أو الإجازة فصفٌّ لكلِّ يومِ عملٍ مضى: وجودُ الصفّ وحدَه كان سيقولهما
        $today = \App\Support\Platform\BusinessDate::today();
        $logged = fn (array $c, string $d): bool => isset($c['hid']['away'])
            ? $d <= $today && ! \App\Support\Workforce\MonthlyAttendance::isWeekend($d)
            : (bool) ($c['checked_in'] || $c['on_leave'] || $c['attendance']);
        $rowCount = $emps->count();
        if (! $payroll) {
            $rowCount = 0;
            foreach ($emps as $emp) {
                foreach ($dates as $d) {
                    $c = $range[$emp->id][$d] ?? null;
                    if ($c && $logged($c, $d)) $rowCount++;
                }
            }
        }
        $bigAt = (int) setting('security.export_stepup_rows', 0);
        $isBig = $bigAt > 0 && $rowCount >= $bigAt;
        if ($isBig && ($resp = hub_require_stepup())) return $resp;
        // بصمةُ التدقيق تسمّي ما خرج فعلاً: صفوفُ الملفِّ (وفيها الإجازةُ والغياب)
        // لا «يومَ حضورٍ» يعدّ الإجازةَ حضوراً
        // وسمُ «خارج الدوام» نظيرُ وسمِ `exportBelt` — فيُرصد كلُّ إقفالٍ ليليٍّ مشروع
        // الوسمُ الزمنيُّ **حقلٌ في الأثر** لا لفظٌ في الاسم (N-7): المالكُ مستثنًى
        // بالتصميم فلا يُوسَم سحبُه فجراً؛ و«متى؟» سؤالٌ يُجاب دائماً — دون أن
        // يصير اسمُ الفعلِ متغيّراً بالساعة.
        hub_audit(($isBig ? 'تصدير كبير' : 'تصدير') . ($night ? ' خارج الدوام (exportNight)' : ''), 'attend', null,
            $payroll ? $rowCount . ' موظفاً (كشف رواتب شهري CSV)' : $rowCount . ' صفّاً (CSV شهري يومي)',
            // // **والأثرُ يُكتب في عمودٍ موجود** (N-14 · ما كشفه إغلاقُه): `hub_audit`
            // يمرّر `$extra` إلى `AuditEntry`، و`creating` **يُجرّد كلَّ مفتاحٍ لا
            // عمودَ له** صامتاً (درعُ «النشر قبل الترحيل»). فمفتاحا `after_hours`
            // و`at` المسطَّحان لم يصلا الجدولَ قطّ — **إصلاحٌ لا يُنفَّذ وهو مكتوب**.
            // فيُوضعان في `after` (عمودُ JSON مُعمَّد): للتصديرِ لا «حالةَ بعدُ»
            // فالعمودُ شاغرٌ له، وهو الاصطلاحُ نفسُه في سائرِ المواضع.
            hub_after_hours() ? ['after' => ['after_hours' => true, 'at' => now()->format('H:i')]] : []);

        // ما يخرج في الملف قراءةٌ لأصحابه: الراتبُ من ملفّ الموظف، والأيامُ من سجلّات حضوره
        if ($payroll) RecordReads::saw('hr', $emps->pluck('id'), 'export', ['name', 'dept', 'salary']);
        elseif (RecordReads::tracks('attend')) RecordReads::saw('attend', collect($range)->flatten(1)->pluck('attendances')->flatten(1)->pluck('id'), 'export', self::STAMPS);

        if ($payroll) {
            return $this->monthlyPayrollCsv($emps, $month, $nameHidden, $deptHidden, $salaryHidden);
        }

        $headers = ['الموظف', 'القسم', 'اليوم', 'الحضور', 'الانصراف', 'الساعات', 'الحالة الفعلية', 'التقرير', 'الحالة المحتسَبة'];
        $file = 'attendance-' . $month . '.csv';

        return response()->streamDownload(function () use ($emps, $dates, $range, $headers, $nameHidden, $deptHidden, $logged) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $safe = fn ($v) => (is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
            fputcsv($out, $headers, ',', '"', '');
            foreach ($emps as $emp) {
                foreach ($dates as $d) {
                    $c = $range[$emp->id][$d] ?? null;
                    if (! $c || ! $logged($c, $d)) continue; // تخطّي العطلِ غيرِ المسجَّلة
                    $h = $c['hid'];
                    $came = isset($h['came']) ? 'محجوب' : ($c['checked_in'] ? (isset($h['status']) ? 'حاضر' : ($c['labels']['physical'] ?? 'حاضر')) : null);
                    fputcsv($out, array_map($safe, [
                        $nameHidden ? '' : $emp->name, $deptHidden ? '' : ($emp->dept ?: ''), $d,
                        isset($h['in']) ? 'محجوب' : ($c['time_in'] ?: ''), isset($h['out']) ? 'محجوب' : ($c['time_out'] ?: ''),
                        isset($h['hours']) ? 'محجوب' : ($c['hours'] ? number_format((float) $c['hours'], 2) : ''),
                        $c['on_leave'] ? 'إجازة' : ($came ?? (isset($h['leave']) ? 'محجوب' : 'غائب')),
                        $c['on_leave'] ? '—' : $c['labels']['compliance'],
                        $c['labels']['effective'],
                    ]), ',', '"', '');
                }
            }
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * **كشفُ الرواتب الشهريّ** (G11): صفٌّ لكلِّ موظّفٍ في النطاق — لا لكلِّ ختم.
     *
     * المحاسبُ يبني الخصوماتِ من هذا الملفّ، فلا بدّ أن يحمل من لا ختمَ له أصلاً
     * (وإلا خُصم صفرٌ من الغائبين كلِّهم)، ومعرّفاً يُطابَق به (لا اسماً عربيّاً
     * وحدَه)، ومقامَ القسمة (أيامُ العملِ المجدولة)، وعدّادَ شذوذاتٍ يقول إن كان
     * الرقمُ موثوقاً. المجاميعُ كلُّها من `MonthlyAttendance` — لا محرّكَ عدٍّ ثانٍ.
     */
    protected function monthlyPayrollCsv($emps, string $month, bool $nameHidden, bool $deptHidden, bool $salaryHidden)
    {
        $rows = $this->maskedTotals(\App\Support\Workforce\MonthlyAttendance::summary($emps, $month)['rows'], new DayMask());
        // `null` عدٌّ محجوبٌ عن الدور يُكتب «محجوب» كالراتب، لا صفراً يُبنى عليه خصم
        $n = fn (array $t, string ...$keys) => in_array(null, array_map(fn ($k) => $t[$k] ?? (array_key_exists($k, $t) ? null : 0), $keys), true)
            ? 'محجوب' : (int) array_sum(array_map(fn ($k) => (int) ($t[$k] ?? 0), $keys));

        $headers = ['الموظف', 'معرّف الموظف', 'القسم', 'أيام العمل', 'أيام الحضور',
            'غياب بلا عذر', 'غياب لعدم التقرير', 'أيام الإجازة', 'مجموع الساعات',
            'أيام التأخّر', 'انصراف مفقود', 'شذوذات', 'الراتب الأساسي'];
        $file = 'payroll-attendance-' . $month . '.csv';

        return response()->streamDownload(function () use ($emps, $rows, $headers, $nameHidden, $deptHidden, $salaryHidden, $n) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $safe = fn ($v) => (is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
            fputcsv($out, $headers, ',', '"', '');
            foreach ($emps as $emp) {
                $t = $rows[$emp->id]['totals'] ?? [];
                fputcsv($out, array_map($safe, [
                    $nameHidden ? '' : $emp->name,
                    (string) $emp->id,
                    $deptHidden ? '' : ($emp->dept ?: ''),
                    $n($t, 'scheduled'),
                    $n($t, 'workdays'),
                    $n($t, 'absent', 'unexcused'),
                    $n($t, 'absence_report'),
                    $n($t, 'leave'),
                    array_key_exists('attendance_hours', $t) && $t['attendance_hours'] === null ? 'محجوب' : number_format((float) ($t['attendance_hours'] ?? 0), 2, '.', ''),
                    $n($t, 'late'),
                    $n($t, 'missing_out'),
                    // الشذوذُ يُجمَع ظاهراً: انصرافٌ مفقودٌ + يومٌ مستحيلٌ (مدّةٌ سالبة)
                    $n($t, 'missing_out', 'invalid_span'),
                    $salaryHidden ? 'محجوب'
                        : ($emp->salary === null ? '' : number_format((float) $emp->salary, 3, '.', '')),
                ]), ',', '"', '');
            }
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /* ────────── مساعدات ────────── */

    protected function validDate(?string $d): ?string
    {
        $d = trim((string) $d);
        if ($d === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
        try { return \Illuminate\Support\Carbon::parse($d)->toDateString(); }
        catch (\Throwable $e) { return null; }
    }
}
