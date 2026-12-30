<?php

namespace Tests\Feature\HiddenFields;

use App\Models\Approval;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\Project;
use App\Models\Task;
use App\Support\Finance\FinPayment;
use App\Support\Platform\Audit;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** ما يحمله قيدُ التدقيق نصّاً من سجلٍّ آخر: طلبُ التعديل المنتظر، وتفاصيلُ العمليات، وما كتبه الفعلُ بكلمته */
class AuditEntryTextTest extends TestCase
{
    use InteractsWithMobileAuth, MasksReader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    /** طلبُ تعديلٍ من بابه الحقيقيّ، وقيدُه @return array{Approval, int} */
    private function request(string $module, string $id, array $data): array
    {
        $this->hubSetting('approval.rules', "$module:e");
        $before = Approval::pluck('id')->all();
        $this->actingAs($this->reader())->put("/m/$module/$id", $data)->assertRedirect()->assertSessionHasNoErrors();
        $ap = Approval::whereNotIn('id', $before)->sole();

        return [$ap, (int) DB::table('audits')->where(['module' => 'approvals', 'record_id' => $ap->id, 'action' => 'إضافة'])->value('id')];
    }

    public function test_a_waiting_request_does_not_tell_a_hidden_field_through_its_audit_entry(): void
    {
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط']);
        [$ap, $entry] = $this->request('hr', $emp->id, ['name' => 'موظف', 'status' => 'نشط', 'salary' => 734521]);
        $this->assertEquals(734521, $ap->payload['salary']);
        $doors = ['/admin/audit', "/admin/audit/$entry", "/m/approvals/{$ap->id}", '/m/approvals', '/m/approvals/export', "/m/hr/{$emp->id}"];

        $blind = [
            'الراتبُ محجوبٌ عن دوره' => $this->reader(['hr' => ['salary']], ['audit', 'exp', 'approve']),
            'لا يملك الحقولَ الحسّاسة' => $this->reader([], ['audit', 'exp', 'approve'], ['matrix' => ['hr' => ['v' => 1]]]),
        ];
        foreach ($blind as $who => $u) {
            foreach ($doors as $url) $this->assertShows($this->seenBy($u, $url), ['734521', '734,521'], [], "$who — $url:");
            // ويبقى الأثر: طلبٌ قُدّم، ومحتواه محجوب
            $this->assertShows($this->seenBy($u, "/admin/audit/$entry"), [], ['محتوى الطلب', '••• محجوب'], $who);
            Auth::forgetGuards();
            $on = $this->bearer($this->mobileLogin($u)['access_token']);
            foreach (["/api/mobile/v1/approvals/{$ap->id}/versions", "/api/mobile/v1/approvals/{$ap->id}", '/api/mobile/v1/ops/activity', '/api/mobile/v1/approvals'] as $url) {
                $this->assertShows(json_encode($this->getJson($url, $on)->assertOk()->json(), JSON_UNESCAPED_UNICODE), ['734521', '734,521'], [], "$who — $url:");
            }
        }
        // ومن لا يرى ملفّاتِ الموظّفين أصلاً لا يقرأ منها شيئاً في طلبٍ عليها
        $out = $this->reader([], ['audit'], ['matrix' => ['hr' => []]]);
        foreach (['/admin/audit', "/admin/audit/$entry"] as $url) $this->assertShows($this->seenBy($out, $url), ['734521'], [], $url);

        // ومن يحقّ له يقرأ ما كان يقرؤه
        foreach ([$this->owner, $this->reader([], ['audit'])] as $u) {
            foreach (['/admin/audit', "/admin/audit/$entry"] as $url) $this->assertShows($this->seenBy($u, $url), ['••• محجوب'], ['734521'], $url);
        }
    }

