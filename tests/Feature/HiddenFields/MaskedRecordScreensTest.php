<?php

namespace Tests\Feature\HiddenFields;

use App\Models\AiProposal;
use App\Models\Application;
use App\Models\Change;
use App\Models\Client;
use App\Models\ComplianceItem;
use App\Models\Deployment;
use App\Models\Issue;
use App\Models\KbArticle;
use App\Models\PlanItem;
use App\Models\Policy;
use App\Models\PolicyAck;
use App\Models\Project;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Platform\Audit;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** ما حول السجلّ: قيودُ التدقيق، والخيطُ وخريطةُ العلاقات، والمُهَل، واللوحات، والمهامُّ المولَّدة من غيرها */
class MaskedRecordScreensTest extends TestCase
{
    use InteractsWithMobileAuth, MasksReader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    /* ───────── التدقيق ───────── */

    public function test_the_audit_difference_folds_hidden_fields_and_keeps_read_only_ones(): void
    {
        $diff = function (User $u): string {
            $this->actingAs($u);

            return (string) json_encode(Audit::diff('clients', ['phone' => '55512377', 'name' => 'قديم'], ['phone' => '55599911', 'name' => 'جديد']), JSON_UNESCAPED_UNICODE);
        };
        $this->assertShows($diff($this->reader(['clients' => ['phone']])), ['55512377', '55599911'], ['قديم', 'جديد']);
        $this->assertShows($diff($this->reader(['clients' => ['phone']], [], ['mode' => 'ro'])), [], ['55512377', '55599911']);
        $this->assertShows($diff($this->owner), [], ['55512377', '55599911']);
    }

    public function test_an_audit_entry_whose_name_carries_a_value_is_masked_wherever_it_is_listed(): void
    {
        $t = Task::create(['title' => 'مهمة', 'status' => 'جديدة']);
        $this->actingAs($this->employee);
        hub_audit('دفعة', 'fin', null, 'INV-7 — 734,521.000 د.ك');
        hub_audit('قرار إجازة', 'leaves', null, 'إجازة مرضية ← معتمد');
        hub_audit('تعديل', 'tasks', $t->id, 'status → قيد المراجعة السرّية');
        $gone = ['734,521', 'إجازة مرضية', 'قيد المراجعة السرّية'];
        $u = $this->reader(['fin' => ['paid'], 'leaves' => ['type'], 'tasks' => ['status']], ['audit', 'secOps', 'monitor']);
        $this->assertShows($this->seenBy($this->owner, '/admin/audit'), [], $gone, 'المالك:');
        $this->assertShows($this->seenBy($u, '/admin/audit'), $gone, [FieldMask::TEXT], 'التدقيق:');
        foreach (DB::table('audits')->whereIn('module', ['fin', 'leaves', 'tasks'])->whereIn('action', ['دفعة', 'قرار إجازة', 'تعديل'])->pluck('id') as $id) {
            $this->assertShows($this->seenBy($u, "/admin/audit/$id"), $gone, [], "القيد $id:");
        }
    }

    /* ───────── العلاقات ───────── */

    public function test_the_thread_stops_at_a_hidden_link(): void
    {
        $p = Project::create(['name' => 'مشروع']);
        $f = PlanItem::create(['title' => 'ميزة أولى', 'project_id' => $p->id]);
        $t = Task::create(['title' => 'مهمة الخيط', 'feat_id' => $f->id, 'project_id' => $p->id]);
        Change::create(['title' => 'تغيير الخيط', 'task_id' => $t->id]);
        $this->assertShows($this->seenBy($this->owner, "/trace/tasks/{$t->id}"), [], ['ميزة أولى', 'تغيير الخيط']);
        $this->assertShows($this->seenBy($this->reader(['changes' => ['taskId']]), "/trace/tasks/{$t->id}"), ['تغيير الخيط'], ['ميزة أولى', 'الرابط إليها محجوب عن دورك']);
        $this->assertShows($this->seenBy($this->reader(['tasks' => ['featId']]), "/trace/tasks/{$t->id}"), ['ميزة أولى'], ['تغيير الخيط', 'الرابط إليها محجوب عن دورك']);
    }

