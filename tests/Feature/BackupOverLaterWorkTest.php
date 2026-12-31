<?php

namespace Tests\Feature;

use App\Console\Commands\HubBackup;
use App\Models\ApiToken;
use App\Models\Asset;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\PayrollRun;
use App\Models\PhoneNumber;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Role;
use App\Models\User;
use App\Support\Finance\JournalPosting;
use App\Support\Ops\BackupReturn;
use Database\Seeders\CoreSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * **النسخةُ تعود وفي القاعدة ما كُتب بعدها، أو على خادمٍ جديد.**
 *
 * كانت تسقط كلُّها بمفتاحٍ مكرّر، أو تكتب فوق ما كُتب بعدها، أو تجمع سطورَ القيد القديمةَ والجديدة. والقاعدة: ما في النسخة يعود
 * كما كان بمعرّفه، وما ليس فيها لا يضيع، وما تغيّر بيد الاستعادة يُقال باسمه.
 */
class BackupOverLaterWorkTest extends TestCase
{
    use InteractsWithMobileAuth;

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
        $kept = $this->written[] = storage_path('app/backups/later-' . Str::random(8) . '.json');
        rename($files[0], $kept);

        return $kept;
    }

    /** نسخةٌ كما كانت تُكتب قبل v2.635.4: حقولُ النماذج وحدَها، ولا تقول ما كان من أعمدةٍ وجداول */
    private function old(string $file): string
    {
        $db = json_decode((string) file_get_contents($file), true);
        unset($db['_meta']['columns'], $db['_meta']['tables']);
        foreach ($db as $key => $rows) {
            if ($key[0] === '_' || ! is_array($rows) || ! array_is_list($rows)) continue;
            foreach ($rows as $i => $r) unset($db[$key][$i]['_x']);
        }
        file_put_contents($file, json_encode($db, JSON_UNESCAPED_UNICODE));

        return $file;
    }

    /** ما قالته الاستعادة */
    private function import(string $file, array $with = []): string
    {
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $file] + $with));

        return Artisan::output();
    }

    /** خادمٌ جديد: جداولُه فارغةٌ ثمّ بُذر كما يبذره `composer run setup` */
    private function freshServer(): void
    {
        foreach (HubBackup::coveredTables() as $t) if ($t !== 'audit_chain' && Schema::hasTable($t)) DB::table($t)->delete();
        DB::table('audit_chain')->where('id', 1)->update(['head' => str_repeat('0', 64)]);
        config(['hub.bootstrap.owner_email' => 'owner@test.local']);
        $this->seed(CoreSeeder::class);
    }

    private function invoice(string $no, string $partner, int $total = 100): FinDocument
    {
        return FinDocument::create(['doc_no' => $no, 'kind' => 'فاتورة مبيعات', 'state' => 'معتمدة', 'partner' => $partner, 'total' => $total, 'currency' => 'KWD']);
    }

    // ── رقمٌ واحدٌ لسجلّين ──

    public function test_فاتورتان_برقم_واحد_تبقيان_حيتين_والاحدث_يعلم_رقمها(): void
    {
        $year = now()->format('Y');
        $a = $this->invoice("INV-{$year}-0001", 'عميل النسخة');
        $file = $this->backup();
        DB::table('fin_documents')->delete();
        $b = $this->invoice("INV-{$year}-0001", 'عميل اليوم', 900);

        $said = $this->import($file);

        $this->assertSame(["INV-{$year}-0001", 'عميل النسخة'], [$a->fresh()->doc_no, $a->fresh()->partner]);
        $this->assertSame(["INV-{$year}-0001-مكرر", 'عميل اليوم', null], [$b->fresh()->doc_no, $b->fresh()->partner, $b->fresh()->deleted_at]);
        $this->assertStringContainsString("INV-{$year}-0001", $said);
        $this->assertStringContainsString('بقي كلاهما', $said);
        // العلامةُ بلا خانات: التاليةُ تلي ما قبلها ولا تقفز
        $this->assertSame("INV-{$year}-0002", FinDocument::nextDocNo());
        // ولماذا تغيّر رقمُها؟ في تدقيقها
        $why = DB::table('audits')->where('module', 'fin')->where('record_id', $b->id)->where('action', BackupReturn::AUDIT_ACTION)->first();
        $this->assertNotNull($why);
        $this->assertSame("INV-{$year}-0001-مكرر", $why->name);
    }

    public function test_كود_الاصل_مثل_رقم_الفاتورة_وعلامة_ثانية_ان_كانت_الاولى_محجوزة(): void
    {
        $a = Asset::create(['name' => 'حاسب النسخة', 'code' => 'LYN-X-1']);
        $file = $this->backup();
        DB::table('assets')->delete();
        $b = Asset::create(['name' => 'حاسب اليوم', 'code' => 'LYN-X-1']);
        $c = Asset::create(['name' => 'معلَّمٌ من استعادةٍ قبلها', 'code' => 'LYN-X-1-مكرر']);

        $this->import($file);

        $this->assertSame(['LYN-X-1', 'LYN-X-1-مكرر-مكرر', 'LYN-X-1-مكرر'], [$a->fresh()->code, $b->fresh()->code, $c->fresh()->code]);
    }

    public function test_رقمان_تبادلهما_سجلان_يعودان_كما_كانا(): void
    {
        [$a, $b] = [$this->invoice('INV-A', 'أ'), $this->invoice('INV-B', 'ب')];
        $file = $this->backup();
        foreach ([[$a, 'X'], [$b, 'INV-A'], [$a, 'INV-B']] as [$m, $no]) DB::table('fin_documents')->where('id', $m->id)->update(['doc_no' => $no]);

        $said = $this->import($file);

        $this->assertSame(['INV-A', 'INV-B'], [$a->fresh()->doc_no, $b->fresh()->doc_no]);
        $this->assertStringNotContainsString('مكرر', $said);
    }

    /** وما كان في المحذوفات برقمٍ في النسخة يُخليه ولا يُحيا ولا يُقال */
    public function test_محذوف_يحمل_رقم_ما_في_النسخة_يبقى_محذوفا(): void
    {
        $a = $this->invoice('INV-D', 'أ');
        $file = $this->backup();
        DB::table('fin_documents')->delete();
        $b = $this->invoice('INV-D', 'ب');
        $b->delete();

        $said = $this->import($file);

        $this->assertNull($a->fresh()->deleted_at);
        $this->assertNotNull(FinDocument::withTrashed()->findOrFail($b->id)->deleted_at);
        $this->assertStringNotContainsString('INV-D', $said);
    }

    // ── الشيءُ نفسُه كُتب مرّتين ──

    public function test_يوم_الحضور_والمسير_والشريحة_يعود_ما_في_النسخة_وما_بعدها_في_المحذوفات(): void
    {
        $co = \App\Models\Company::create(['name_ar' => 'شركة', 'status' => 'نشط']);
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط']);
        $day = fn (string $in) => Attendance::create(['emp_id' => $emp->id, 'date' => '2026-12-20', 'time_in' => $in, 'status' => 'حاضر']);
        $month = fn (string $name) => PayrollRun::create(['name' => $name, 'month' => '2026-12', 'company_id' => $co->id, 'status' => 'مسودة', 'currency' => 'KWD']);
        $sim = fn (string $name) => PhoneNumber::create(['number' => $name, 'iccid' => '8996500000000000001', 'status' => 'نشط']);
        $was = [$day('08:00'), $month('الأوّل'), $sim('90000001')];
        $file = $this->backup();

        foreach ([$was[0], $was[1]] as $m) $m->delete();
        DB::table('phone_numbers')->delete();
        $later = [$day('09:00'), $month('الثاني'), $sim('90000002')];

        $said = $this->import($file);

        foreach ($was as $m) $this->assertNull($m->fresh()?->deleted_at, $m->getTable());
        foreach ($later as $m) $this->assertNotNull(DB::table($m->getTable())->where('id', $m->id)->value('deleted_at'), $m->getTable());
        $this->assertSame('2026-12-20', substr((string) DB::table('attendance')->where('id', $was[0]->id)->value('day_key'), 0, 10));
        // والمشتقُّ يُفرَّغ ولا يُكتب فيه يومٌ لا وجودَ له
        $this->assertSame([null, null], [DB::table('attendance')->where('id', $later[0]->id)->value('day_key'), DB::table('payroll_runs')->where('id', $later[1]->id)->value('month_key')]);
        $this->assertStringContainsString('2026-12-20', $said);
        $this->assertSame(1, DB::table('audits')->where('module', 'attend')->where('record_id', $later[0]->id)->where('action', BackupReturn::AUDIT_ACTION)->count());
    }

    /** والنسخُ القديمةُ لا تحمل مفتاحَ اليوم: بلا اشتقاقه يعود المحذوفُ حيّاً ومعه ما كُتب بدلاً منه */
    public function test_نسخة_قديمة_لا_تعيد_ليوم_واحد_حضورين(): void
    {
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط']);
        $wrong = Attendance::create(['emp_id' => $emp->id, 'date' => '2026-12-20', 'time_in' => '08:00', 'status' => 'حاضر']);
        $file = $this->old($this->backup());
        $wrong->delete();
        Attendance::create(['emp_id' => $emp->id, 'date' => '2026-12-20', 'time_in' => '09:00', 'status' => 'متأخر']);

        $this->import($file);

        $this->assertSame([$wrong->id], Attendance::where('emp_id', $emp->id)->pluck('id')->all());
        $this->assertSame('2026-12-20', substr((string) DB::table('attendance')->where('id', $wrong->id)->value('day_key'), 0, 10));
    }

    /** وفي قاعدةٍ أقدمَ من مفتاح اليوم قد يكون لليوم صفّان: يعودان كلاهما، والمفتاحُ لواحد */
    public function test_نسخة_قديمة_فيها_ليوم_واحد_صفان_تعود_كاملة(): void
    {
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط']);
        $one = Attendance::create(['emp_id' => $emp->id, 'date' => '2026-12-20', 'time_in' => '08:00', 'status' => 'حاضر']);
        $file = $this->old($this->backup());
        $db = json_decode((string) file_get_contents($file), true);
        $db['attend'][] = ['id' => $two = (string) Str::uuid()] + $db['attend'][0];
        file_put_contents($file, json_encode($db, JSON_UNESCAPED_UNICODE));

        $this->import($file);

        $keys = DB::table('attendance')->whereNull('deleted_at')->whereIn('id', [$one->id, $two])->pluck('day_key', 'id');
        $this->assertCount(2, $keys);
        $this->assertSame(['2026-12-20', null], [substr((string) $keys[$one->id], 0, 10), $keys[$two]]);
    }

    /** مفتاحٌ نقص منه جزءٌ لا يجمع شيئين: قيدٌ يدويٌّ بلا مصدر، ومسيّرٌ بلا شركة */
    public function test_ما_لا_مفتاح_له_لا_ينقل_الى_المحذوفات(): void
    {
        $entry = fn (string $no) => JournalEntry::create(['doc_no' => $no, 'date' => '2026-12-20', 'description' => 'قيدٌ يدويّ', 'state' => 'مسودة']);
        $run = function (string $name) {
            DB::table('payroll_runs')->insert(['id' => $id = (string) Str::uuid(), 'name' => $name, 'month' => '2026-12', 'month_key' => \App\Support\Workforce\PayrollMonth::key('2026-12'), 'company_id' => null, 'status' => 'مسودة']);

            return $id;
        };
        [$was, $wasRun] = [$entry('JV-1'), $run('الأوّل')];
        $file = $this->backup();
        [$later, $laterRun] = [$entry('JV-2'), $run('الثاني')];

        $said = $this->import($file);

        $this->assertSame([null, null], [$was->fresh()->deleted_at, $later->fresh()->deleted_at]);
        $this->assertSame(2, DB::table('payroll_runs')->whereIn('id', [$wasRun, $laterRun])->whereNull('deleted_at')->count());
        $this->assertStringNotContainsString('نُقل إلى المحذوفات', $said);
    }

    /** ورقمٌ بعرض عموده يُقصّ آخرُه للعلامة ولا يتجاوزه */
    public function test_رقم_بعرض_عموده_يعلم_ولا_يتجاوزه(): void
    {
        $type = collect(Schema::getColumns('fin_documents'))->firstWhere('name', 'doc_no')['type'];
        $wide = preg_match('/\((\d+)\)/', (string) $type, $m) ? (int) $m[1] : 255;
        $no = str_pad('INV-', $wide, '7');
        $a = $this->invoice('INV-A', 'عميل النسخة');
        DB::table('fin_documents')->where('id', $a->id)->update(['doc_no' => $no]);
        $file = $this->backup();
        DB::table('fin_documents')->delete();
        $b = $this->invoice('INV-B', 'عميل اليوم');
        DB::table('fin_documents')->where('id', $b->id)->update(['doc_no' => $no]);

        $this->import($file);

        $this->assertSame([$no, mb_substr($no, 0, $wide - 5) . '-مكرر'], [$a->fresh()->doc_no, $b->fresh()->doc_no]);
        $this->assertSame($wide, mb_strlen($b->fresh()->doc_no));
    }

    // ── سطورُ السجلّ ──

    public function test_سطور_العرض_والمسير_تعود_كما_كانت_بالتفريغ_وبدونه(): void
    {
        $quote = Quote::create(['title' => 'عرض', 'status' => 'مسودة', 'currency' => 'KWD']);
        $run = PayrollRun::create(['name' => 'مسير', 'month' => '2026-11', 'status' => 'مسودة', 'currency' => 'KWD']);
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط']);
        $line = fn (string $title) => DB::table('quote_lines')->insert(['id' => (string) Str::uuid(), 'quote_id' => $quote->id, 'title' => $title, 'qty' => 1, 'unit_price' => 10, 'line_total' => 10]);
        $pay = fn (int $net) => DB::table('payroll_lines')->insert(['id' => (string) Str::uuid(), 'run_id' => $run->id, 'emp_id' => $emp->id, 'net' => $net]);
        $line('كان');
        $pay(100);
        $file = $this->backup();

        foreach ([[], ['--truncate' => true]] as $with) {
            $line('أُضيف بعدها');
            $pay(130);
            $said = $this->import($file, $with);
            $this->assertSame(['كان'], DB::table('quote_lines')->where('quote_id', $quote->id)->whereNull('deleted_at')->pluck('title')->all());
            $this->assertSame([100.0], DB::table('payroll_lines')->where('run_id', $run->id)->pluck('net')->map(fn ($v) => (float) $v)->all());
            $this->assertStringContainsString('أُزيل ما أُضيف إلى سطورها', $said);
        }
    }

    /** ونسخةٌ لا تعرف جدولَ السطور لا تمحو سطورَ أحد */
    public function test_نسخة_لا_تعرف_السطور_لا_تمحوها(): void
    {
        $quote = Quote::create(['title' => 'عرض', 'status' => 'مسودة', 'currency' => 'KWD']);
        $file = $this->old($this->backup());
        DB::table('quote_lines')->insert(['id' => (string) Str::uuid(), 'quote_id' => $quote->id, 'title' => 'كُتب بعدها', 'qty' => 1, 'unit_price' => 10, 'line_total' => 10]);

        $this->import($file);

        $this->assertSame(1, DB::table('quote_lines')->where('quote_id', $quote->id)->whereNull('deleted_at')->count());
    }

    /** أمّا نسخةٌ تعرفه وكان فارغاً يومَها فتقول إن العرضَ كان بلا سطور */
    public function test_عرض_كان_بلا_سطور_يعود_بلا_سطور(): void
    {
        $quote = Quote::create(['title' => 'عرض', 'status' => 'مسودة', 'currency' => 'KWD']);
        $file = $this->backup();
        DB::table('quote_lines')->insert(['id' => (string) Str::uuid(), 'quote_id' => $quote->id, 'title' => 'كُتب بعدها', 'qty' => 1, 'unit_price' => 10, 'line_total' => 10]);

        $this->import($file);

        $this->assertSame(0, DB::table('quote_lines')->where('quote_id', $quote->id)->whereNull('deleted_at')->count());
    }

    public function test_التفريغ_يسمي_الوحدات_التي_كانت_فارغة_يومها(): void
    {
        Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        $file = $this->backup();
        $later = $this->invoice('INV-L', 'بعدها');

        $said = $this->import($file, ['--truncate' => true]);

        $this->assertNotNull($later->fresh());
        $this->assertStringContainsString('فبقي ما كُتب بعدها في: «' . hub_mod('fin')['label'] . '»', $said);
        $this->assertStringNotContainsString('--truncate لا يُفرغ', $this->import($file));
    }

    // ── النسخُ السابقة ──

    public function test_ما_لم_يعدل_بعدها_يبقى_رقمه_وما_عدل_يعلو_ما_بعدها(): void
    {
        [$same, $edited] = [Project::create(['name' => 'ثابت', 'status' => 'قيد التنفيذ']), Project::create(['name' => 'أ', 'status' => 'قيد التنفيذ'])];
        $file = $this->backup();
        $edited->update(['name' => 'ب']);
        $edited->update(['name' => 'ج']);
        $top = (int) $edited->fresh()->version;

        $said = $this->import($file);

        $this->assertSame((int) $same->version, (int) $same->fresh()->version);
        $this->assertSame(['أ', $top + 1], [$edited->fresh()->name, (int) $edited->fresh()->version]);
        $names = DB::table('record_versions')->where('module', 'projects')->where('record_id', $edited->id)->orderBy('version')->pluck('snapshot')->map(fn ($s) => json_decode((string) $s, true)['name'])->all();
        $this->assertSame(['ب', 'ج', 'أ'], array_slice($names, -3), 'ما كُتب بعد النسخة باقٍ لمن أراد شيئاً منه');
        $this->assertStringContainsString('باقٍ في «النسخ السابقة»', $said);
    }

    public function test_قالب_توقيع_عدل_بعدها_يقبل_التعديل_بعد_الاستعادة(): void
    {
        $t = \App\Models\SignTemplate::create(['name' => 'قالب', 'kind' => 'عام', 'body' => 'أوّل']);
        $edit = function (string $body) use ($t) {
            $m = $t->fresh();
            $m->snapshotVersion();
            $m->forceFill(['body' => $body, 'version' => (int) ($m->version ?: 1) + 1])->save();
        };
        $file = $this->backup();
        $edit('ثانٍ');

        $this->import($file);
        $edit('بعد الاستعادة');

        $this->assertSame('بعد الاستعادة', $t->fresh()->body);
        $this->assertSame(['أوّل', 'أوّل'], DB::table('sign_template_versions')->where('template_id', $t->id)->orderBy('version')->pluck('body')->all());
    }

    /** نصٌّ كتبه إنسانٌ وشكلُه JSON يعود حرفاً بحرف، والقوائمُ تعود قوائم */
    public function test_ملاحظة_شكلها_json_تعود_كما_كتبت_والقائمة_قائمة(): void
    {
        $note = "{\n  \"timeout\": 1.0,\n  \"headers\": {}\n}";
        $t = \App\Models\Task::create(['title' => 'ضبطُ الخادم', 'status' => 'جديدة', 'description' => $note, 'tags' => ['خادم', 'ضبط']]);
        $file = $this->backup();
        DB::table('tasks')->delete();

        $row = json_decode((string) file_get_contents($file), true)['tasks'][0];
        $this->assertSame([$note, ['خادم', 'ضبط']], [$row['description'] ?? $row['desc'] ?? null, $row['tags']]);
        $this->import($file);

        $this->assertSame([$note, ['خادم', 'ضبط']], [(string) DB::table('tasks')->where('id', $t->id)->value('description'), $t->fresh()->tags]);
    }

    // ── الحسابات ──

    public function test_بريد_صار_لغيره_يبقى_كل_على_بريده(): void
    {
        $was = User::create(['name' => 'صاحبه الأوّل', 'email' => 'shared@test.local', 'password' => 'Secret!2026x', 'role_id' => $this->employee->role_id, 'status' => 'نشط']);
        $file = $this->backup();
        $was->update(['email' => 'moved@test.local']);
        $now = User::create(['name' => 'صاحبه الآن', 'email' => 'shared@test.local', 'password' => 'Secret!2026x', 'role_id' => $this->employee->role_id, 'status' => 'نشط']);

        $said = $this->import($file);

        $this->assertSame(['moved@test.local', 'shared@test.local'], [$was->fresh()->email, $now->fresh()->email]);
        $this->assertStringContainsString('صاحبه الآن', $said);
    }

    public function test_حسابان_تبادلا_بريديهما_يعودان(): void
    {
        $mk = fn (string $name, string $email) => User::create(['name' => $name, 'email' => $email, 'password' => 'Secret!2026x', 'role_id' => $this->employee->role_id, 'status' => 'نشط']);
        [$a, $b] = [$mk('أ', 'a@test.local'), $mk('ب', 'b@test.local')];
        $file = $this->backup();
        foreach ([[$a, 'x@test.local'], [$b, 'a@test.local'], [$a, 'b@test.local']] as [$u, $mail]) DB::table('users')->where('id', $u->id)->update(['email' => $mail]);

        $this->import($file);

        $this->assertSame(['a@test.local', 'b@test.local'], [$a->fresh()->email, $b->fresh()->email]);
    }

    public function test_ما_يفتح_الحساب_يعود_ويقال_اسمه(): void
    {
        $co = \App\Models\Company::create(['name_ar' => 'شركة', 'status' => 'نشط']);
        $two = [$co->id, \App\Models\Company::create(['name_ar' => 'ثانية', 'status' => 'نشط'])->id];
        $this->owner->forceFill(['companies' => $two])->save();
        $file = $this->backup();
        $this->owner->forceFill(['companies' => array_reverse($two)])->save();   // ترتيبُ القائمة ليس تغييراً
        $this->employee->forceFill(['password' => 'Another!2026x', 'companies' => [$co->id], 'role_id' => $this->viewer->role_id, 'status' => 'موقوف'])->save();
        $this->viewer->forceFill(['totp_enabled' => true])->save();
        $role = Role::findOrFail($this->viewer->role_id);
        $role->forceFill(['flags' => []] + ['matrix' => ['projects' => ['v' => 0]]])->save();

        $said = $this->import($file);
        $this->assertStringContainsString("راجِع الحساب: «{$this->employee->name}» كان «موقوف» وعاد «نشط»، ورجع إلى ما كان عليه يومَ النسخة: كلمة المرور، الدور، الشركات", $said);
        $this->assertStringContainsString("راجِع الحساب: «{$this->viewer->name}» رجع إلى ما كان عليه يومَ النسخة: التحقق بخطوتين", $said);
        $this->assertStringContainsString("راجِع الدور: «{$role->name}» رجعت صلاحياتُه", $said);
        $this->assertStringNotContainsString("«{$this->owner->name}»", $said);

        // ومن لم يتغيّر لا يُسمّى: استعادةٌ ثانيةٌ لا تقول شيئاً عن أحد
        $this->assertStringNotContainsString('راجِع', $this->import($file));
    }

    /** مفتاحٌ أُبطل، ورابطٌ أُغلق، وهاتفٌ أُخرج، وتفعيلٌ استُهلك: لا تُعيدها استعادةٌ إلى العمل */
    public function test_ما_ابطل_بعدها_لا_يعود_يعمل(): void
    {
        $plain = $this->apiToken($this->owner);
        $phone = $this->mobileLogin($this->employee, (string) Str::uuid());
        $link = (string) Str::uuid();
        DB::table('share_links')->insert(['id' => $link, 'token' => Str::random(40), 'title' => 'ملف', 'path' => 'x.pdf', 'created_by' => $this->owner->id, 'created_at' => now()]);
        $gone = (string) Str::uuid();
        DB::table('share_links')->insert(['id' => $gone, 'token' => Str::random(40), 'title' => 'حُذف صفُّه', 'path' => 'y.pdf', 'created_by' => $this->owner->id, 'created_at' => now()]);
        $file = $this->backup();

        ApiToken::where('token_hash', hash('sha256', $plain))->update(['revoked_at' => now()]);
        DB::table('mobile_sessions')->where('id', $phone['session_id'])->update(['revoked_at' => now(), 'revoked_reason' => 'lost']);
        DB::table('share_links')->where('id', $link)->update(['revoked' => 1]);
        DB::table('share_links')->where('id', $gone)->delete();

        $this->import($file);

        $this->assertNotNull(ApiToken::where('token_hash', hash('sha256', $plain))->firstOrFail()->revoked_at);
        $this->assertNotNull(DB::table('mobile_sessions')->where('id', $phone['session_id'])->value('revoked_at'));
        $this->assertSame(1, (int) DB::table('share_links')->where('id', $link)->value('revoked'));
        $this->assertDatabaseHas('share_links', ['id' => $gone]);   // وما ضاع صفُّه يعود
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer ' . $plain])->assertStatus(401);
        $this->getJson('/api/mobile/v1/sync/projects', $this->bearer($phone['access_token']))->assertStatus(401);
    }

    // ── سلسلةُ التدقيق ──

    /** على الخادم نفسِه السلسلةُ امتدّت بعد النسخة: إرجاعُ رأسِها يُظهر «عبثاً» لم يقع */
    public function test_سلسلة_التدقيق_تبقى_سليمة_بعد_استعادة_على_الخادم_نفسه(): void
    {
        $p = Project::create(['name' => 'أ', 'status' => 'قيد التنفيذ']);
        $file = $this->backup();
        $p->update(['name' => 'ب']);
        $count = DB::table('audits')->count();

        $said = $this->import($file);
        Project::create(['name' => 'بعدها', 'status' => 'قيد التنفيذ']);

        $this->assertGreaterThan($count, DB::table('audits')->count());
        $this->assertSame(0, Artisan::call('hub:audit-verify'), Artisan::output());
        $this->assertStringNotContainsString('--rebuild', $said);
    }

    /** وقيدٌ كُتب على خادمٍ جديدٍ برقم قيدٍ في النسخة لا يُكتب فوقه: يأخذ رقماً فوقها، ويتبعه من يشير إليه */
    public function test_قيود_الخادم_الجديد_لا_تمحوها_قيود_النسخة(): void
    {
        Project::create(['name' => 'أ', 'status' => 'قيد التنفيذ']);
        $file = $this->backup();
        $first = (int) DB::table('audits')->min('id');
        $theirs = DB::table('audits')->where('id', $first)->value('action');
        $this->freshServer();
        $clean = ['name' => null, 'before' => null, 'after' => null, 'created_at' => now()->subDay()];
        DB::table('audits')->insert(['id' => $first, 'action' => 'كُتب على الجديد', 'module' => 'settings'] + $clean);
        DB::table('setting_changes')->insert(['id' => 1, 'key' => 'app.name', 'source' => 'web', 'audit_id' => $first, 'created_at' => now()->subDay()]);

        $said = $this->import($file);

        $this->assertSame($theirs, DB::table('audits')->where('id', $first)->value('action'));
        $mine = DB::table('audits')->where('action', 'كُتب على الجديد')->first();
        $this->assertNotNull($mine);
        $this->assertGreaterThan($first, $mine->id);
        $this->assertSame((int) $mine->id, (int) DB::table('setting_changes')->where('key', 'app.name')->where('source', 'web')->value('audit_id'));
        $this->assertStringContainsString('--rebuild', $said);
        // وعدّادُ الجدول تقدّم: القيدُ التالي لا يصطدم برقمٍ محجوز
        $this->assertNotNull(hub_audit('تعديل', 'projects', null, 'بعد الاستعادة'));
    }

    // ── خادمٌ جديد ──

    public function test_خادم_جديد_مبذور_يعود_بحساب_واحد_لكل_رمز_وبمالكه(): void
    {
        $cash = LedgerAccount::create(['code' => '1010', 'name' => 'صندوق المنشأة', 'type' => 'أصول']);
        $sales = LedgerAccount::create(['code' => '4100', 'name' => 'إيراداتُنا', 'type' => 'إيرادات']);
        $entry = JournalEntry::create(['doc_no' => 'JV-1', 'date' => '2026-12-20', 'description' => 'قيد', 'state' => 'مسودة']);
        foreach ([[$cash, 100, 0], [$sales, 0, 100]] as [$a, $d, $c]) DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'entry_id' => $entry->id, 'acc_id' => $a->id, 'debit' => $d, 'credit' => $c]);
        foreach (['مدير', 'عضو فريق'] as $name) Role::create(['name' => $name, 'scope' => 'all', 'flags' => ['approve' => 1], 'matrix' => []]);
        $file = $this->backup();

        $this->freshServer();
        $seeded = DB::table('users')->where('email', 'owner@test.local')->value('id');
        // ودورٌ مبذورٌ يحمله حسابٌ على الجديد لا يقال «احذفه»، وحسابٌ برمز ما في النسخة لشركةٍ أخرى ليس هو
        User::create(['name' => 'زميل', 'email' => 'mate@test.local', 'password' => 'Secret!2026x', 'status' => 'نشط', 'role_id' => Role::where('name', 'عضو فريق')->sole()->id]);
        $other = LedgerAccount::create(['code' => '1010', 'name' => 'صندوق شركة أخرى', 'type' => 'أصول', 'company_id' => \App\Models\Company::create(['name_ar' => 'شركة الجديد', 'status' => 'نشط'])->id]);
        // وعلى الجديد حسابٌ مبذورٌ استُعمل في حساب بنك: لا يُنقل بل يُسمّى
        $bank = DB::table('ledger_accounts')->where('code', '4100')->value('id');
        \App\Models\BankAccount::create(['name' => 'بنكُ الجديد', 'acc_id' => $bank, 'currency' => 'KWD', 'balance' => 0]);
        $said = $this->import($file);

        $this->assertSame([$cash->id], LedgerAccount::where('code', '1010')->whereNull('company_id')->pluck('id')->all());
        $this->assertNull($other->fresh()->deleted_at);
        $this->assertSame($cash->id, JournalPosting::resolveAccount('1010', null));
        $this->assertSame(2, LedgerAccount::where('code', '4100')->count());
        $this->assertSame(1, LedgerAccount::where('code', '5100')->count(), 'ورمزٌ ليس في النسخة يبقى حسابُه');
        $this->assertStringContainsString('رمزٌ واحدٌ لحسابين كلاهما مستعمل: 4100', $said);
        $this->assertStringContainsString('ولا يحملها أحد: مدير. ', $said);

        $owner = User::where('email', 'owner@test.local')->get();
        $this->assertSame([$this->owner->id], $owner->pluck('id')->all());
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Secret!2026x', $owner[0]->password));
        $this->assertStringContainsString('يدخل صاحبُه بكلمة مروره', $said);
        $this->assertNotNull(DB::table('users')->where('id', $seeded)->value('deleted_at'), 'ومالكُ البذر إلى المحذوفات: لا يبقى حسابٌ حيٌّ بكلمة مرور البذر');
    }

    // ── الهاتفُ والأثر ──

    /** ما على الهاتف قد يكون ممّا كُتب بعد النسخة ولم يعد قائماً: يزامن من أوّله */
    public function test_الهاتف_يزامن_من_اوله_بعد_الاستعادة(): void
    {
        $phone = $this->mobileLogin($this->owner, (string) Str::uuid());
        $version = fn () => $this->getJson('/api/mobile/v1/sync/projects', $this->bearer($phone['access_token']))->assertOk()->json('data.sync_version');
        $file = $this->backup();
        $before = $version();

        $this->import($file);
        $after = $version();

        $this->assertNotSame($before, $after);
        $this->assertSame($after, $version());
    }

    public function test_الاستعادة_في_سجل_التدقيق_بما_قالته(): void
    {
        $this->invoice('INV-S', 'أ');
        $file = $this->backup();
        DB::table('fin_documents')->delete();
        $this->invoice('INV-S', 'ب');

        $this->import($file);

        $row = DB::table('audits')->where('action', BackupReturn::AUDIT_ACTION)->whereNull('module')->first();
        $this->assertNotNull($row);
        $this->assertSame(basename($file), $row->name);
        $after = json_decode((string) $row->after, true);
        $this->assertGreaterThan(0, $after['السجلات']);
        $this->assertStringContainsString('INV-S', $after['ما قيل لمن استعاد']);
    }
}
