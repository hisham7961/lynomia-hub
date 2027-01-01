<?php

namespace Tests\Feature\Platform;

use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\ChangeOrder;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Project;
use App\Models\Role;
use App\Models\StockItem;
use App\Models\StockMove;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkUpdate;
use App\Support\Access\CompanyAuthority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * من تحدّه شركاتُه لا يغيّر سجلَّ غيرها بأثرِ فعلٍ على سجلّه، من أيِّ باب.
 *
 * السؤالُ في `CompanyGate` (كلُّ حفظِ نموذج) و`CompanyAuthority::touching` (الكتابةُ الجماعيّةُ والخام). والعدُّ أدناه يسقط حين تُضاف
 * كتابةٌ من الصنف الثاني على جدولِ وحدة: يُسأل عندها، أو يُكتب هنا لماذا لا يلزم.
 */
class EffectsAskTheirCompanyTest extends TestCase
{
    /** كتابةٌ بلا نموذجٍ على جدولِ وحدة: [عددُها، أين تُسأل أو لماذا لا تُسأل] */
    private const RAW = [
        'app/Models/WorkUpdate.php tasks' => [1, 'تسأل'],
        'app/Models/Contract.php contract_obligations' => [1, 'تسأل'],
        'app/Support/Security/Identity.php assets' => [1, 'تسأل عن كلِّ قطعةٍ قبل نقلها'],
        'app/Http/Controllers/Web/ReportsController.php work_updates' => [1, 'تسأل قبل أن يُنشأ البلاغ'],
        'app/Models/PayrollRun.php payroll_runs' => [1, 'السجلُّ نفسُه بعد حذفه، وحذفُه مرّ بالبوّابة'],
        'app/Models/Document.php documents' => [1, 'بصمةُ ملفِّ السجلِّ نفسِه بعد حفظه'],
        'app/Support/helpers.php policy_acks' => [1, 'إقراراتُ السياسة التي حُفظت: تتبعها لا شركةَ لها غيرُها'],
        'app/Support/Assets/SiteHosts.php websites' => [3, 'مفتاحُ النطاق يُشتقّ من عنوان الموقع نفسِه، والمحذوفُ يُخلي مفتاحَه: لا بيانَ عملٍ فيه'],
        'app/Support/Security/Sessions.php users' => [1, 'حسابٌ لا سجلُّ شركة'],
        'app/Support/Access/Recovery/Recoveries.php users' => [2, 'حسابٌ لا سجلُّ شركة'],
        'app/Support/Platform/Approvals/ApprovalLife.php approvals' => [1, 'مجدولٌ بلا داخل'],
        'app/Support/Platform/Approvals/HeldSecrets.php approvals' => [1, 'أمرٌ من الخادم'],
        'app/Support/Ops/BackupReturn.php ledger_accounts' => [1, 'إعادةُ نسخة: للمالك'],
        'app/Support/Ops/BackupReturn.php users' => [2, 'إعادةُ نسخة: للمالك'],
        'app/Console/Commands/HubEncryptVault.php vault_secrets' => [1, 'أمرٌ من الخادم'],
        'app/Console/Commands/HubAlertsStarter.php alert_rules' => [2, 'أمرٌ من الخادم'],
        'app/Console/Commands/HubPayrollMonths.php payroll_runs' => [2, 'أمرٌ من الخادم'],
    ];

    /** جدولٌ يُختار اسمُه وقتَ التشغيل */
    private const CHOSEN = [
        'app/Support/Ops/Remediation.php' => [1, 'تسأل'],
        'app/Support/Apps/AppsProjects.php' => [1, 'تسأل، وما لشركةٍ أخرى يُعدّ مردوداً'],
        'app/Support/Ops/BackupReturn.php' => [2, 'إعادةُ نسخة: للمالك'],
        'app/Support/Ops/BackupRoom.php' => [3, 'كذلك'],
        'app/Console/Commands/HubDemo.php' => [2, 'أمرٌ من الخادم'],
        'app/Console/Commands/HubImportJson.php' => [4, 'أمرٌ من الخادم'],
        'app/Support/Fabric/Intake/Tables.php' => [5, 'جداولُ الاستقبال، لا وحدة'],
        'app/Support/Fabric/Keep/Clearing.php' => [2, 'كذلك'],
        'app/Support/Fabric/Keep/FactsReturn.php' => [4, 'كذلك'],
        'app/Support/Fabric/Keep/Forget.php' => [1, 'كذلك'],
        'app/Http/Controllers/Web/OutsideReadingController.php' => [2, 'حدودُ القراءة من الإنترنت، للمالك وحده'],
        'app/Support/Research/Statistics/OfficialNumbers.php' => [5, 'أرقامُ دولٍ منشورة، لا وحدة'],
        'app/Support/Law/EntityDesk.php' => [1, 'سطورُ الكيان: مكتبُه يسأل عن شركته'],
        'app/Support/Sources/Odoo/ConnectionPurge.php' => [1, 'مرآةُ أودو، لا وحدة'],
        'app/Support/Sources/Odoo/ConnectionRestore.php' => [2, 'كذلك'],
        'app/Support/Sources/Odoo/MirrorSync.php' => [5, 'كذلك'],
    ];

    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    // ── العدّ ──

