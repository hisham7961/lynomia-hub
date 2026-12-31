<?php

namespace Tests\Feature\HiddenFields;

use App\Models\Asset;
use App\Models\Attendance;
use App\Models\Client;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Quote;
use App\Models\User;
use App\Models\WorkUpdate;
use App\Support\Law\EntityScope;
use App\Support\Platform\Audit;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\UndeclaredColumns;
use App\Support\Workforce\ReportReview;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** أعمدةٌ لا يعلنها السجلّ وتعود مع السجلّ في الواجهة: لا يقول واحدٌ منها ما حُجب، ولا يُنسى جديدُها */
class UndeclaredColumnsTest extends TestCase
{
    use InteractsWithMobileAuth, MasksReader;

    /** أعمدةُ الهيكل: لا قيمةَ فيها من حقول السجلّ (و`meta` لا يعود أصلاً) */
    private const FRAME = ['id', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'version', 'archived', 'meta'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    public function test_every_undeclared_column_says_what_it_reveals(): void
    {
        $there = [];
        foreach (hub_modules() as $module => $def) {
            if ($module === 'users') continue;   // لا بابَ لها في الواجهة
            $never = (new ('App\\Models\\' . $def['model']))->getHidden();   // يحجبه النموذجُ نفسُه عن كلِّ مخرج
            $cols = array_diff(Schema::getColumnListing($def['table']), self::FRAME, array_column($def['fields'], 'col'), $never);
            $said = [...array_keys(UndeclaredColumns::FROM[$module] ?? []), ...array_keys(UndeclaredColumns::PLAIN[$module] ?? [])];
            $new = array_diff($cols, $said, array_keys(UndeclaredColumns::PLAIN['*']));
            $this->assertSame([], array_values($new), "{$module}: أعمدةٌ تعود مع السجلّ في الواجهة ولا يُعرف ما تكشفه. اذكرها في UndeclaredColumns: مشتقّةً من حقولها، أو في PLAIN بسببها");
            $this->assertSame([], array_values(array_diff($said, $cols, $never)), "{$module}: أعمدةٌ مذكورةٌ في UndeclaredColumns ولم تعد كذلك");
            $this->assertSame($said, array_values(array_unique($said)), "{$module}: عمودٌ مشتقٌّ ولا يقول محجوباً معاً");
            $there[] = $module;
        }
        foreach (UndeclaredColumns::FROM as $module => $cols) {
            $this->assertContains($module, $there);
            foreach ($cols as $col => $from) foreach (array_is_list($from) ? [$module => $from] : $from as $m => $keys) {
                $this->assertSame([], array_diff($keys, array_column(hub_mod($m)['fields'], 'key')), "{$module}.{$col} يذكر حقلاً ليس في {$m}");
            }
        }
    }

    public function test_the_api_drops_a_column_that_says_a_hidden_field(): void
    {
        $id = (string) Str::uuid();
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط']);
        $co = (string) Company::create(['name_ar' => 'شركة', 'short' => 'ش'])->id;
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, $co, true, 'اختبار');
        $rows = [
            'acts' => ['title' => 'محضر', 'company_id' => $co, 'kind' => 'قرار شركاء'],
            'projects' => ['name' => 'مشروع', 'status' => 'نشط'],
            'tasks' => ['title' => 'مهمة', 'status' => 'منجزة'],
            'approvals' => ['title' => 'طلب', 'type' => 'عام', 'status' => 'معلّق'],
            'updates' => ['done' => 'عمل', 'work_date' => '2026-03-04'],
            'vault' => ['title' => 'سر'],
            'websites' => ['name' => 'موقع', 'url' => 'https://shop.example.test'],
            'visits' => ['name' => 'زيارة'],
            'assets' => ['name' => 'جهاز', 'type' => 'لابتوب'],
            'okrs' => ['title' => 'هدف'],
            'quotes' => ['title' => 'عرض', 'total' => 500],
            'changeorders' => ['title' => 'أمر'],
            'attend' => ['emp_id' => $emp->id, 'date' => '2026-03-04', 'time_in' => '09:00', 'time_out' => '17:00'],
            'payroll' => ['name' => 'مسيّر', 'month' => '2026-03'],
            'policyacks' => ['title' => 'إقرار', 'policy_id' => $id, 'user_id' => $this->owner->id],
            'entries' => ['doc_no' => 'JE-1', 'date' => '2026-03-04'],
            'endpoints' => ['hostname' => 'PC-1', 'os' => 'windows', 'device_uuid' => $id, 'status' => 'active'],
        ];
        $this->assertSame([], array_diff_key(UndeclaredColumns::FROM, $rows), 'وحدةٌ في الجدول بلا سجلٍّ هنا');
        $hide = [];
        foreach (UndeclaredColumns::FROM as $module => $cols) {
            foreach ($cols as $from) foreach (array_is_list($from) ? [$module => $from] : $from as $m => $keys) $hide[$m] = [...$hide[$m] ?? [], ...$keys];
        }
        $law = ['matrix' => ['companies' => ['v' => 1, 'lawView' => 1, 'lawPrivate' => 1]]];   // والمحاضرُ لمن يقرأ الخاصَّ من ملفِّ شركته
        $all = $this->apiToken($this->reader([], ['secOps', 'copySec'], $law));
        $few = $this->apiToken($this->reader($hide, ['secOps', 'copySec'], $law));

        foreach (UndeclaredColumns::FROM as $module => $cols) {
            $class = 'App\\Models\\' . hub_mod($module)['model'];
            $row = $class::create($rows[$module]);
            foreach (["/api/v1/{$module}/{$row->id}" => 'data', "/api/v1/{$module}" => 'data.0'] as $url => $at) {
                $seen = $this->ask($url, $all)->json($at);
                $this->assertSame([], array_diff(array_keys($cols), array_keys($seen)), "{$url}: من يرى الحقولَ فقد عموداً كان يعود له");
                $left = array_intersect(array_keys($cols), array_keys($this->ask($url, $few)->json($at)));
                $this->assertSame([], array_values($left), "{$url}: عادت أعمدةٌ تقول حقولاً محجوبة");
            }
        }
        // وواحدٌ من أصوله يكفي لحجبه، وما ليس من أصله لا يحجبه
        foreach (UndeclaredColumns::FROM as $module => $cols) foreach ($cols as $col => $from) {
            foreach (array_is_list($from) ? [$module => $from] : $from as $m => $keys) foreach ($keys as $key) {
                $this->assertContains($col, UndeclaredColumns::hidden($module, $this->reader([$m => [$key]])), "{$module}.{$col} لم يسقط بحجب {$m}.{$key}");
            }
        }
        $this->assertSame([], UndeclaredColumns::hidden('quotes', $this->reader(['quotes' => ['title', 'cost']])));
    }

