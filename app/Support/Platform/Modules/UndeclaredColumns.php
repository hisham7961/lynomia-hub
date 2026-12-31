<?php

namespace App\Support\Platform\Modules;

use App\Support\Workforce\DayMask;
use App\Support\Workforce\ReportReview;

/**
 * **أعمدةٌ لا يعلنها سجلُّ الوحدة** — تعود مع السجلّ في `/api/v1` ومزامنةِ الجوال، وتُكتب في سجلّ التدقيق.
 *
 * حجبُ الحقول يُسأل عن المُعلَن وحدَه: فمن حُجب عنه إجماليُّ العرض كان يقرأ `mrr` و`tcv` بجانبه، ومن
 * حُجبت عنه الحالةُ يقرأ `accepted_at`. فكلُّ عمودٍ منها هنا بما يقوله: **مشتقٌّ** من حقولٍ يسقط مع أوّل
 * محجوبٍ منها (`FROM`)، أو **لمن تعرضه له الشاشةُ** (`off`)، أو **لا يقول محجوباً** فيبقى (`PLAIN`).
 * وعمودٌ جديدٌ لا يُذكر في واحدٍ منها يُسقط `UndeclaredColumnsTest`.
 */
final class UndeclaredColumns
{
    /** الوحدةُ ⇒ العمودُ ⇒ الحقولُ التي يقولها: مفاتيحُ من وحدته، أو وحدةٌ أخرى ⇒ مفاتيحُها */
    public const FROM = [
        'projects' => ['source_quote_id' => ['quotes' => ['projectId']]],
        'tasks' => ['completed_at' => ['status'], 'assignee_deployment_id' => ['assigneeId']],
        // ما أُغلق به الطلبُ وما كُتب عند حسمه يقولان حالتَه، وصاحبُ الدور من سلسلته
        'approvals' => [
            'decision_note' => ['status'], 'closed_as' => ['status'], 'closed_at' => ['status'], 'closed_by' => ['status'],
            'closed_note' => ['status'], 'superseded_by' => ['status'], 'turn_id' => ['chain', 'approverId', 'status'],
        ],
        'updates' => ['submitted_at' => ['workDate']],
        'vault' => ['rotated_at' => ['secret']],
        'websites' => ['site_host' => ['url'], 'host_key' => ['url']],
        'visits' => ['territory_id' => ['hcpId']],
        'assets' => ['specs' => ['type']],
        'endpoints' => ['public_key' => ['pubkeyFp'], 'hw' => ['assets' => ['serial']]],
        'okrs' => ['progress_at_risk' => ['progress', 'start', 'due']],
        'quotes' => [
            'mrr' => ['total', 'amount', 'items'], 'arr' => ['total', 'amount', 'items'], 'tcv' => ['total', 'amount', 'items'],
            'sent_at' => ['status'], 'accepted_at' => ['status'], 'accepted_by' => ['status'], 'contact_id' => ['clientId'],
        ],
        'acts' => ['approved_by' => ['status'], 'approved_at' => ['status'], 'cancelled_by' => ['status'], 'cancelled_at' => ['status'], 'cancel_reason' => ['status']],
        'changeorders' => ['approved_at' => ['status'], 'approved_by' => ['status'], 'applied_at' => ['status']],
        'attend' => [
            'day_key' => ['date'], 'in_at' => ['in', 'date'], 'out_at' => ['out', 'date', 'overnight'],
            'report_deadline_at' => ['out', 'date', 'overnight'],
        ],
        'payroll' => ['month_key' => ['month']],
        'policyacks' => ['record_id' => ['policyId'], 'sign_request_id' => ['policyId']],
        'entries' => ['source_module' => ['finId'], 'source_id' => ['finId'], 'source_key' => ['finId']],
    ];

    /** ختمُ اليوم: يُحجب بما يحجب الحكمَ في الشاشة (`DayMask`) */
    private const VERDICT = ['compliance_outcome', 'compliance_finalized_at', 'compliance_note', 'compliance_finalized_by'];

