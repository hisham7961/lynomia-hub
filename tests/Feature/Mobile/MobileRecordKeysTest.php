<?php

namespace Tests\Feature\Mobile;

use App\Models\Company;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use Tests\TestCase;

/**
 * **السجلُّ يعود بالمفاتيح التي يعلنها المخطّط** — عيبٌ إنتاجيّ: نموذجُ التعديل على الجوال كان
 * يقرأ `nameEn` خالياً (العمودُ `name_en`) فيرسله `null` في استبدالٍ كامل **فيمحو البيانات**.
 */
class MobileRecordKeysTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const B = '/api/mobile/v1/';

    private function headers(User $u): array
    {
        return $this->bearer($this->mobileLogin($u)['access_token']);
    }

    /** جولةُ النموذج كما يفعلها التطبيق حرفاً: اقرأ كلَّ حقلٍ بمفتاحه ثم استبدل */
    private function roundTrip(string $module, string $id): array
    {
        $fields = collect($this->getJson(self::B . 'schema/modules')->assertOk()->json('data.modules'))->firstWhere('key', $module)['fields'];
        $rec = $this->getJson(self::B . "$module/$id")->assertOk()->json('data');
        $body = [];
        foreach ($fields as $f) {
            if ($f['readonly'] || in_array($f['type'], ['file', 'img'], true)) continue;
            $body[$f['key']] = $rec[$f['key']] ?? null;
        }
        $this->putJson(self::B . "$module/$id", $body, ['If-Match' => '"' . $rec['version'] . '"'])->assertOk();

        return $rec;
    }

    public function test_editing_from_the_phone_does_not_erase_untouched_fields(): void
    {
        $this->seedCore();
        $this->withHeaders($this->headers($this->owner));
        $c = Company::create(['name_ar' => 'ألف', 'name_en' => 'Alef', 'reg_no' => 'CR-7788', 'status' => 'نشطة', 'tags' => ['مهمّ', 'خليجي']]);
        $p = Project::create(['name' => 'مشروع', 'status' => 'تخطيط', 'company_id' => $c->id, 'start_date' => '2026-03-01', 'description' => 'وصفٌ باقٍ']);

        $rec = $this->roundTrip('companies', $c->id);
        $this->assertSame('Alef', $rec['nameEn']);
        $c->refresh();
        $this->assertSame('Alef', $c->name_en, 'التعديلُ من الجوال محا الاسمَ الإنجليزيّ');
        $this->assertSame('CR-7788', $c->reg_no);
        $this->assertSame(['مهمّ', 'خليجي'], array_values((array) $c->tags), 'الوسومُ مُحيت');

        $this->roundTrip('projects', $p->id);
        $p->refresh();
        $this->assertSame($c->id, $p->company_id);
        $this->assertSame('وصفٌ باقٍ', $p->description);
        $this->assertStringStartsWith('2026-03-01', (string) $p->start_date);
    }

    /** لا مفتاحَ مخطّطٍ يصادم **عموداً آخر** في وحدته — وإلا لقرأ التطبيقُ قيمةَ حقلٍ مكان حقل */
    public function test_no_schema_key_shadows_another_column(): void
    {
        $bad = [];
        foreach (hub_modules() as $k => $def) {
            if (empty($def['table']) || ! \Illuminate\Support\Facades\Schema::hasTable($def['table'])) continue;
            $cols = \Illuminate\Support\Facades\Schema::getColumnListing($def['table']);
            foreach ($def['fields'] as $f) {
                if ($f['key'] !== $f['col'] && in_array($f['key'], $cols, true)) $bad[] = "$k.{$f['key']}";
            }
        }
        $this->assertSame([], $bad);
    }

    public function test_a_masked_field_gains_no_key(): void
    {
        $this->seedCore();
        $role = Role::create(['name' => 'محجوب', 'scope' => 'all', 'flags' => [], 'matrix' => ['companies' => ['v' => 1]],
            'field_rules' => ['companies' => ['regNo' => 'hide']]]);
        $u = User::create(['name' => 'م', 'email' => 'masked@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now()]);
        $c = Company::create(['name_ar' => 'ألف', 'reg_no' => 'CR-778899', 'status' => 'نشطة']);
        $this->withHeaders($this->headers($u));
        foreach (["companies/{$c->id}", 'companies', 'sync/companies'] as $path) {
            $res = $this->getJson(self::B . $path)->assertOk();
            $this->assertStringContainsString('nameAr', $res->getContent(), $path);
            $this->assertStringNotContainsString('regNo', $res->getContent(), $path);
            $this->assertMaskedValueAbsent($res->getContent(), 'CR-778899');
        }
    }

    public function test_single_record_names_its_references_and_people_are_pickable(): void
    {
        $this->seedCore();
        $this->withHeaders($this->headers($this->owner));
        $p = Project::create(['name' => 'مشروعُ الاسم', 'status' => 'تخطيط', 'manager_id' => $this->owner->id]);
        $res = $this->getJson(self::B . "projects/{$p->id}")->assertOk();
        $this->assertSame($this->owner->name, $res->json("refs.managerId.{$this->owner->id}"));

        User::create(['name' => 'عميلٌ خارجيّ', 'email' => 'cl@test.local', 'password' => 'Secret!2026x', 'status' => 'نشط',
            'account_type' => 'client', 'role_id' => $this->owner->role_id, 'password_changed_at' => now()]);
        $names = collect($this->getJson(self::B . 'ops/options/users')->assertOk()->json('data.items'))->pluck('name');
        $this->assertContains($this->owner->name, $names);
        $this->assertNotContains('عميلٌ خارجيّ', $names);
    }

    public function test_options_need_a_writable_field_pointing_there(): void
    {
        $this->seedCore();
        $role = Role::create(['name' => 'قارئ', 'scope' => 'all', 'flags' => [], 'matrix' => ['tasks' => ['v' => 1]]]);
        $u = User::create(['name' => 'ق', 'email' => 'ro@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now()]);
        $this->withHeaders($this->headers($u))->getJson(self::B . 'ops/options/users')->assertStatus(403);
    }
}