    public function test_a_request_that_carries_nothing_hidden_is_still_read(): void
    {
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط', 'salary' => 734521]);
        [, $entry] = $this->request('hr', $emp->id, ['name' => 'موظف', 'status' => 'نشط', 'phone' => '55512377']);
        $this->assertShows($this->seenBy($this->reader(['hr' => ['salary']], ['audit']), "/admin/audit/$entry"), ['734521'], ['55512377']);
        $this->assertShows($this->seenBy($this->reader(['hr' => ['phone']], ['audit']), "/admin/audit/$entry"), ['55512377'], ['••• محجوب']);
    }

    /** وسببُ الطلب حقلٌ منه، ويُكتب في قيده وفي خطِّه الزمنيّ */
    public function test_the_reason_of_a_request_is_hidden_with_its_field(): void
    {
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط']);
        // القرّاءُ قبل الطلب: ما يُنشأ بعده في الاختبار يحمل سببَه في قيده هو
        [$blind, $sees] = [$this->reader(['approvals' => ['reason']], ['audit']), $this->reader([], ['audit'])];
        [$ap, $entry] = $this->request('hr', $emp->id, ['name' => 'موظف', 'status' => 'نشط', 'phone' => '55512377', '_reason' => 'سببٌ رقمُه 734521']);
        $this->assertSame('سببٌ رقمُه 734521', $ap->reason);
        foreach (['/admin/audit', "/admin/audit/$entry", "/m/approvals/{$ap->id}"] as $url) {
            $this->assertShows($this->seenBy($blind, $url), ['734521'], [], $url);
            $this->assertShows($this->seenBy($sees, $url), [], ['سببٌ رقمُه 734521'], $url);
        }
    }

    /** والبحثُ لا يقع على نصٍّ محجوب: وجودُ النتيجة يقوله */
    public function test_a_search_does_not_find_a_hidden_text(): void
    {
        $id = '0b1c2d3e-734f-4a5b-8c6d-7e8f90a1b2c3';
        $cases = [
            ['تعديل مسيّر', 'payroll', 'مسيّر — 734521', ['payroll' => ['total']]],
            ['تعديل', 'tasks', 'status → قيد 734521', ['tasks' => ['status']]],
            ['تعديل', 'tasks', 'مهمةُ 734521', ['tasks' => ['title']]],
            ['إضافة', 'approvals', 'طلب', ['approvals' => ['reason']], 'سببُه 734521'],
        ];
        foreach ($cases as $case) {
            [$action, $module, $name, $hide] = $case;
            hub_audit($action, $module, $id, $name, isset($case[4]) ? ['reason' => $case[4]] : []);
            $entry = '/admin/audit/' . DB::table('audits')->max('id') . '"';
            $found = fn ($u, $q) => str_contains($this->seenBy($u, '/admin/audit?q=' . urlencode($q)), $entry);
            $why = "$module $name";
            $this->assertFalse($found($this->reader($hide, ['audit']), '734521'), $why);
            foreach ([$this->owner, $this->reader([], ['audit'])] as $u) $this->assertTrue($found($u, '734521'), $why);
            DB::table('audits')->where('record_id', $id)->update(['name' => 'قيدٌ سابق', 'reason' => null]);
        }
        // وما لم يُحجب يُعثر عليه كما كان
        hub_audit('إضافة', 'tasks', $id, 'مهمةُ الزهرة');
        $this->assertStringContainsString('/admin/audit/' . DB::table('audits')->max('id') . '"', $this->seenBy($this->reader(['payroll' => ['total'], 'tasks' => ['status']], ['audit']), '/admin/audit?q=' . urlencode('الزهرة')));
    }