    /** ما لا يقول محجوباً، بسببه. و`*` لكلِّ وحدة */
    public const PLAIN = [
        '*' => [
            'custom' => 'الحقولُ المخصَّصة لا حجبَ لها في الشاشة أيضاً',
            'company_id' => 'شركةُ السجلّ: يعمل بها العزل',
            'project_id' => 'مشروعُ السجلّ: يعمل به النطاق',
        ],
        'projects' => ['audience' => 'داخليٌّ أو لعميل، بلا اسم العميل', 'hold_reason' => 'تعرضه صفحةُ المشروع لفريق المنشأة', 'blocked' => 'كسابقه'],
        'phones' => ['client_id' => 'يعمل به عزلُ العملاء، ولا حقلَ له يُحجب'],
        'updates' => ['review_status' => 'تعرضه صفحةُ المشروع مع البند', 'reviewed_by' => 'لمن يراجع', 'reviewed_at' => 'لمن يراجع', 'review_feedback' => 'لمن يراجع'],
        'approvals' => [
            'mod' => 'تعرضه صفحةُ الموافقة لكلِّ قارئها', 'record_id' => 'كسابقه', 'op' => 'كسابقه', 'requested_by' => 'كسابقه',
            'decided_by' => 'تقول الصفحةُ من حسم ومتى، والقرارُ نفسُه في الحالة', 'decided_at' => 'كسابقه',
            'payload' => 'صفحةُ الموافقة تعرضه بحقول السجلّ الذي يعدّله، وسجلُّ التدقيق بـ`folds`',
            'expires_at' => 'مهلةُ الطلب تعرضها صفحتُه، وليست موعدَه (`due`)',
        ],
        'budgets' => ['basis' => 'موازنةُ مالٍ أم مؤشّر، بلا رقمها', 'basis_key' => 'أيُّ مؤشّر، بلا رقمه'],
        'contracts' => ['parent_id' => 'سلسلةُ العقد تعرضها صفحتُه', 'kind' => 'كسابقه'],
        'products' => ['specs' => 'لا تكتبه شاشةٌ بعد'],
        'endpoints' => [
            'agent_version' => 'تعرضه صفحةُ الجهاز', 'posture' => 'كسابقه', 'policy_id' => 'كسابقه',
            'wifi_ssid' => 'اسمُ شبكةٍ اعتمدتها المنشأة، ولا يُخزَّن غيرُه',
        ],
        'okrs' => ['computed_at' => 'وقتُ الحساب لا رقمُه'],
        'krs' => ['read_at' => 'وقتُ القراءة لا قيمتُها'],
        'kb' => ['audience' => 'لا يكتبه شيءٌ بعد', 'announced_at' => 'متى أُعلن المقال'],
        'policies' => ['audience' => 'لا يكتبه شيءٌ بعد', 'announced_at' => 'متى أُعلنت السياسة'],
        'policyacks' => ['src_module' => 'سياسةٌ أم مقال، بلا اسمه'],
        'incidents' => ['request_id' => 'رقمُ الطلب في سجلّ الأخطاء', 'kind' => 'تعرضه صفحةُ الحادثة'],
        'attend' => ['compliance_outcome' => 'بـ`DayMask`', 'compliance_finalized_at' => 'بـ`DayMask`', 'compliance_finalized_by' => 'بـ`DayMask`', 'compliance_note' => 'بـ`DayMask`'],
    ];

    /** الوحدةُ ⇒ وحداتٌ تُنسخ قيمُها إلى `meta` سجلّاتها: العرضُ المقبولُ في المشروع، وتقريرُ العمل في المهمّة… */
    private const COPIED = ['projects' => ['quotes', 'changeorders'], 'tasks' => ['updates'], 'purchases' => ['stockmv']];

    /** الأعمدةُ التي تقول محجوباً عن هذا القارئ @return list<string> */
    public static function hidden(string $module, $user = null): array
    {
        $out = [];
        foreach (self::FROM[$module] ?? [] as $col => $from) {
            if (FieldMask::says($module, $from, $user)) $out[] = $col;
        }

        return $module === 'attend' && (new DayMask($user))->hides('verdict') ? [...$out, ...self::VERDICT] : $out;
    }

    /**
     * أفي نصِّ هذا العمود ما حُجب عن القارئ؟ سجلُّ التدقيق يطبعه كما كُتب، وفيه قيمٌ بلا حقلٍ في وحدته يُسأل عن حجبه:
     * طلبُ التعديل يحمل حقولَ سجلِّه بمفاتيحها، و`meta` تفاصيلَ العمليات (مبلغَ الدفعة، وقتَ البصمة، إجماليَّ العرض).
     *
     * @param  array<string, mixed>  $entry  ما في القيد
     */
    public static function folds(string $module, string $col, array $entry, $user = null): bool
    {
        if ($col === 'meta') {
            foreach ([$module, ...self::COPIED[$module] ?? []] as $m) {
                if (hub_mod($m) && (! hub_can($user, $m, 'v') || FieldMask::columns($m, $user))) return true;
            }
        }
        if ($module !== 'approvals' || $col !== 'payload') return false;

        $target = (string) ($entry['mod'] ?? '');
        if (! hub_mod($target)) return ! hub_is_owner($user);
        $text = is_string($entry[$col] ?? null) ? $entry[$col] : (string) json_encode($entry[$col] ?? null);
        foreach (hub_mod($target)['fields'] as $f) {
            // والسرُّ لا يُطبع لأحد: بصمتُه في قيد سجلِّه، وكشفُه من بابه
            if (str_contains($text, '"' . $f['key'] . '":') && ($f['type'] === 'sec' || FieldMask::hidden($target, $f['key'], $user))) return true;
        }

        return ! hub_can($user, $target, 'v');
    }

    /**
     * وما يسقط من سجلٍّ بعينه يعود لبرنامج: المشتقُّ من محجوب، وما لا تعرضه الشاشةُ لهذا القارئ.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    public static function off(string $module, array $row, $user = null): array
    {
        $user ??= auth()->user();
        if (! $user) return [];

        return [...self::hidden($module, $user), ...match ($module) {
            // إيقافُ المشروع وسببُه كلامٌ داخليّ: بوّابةُ العميل لا تعرضه له
            'projects' => hub_is_client($user) ? ['blocked', 'hold_reason', 'source_quote_id'] : [],
            // ملاحظةُ المراجع للكاتب ولمن يراجع
            'updates' => ReportReview::reads($user, $row) ? [] : ['review_feedback', 'reviewed_by', 'reviewed_at'],
            // سببُ ختم اليوم ومن ختمه: على صفحة يوم الموظّف، وهي لمن يرى ملفّات الموظّفين
            'attend' => hub_can($user, 'hr', 'v') ? [] : ['compliance_note', 'compliance_finalized_by'],
            default => [],
        }];
    }
}
