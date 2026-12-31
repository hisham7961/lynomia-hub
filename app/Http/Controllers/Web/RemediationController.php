<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\KpiDef;
use App\Models\Objective;
use App\Models\Ticket;
use App\Support\Insights\DataQuality;
use App\Support\Insights\KpiCentre;
use App\Support\Insights\OkrCentre;
use App\Support\Ops\Remediation;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Http\Request;

/**
 * زرُّ «أنشئ مهمّةَ معالجة» (WP-8.5 · spec §6.13) — مدخلٌ واحدٌ لأربعة مصادر.
 *
 * والقاعدةُ التي تفصله عن زرٍّ يفتح مهامَّ فارغة: **لا مهمّةَ لما ليس نتيجة.**
 * كلُّ صنفٍ يُتحقَّق من مصدره الحيّ قبل الكتابة — المؤشّرُ خارجَ هدفه فعلاً،
 * والهدفُ عليه علَمٌ فعلاً، والتذكرةُ خرقت SLA فعلاً، وقاعدةُ الجودة لها نتائجُ
 * فعلاً. وإلا ٤٢٢: «لا شيء يُعالَج هنا» أصدقُ من مهمّةٍ تولد مغلقة.
 */
class RemediationController extends Controller
{
    protected function gate(): void
    {
        abort_unless(hub_monitor_group('secOps'), 403,
            'أفعالُ المعالجة للمالكين ومن يحمل صلاحية المتابعة');
    }

    public function store(Request $r)
    {
        $this->gate();

        $kind = hub_str($r->input('kind'));
        abort_unless(in_array($kind, ['kpi', 'okr', 'sla', 'quality'], true), 422,
            isset(Remediation::KINDS[$kind]) ? 'هذه النتيجة تُعالَج من شاشتها' : 'صنفُ معالجةٍ غير معروف');

        $input = $r->validate([
            'assignee_id' => ['nullable', 'uuid', \Illuminate\Validation\Rule::exists('users', 'id')],
            'priority'    => ['nullable', \Illuminate\Validation\Rule::in(['عاجلة', 'عالية', 'متوسطة', 'منخفضة'])],
            'due'         => ['nullable', 'date'],
        ]);

        $origin = match ($kind) {
            'kpi'     => $this->fromKpi($r),
            'okr'     => $this->fromObjective($r),
            'sla'     => $this->fromTicket($r),
            'quality' => $this->fromQuality($r),
        };

        ['task' => $task, 'created' => $created] = Remediation::open($origin, $input);

        return redirect()->route('m.show', ['tasks', $task->id])->with('ok', $created
            ? '🛠 أُنشئت مهمّةُ المعالجة — أسنِدها وحدّد موعدها'
            : 'فُتحت من قبل لهذه النتيجة — هذه مهمّتها');
    }

    /* ────────── المصادر الأربعة ────────── */

    /** مؤشّرٌ خارج الهدف — أو فلترٌ ميّت، وكلاهما نتيجةٌ تُعالَج (§6.9) */
    protected function fromKpi(Request $r): array
    {
        $k = KpiDef::findOrFail(hub_str($r->input('ref')));
        $row = collect(KpiCentre::rows(auth()->user()))->firstWhere('id', $k->id);
        abort_unless($row && in_array($row['health'], ['off', 'dead'], true), 422,
            'هذا المؤشّر ليس خارج هدفه — لا شيء يُعالَج');

        // بلا أرقام: المهمّةُ يقرؤها من يرى المهام، والقيمةُ والهدفُ لمن يراهما في مركزهما
        $body = "مؤشّرٌ خارج الهدف من مركز المؤشّرات.\n\n"
            . "المؤشّر: {$k->name}\n"
            . 'الاتجاه: ' . ($row['good'] === 'up' ? 'الأعلى أفضل' : 'الأقلّ أفضل') . "\n"
            . 'المعادلة: ' . $row['explain'] . "\n"
            . 'رُصد في ' . now()->toDateString() . '. القيمة والهدف والانحراف في مركز المؤشرات: ' . route('kpis.index') . "\n"
            . ($row['dead']
                ? "\n⚠️ فلترٌ لا يطابق السجل: " . collect($row['dead'])
                    ->map(fn ($d) => "«{$d['status']}» في {$d['label']} — {$d['why']}")->implode(' · ')
                : '');

        return ['kind' => 'kpi', 'module' => null, 'record' => $k->id,
                'key' => 'kpi:' . $k->id, 'title' => $k->name, 'name' => $k->name,
                'body' => $body, 'company_id' => null, 'project_id' => null];
    }