    /** `meta` بلا حقلٍ يُسأل عن حجبه، وفيها مبلغُ الدفعة ووقتُ البصمة وما نُسخ من سجلٍّ في وحدةٍ أخرى */
    public function test_the_details_of_an_operation_do_not_tell_a_hidden_field(): void
    {
        $doc = FinDocument::create(['doc_no' => 'F-1', 'kind' => 'فاتورة مبيعات', 'state' => 'مرسلة', 'total' => 900000, 'currency' => 'د.ك']);
        FinPayment::pay($this->owner, $doc, ['amount' => 734521]);
        $p = Project::create(['name' => 'مشروع', 'status' => 'نشط']);
        $p->update(['meta' => ['baseline' => ['amount' => '648231.000', 'currency' => 'د.ك']]]);
        $t = Task::create(['title' => 'مهمة', 'status' => 'جديدة']);
        $t->update(['meta' => ['suggested_progress' => ['pct' => 531975]]]);

        $entries = DB::table('audits')->where('action', 'تعديل')->whereIn('module', ['fin', 'projects', 'tasks'])->where('after', 'like', '%meta%')->pluck('id', 'module')->all();
        $this->assertCount(3, $entries);
        $hide = ['fin' => ['fin' => ['paid']], 'projects' => ['quotes' => ['total']], 'tasks' => ['updates' => ['progress']]];
        $value = ['fin' => '734521', 'projects' => '648231', 'tasks' => '531975'];
        foreach ($entries as $module => $id) {
            $blind = [$this->reader($hide[$module], ['audit'])];
            // ومن لا يرى الوحدةَ التي نُسخت منها القيمةُ لا يقرؤها هنا
            if ($module !== 'fin') $blind[] = $this->reader([], ['audit'], ['matrix' => [array_key_first($hide[$module]) => []]]);
            foreach ($blind as $u) {
                $this->assertShows($this->seenBy($u, "/admin/audit/$id"), [$value[$module]], ['تفاصيل العملية', '••• محجوب'], $module);
                $this->assertShows($this->seenBy($u, '/admin/audit'), [$value[$module]], [], $module);
            }
            foreach ([$this->owner, $this->reader([], ['audit'])] as $u) $this->assertShows($this->seenBy($u, "/admin/audit/$id"), ['••• محجوب'], [$value[$module]], $module);
        }
    }

    /** وقيمةٌ كتبها الفعلُ بكلمته: حقلُها في وحدته أو في وحدةٍ أخرى */
    public function test_a_value_written_in_the_actions_own_word_is_folded_with_its_field(): void
    {
        $id = '0b1c2d3e-734f-4a5b-8c6d-7e8f90a1b2c3';
        $cases = [
            ['assets', ['assets' => ['status']], ['الحالة' => 'مفقود'], ['العودة' => '2026-03-04']],
            ['assets', ['assets' => ['stationId']], ['المحطة' => $id], ['الحالة' => 'متاح']],
            ['assets', ['products' => ['code']], ['product' => 'PRD-734521'], ['qty' => '3']],
            ['assets', ['assets' => ['productId']], ['product' => 'PRD-734521'], ['codes' => 'LYN-1']],
            ['endpoints', ['assets' => ['status']], ['reason' => 'asset_status:مفقود'], []],
            ['entries', ['entries' => ['finId']], ['المصدر' => "fin:$id:payment"], ['المبلغ' => '12.000']],
            ['clients', ['clients' => ['phone']], ['match' => '55512377'], ['by' => 'phone']],
            ['clients', ['clients' => ['email']], ['match' => 'a@b.test'], ['by' => 'email']],
            ['clients', ['projects' => ['clientId']], ['project_id' => $id], ['role' => 'owner']],
            ['clients', ['quotes' => ['clientId']], ['quote_id' => $id], ['role' => 'owner']],
            ['policyacks', ['policyacks' => ['ver']], ['نسخة السجل' => '7.3'], ['القناة' => 'web']],
            ['policyacks', ['policyacks' => ['notes']], ['رمز التحقق' => 'V-734521', 'الموقّع' => 'زائر'], ['القناة' => 'web']],
        ];
        foreach ($cases as [$module, $hide, $gone, $there]) {
            $said = function (array $hide) use ($module, $gone, $there) {
                $this->actingAs($this->reader($hide));

                return array_column(Audit::diff($module, [], $gone + $there), 'to', 'col');
            };
            $why = $module . ' ' . json_encode($hide);
            $this->assertNotContains('••• محجوب', $said([]), $why);
            $this->assertSame(array_map(fn () => '••• محجوب', $gone) + $there, $said($hide), $why);
        }
    }

