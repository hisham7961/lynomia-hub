<?php

namespace Tests\Feature\Review20;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\RecordVersion;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مراجعةٌ مستقلّة للدفعة ٢٠ — **استعادةُ النسخة الاحتياطية فوق قاعدةٍ تغيّرت بعدها، وعلى خادمٍ جديد**.
 *
 * كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح.
 */
class BackupOverLaterDataTest extends TestCase
{
    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
    }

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
        $kept = $this->written[] = storage_path('app/backups/r20-' . Str::random(8) . '.json');
        rename($files[0], $kept);

        return $kept;
    }

    /** الاستعادةُ وما قالته، أو نصُّ الخطأ الذي أسقطها */
    private function import(string $file, array $with = []): ?string
    {
        try {
            $this->artisan('hub:import', ['file' => $file] + $with)->assertExitCode(0)->run();
        } catch (\Illuminate\Database\QueryException $e) {
            return Str::limit($e->getMessage(), 160);
        }

        return null;
    }

    /** أُدخل الحضورُ خطأً فحُذف وأُدخل صحيحاً لليوم نفسِه: نسخةُ ما قبل التصحيح لا تُستعاد أبداً، بأيِّ سجلٍّ فيها */
    public function test_تصحيح_حضور_بعد_النسخة_يسقط_استعادتها_كلها(): void
    {
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط']);
        $wrong = Attendance::create(['emp_id' => $emp->id, 'date' => '2026-12-20', 'time_in' => '08:00', 'status' => 'حاضر']);
        $project = Project::create(['name' => 'يُراد استرجاعه', 'status' => 'قيد التنفيذ']);
        $file = $this->backup();

        $wrong->delete();
        Attendance::create(['emp_id' => $emp->id, 'date' => '2026-12-20', 'time_in' => '09:00', 'status' => 'متأخر']);
        $project->update(['name' => 'كُتب فوقه بالخطأ']);

        $this->assertNull($this->import($file), 'سقطت الاستعادةُ كلُّها بخطأ قاعدة بيانات');
        $this->assertSame('يُراد استرجاعه', $project->fresh()->name);
    }

    /** والمسيّرُ مثله: حُذف مسيّرُ الشهر وكُتب غيرُه */
    public function test_مسير_كتب_بدل_محذوف_بعد_النسخة_يسقط_استعادتها_كلها(): void
    {
        $co = \App\Models\Company::create(['name_ar' => 'شركة', 'status' => 'نشط']);
        $old = PayrollRun::create(['name' => 'مسير ديسمبر', 'month' => '2026-12', 'company_id' => $co->id, 'status' => 'مسودة', 'currency' => 'KWD']);
        $project = Project::create(['name' => 'يُراد استرجاعه', 'status' => 'قيد التنفيذ']);
        $file = $this->backup();

        $old->delete();
        PayrollRun::create(['name' => 'مسير ديسمبر الصحيح', 'month' => '2026-12', 'company_id' => $co->id, 'status' => 'مسودة', 'currency' => 'KWD']);
        $project->update(['name' => 'كُتب فوقه بالخطأ']);

        $this->assertNull($this->import($file), 'سقطت الاستعادةُ كلُّها بخطأ قاعدة بيانات');
        $this->assertSame('يُراد استرجاعه', $project->fresh()->name);
    }

    /** سطورُ قيدٍ عُدّلت بعد النسخة: يعود القيدُ بسطوره وتبقى السطورُ الجديدة معها، فيُرحَّل المبلغُ مرّتين. و`--truncate` مثلُه */
    public function test_قيد_عدلت_سطوره_بعد_النسخة_يعود_بالقديم_والجديد_معا(): void
    {
        [$cash, $sales] = [LedgerAccount::create(['code' => '1101', 'name' => 'النقد', 'type' => 'أصل']), LedgerAccount::create(['code' => '4101', 'name' => 'المبيعات', 'type' => 'إيراد'])];
        $entry = JournalEntry::create(['doc_no' => 'JV-9001', 'date' => '2026-12-20', 'description' => 'قيد', 'state' => 'مسودة']);
        $line = fn (LedgerAccount $a, string $debit, string $credit) => $this->post(route('entries.line', $entry->id), ['accId' => $a->id, 'debit' => $debit, 'credit' => $credit])->assertSessionHasNoErrors();
        $line($cash, '100', '0');
        $line($sales, '0', '100');
        $file = $this->backup();

        foreach (DB::table('journal_lines')->where('entry_id', $entry->id)->pluck('id') as $id) $this->delete(route('entries.line.drop', [$entry->id, $id]));
        $line($cash, '130', '0');
        $line($sales, '0', '130');
        $this->assertSame(2, DB::table('journal_lines')->where('entry_id', $entry->id)->count());

        $totals = [];
        foreach ([[], ['--truncate' => true]] as $with) {
            $this->assertNull($this->import($file, $with));
            $totals[] = (float) DB::table('journal_lines')->where('entry_id', $entry->id)->sum('debit');
        }
        $this->assertSame([100.0, 100.0], $totals, 'القيدُ كما كان يومَ النسخة: ١٠٠ مدين');
    }

    /** نسخُ السجلّ التي كُتبت بعد النسخة تبقى بأرقامها، فأوّلُ حفظٍ بعد الاستعادة لا تُحفظ له نسخة */
    public function test_اول_تعديل_بعد_الاستعادة_لا_تحفظ_له_نسخة(): void
    {
        $p = Project::create(['name' => 'أ', 'status' => 'قيد التنفيذ']);
        $file = $this->backup();
        $p->update(['name' => 'ب قبل الاستعادة']);
        $this->assertNull($this->import($file));

        $p = $p->fresh();
        // الاسمُ كما كان. والرقمُ فوق ما كُتب بعد النسخة لا ١: لقطةُ ٢ محجوزةٌ له، ومن يحفظ من صفحةٍ فُتحت قبل الاستعادة يُقال له تغيّر
        $this->assertSame('أ', $p->name);
        $this->assertGreaterThan(2, (int) $p->version);
        $p->update(['name' => 'ج بعد الاستعادة']);

        $now = RecordVersion::where('module', 'projects')->where('record_id', $p->id)->where('version', $p->fresh()->version)->orderBy('id')->firstOrFail();
        $this->assertSame('ج بعد الاستعادة', $now->snapshot['name'], 'نسخةُ السجلّ الحاليّةُ تحمل ما كُتب قبل الاستعادة');
    }

    /** خادمٌ جديد: `composer run setup` يبذر المالكَ ببريده، والنسخةُ تحمله بمعرّفٍ آخر، فلا يعود منها شيء */
    public function test_الاستعادة_على_خادم_جديد_فيه_حساب_المالك_نفسه_تسقط_كلها(): void
    {
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        $file = $this->backup();
        $mail = $this->owner->email;

        // خادمٌ جديدٌ بُذر: الدورُ والمالكُ بمعرّفين جديدين والبريدُ نفسُه
        foreach (['projects', 'users', 'roles', 'record_versions', 'audits'] as $t) DB::table($t)->delete();
        $role = Role::create(['name' => 'مالك النظام', 'is_owner' => true, 'scope' => 'all', 'flags' => [], 'matrix' => []]);
        User::create(['name' => 'المالك', 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط']);

        $this->assertNull($this->import($file), 'سقطت الاستعادةُ كلُّها بخطأ قاعدة بيانات');
        $this->assertDatabaseHas('projects', ['id' => $p->id]);
    }

    /**
     * رقمٌ واحدٌ لفاتورتين: التي في النسخة والتي في القاعدة. على MySQL تُكتب الأولى فوق الثانية بمعرّف الثانية وبلا
     * كلمة: تضيع فاتورةٌ ولا تعود الأخرى بمعرّفها. وعلى SQLite تسقط الاستعادةُ كلُّها.
     */
    public function test_فاتورة_في_القاعدة_برقم_فاتورة_في_النسخة_تمحى_بصمت(): void
    {
        $a = FinDocument::create(['doc_no' => 'INV-2026-0001', 'kind' => 'فاتورة مبيعات', 'state' => 'معتمدة', 'partner' => 'عميل النسخة', 'total' => 100, 'currency' => 'KWD']);
        $file = $this->backup();
        DB::table('fin_documents')->delete();
        $b = FinDocument::create(['doc_no' => 'INV-2026-0001', 'kind' => 'فاتورة مبيعات', 'state' => 'معتمدة', 'partner' => 'عميل اليوم', 'total' => 900, 'currency' => 'KWD']);

        $fell = $this->import($file);
        $this->assertSame('عميل اليوم', DB::table('fin_documents')->where('id', $b->id)->value('partner'), 'مُحيت فاتورةٌ قائمة بفاتورةٍ أخرى تحمل رقمَها');
        $this->assertNull($fell, 'سقطت الاستعادةُ كلُّها بخطأ قاعدة بيانات');
        $this->assertSame('عميل النسخة', DB::table('fin_documents')->where('id', $a->id)->value('partner'), 'فاتورةُ النسخة لم تعد بمعرّفها');
    }
}