    public function test_the_relationship_map_does_not_draw_a_hidden_link(): void
    {
        $p = Project::create(['name' => 'مشروع الخريطة']);
        $t = Task::create(['title' => 'مهمة الخريطة', 'project_id' => $p->id]);
        $this->assertShows($this->seenBy($this->owner, "/graph/explore?m=projects&id={$p->id}"), [], ['مهمة الخريطة']);
        foreach (["m=projects&id={$p->id}" => 'مهمة الخريطة', "m=tasks&id={$t->id}" => 'مشروع الخريطة'] as $q => $far) {
            $html = $this->seenBy($this->reader(['tasks' => ['projectId']]), "/graph/explore?$q");
            $this->assertStringNotContainsString($far, (string) preg_replace('~<select\b.*?</select>~s', '', $html), $q);
            $this->assertStringContainsString('روابطُ حقولٍ محجوبةٍ عن دورك لا تُرسم ولا تُعدّ', $html);
        }
    }

    /* ───────── المُهَل والمعالجة ───────── */

    public function test_a_ticket_deadline_is_not_told_to_who_cannot_see_its_priority(): void
    {
        $t = Ticket::create(['subject' => 'تذكرة', 'priority' => 'عاجلة', 'status' => 'جديدة', 'body' => 'نص']);
        $t->forceFill(['created_at' => now()->subDays(9)])->saveQuietly();
        $due = hub_sla($t)['respDue']->format('Y-m-d H:i');
        $this->assertShows($this->seenBy($this->owner, "/m/tickets/{$t->id}"), [], [$due]);
        $u = $this->reader(['tickets' => ['priority']]);
        $this->assertShows($this->seenBy($u, "/m/tickets/{$t->id}"), [$due, 'خرق', 'عاجلة'], ['الأولويةُ محجوبةٌ عن دورك']);
        $this->assertShows($this->seenBy($u, '/support'), ['عاجلة'], ['المهل من أولوية التذكرة، وهي محجوبة عن دورك']);
        $this->assertShows($this->seenBy($this->reader(['tickets' => ['status']]), '/support'), ['تذكرة</b>'], ['حالة التذكرة محجوبة عن دورك']);

        // والمهمّةُ المولَّدة من الخرق يقرؤها غيرُ صاحبها: تدلّ على التذكرة ولا تنسخ مهلتها
        $this->actingAs($u)->post(route('remediation.store'), ['kind' => 'sla', 'ref' => $t->id])->assertForbidden();
        $this->assertSame(0, Task::count());
        $this->actingAs($this->owner)->post(route('remediation.store'), ['kind' => 'sla', 'ref' => $t->id])->assertRedirect();
        $body = (string) Task::firstOrFail()->description;
        $this->assertShows($body, [$due, hub_sla($t)['resDue']->format('Y-m-d H:i')], ['تذكرة', $t->id]);
    }

    /* ───────── الاقتراحات ───────── */

    public function test_a_proposal_does_not_quote_a_hidden_field(): void
    {
        $t = Task::create(['title' => 'مهمة', 'status' => 'قيد التنفيذ', 'progress' => 10, 'late_reason' => 'ملاحظة مكتومة تشهد على الإنجاز']);
        $p = AiProposal::create(['kind' => 'task_progress', 'module' => 'tasks', 'record_id' => $t->id, 'field' => 'progress', 'current_value' => '10', 'proposed_value' => '80', 'status' => 'open',
            'confidence' => 90, 'rationale' => 'لأنّ الملاحظة تقول: مكتومة تشهد', 'evidence' => [['module' => 'tasks', 'record_id' => $t->id, 'quote' => 'ملاحظة مكتومة تشهد على الإنجاز']]]);
        $yes = $this->reader();
        $this->assertSame('ملاحظة مكتومة تشهد على الإنجاز', ProposalService::evidenceFor($yes, $p)[0]['quote']);
        $this->assertStringContainsString('تشهد', ProposalService::rationaleFor($yes, $p));
        $no = $this->reader(['tasks' => ['lateReason']]);
        $this->assertNull(ProposalService::evidenceFor($no, $p)[0]['quote']);
        $this->assertShows($this->seenBy($no, route('ai.proposals', absolute: false)), ['مكتومة تشهد'], ['مهمة', 'السبب محجوب عن دورك']);
    }

    /* ───────── اللوحات ───────── */