    /** هدفٌ عليه علَم: فات موعدَه أو متعثّرٌ أو راكد (§6.10) */
    protected function fromObjective(Request $r): array
    {
        $id = hub_str($r->input('ref'));
        // التنطيقُ قبل القراءة: هدفٌ خارج نطاق القارئ لا يُفتح له فعلٌ ولا يُفشى وجودُه
        $o = hub_scope(Objective::query(), 'okrs')->whereNull('deleted_at')
            ->where('id', $id)->firstOrFail();

        $row = collect(OkrCentre::board(auth()->user())['rows'] ?? [])
            ->first(fn ($x) => $x['o']->id === $o->id);
        abort_unless($row && ($row['overdue'] || $row['blocked'] || $row['stalled']), 422,
            'هذا الهدف بلا علَمٍ يستدعي المعالجة');

        $flags = collect(['overdue' => 'فات موعدَه', 'blocked' => 'متعثّر',
                          'stalled' => 'راكد منذ ' . OkrCentre::STALL_DAYS . ' أيامٍ فأكثر'])
            ->filter(fn ($lbl, $k) => $row[$k])->values()->implode(' · ');

        // بلا قيمِ الهدف كما في المؤشّر أعلاه: المهمّةُ يقرؤها من يرى المهام، وقد يُحجب عنه إنجازُ الهدف أو موعدُه
        $title = FieldMask::title('okrs', $o);
        $body = "هدفٌ يحتاج معالجةً من مركز الأهداف.\n\n"
            . "الهدف: {$title}\n"
            . "الأعلام: {$flags}\n"
            . 'المستوى والدورة والإنجاز والاستحقاق في بطاقته: ' . route('m.show', ['okrs', $o->id]);

        return ['kind' => 'okr', 'module' => 'okrs', 'record' => $o->id,
                'key' => 'okr:' . $o->id, 'title' => $title, 'name' => $title,
                'body' => $body, 'company_id' => $o->company_id, 'project_id' => $o->project_id];
    }

    /** تذكرةٌ خرقت SLA — بالمحرّك القائم `hub_sla` لا بحسابٍ ثانٍ */
    protected function fromTicket(Request $r): array
    {
        $id = hub_str($r->input('ref'));
        $t = hub_scope(Ticket::query(), 'tickets')->whereNull('deleted_at')
            ->where('id', $id)->firstOrFail();

        abort_if(FieldMask::hidden('tickets', ['priority', 'status']), 403, 'مهلة التذكرة من أولويتها وحالتها، وأحدهما محجوب عن دورك');
        $sla = hub_sla($t);
        abort_unless($sla['respLate'] || $sla['resLate'], 422, 'هذه التذكرة لم تخرق SLA');

        $breach = collect(['respLate' => 'تأخّرُ الاستجابة', 'resLate' => 'تأخّرُ الحل'])
            ->filter(fn ($lbl, $k) => $sla[$k])->values()->implode(' · ');

        $title = FieldMask::title('tickets', $t) ?: (string) $t->id;
        $body = "خرقُ SLA من مركز الدعم.\n\n"
            . "التذكرة: {$title}\n"
            . "الخرق: {$breach}\n"
            . 'السياسة وموعدا الاستجابة والحل في بطاقتها: ' . route('m.show', ['tickets', $t->id]);

        return ['kind' => 'sla', 'module' => 'tickets', 'record' => $t->id,
                'key' => 'sla:' . $t->id, 'title' => $title,
                'name' => $title, 'body' => $body,
                'company_id' => $t->company_id ?? null, 'project_id' => $t->project_id ?? null];
    }

    /**
     * نتيجةُ جودةٍ — **للمالك وحدَه**: مسحُ الجودة غيرُ منطَّق ويُظهر أسماءَ
     * سجلاتٍ من كل الوحدات تحت مفتاحٍ كاشٍ عامّ (نفسُ حارس تبويب «البيانات»).
     */
    protected function fromQuality(Request $r): array
    {
        abort_unless(hub_is_owner(), 403,
            'نتائجُ الجودة غيرُ منطَّقة — معالجتُها للمالك وحدَه');

        $module = hub_str($r->input('module'));
        $rule = hub_str($r->input('rule'));
        $def = hub_mod($module);
        abort_unless($def, 422, 'وحدةٌ غير معروفة');

        $finding = collect(DataQuality::scan()['checks'] ?? [])
            ->first(fn ($c) => $c['module'] === $module && $c['key'] === $rule);
        abort_unless($finding, 422, 'لا نتيجةَ جودةٍ بهذا المفتاح — لا شيء يُعالَج');

        $body = "نتيجةُ جودةِ بيانات من مركز الجودة.\n\n"
            . 'الوحدة: ' . $def['label'] . "\n"
            . 'النقص: ' . $finding['label'] . "\n"
            . 'العدد: ' . $finding['count'] . ' من ' . $finding['total'] . " سجلاً\n"
            . 'الشدّة: ' . \App\Support\Platform\Severity::label((string) ($finding['sev'] ?? '')) . "\n\n"
            . 'لماذا يهمّ: ' . ($finding['why'] ?? '') . "\n"
            . 'الإصلاح: ' . ($finding['fix'] ?? '');

        return ['kind' => 'quality', 'module' => $module, 'record' => null,
                'key' => 'quality:' . $module . ':' . $rule,
                'title' => $def['label'] . ' — ' . $finding['label'],
                'name' => $def['label'] . ' — ' . $finding['label'],
                'body' => $body, 'company_id' => null, 'project_id' => null];
    }
}