    /** واسمُ القيد عنوانُ سجلِّه، وقد يزيد الفعلُ فيه قيمةَ حقل */
    public function test_an_entry_name_that_says_a_field_is_masked_with_it(): void
    {
        $cases = [
            'تطبيق أمر تغيير' => ['changeorders', ['changeorders' => ['projectId']], 'CO-1 → مشروعُ الواحة'],
            'إنشاء ملحق عقد' => ['contracts', ['contracts' => ['doc_no']], 'عقد → C-734521'],
            'بدء تجديد عقد' => ['contracts', ['contracts' => ['doc_no']], 'عقد → C-734521'],
            'إضافة بند عرض' => ['quotes', ['quotes' => ['items']], 'Q-1 — تصميمُ الهوية'],
            'زيادة كمية بند عرض' => ['quotes', ['quotes' => ['items']], 'Q-1 — تصميمُ الهوية'],
            'تحويل عرض إلى مشروع' => ['quotes', ['quotes' => ['projectId']], 'Q-1 → مشروعُ الواحة'],
            'قبول عرض سعر' => ['quotes', ['quotes' => ['status']], 'Q-1 — من الويب — زائرُ العميل'],
            'ربط ملف وظيفي بحساب' => ['hr', ['hr' => ['userId']], 'موظف ← حسابُه'],
            'إنشاء حساب لموظف جديد' => ['users', ['users' => ['roleId']], 'موظف — دور محاسب'],
            'إيقاف حساب تبعاً للملف الوظيفي' => ['users', ['hr' => ['status']], 'موظف — حالة الملف: موقوف'],
            'تسجيل بالمسح' => ['assets', ['assets' => ['productId']], 'لابتوب 734521'],
        ];
        foreach ($cases as $action => [$module, $hide, $name]) {
            $this->assertSame(FieldMask::TEXT, FieldMask::entry($module, $action, $name, $this->reader($hide)), $action);
            $this->assertSame($name, FieldMask::entry($module, $action, $name, $this->reader()), $action);
        }
    }

    /** جدولا الكلمات والأسماء على ما في الكود: فعلٌ تغيّر اسمُه أو حقلٌ حُذف يترك قيمتَه مكشوفة */
    public function test_the_tables_name_real_actions_and_fields(): void
    {
        $code = collect(File::allFiles(app_path()))->reject(fn ($f) => in_array($f->getFilename(), ['FieldMask.php', 'Audit.php'], true))->map->getContents()->implode("\n");
        $known = fn (string $m, array $keys, string $why) => $this->assertSame([], array_diff($keys, array_column(hub_mod($m)['fields'] ?? [], 'key')), $why);
        foreach ((new \ReflectionClassConstant(FieldMask::class, 'ENTRY_SAYS'))->getValue() as $action => $from) {
            $this->assertStringContainsString("'$action'", $code, 'فعلٌ لا يكتبه أحد');
            foreach ($from as $m => $keys) $known($m, $keys, $action);
        }
        foreach ((new \ReflectionClassConstant(Audit::class, 'SAID'))->getValue() as $module => $words) {
            foreach ($words as $word => $from) {
                $this->assertStringContainsString("'$word'", $code, 'كلمةٌ لا يكتبها أحد');
                foreach (array_is_list($from) ? [$module => $from] : $from as $m => $keys) $known($m, $keys, "$module.$word");
            }
        }
    }

    /** سرٌّ في طلبٍ لا يُقرأ في السجلّ لأحد: الأسرارُ فيه بصمات، وبابُ كشفها غيرُه */
    public function test_a_secret_held_by_a_request_is_not_printed_for_anyone(): void
    {
        $entry = fn () => array_column(Audit::diff('approvals', [], ['mod' => 'vault', 'op' => 'e', 'payload' => '{"title":"خادم","secret":"Kx9-734521"}']), 'to', 'col')['payload'];
        foreach ([$this->owner, $this->reader([], ['audit', 'secOps', 'copySec'])] as $u) {
            $this->actingAs($u);
            $this->assertSame('••• محجوب', $entry());
        }
    }
}
