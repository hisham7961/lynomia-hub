<?php

namespace Tests\Feature\Terms;

use App\Models\Attachment;
use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractTerm;
use App\Models\FinDocument;
use App\Models\Role;
use App\Models\User;
use App\Support\Law\Terms\TermScope;
use App\Support\Law\Terms\TermScreen;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** عقدٌ وملفُّه وشخصان يكتبان بنودَه */
abstract class TermsCase extends TestCase
{
    use InteractsWithMobileAuth;

    protected const TEXT = "عقد توريد\nقيمة العقد 9,000 دينار كويتي غير شاملة الضريبة.\nتسدد الدفعة الأولى وقدرها ٣٬٠٠٠ دينار في 1 مارس 2027.\nتسدد الدفعة الثانية وقدرها 6000 دينار في 1 يونيو 2027.\nمهلة السداد 30 يوماً من تاريخ الفاتورة.\nيسلم الطرف الثاني التقرير الختامي في 5 مارس 2027.";

    protected const PRICE = 'قيمة العقد 9,000 دينار كويتي غير شاملة الضريبة.';

    protected const FIRST = 'تسدد الدفعة الأولى وقدرها ٣٬٠٠٠ دينار في 1 مارس 2027.';

    protected const SECOND = 'تسدد الدفعة الثانية وقدرها 6000 دينار في 1 يونيو 2027.';

    protected const ALL = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];

    protected Company $co;

    protected Client $client;

    protected Contract $deal;

    protected Attachment $file;

    protected User $writer;

    protected User $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-20 10:00:00');
        $this->seedCore();
        Storage::fake('local');
        $this->co = Company::create(['name_ar' => 'ألِف']);
        CompanyFeatures::set($this->owner, TermScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->client = Client::create(['name' => 'متجرُ الواحة', 'company_id' => $this->co->id]);
        $this->deal = $this->contract();
        $this->file = $this->paper($this->deal, self::TEXT);
        $this->writer = $this->person();
        $this->second = $this->person();
    }

    /** @param array<string, mixed> $x */
    protected function contract(array $x = []): Contract
    {
        return Contract::create($x + ['title' => 'توريدُ الواحة', 'type' => 'عقد عميل', 'status' => 'ساري', 'company_id' => $this->co->id, 'client_id' => $this->client->id, 'value' => 9000, 'currency' => 'د.ك']);
    }

    protected function paper(Contract $c, string $body, string $name = 'العقد.txt'): Attachment
    {
        $path = 'hub/' . Str::random(12) . '.' . pathinfo($name, PATHINFO_EXTENSION);
        Storage::disk('local')->put($path, $body);

        return Attachment::create(['module' => 'contracts', 'record_id' => $c->id, 'disk' => 'local', 'path' => $path, 'original_name' => $name, 'size' => strlen($body), 'checksum' => hash('sha256', $body), 'av_status' => 'clean']);
    }

    /** @param array<string, array<string, int>> $m @param array<string, mixed> $role */
    protected function person(array $m = [], ?Company $of = null, array $role = []): User
    {
        $r = Role::create($role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => $m + ['contracts' => self::ALL, 'fin' => ['v' => 1], 'obligations' => self::ALL]]);

        return User::create(['name' => 'شخص ' . Str::random(5), 'email' => Str::random(9) . '@example.test', 'password' => 'Secret!2026x', 'password_set_by' => null, 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [($of ?? $this->co)->id]]);
    }

    /** @param array<string, mixed> $x */
    protected function first(array $x = []): array
    {
        return $x + ['do' => 'write', 'kind' => 'instalment', 'label' => 'الدفعة الأولى', 'amount' => '3000', 'currency' => 'KWD', 'tax' => 'out', 'due_on' => '2027-03-01', 'quote' => self::FIRST, 'file' => $this->file->id];
    }

    /** @param array<string, mixed> $in */
    protected function send(array $in, ?User $by = null, ?Contract $c = null)
    {
        return $this->actingAs($by ?? $this->writer)->withSession(['stepup.ok_until' => now()->addMinutes(5)->timestamp])->from('/')->post(route('terms.act', ($c ?? $this->deal)->id), $in);
    }

    /** يُكتب ويتحقّق منه الثاني @param array<string, mixed> $in */
    protected function sure(array $in): ContractTerm
    {
        $this->send($in)->assertSessionHasNoErrors();
        $t = ContractTerm::query()->where('state', 'waiting')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
        $this->send(['do' => 'verify', 'term' => $t->id], $this->second)->assertSessionHasNoErrors();

        return $t->fresh();
    }

    /** @param array<string, mixed> $x */
    protected function invoice(string $no, string $amount, string $tax = '0', array $x = []): FinDocument
    {
        return FinDocument::create($x + ['doc_no' => $no, 'kind' => 'فاتورة مبيعات', 'date' => '2027-03-02', 'due' => '2027-04-01', 'amount' => $amount, 'tax' => $tax, 'total' => (string) ((float) $amount + (float) $tax), 'paid' => '0', 'currency' => 'KWD', 'state' => 'مرسلة', 'company_id' => $this->co->id, 'client_id' => $this->client->id]);
    }

    protected function tie(FinDocument $d, ?ContractTerm $t = null): void
    {
        $this->send(['do' => 'link', 'document' => $d->id, 'term' => $t?->id])->assertSessionHasNoErrors();
    }

    /** @return array<string, array<string, mixed>> */
    protected function found(?User $u = null): array
    {
        return array_column(TermScreen::contract($u ?? $this->writer->fresh(), $this->deal->fresh())['findings'], null, 'key');
    }
}
