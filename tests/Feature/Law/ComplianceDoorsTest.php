<?php

namespace Tests\Feature\Law;

use App\Models\ComplianceItem;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/** استيرادُ سجلّات الامتثال و`/api/v1` عليها: كما كانا قبل التقديمات. لا يذكر هذا الملفُّ التقديمَ، فيُشغَّل على ما قبله ويُقارن */
class ComplianceDoorsTest extends TestCase
{
    private const KEYS = ['archived', 'att_id', 'authority', 'company_id', 'created_at', 'created_by', 'custom', 'deleted_at', 'due', 'every_months', 'fee', 'id', 'kind', 'notes', 'owner_id', 'ref_no', 'renewed_at', 'req', 'source', 'status', 'tags', 'title', 'updated_at', 'updated_by', 'version'];

    private Company $co;

    private Company $far;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-10 09:00');
        $this->seedCore();
        $this->co = Company::create(['name_ar' => 'متجرُ الواحة']);
        $this->far = Company::create(['name_ar' => 'مصنعُ التلّ']);
    }

    /** @param array<string, int> $rights */
    private function one(array $rights): User
    {
        $r = Role::create(['name' => 'دور ' . Str::random(5), 'scope' => 'all', 'flags' => [], 'matrix' => ['compliance' => $rights]]);

        return User::create(['name' => 'شخص', 'email' => Str::random(8) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$this->co->id]]);
    }

    /** @return array<string, string> */
    private function key(User $u): array
    {
        return ['Authorization' => 'Bearer ' . $this->apiToken($u)];
    }

    public function test_the_api_reads_writes_and_deletes_with_the_same_keys(): void
    {
        $h = $this->key($this->one(['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]));
        $new = $this->withHeaders($h)->postJson('/api/v1/compliance', ['title' => 'إقرارٌ تجريبيّ', 'kind' => 'ضريبة', 'authority' => 'جهة', 'companyId' => $this->co->id, 'due' => '2027-04-15', 'status' => 'مطلوب إجراء'])->assertCreated()->json();
        $id = (string) ($new['id'] ?? $new['data']['id']);
        $row = $this->getJson('/api/v1/compliance/' . $id)->assertOk()->json();
        $keys = array_keys($row['data'] ?? $row);
        sort($keys);
        $this->assertSame(self::KEYS, $keys);
        $this->putJson('/api/v1/compliance/' . $id, ['title' => 'إقرارٌ تجريبيّ', 'companyId' => $this->co->id, 'due' => '2027-05-01', 'status' => 'ملتزم'])->assertOk();
        $this->assertSame(['2027-05-01', 'ملتزم'], [ComplianceItem::findOrFail($id)->due?->toDateString(), ComplianceItem::findOrFail($id)->status]);
        ComplianceItem::create(['title' => 'بعيد', 'company_id' => $this->far->id]);
        $list = $this->getJson('/api/v1/compliance')->assertOk()->json();
        $this->assertSame([['إقرارٌ تجريبيّ'], 1], [array_column($list['data'], 'title'), $list['total']]);
        $this->deleteJson('/api/v1/compliance/' . $id)->assertSuccessful();
        $this->assertSoftDeleted('compliance_items', ['id' => $id]);
        // ومن يقرأ وحدَه لا يكتب
        $this->flushHeaders()->withHeaders($this->key($this->one(['v' => 1])))->postJson('/api/v1/compliance', ['title' => 'x'])->assertForbidden();
    }

    public function test_a_file_of_records_comes_in_as_before(): void
    {
        $this->actingAs($this->owner)->post(route('m.import', 'compliance'), ['file' => UploadedFile::fake()->createWithContent('c.csv', "الالتزام,النوع,الجهة,الشركة,الاستحقاق\nإقرارٌ أول,ضريبة,جهةٌ أولى,متجرُ الواحة,2027-04-15\nرخصةٌ ثانية,ترخيص تجاري,جهةٌ ثانية,متجرُ الواحة,2027-05-15\n")])->assertOk();
        $this->post(route('m.import.run', 'compliance'), ['map' => ['0' => 'title', '1' => 'kind', '2' => 'authority', '3' => 'companyId', '4' => 'due']])->assertOk();
        $this->assertSame([['إقرارٌ أول', 'ضريبة', 'جهةٌ أولى', (string) $this->co->id, '2027-04-15'], ['رخصةٌ ثانية', 'ترخيص تجاري', 'جهةٌ ثانية', (string) $this->co->id, '2027-05-15']],
            ComplianceItem::orderBy('due')->get()->map(fn (ComplianceItem $i) => [$i->title, $i->kind, $i->authority, (string) $i->company_id, $i->due?->toDateString()])->all());
    }
}
