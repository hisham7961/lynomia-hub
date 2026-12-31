<?php

namespace Tests\Feature\Review29;

use App\Models\Client;
use App\Models\Company;
use App\Models\FinDocument;
use App\Models\Flow;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\Role;
use App\Models\User;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\FlowRunner;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** مراجعة 29: ما بقي مفتوحاً في فترةٍ مقفلة، وما يمنع إقفالاً بلا سبب */
class ClosingGapsTest extends TestCase
{
    private Company $co;

    private User $asker;

    private User $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-02-10 10:00:00');
        $this->co = Company::create(['name_ar' => 'ألِف']);
        CompanyFeatures::set($this->owner, Closings::FEATURE, (string) $this->co->id, true, 'تجربة');
        [$this->asker, $this->signer] = [$this->person('asker'), $this->person('signer', ['approve' => 1])];
    }

    private function person(string $name, array $flags = []): User
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];
        $role = Role::create(['name' => $name . uniqid(), 'scope' => 'all', 'flags' => $flags, 'matrix' => ['entries' => $all, 'fin' => $all, 'clients' => $all]]);

        return User::create(['name' => $name, 'email' => uniqid($name) . '@c.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$this->co->id]]);
    }

    private function close(string $through = '2026-01-31'): void
    {
        $a = Closings::act($this->asker, $this->co->id, 'ask', ['through' => $through]);
        $this->assertTrue($a['ok'], (string) $a['why']);
        $r = Closings::act($this->signer, $this->co->id, 'approve', ['id' => (string) DB::table(PeriodLock::TABLE)->where('state', 'asked')->value('id')]);
        $this->assertTrue($r['ok'], (string) $r['why']);
    }

    public function test_فاتورةٌ_في_فترةٍ_مقفلة_لا_تُنقل_إلى_عميلٍ_آخر(): void
    {
        [$a, $b] = [Client::create(['name' => 'عميل أوّل', 'company_id' => $this->co->id]), Client::create(['name' => 'عميل ثانٍ', 'company_id' => $this->co->id])];
        $d = FinDocument::create(['doc_no' => 'D-1', 'kind' => 'فاتورة مبيعات', 'date' => '2026-01-20', 'total' => 100, 'paid' => 0, 'state' => 'مرسلة', 'company_id' => $this->co->id, 'client_id' => $a->id, 'currency' => 'د.ك']);
        $this->close();
        $this->assertSame('عميل أوّل', $d->fresh()->partner);
        // من نموذج التعديل نفسِه، بلا تبديلٍ سوى العميل
        $form = ['no' => 'D-1', 'kind' => 'فاتورة مبيعات', 'date' => '2026-01-20', 'total' => 100, 'state' => 'مرسلة', 'companyId' => $this->co->id, 'currency' => 'د.ك'];
        $this->actingAs($this->asker)->put("/m/fin/{$d->id}", ['clientId' => $b->id] + $form);
        $this->assertSame('عميل أوّل', $d->fresh()->partner, 'فاتورةُ يناير المقفل صارت على عميلٍ آخر');
    }

    public function test_وسطرُ_قيدٍ_في_فترةٍ_مقفلة_لا_يُنقل_إلى_قيدٍ_مفتوح(): void
    {
        $acc = LedgerAccount::create(['code' => '1010', 'name' => 'البنك', 'type' => 'أصول']);
        $old = JournalEntry::create(['doc_no' => 'OLD', 'date' => '2026-01-20', 'state' => 'مسودة', 'company_id' => $this->co->id]);
        foreach ([[5, 0], [0, 5]] as [$d, $c]) JournalLine::create(['entry_id' => $old->id, 'acc_id' => $acc->id, 'debit' => $d, 'credit' => $c]);
        $old->fresh()->update(['state' => 'مرحّل']);
        $new = JournalEntry::create(['doc_no' => 'NEW', 'date' => '2026-02-03', 'state' => 'مسودة', 'company_id' => $this->co->id]);
        $this->close();
        try {
            JournalLine::where('entry_id', $old->id)->orderBy('id')->first()->update(['entry_id' => $new->id]);
        } catch (ValidationException) {
        }
        $this->assertSame(2, JournalLine::where('entry_id', $old->id)->count());
    }

    public function test_والقيدُ_الملغى_ليس_مسودةً_تمنع_الإقفال(): void
    {
        JournalEntry::create(['doc_no' => 'VOID', 'date' => '2026-01-20', 'state' => 'ملغى', 'company_id' => $this->co->id]);
        $r = Closings::act($this->asker, $this->co->id, 'ask', ['through' => '2026-01-31']);
        $this->assertTrue($r['ok'], (string) $r['why']);
    }

    /** «تعيين حقل» في مسار العمل يحفظ بـ`saveQuietly`، فلا يبلغه قفلُ الفترة */
    public function test_ومسارُ_العمل_لا_يكتب_في_فترةٍ_مقفلة(): void
    {
        $d = FinDocument::create(['doc_no' => 'D-2', 'kind' => 'فاتورة مبيعات', 'date' => '2026-01-20', 'total' => 100, 'paid' => 0, 'state' => 'مرسلة', 'company_id' => $this->co->id]);
        $e = JournalEntry::create(['doc_no' => 'E-2', 'date' => '2026-02-03', 'state' => 'مسودة', 'company_id' => $this->co->id]);
        $this->close();
        $total = collect(hub_modules()['fin']['fields'])->firstWhere('col', 'total')['key'];
        $date = collect(hub_modules()['entries']['fields'])->firstWhere('col', 'date')['key'];
        Flow::create(['name' => 'م1', 'module' => 'fin', 'event' => 'updated', 'enabled' => true, 'runs' => 0, 'actions' => [['type' => 'set', 'field' => $total, 'value' => '999']]]);
        Flow::create(['name' => 'م2', 'module' => 'entries', 'event' => 'updated', 'enabled' => true, 'runs' => 0, 'actions' => [['type' => 'set', 'field' => $date, 'value' => '2026-01-15']]]);
        $this->actingAs($this->owner);
        FlowRunner::run('updated', 'fin', $d->fresh());
        FlowRunner::run('updated', 'entries', $e->fresh());
        $this->assertSame(['100', '2026-02-03'], [(string) (float) $d->fresh()->total, substr((string) DB::table('journal_entries')->where('id', $e->id)->value('date'), 0, 10)]);
    }
}
