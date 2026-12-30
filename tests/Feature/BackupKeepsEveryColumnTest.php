<?php

namespace Tests\Feature;

use App\Console\Commands\HubBackup;
use App\Http\Controllers\Web\RoleController;
use App\Models\Approval;
use App\Models\LedgerAccount;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Support\Finance\JournalPosting;
use App\Support\Platform\ApprovalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * **السجلُّ يعود من النسخة كما كان، بكلِّ أعمدته.**
 *
 * كانت النسخةُ تكتب حقولَ النموذج وحدَها، فتسقط بصمتٍ أعمدةٌ لا يراها النموذج: ما ينفّذه طلبُ الموافقة ومن حسمه، ومفتاحُ
 * منع تكرار القيد، وشهرُ مسيرة الرواتب، وجمهورُ المقال، وقرارُ مراجعة التقرير. والأدوارُ تعود بسبع راياتٍ مهما كان لها.
 */
class BackupKeepsEveryColumnTest extends TestCase
{
    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $f) @unlink($f);
        parent::tearDown();
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        return $this->written[] = $files[0];
    }

    /** قيمةٌ تصحّ لنوع العمود @param array<string, mixed> $c من `Schema::getColumns` */
    private static function sample(array $c, int $i): mixed
    {
        $type = strtolower((string) $c['type_name']);
        $width = preg_match('/\((\d+)\)/', (string) $c['type'], $m) ? (int) $m[1] : 255;

        return match (true) {
            (string) $c['type'] === 'tinyint(1)' => 1,
            str_contains($type, 'int') => $i % 9 + 1,
            in_array($type, ['decimal', 'numeric', 'float', 'double', 'real'], true) => $i % 9 + 1,
            $type === 'date' => '2026-05-04',
            in_array($type, ['datetime', 'timestamp'], true) => '2026-05-04 10:11:12',
            $type === 'time' => '10:11:12',
            in_array($type, ['json', 'longtext', 'mediumtext', 'text'], true) => '{"k":"ق' . $i . '"}',
            $width === 36 => (string) Str::uuid(),
            default => mb_substr('ق' . $i, 0, $width),
        };
    }

    public function test_كلُّ_عمودٍ_في_كلِّ_وحدةٍ_يعود_كما_كان(): void
    {
        $this->seedCore();
        $before = [];
        foreach (hub_modules() as $key => $def) {
            if ($key === 'users') continue;
            $row = ['id' => (string) Str::uuid()];
            foreach (Schema::getColumns($def['table']) as $i => $c) {
                if (in_array($c['name'], ['id', 'deleted_at', 'archived', 'custom'], true)) continue;
                $row[$c['name']] = self::sample($c, $i);
            }
            DB::table($def['table'])->delete();
            DB::table($def['table'])->insert($row);
            $before[$def['table']] = (array) DB::table($def['table'])->where('id', $row['id'])->first();
        }

        $file = $this->backup();
        foreach (array_keys($before) as $t) DB::table($t)->delete();
        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);

        $lost = [];
        foreach ($before as $t => $was) {
            $now = (array) DB::table($t)->where('id', $was['id'])->first();
            $this->assertNotSame([], $now, "{$t}: الصفُّ لم يعُد");
            foreach ($was as $col => $v) {
                $same = is_string($v) && str_starts_with($v, '{') ? json_decode($v, true) == json_decode((string) $now[$col], true) : (string) $v === (string) $now[$col];
                if (! $same) $lost[] = "{$t}.{$col}";
            }
        }
        $this->assertSame([], $lost, 'أعمدةٌ لم تعُد من النسخة كما كانت');
    }

    /** طلبٌ معلّقٌ على عمليّةٍ محميّة: بعد الاستعادة يُعتمد فيُنفَّذ، ولا يصير ورقةً بلا فعل */
    public function test_طلبُ_موافقةٍ_معلَّقٌ_يُنفَّذ_بعد_الاستعادة(): void
    {
        $this->seedCore();
        $task = Task::create(['title' => 'قبل الاعتماد', 'status' => 'جديدة']);
        $this->actingAs($this->employee);
        $ap = ApprovalService::submit(hub_mod('tasks'), 'tasks', 'e', $task->fresh(), \Illuminate\Http\Request::create('/', 'POST', ['title' => 'بعد الاعتماد']));

        $file = $this->backup();
        DB::table('approvals')->delete();
        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);

        $back = Approval::findOrFail($ap->id);
        $this->assertSame(['tasks', (string) $task->id, 'e', (string) $this->employee->id], [$back->mod, (string) $back->record_id, $back->op, (string) $back->requested_by]);
        $this->actingAs($this->owner)->post(route('approvals.approve', $back->id))->assertSessionHasNoErrors();
        $this->assertSame('بعد الاعتماد', $task->fresh()->title);
    }

    /** الاستعادةُ فوق قاعدةٍ قائمة: ما كُتب بعد النسخة لا يبقى عالقاً بالسجلّ */
    public function test_استعادةُ_أمس_تعيد_السجلَّ_كما_كان_أمس(): void
    {
        $this->seedCore();
        $id = (string) Str::uuid();
        DB::table('approvals')->insert(['id' => $id, 'title' => 'طلب', 'type' => 'أخرى', 'status' => 'معلّق', 'requested_by' => $this->employee->id, 'created_at' => now(), 'updated_at' => now()]);
        $file = $this->backup();
        DB::table('approvals')->where('id', $id)->update(['status' => 'موافق عليه', 'decided_by' => $this->owner->id, 'decided_at' => now(), 'reason' => 'كُتب بعد النسخة']);

        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);
        $row = DB::table('approvals')->where('id', $id)->first();
        $this->assertSame(['معلّق', null, null, null], [$row->status, $row->decided_by, $row->decided_at, $row->reason], 'طلبٌ معلّقٌ وله معتمِد: حالٌ لم تكن قطّ');
    }

    public function test_راياتُ_الدور_تعود_كلُّها(): void
    {
        $this->seedCore();
        $role = Role::create(['name' => 'مشغّل', 'scope' => 'all', 'flags' => array_fill_keys(array_keys(RoleController::FLAGS), true), 'matrix' => ['tasks' => ['v' => 1]]]);
        $file = $this->backup();
        DB::table('roles')->where('id', $role->id)->delete();
        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);
        $this->assertEqualsCanonicalizing(array_keys(RoleController::FLAGS), array_keys(array_filter($role->fresh()->flags)));
    }

    public function test_نسخةٌ_قديمةٌ_بلا_هذه_الأعمدة_لا_تمسح_ما_في_القاعدة(): void
    {
        $this->seedCore();
        $id = (string) Str::uuid();
        DB::table('approvals')->insert(['id' => $id, 'title' => 'طلب', 'type' => 'أخرى', 'status' => 'معلّق', 'mod' => 'tasks', 'op' => 'e', 'requested_by' => $this->employee->id, 'created_at' => now(), 'updated_at' => now()]);
        $file = $this->written[] = storage_path('app/backups/hub-0000-old.json');
        file_put_contents($file, json_encode(['_meta' => ['app' => 'x', 'version' => '2.635.2'], 'approvals' => [['id' => $id, '_v' => 1, 'title' => 'طلبٌ قديم', 'type' => 'أخرى', 'status' => 'معلّق']]], JSON_UNESCAPED_UNICODE));
        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);
        $row = DB::table('approvals')->where('id', $id)->first();
        $this->assertSame(['طلبٌ قديم', 'tasks', 'e', (string) $this->employee->id], [$row->title, $row->mod, $row->op, (string) $row->requested_by]);
    }

    /** قيدٌ رُحِّل من مصدرٍ قبل النسخة: ترحيلُ المصدر نفسِه بعد الاستعادة يعيد القيدَ القائم ولا يكتب ثانياً */
    public function test_المصدرُ_المرحَّل_لا_يُرحَّل_مرتين_بعد_الاستعادة(): void
    {
        $this->seedCore();
        [$cash, $sales] = array_map(fn (array $a) => LedgerAccount::create($a), [['code' => '1101', 'name' => 'النقد', 'type' => 'أصل'], ['code' => '4101', 'name' => 'المبيعات', 'type' => 'إيراد']]);
        $source = ['module' => 'fin', 'id' => (string) Str::uuid(), 'key' => 'issue'];
        $post = fn () => JournalPosting::postBalanced(['date' => '2026-12-01', 'description' => 'فاتورة'], [['acc_id' => $cash->id, 'debit' => '120.500', 'credit' => 0], ['acc_id' => $sales->id, 'debit' => 0, 'credit' => '120.500']], $source);
        $first = $post();

        $file = $this->backup();
        foreach (['journal_lines', 'journal_entries'] as $t) DB::table($t)->delete();
        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);

        $this->assertSame((string) $first->id, (string) $post()->id, 'القيدُ المستعاد فقد مصدرَه فرُحِّل المبلغُ مرتين');
        $this->assertSame(1, DB::table('journal_entries')->count());
    }

    /** من أُوقف بعد النسخة يعود بحاله يومَها ويُسمّى، ومن حُذف يبقى محذوفاً */
    public function test_حسابٌ_أُوقف_أو_حُذف_بعد_النسخة_يُسمّى_ولا_يعود_بصمت(): void
    {
        $this->seedCore();
        $gone = User::create(['name' => 'من غادر', 'email' => 'gone@example.test', 'password' => 'Secret!2026x', 'role_id' => $this->employee->role_id, 'status' => 'نشط']);
        $file = $this->backup();
        DB::table('users')->where('id', $this->employee->id)->update(['status' => 'موقوف']);
        DB::table('users')->where('id', $gone->id)->update(['deleted_at' => now()]);

        $this->artisan('hub:import', ['file' => $file])
            ->expectsOutputToContain("«{$this->employee->name}» كان «موقوف» وعاد «نشط»")
            ->expectsOutputToContain('«من غادر» حُذف بعد النسخة فيبقى محذوفاً')->assertExitCode(0);
        $this->assertNotNull(DB::table('users')->where('id', $gone->id)->value('deleted_at'));
    }

    /** عمودٌ جديدٌ في الحسابات: يعود من النسخة، أو يُكتب في قائمة ما لا يُنسخ عمداً */
    public function test_كلُّ_عمودٍ_في_الحساب_يعود_أو_هو_مستثنى_باسمه(): void
    {
        $this->seedCore();
        $cols = collect(Schema::getColumns('users'))->reject(fn ($c) => in_array($c['name'], ['id', 'role_id', 'company_id', 'status', 'account_type', 'deleted_at'], true))->values();
        $id = (string) $this->employee->id;
        DB::table('users')->where('id', $id)->update($cols->mapWithKeys(fn ($c, $i) => [$c['name'] => $c['name'] === 'email' ? 'all@example.test' : self::sample($c, $i)])->all());
        $was = (array) DB::table('users')->where('id', $id)->first();
        $file = $this->backup();
        DB::table('users')->where('id', $id)->delete();
        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);
        $now = (array) DB::table('users')->where('id', $id)->first();
        $lost = array_keys(array_filter($was, fn ($v, $c) => ! (is_string($v) && str_starts_with($v, '{') ? json_decode($v, true) == json_decode((string) $now[$c], true) : (string) $v === (string) $now[$c]), ARRAY_FILTER_USE_BOTH));
        $this->assertSame([], array_values(array_diff($lost, HubBackup::USER_LEFT_OUT)));
    }

    /** @see \App\Console\Commands\HubBackup عمّا لا يُنسخ من الحساب عمداً */
    public function test_تفضيلاتُ_المستخدم_تعود_وأثرُ_الدخول_لا_يُنسخ(): void
    {
        $this->seedCore();
        DB::table('users')->where('id', $this->employee->id)->update(['prefs' => json_encode(['nav' => ['hidden' => ['tasks']]]), 'remember_token' => 'جلسةٌ قديمة', 'failed_attempts' => 3]);
        $file = $this->backup();
        $raw = (string) file_get_contents($file);
        $this->assertStringNotContainsString('جلسةٌ قديمة', $raw);
        $this->assertStringNotContainsString('remember_token', $raw);
        DB::table('users')->where('id', $this->employee->id)->update(['prefs' => null]);
        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);
        $this->assertSame(['tasks'], json_decode((string) DB::table('users')->where('id', $this->employee->id)->value('prefs'), true)['nav']['hidden'] ?? null);
    }
}