    public function test_the_mobile_doors_and_the_answers_to_writes_follow(): void
    {
        $q = Quote::create(['title' => 'عرض', 'total' => 500, 'status' => 'مقبول']);
        $q->forceFill(['tcv' => 648231, 'mrr' => 531975, 'accepted_at' => now(), 'accepted_by' => 'زائر العميل'])->saveQuietly();
        $u = $this->reader(['quotes' => ['total', 'status']]);
        $cols = ['tcv', 'mrr', 'accepted_at', 'accepted_by'];

        $row = $this->patchJson("/api/v1/quotes/{$q->id}", ['title' => 'عرضٌ آخر'], ['Authorization' => 'Bearer ' . $this->apiToken($u)])->assertSuccessful()->json('data');
        $this->assertSame('عرضٌ آخر', $row['title']);
        $this->assertSame([], array_intersect($cols, array_keys($row)), 'ردُّ الكتابة');
        foreach ([[$this->reader(), $cols], [$u, []]] as [$who, $sees]) {
            Auth::forgetGuards();
            $on = $this->bearer($this->mobileLogin($who)['access_token']);
            foreach (["/api/mobile/v1/quotes/{$q->id}" => 'data', '/api/mobile/v1/sync/quotes' => 'data.records.0'] as $url => $at) {
                $row = $this->getJson($url, $on)->assertOk()->json($at);
                $this->assertSame($q->id, $row['id'], $url);
                $this->assertSame($sees, array_values(array_intersect($cols, array_keys($row))), $url);
            }
        }
    }