    public function test_boards_built_on_a_hidden_field_say_so_and_never_say_all_is_well(): void
    {
        ComplianceItem::create(['title' => 'رخصة مكتومة الموعد', 'status' => 'ساري', 'due' => now()->addDays(3)->toDateString(), 'fee' => 648231]);
        $this->assertShows($this->seenBy($this->owner, '/compliance-board'), [], ['رخصة مكتومة الموعد']);
        $html = $this->seenBy($this->reader(['compliance' => ['due', 'fee']]), '/compliance-board');
        $this->assertShows($html, [now()->addDays(3)->toDateString(), '648,231', 'لا بندَ دخل مهلة إجرائه'], ['محجوب عن دورك']);

        $app = Application::create(['name' => 'تطبيق', 'rating' => 4.7, 'downloads' => 648231]);
        Issue::create(['title' => 'عطل', 'app_id' => $app->id, 'severity' => 'حرج', 'status' => 'مفتوح']);
        $u = $this->reader(['apps' => ['downloads']], ['opsAnalytics', 'monitor']);
        $this->assertShows($this->seenBy($u, '/app-quality'), ['648,231'], ['محجوب', '4.7']);
        // حُجب الحقلُ بعد أن خُبّئت الصفحة: يسري في لحظته
        $url = '/app-quality';
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($u)->get($url)->assertOk()->assertSee('4.7');
        $u->role->field_rules = ['apps' => ['downloads' => 'hide', 'rating' => 'hide']];
        $u->role->save();
        $this->assertStringNotContainsString('4.7', self::withoutOpaqueIds((string) $this->actingAs($u->fresh())->get($url)->assertOk()->getContent()));
    }

    public function test_the_delivery_path_names_the_checks_hidden_from_its_reader(): void
    {
        $app = Application::create(['name' => 'تطبيق المسار']);
        Deployment::create(['ver' => '1.2.3', 'app_id' => $app->id, 'env' => 'إنتاج', 'status' => 'ناجح', 'deployed_at' => now()->subDay(), 'commit' => '']);
        $this->assertShows($this->seenBy($this->owner, '/delivery'), ['فحوصٌ محجوبة عن دورك'], ['1.2.3']);
        $this->assertShows($this->seenBy($this->reader(['deploys' => ['changeId', 'changesLog']]), '/delivery'), [], ['فحوصٌ محجوبة عن دورك']);
    }

    public function test_policy_acknowledgements_are_masked_and_ones_own_duty_stays(): void
    {
        $u = $this->reader(['policies' => ['ackRequired', 'cat', 'effDate'], 'policyacks' => ['policyId', 'status', 'userId']]);
        $p = Policy::create(['title' => 'سياسة العمل', 'ver' => '2', 'body' => 'نص', 'status' => 'سارية', 'ack_required' => 1, 'eff_date' => '2024-02-03', 'cat' => 'صنف مكتوم']);
        $this->assertShows($this->seenBy($this->owner, '/policies'), [], ['سياسة العمل']);
        // ما يلزمه إقرارٌ محجوبٌ عنه: لا يُقال «لا سياسةَ عليها إقرار»، ولا تُعرض له إلا ما ينتظر إقرارَه هو
        $this->assertShows($this->seenBy($u, '/policies'), ['سياسة العمل', 'لا سياسة ولا مقالٍ عليه'], ['وما يلزمه إقرار محجوب عن دورك', 'لا شيء ينتظر إقرارك']);
        PolicyAck::create(['title' => 'إقرار القارئ', 'policy_id' => $p->id, 'record_id' => $p->id, 'src_module' => 'policies', 'user_id' => $u->id, 'ver' => '2', 'status' => 'بانتظار الإقرار']);
        $this->assertShows($this->seenBy($u, '/policies'), ['2024-02-03', 'صنف مكتوم'], ['سياسة العمل', 'محجوب عن دورك', 'وإقرارك أنت ما زال معلّقاً']);
    }

    /** «يجب قراءتها» في صفحة القارئ كانت تطبع تصنيفَ المقال */
    public function test_the_must_read_list_does_not_print_a_hidden_category(): void
    {
        KbArticle::create(['title' => 'مقال الدليل', 'cat' => 'تصنيف مكتوم', 'must_read' => 1, 'status' => 'منشور']);
        $this->assertShows($this->seenBy($this->reader(), '/me'), [], ['مقال الدليل', 'تصنيف مكتوم']);
        $this->assertShows($this->seenBy($this->reader(['kb' => ['cat']]), '/me'), ['تصنيف مكتوم'], ['مقال الدليل']);
    }

    public function test_the_project_picker_is_not_ordered_by_a_hidden_status(): void
    {
        foreach ([['أ مشروع مغلق', 'مكتمل'], ['ي مشروع مفتوح', 'قيد التنفيذ']] as [$n, $s]) Project::create(['name' => $n, 'status' => $s]);
        $names = fn (User $u) => array_values(collect($this->actingAs($u)->get('/')->assertOk() ? hub_lens_projects() : [])->map(fn ($p) => is_object($p) ? $p->name : (is_array($p) ? $p['name'] : $p))->all());
        $this->assertSame(['ي مشروع مفتوح', 'أ مشروع مغلق'], $names($this->owner));
        $this->assertSame(['أ مشروع مغلق', 'ي مشروع مفتوح'], $names($this->reader(['projects' => ['status']])));
    }