    public function test_no_mass_write_on_a_module_table_goes_uncounted(): void
    {
        $tables = $models = [];
        foreach (hub_modules() as $m) {
            $tables[$m['table']] = true;
            $models[class_basename($m['model'])] = $m['table'];
        }
        $verbs = 'update|increment|decrement|incrementEach|decrementEach|delete|forceDelete|insert|insertGetId|insertOrIgnore|insertUsing|upsert|updateOrInsert|restore|touch';
        $fetch = 'first|firstOrFail|find|findOrFail|sole|get|each|cursor|value|pluck|exists|count|sum|max|min';
        $raw = $chosen = [];
        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') continue;
            $at = 'app/' . str_replace('\\', '/', $file->getRelativePathname());
            $held = [];
            foreach ($this->statements($file->getContents()) as $s) {
                // ما في شرطٍ قراءة: لا يُحسب جدولُه كتابةً ولا يُنجي ما بعده
                $s = (string) preg_replace('/->((?:or)?[wW]here\w*|select|join\w*)(\((?:[^()]|(?2))*\))/u', '->$1()', $s);
                // استعلامٌ حُفظ في متغيّر ثم كُتب به
                if (preg_match("/(\\$\\w+) = (DB::table\\([^)]*\\))/", $s, $v) && ! preg_match("/->(?:{$fetch})\\(/", $s)) $held[$v[1]] = $v[2];
                if (preg_match("/^\\s*(?:if \\(.*\\) )?(\\$\\w+)((?:->.*)?->(?:{$verbs})\\(.*)/su", $s, $v) && isset($held[$v[1]])) $s = $held[$v[1]] . $v[2];
                // من نموذجٍ أو جدولٍ إلى فعل الكتابة بلا سجلٍّ يُجلب بينهما: ما جُلب يحفظه نموذجُه فتراه البوّابة
                if (! preg_match("/(?:DB::table\\((?<t>[^)]*)\\)?|\\b(?<m>(?!DB\\b)[A-Z]\\w*)::(?!create|find|first)\\w+\\()(?<via>(?:(?!DB::table|\\b[A-Z]\\w*::(?:query|where)).)*?)->(?:{$verbs})\\(/su", $s, $x)) continue;
                if (preg_match("/->(?:{$fetch})\\(/", $x['via'])) continue;
                $t = trim($x['t'] ?? '', " '\"");
                if (($x['m'] ?? '') !== '') {
                    if (($t = $models[$x['m']] ?? '') === '') continue;
                } elseif (! preg_match('/^\w+$/', $t)) {
                    if (str_contains($t, '::TABLE')) continue;   // ثابتٌ في صنفه: جداولُ الأنظمة لا الوحدات (يُثبَت أدناه)
                    $chosen[$at] = ($chosen[$at] ?? 0) + 1;

                    continue;
                }
                if (isset($tables[$t])) $raw["{$at} {$t}"] = ($raw["{$at} {$t}"] ?? 0) + 1;
            }
            if (preg_match_all("/const TABLE = '(\w+)'/", $file->getContents(), $own)) foreach ($own[1] as $t) $this->assertArrayNotHasKey($t, $tables, $at);
        }
        $said = fn (array $list) => collect($list)->map(fn ($v) => $v[0])->sortKeys()->all();
        ksort($raw);
        ksort($chosen);
        $this->assertSame($said(self::RAW), $raw, 'كتابةٌ خامٌ على جدولِ وحدة: اسأل `CompanyAuthority::touching` حيث تُكتب، ثم سجّلها');
        $this->assertSame($said(self::CHOSEN), $chosen);
    }

    /** @return list<string> */
    private function statements(string $php): array
    {
        $out = [];
        $now = '';
        foreach (token_get_all($php) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
            $now .= is_array($t) ? $t[1] : $t;
            if (in_array($t, [';', '{', '}'], true)) {
                $out[] = $now;
                $now = '';
            }
        }

        return $out;
    }

    /** ما لا يُكتب بنموذجٍ يُكتب بـ`DB`، وكلُّ نموذجِ وحدةٍ تراه البوّابة */
    public function test_every_module_model_passes_the_gate(): void
    {
        foreach (hub_modules() as $k => $m) {
            $this->assertContains(\App\Traits\Auditable::class, class_uses_recursive('App\\Models\\' . class_basename($m['model'])), $k);
        }
    }

    // ── السلوك ──

    /** @param list<string> $companies */
    private function person(array $companies, string $mail = 'p@test.local'): User
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'approve' => 1];
        $role = Role::firstOrCreate(['name' => 'دور'], ['scope' => 'all', 'flags' => ['combine' => 1, 'approve' => 1], 'matrix' => array_fill_keys(['stockmv', 'stock',
            'changeorders', 'projects', 'leaves', 'hr', 'contracts', 'obligations', 'assetlog', 'assets', 'tasks', 'updates'], $all)]);

        return User::create(['name' => 'شخص', 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => $companies, 'company_reach' => 'listed']);
    }

    /** سجلٌّ في الأولى يترك أثراً في الثانية: [الفعل، ما لا يتغيّر من السجلّين] */
    private function acts(): array
    {
        $d = now()->toDateString();
        $item = StockItem::create(['name' => 'صنفُ الصفصاف', 'company_id' => $this->b->id, 'qty' => 10]);
        $draft = StockMove::create(['item_id' => $item->id, 'company_id' => $this->a->id, 'kind' => 'استلام', 'qty' => 5, 'status' => 'مسودة', 'to_wh' => 'الرئيسي', 'date' => $d]);
        $p = Project::create(['name' => 'مشروعُ الصفصاف', 'company_id' => $this->b->id, 'budget' => 100]);
        $co = ChangeOrder::create(['title' => 'أمر', 'project_id' => $p->id, 'company_id' => $this->a->id, 'status' => 'معتمد', 'value_delta' => 5, 'cost_delta' => 7, 'timeline_days' => 1]);
        $e = Employee::create(['name' => 'موظفُ الصفصاف', 'company_id' => $this->b->id, 'status' => 'نشط', 'leave_bal' => 20]);
        $l = LeaveRequest::create(['emp_id' => $e->id, 'company_id' => $this->a->id, 'type' => 'إجازة سنوية', 'date_from' => $d, 'date_to' => $d, 'days' => 1, 'status' => 'مقدّم']);
        $asset = Asset::create(['name' => 'أصلُ الصفصاف', 'company_id' => $this->b->id, 'status' => 'قيد الاستخدام']);
        $fix = AssetMaintenance::create(['title' => 'صيانة', 'asset_id' => $asset->id, 'company_id' => $this->a->id, 'kind' => 'فحص', 'status' => 'مجدولة', 'date' => $d]);
        $c = Contract::create(['title' => 'عقد', 'type' => 'خدمات', 'status' => 'مسودة', 'company_id' => $this->a->id]);
        $duty = ContractObligation::create(['title' => 'التزامُ الصفصاف', 'contract_id' => $c->id, 'company_id' => $this->b->id, 'status' => 'قائم', 'due' => $d]);
        $gone = Contract::create(['title' => 'عقدٌ محذوف', 'type' => 'خدمات', 'status' => 'مسودة', 'company_id' => $this->a->id]);
        $was = ContractObligation::create(['title' => 'التزامُ الصفصاف', 'contract_id' => $gone->id, 'company_id' => $this->b->id, 'status' => 'قائم', 'due' => $d]);
        $gone->delete();

        return [
            'ترحيل' => [fn () => $this->post(route('stockmv.act', $draft->id), ['do' => 'confirm']), [$draft, $item]],
            'أمر تغيير' => [fn () => $this->post(route('changeorders.apply', $co->id)), [$co, $p]],
            'إجازة' => [fn () => $this->post(route('leaves.decide', $l->id), ['do' => 'approve', 'decision' => 'approve']), [$l, $e]],
            'صيانة' => [fn () => $this->post(route('m.status', ['assetlog', $fix->id]), ['status' => 'قيد التنفيذ']), [$fix, $asset]],
            'صيانةٌ جملةً' => [fn () => $this->post(route('m.bulk', 'assetlog'), ['do' => 'status', 'ids' => [$fix->id], 'status' => 'قيد التنفيذ']), [$fix, $asset]],
            'حذف عقد' => [fn () => $this->delete(route('m.destroy', ['contracts', $c->id])), [$c, $duty]],
            'حذفُ عقدٍ جملةً' => [fn () => $this->post(route('m.bulk', 'contracts'), ['do' => 'delete', 'ids' => [$c->id]]), [$c, $duty]],
            'استعادة عقد' => [fn () => $this->post(route('m.restore', ['contracts', $gone->id])), [$gone, $was]],
        ];
    }

    /** @param list<\Illuminate\Database\Eloquent\Model> $of */
    private function rows(array $of): array
    {
        return array_map(fn ($m) => (array) DB::table($m->getTable())->where('id', $m->id)->first(), $of);
    }

    public function test_who_is_limited_is_refused_plainly_and_nothing_is_half_written(): void
    {
        $u = $this->person([$this->a->id]);
        foreach ($this->acts() as $what => [$do, $of]) {
            $before = $this->rows($of);
            $this->actingAs($u);
            $r = $do();
            $this->assertEquals($before, $this->rows($of), $what);
            $said = $r->getContent() . json_encode(session()->all(), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('الصفصاف', $said, $what);
            $this->assertStringContainsString('خارج الشركات المفتوحة لك', $said, $what);
        }
    }

    /** زميلٌ له الشركتان يُتمّه، وإن اختار إحداهما الآن، وكذلك المالك */
    public function test_who_holds_both_companies_finishes_it(): void
    {
        $both = $this->person([$this->a->id, $this->b->id]);
        foreach ([[$both, null], [$both, $this->a->id], [$this->owner, null]] as [$who, $picked]) {
            foreach ($this->acts() as $what => [$do, $of]) {
                if (str_ends_with($what, 'جملةً')) continue;   // السجلُّ نفسُه فُعل به قبلها
                $before = $this->rows($of);
                $this->actingAs($who)->withSession($picked === null ? [] : ['hub.company' => $picked]);
                $do();
                $now = $this->rows($of);
                $this->assertNotEquals($before[0], $now[0], $what);
                $this->assertNotEquals($before[1], $now[1], $what);
            }
            $this->flushSession();
        }
    }

    /** المجدولُ والطابورُ بلا داخل: لا يُسأل */
    public function test_work_with_nobody_signed_in_is_not_asked(): void
    {
        $t = Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'company_id' => $this->b->id, 'act_h' => 1]);
        WorkUpdate::create(['task_id' => $t->id, 'hours' => 2, 'work_date' => now()->toDateString(), 'done' => 'عمل']);
        $this->assertSame(3.0, (float) $t->fresh()->act_h);
        CompanyAuthority::touching('tasks', $t->id);
        $this->assertFalse(CompanyAuthority::bounded());
    }

    /** البابُ الذي لم يُكتب بعد: حفظٌ من أيِّ مكان يُسأل */
    public function test_a_door_not_yet_written_is_asked_too(): void
    {
        $theirs = Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'company_id' => $this->b->id]);
        $nobodys = Task::create(['title' => 'مهمة', 'status' => 'جديدة']);
        $this->actingAs($this->person([$this->a->id]));
        foreach ([fn () => $theirs->forceFill(['status' => 'منجزة'])->saveQuietly(), fn () => $theirs->increment('act_h'), fn () => $theirs->delete(),
            fn () => CompanyAuthority::touching('tasks', $theirs->id)] as $i => $do) {
            try {
                $do();
                $this->fail("كُتب بلا سؤال: {$i}");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->assertSame('جديدة', $theirs->fresh()->status);
        // والجديدُ لا يُكتب لها من بابه، ولا يُنقل إليها
        $mine = Task::create(['title' => 'مهمتي', 'status' => 'جديدة', 'company_id' => $this->a->id]);
        $this->post(route('m.store', 'tasks'), ['title' => 'جديدة', 'status' => 'جديدة', 'companyId' => $this->b->id]);
        $this->put(route('m.update', ['tasks', $mine->id]), ['title' => 'مهمتي', 'status' => 'جديدة', 'companyId' => $this->b->id]);
        $this->assertSame([$theirs->id], Task::where('company_id', $this->b->id)->pluck('id')->all());
        $nobodys->forceFill(['status' => 'منجزة'])->save();
        CompanyAuthority::touching('tasks', $nobodys->id);
    }
}