    public function test_a_reviewers_remark_reaches_its_writer_and_the_reviewers_only(): void
    {
        $p = Project::create(['name' => 'مشروع', 'status' => 'نشط']);
        $w = WorkUpdate::create(['done' => 'أنجزت', 'project_id' => $p->id, 'work_date' => '2026-03-04']);
        $w->forceFill(['created_by' => $this->employee->id])->saveQuietly();
        ReportReview::needsRevision($w, $this->owner, 'الملاحظة 648231');

        $see = fn (User $u) => $this->ask("/api/v1/updates/{$w->id}", $this->apiToken($u))->json('data');
        $none = ['updates' => ['v' => 1], 'hr' => []];
        $this->assertSame('الملاحظة 648231', $see($this->owner)['review_feedback']);
        $this->assertSame('الملاحظة 648231', $see($this->reader([], [], ['matrix' => ['updates' => ['v' => 1]]]))['review_feedback'], 'من يرى ملفّات الموظّفين يفتح صفحةَ اليوم');
        $this->assertSame('الملاحظة 648231', $see($this->reader([], [], ['matrix' => ['hr' => []]]))['review_feedback'], 'من يراجع بنودَ المشاريع');
        $reader = $see($this->reader([], [], ['matrix' => $none]));
        $this->assertSame([], array_intersect(['review_feedback', 'reviewed_by', 'reviewed_at'], array_keys($reader)), 'قارئُ التحديثات قرأ ما قاله المراجعُ لزميله');
        $this->assertSame('needs_revision', $reader['review_status']);
        $w->forceFill(['created_by' => ($me = $this->reader([], [], ['matrix' => $none]))->id])->saveQuietly();
        $this->assertSame('الملاحظة 648231', $see($me)['review_feedback'], 'والكاتبُ يقرأ ما قيل له');
    }

    public function test_the_sealed_day_is_as_hidden_in_the_api_as_on_screen(): void
    {
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط']);
        $a = Attendance::create(['emp_id' => $emp->id, 'date' => '2026-03-04', 'time_in' => '09:00', 'time_out' => '17:00']);
        ReportReview::finalizeCompliance($a, $this->owner, 'excused', 'ظرفٌ عائليّ 648231');
        $keys = fn (User $u) => array_keys(array_filter((array) $this->ask("/api/v1/attend/{$a->id}", $this->apiToken($u))->json('data'), fn ($v) => $v !== null));
        $seal = ['compliance_outcome', 'compliance_finalized_at', 'compliance_finalized_by', 'compliance_note'];

        $this->assertSame([], array_diff($seal, $keys($this->reader())));
        // المحاسبُ يرى الحكمَ في الكشف الشهريّ، والسببُ على صفحة اليوم للموارد البشرية
        $this->assertSame(['compliance_outcome', 'compliance_finalized_at'], array_values(array_intersect($seal, $keys($this->reader([], [], ['matrix' => ['hr' => []]])))));
        // الحكمُ يُجمع من الحضور والإجازة والتقرير: يُحجب بحجب واحدٍ منها
        $this->assertSame([], array_intersect($seal, $keys($this->reader(['updates' => ['workDate']]))));
        $this->assertSame([], array_intersect(['in_at', 'day_key'], $keys($this->reader(['attend' => ['date']]))));
    }