    /* ───────── الحسابات وأجوبةُ الكتابة ───────── */

    public function test_a_hidden_account_email_is_masked_where_accounts_are_listed(): void
    {
        $c = Client::create(['name' => 'عميل']);
        $guest = User::create(['name' => 'عضو', 'email' => 'guest771@client.test', 'account_type' => 'client', 'password' => 'Secret!2026x', 'role_id' => $this->viewer->role_id, 'status' => 'نشط']);
        DB::table('client_memberships')->insert(['id' => (string) Str::uuid(), 'client_id' => $c->id, 'user_id' => $guest->id, 'role' => 'viewer', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->mobileLogin($this->employee);   // جلسةُ جوالٍ تُسرَد في مركز الجوال
        $mail = (string) $this->employee->email;
        $u = $this->reader(['users' => ['email']], ['users', 'mobile', 'monitor']);
        $all = $this->reader([], ['users', 'mobile', 'monitor']);

        $this->assertShows($this->seenBy($all, "/m/clients/{$c->id}"), [], ['guest771@client.test']);
        $this->assertShows($this->seenBy($u, "/m/clients/{$c->id}"), ['guest771@client.test'], ['عضو', 'البريد محجوب عن دورك']);
        foreach ([[$all, 'guest771@client.test'], [$u, null]] as [$who, $email]) {
            \Illuminate\Support\Facades\Auth::forgetGuards();
            $row = $this->getJson("/api/mobile/v1/clients/{$c->id}/members", $this->bearer($this->mobileLogin($who)['access_token']))->assertOk()->json('data.members.0.user');
            $this->assertSame([$email, 'عضو'], [$row['email'], $row['name']]);
        }

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $devices = '/admin/mobile-platform?tab=devices';
        $session = $devices . '&session=' . DB::table('mobile_sessions')->where('user_id', $this->employee->id)->value('id');
        $this->assertShows($this->seenBy($all, $session), [], [$mail]);
        $this->assertShows($this->seenBy($u, $session), [$mail], [$this->employee->name, 'محجوب عن دورك']);
        // والبحثُ به لا يجيب عمّن هو: من لا يراه تُعرَض له القائمةُ كأنّه لم يبحث
        $this->assertStringNotContainsString($this->employee->name, $this->listOf($this->seenBy($all, $devices . '&q=nobody@nowhere')));
        $this->assertSame($this->listOf($this->seenBy($u, $devices . '&q=nobody@nowhere')), $this->listOf($this->seenBy($u, $devices . '&q=' . urlencode($mail))));
    }

    /** أسطرُ القائمة دون نموذج التصفية الذي يعيد ما كُتب فيه */
    private function listOf(string $html): string
    {
        return (string) preg_replace(['~^.*?<main\b~s', '~</main>.*$~s', '~<form\b.*?</form>~s', '~<header\b.*?</header>~s', '~href="[^"]*"~'], '', $html);
    }

    public function test_the_answer_to_a_write_is_masked_like_a_read(): void
    {
        $c = Client::create(['name' => 'عميل', 'phone' => '55512377', 'value' => 648231]);
        $u = $this->reader(['clients' => ['phone', 'value']], ['exp']);
        $headers = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        $r = $this->patchJson("/api/v1/clients/{$c->id}", ['name' => 'اسمٌ جديد'], $headers)->assertSuccessful();
        $this->assertShows((string) $r->getContent(), ['55512377', '648231']);
        $this->assertSame('اسمٌ جديد', $c->fresh()->name);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $r = $this->patchJson("/api/mobile/v1/clients/{$c->id}", ['name' => 'اسمٌ آخر', 'version' => $c->fresh()->version], $this->bearer($this->mobileLogin($u)['access_token']))->assertSuccessful();
        $this->assertShows((string) $r->getContent(), ['55512377', '648231']);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $csv = $this->actingAs($u)->post('/m/clients/bulk', ['do' => 'export', 'ids' => [$c->id]]);
        $body = $csv->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $csv->streamedContent() : (string) $csv->getContent();
        $this->assertShows($body, ['55512377', '648231'], ['اسمٌ آخر']);
    }
}
