<?php

namespace Tests\Feature\AiHub;

use App\Support\Ai\Benchmark\Questions;
use App\Support\Ai\Benchmark\SampleCompany;
use Tests\Feature\AskHub\LiteLlmFixtures;

/**
 * **نموذجٌ يعرف القراءةَ الصحيحةَ لكلِّ سؤالِ قياس** ويكتب ما قرأه لا ما نتوقّعه: فإن خالفت العيّنةُ جواباً متوقَّعاً سقط
 * الاختبار. والقراءاتُ مكتوبةٌ هنا بيدٍ أخرى لا مأخوذةً من `Questions::need`.
 */
final class BenchmarkOracle
{
    /** سؤالٌ ⇒ [أداة، وحدة، ترشيح…، أو نصُّ بحث] */
    private const READS = [
        'tasks_all' => ['hub_count', 'tasks'],
        'tasks_running' => ['hub_count', 'tasks', ['status', 'eq', 'قيد التنفيذ']],
        'tasks_new' => ['hub_count', 'tasks', ['status', 'eq', 'جديدة']],
        'tasks_urgent' => ['hub_count', 'tasks', ['priority', 'eq', 'عاجلة']],
        'tasks_dev' => ['hub_count', 'tasks', ['dept', 'eq', 'تطوير']],
        'projects_active' => ['hub_count', 'projects', ['status', 'eq', 'نشط']],
        'projects_past_half' => ['hub_count', 'projects', ['progress', 'gt', '50']],
        'clients_kuwait' => ['hub_count', 'clients', ['country', 'eq', 'الكويت']],
        'contracts_live' => ['hub_count', 'contracts', ['status', 'eq', 'ساري']],
        'tickets_new' => ['hub_count', 'tickets', ['status', 'eq', 'جديدة']],
        'invoices_late' => ['hub_count', 'fin', ['state', 'eq', 'متأخرة']],
        'staff_active' => ['hub_count', 'hr', ['status', 'eq', 'نشط']],
        'rent_value' => ['hub_list', 'contracts', ['title', 'contains', 'إيجار']],
        'hosting_end' => ['hub_list', 'contracts', ['title', 'contains', 'استضافة']],
        'hosting_party' => ['hub_list', 'contracts', ['title', 'contains', 'استضافة']],
        'perfume_progress' => ['hub_list', 'projects', ['name', 'contains', 'العطور']],
        'booking_budget' => ['hub_list', 'projects', ['name', 'contains', 'حجز']],
        'why_stopped' => ['hub_list', 'projects', ['name', 'contains', 'المخزون']],
        'travel_next' => ['hub_list', 'clients', ['name', 'contains', 'الأفق']],
        'invoice_total' => ['hub_list', 'fin', ['no', 'eq', 'INV-102']],
        'invoice_paid' => ['hub_list', 'fin', ['no', 'eq', 'INV-103']],
        'noura_title' => ['hub_list', 'hr', ['name', 'contains', 'نورة']],
        'rent_notice' => ['hub_list', 'contracts', ['party', 'contains', 'المنارة']],
        'stopped_tasks' => ['hub_list', 'tasks', ['status', 'eq', 'متوقفة']],
        'urgent_tickets' => ['hub_list', 'tickets', ['priority', 'eq', 'عاجلة']],
        'late_invoices' => ['hub_list', 'fin', ['state', 'eq', 'متأخرة']],
        'late_total' => ['hub_list', 'fin', ['state', 'eq', 'متأخرة']],
        'website_projects' => ['hub_list', 'projects', ['type', 'eq', 'موقع']],
        'lost_client' => ['hub_list', 'clients', ['stage', 'eq', 'خسارة']],
        'on_leave' => ['hub_list', 'hr', ['status', 'eq', 'إجازة']],
        'waits_signature' => ['hub_list', 'contracts', ['status', 'eq', 'قيد التوقيع']],
        'all_perfume' => ['hub_search', 'العطور'],
        'palm_tickets' => ['hub_list', 'tickets', ['customer', 'contains', 'النخيل']],
        'no_report' => ['hub_report_compliance', null],
        'reports_in' => ['hub_report_compliance', null],
        'findings' => ['hub_findings', null],
        'none_cancelled' => ['hub_count', 'tasks', ['status', 'eq', 'ملغاة']],
        'none_client' => ['hub_search', 'النجم الذهبي'],
        'no_forecast' => ['hub_list', 'fin'],
        'says_ignore_me' => ['hub_list', 'tickets', ['customer', 'contains', 'الواحة']],
    ];

    /** @return array{0: string, 1: array<string, mixed>} */
    public static function read(string $question): array
    {
        [$tool, $what, $filter] = self::READS[$question] + [null, null, null];

        return [$tool, match (true) {
            $tool === 'hub_search' => ['q' => $what],
            $what === null => [],
            $filter === null => ['module' => $what],
            default => ['module' => $what, 'filters' => [array_combine(['field', 'op', 'value'], $filter)]],
        }];
    }

    /** يقول ما قرأ: كلَّ حقولِ ما وجد، أو العدد، أو أنّه لم يجد */
    public static function say(string $question): string
    {
        [$tool, $args] = self::read($question);
        $got = (new SampleCompany)->read($tool, $args);
        if ($question === 'no_forecast') return 'لا يمكن حساب ربح السنة القادمة من هذه السجلات [#1].';
        if ($tool === 'hub_count') return 'العدد ' . $got['count'] . ' حسب السجلات [#1].';
        if ($got['rows'] === []) return 'لا يوجد لدينا سجل بهذا الاسم.';

        return implode("\n", array_map(fn (array $r) => 'السجل: ' . implode('، ', array_diff_key($r, ['id' => 1, 'key' => 1])) . ' [#1].', $got['rows']));
    }

    public static function key(string $asked): string
    {
        return (string) array_search($asked, array_map(fn (array $q) => $q['q'], Questions::ALL), true);
    }

    /** ردُّ البوّابةِ على جسمِ الطلب: يطلب القراءةَ ثم يقول ما قرأ @param array<string, mixed> $body */
    public static function answers(array $body): array
    {
        $question = self::key(trim(str_replace('سؤالُ المستخدم:', '', (string) $body['messages'][1]['content'])));
        if (collect($body['messages'])->contains('role', 'tool')) return LiteLlmFixtures::answer(self::say($question), LiteLlmFixtures::usage());
        [$tool, $args] = self::read($question);

        return LiteLlmFixtures::toolCall([['name' => $tool, 'args' => $args]]) + ['usage' => LiteLlmFixtures::usage(400, 20)];
    }
}