    public function test_a_client_account_does_not_read_why_a_project_is_on_hold(): void
    {
        $c = Client::create(['name' => 'عميل']);
        $p = Project::create(['name' => 'مشروعُه', 'status' => 'نشط', 'client_id' => $c->id]);
        $p->forceFill(['blocked' => true, 'hold_reason' => 'العميلُ متأخّرٌ في الدفع'])->saveQuietly();
        $guest = $this->reader([], [], ['account_type' => 'client']);
        DB::table('client_memberships')->insert(['id' => (string) Str::uuid(), 'client_id' => $c->id, 'user_id' => $guest->id, 'role' => 'viewer', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('العميلُ متأخّرٌ في الدفع', $this->ask("/api/v1/projects/{$p->id}", $this->apiToken($this->reader()))->json('data.hold_reason'));
        $row = $this->ask("/api/v1/projects/{$p->id}", $this->apiToken($guest))->json('data');
        $this->assertSame('مشروعُه', $row['name']);
        $this->assertSame([], array_intersect(['blocked', 'hold_reason', 'source_quote_id'], array_keys($row)));
    }

    /** القيدُ يكتب بعضَ القيم بكلمة الفعل أو بمفتاح الحقل، ويكتب أعمدةً لا يعلنها السجلّ */
    public function test_the_audit_difference_folds_what_the_action_wrote_in_its_own_words(): void
    {
        $cases = [
            ['leaves', ['status'], ['الحالة' => 'معتمد'], ['ملاحظة' => 'وافق المدير']],
            ['attend', ['in'], ['in' => '09:17:00', 'in_at' => '2026-03-04 09:17:00'], ['mode' => 'مكتب']],
            ['attend', ['out', 'hours'], ['out' => '17:41:00', 'hours' => '8.4'], ['status' => 'حاضر']],
            ['leaves', ['note'], ['ملاحظة' => 'وافق المدير'], ['الحالة' => 'معتمد']],
            ['assets', ['holderId'], ['المستلم' => 'صاحبُ العهدة', 'holder' => 'صاحبُ العهدة'], ['التاريخ' => '2026-03-04']],
            ['assets', ['code'], ['codes' => 'LYN-1 LYN-2'], ['qty' => '2']],
            ['quotes', ['total', 'status'], ['tcv' => '648231', 'accepted_at' => '2026-03-04 10:00:00'], ['title' => 'عرض']],
            ['updates', ['estH'], [], ['done' => 'عمل']],
        ];
        foreach ($cases as [$module, $hide, $gone, $there]) {
            $said = function (array $hide) use ($module, $gone, $there) {
                $this->actingAs($this->reader($hide ? [$module => $hide] : []));

                return array_column(Audit::diff($module, [], $gone + $there), 'to', 'col');
            };
            $this->assertSame(array_map('strval', $gone + $there), $said([]), $module);
            // وعمودٌ لا يعلنه السجلُّ لا يُذكر أصلاً: اسمُه وحدَه يقول المحجوب (`accepted_at` ⇒ قُبل)
            $folded = array_diff_key($gone, UndeclaredColumns::FROM[$module] ?? []);
            $this->assertSame(array_map(fn () => '••• محجوب', $folded) + array_map('strval', $there), $said($hide), $module);
        }
    }

    public function test_the_hardware_serial_is_the_assets_serial(): void
    {
        $asset = Asset::create(['name' => 'لابتوب', 'type' => 'لابتوب', 'serial' => 'SN-648231', 'status' => 'نشط']);
        $id = (string) Str::uuid();
        DB::table('endpoint_devices')->insert(['id' => $id, 'hostname' => 'PC-7', 'os' => 'windows', 'device_uuid' => (string) Str::uuid(), 'status' => 'active',
            'asset_id' => $asset->id, 'hw' => json_encode(['serial' => 'SN-648231', 'cpu' => 'i7']), 'created_at' => now(), 'updated_at' => now()]);
        $url = route('endpoints.show', $id);
        $this->assertShows($this->seenBy($this->reader([], ['secOps', 'monitor']), $url), [], ['SN-648231']);
        $this->assertShows($this->seenBy($this->reader(['assets' => ['serial']], ['secOps', 'monitor']), $url), ['SN-648231'], ['PC-7']);
    }

    private function ask(string $url, string $token): \Illuminate\Testing\TestResponse
    {
        Auth::forgetGuards();

        return $this->getJson($url, ['Authorization' => 'Bearer ' . $token])->assertOk();
    }
}
