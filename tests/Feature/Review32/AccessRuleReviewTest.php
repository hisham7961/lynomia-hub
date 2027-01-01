<?php

namespace Tests\Feature\Review32;

use App\Models\Asset;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Incident;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\ByLink;
use App\Support\Access\CompanyAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** المراجعةُ الرابعة للوصول: قاعدةُ القائمة في السجلّ والنموذج، وسلطةُ الرابط، وما تصنعه المعاملةُ الواحدة بالتسابق */
class AccessRuleReviewTest extends TestCase
{
    private const ALL = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];

    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    /** @param list<string> $modules */
    private function person(array $modules): User
    {
        $role = Role::create(['name' => 'دور', 'scope' => 'all', 'flags' => ['combine' => 1], 'matrix' => array_fill_keys($modules, self::ALL)]);

        return User::create(['name' => 'شخص', 'email' => 'p@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => [$this->a->id], 'company_reach' => 'listed']);
    }

    /** أصلٌ بلا شركةٍ مكتوبة على مشروعِ شركةٍ أخرى: مخفيٌّ عنه، ويُسمّى بمعرّفه في صيانةٍ له فتتغيّر حالُه */
    public function test_a_hidden_asset_on_a_project_of_another_company_is_not_changed(): void
    {
        $p = Project::create(['name' => 'مشروع', 'company_id' => $this->b->id]);
        $asset = Asset::create(['name' => 'أصل', 'status' => 'قيد الاستخدام', 'project_id' => $p->id]);
        DB::table('assets')->where('id', $asset->id)->update(['company_id' => null]);
        $this->actingAs($this->person(['assets', 'assetlog']))->get(route('m.show', ['assets', $asset->id]))->assertNotFound();
        $this->post(route('m.store', 'assetlog'), ['title' => 'صيانة', 'assetId' => $asset->id, 'companyId' => $this->a->id, 'kind' => 'فحص', 'status' => 'قيد التنفيذ', 'date' => now()->toDateString()]);
        $this->assertSame('قيد الاستخدام', $asset->fresh()->status, 'غُيّر أصلٌ لا يراه');
    }

    public function test_an_old_version_does_not_take_a_record_to_another_company(): void
    {
        [$pb, $pa] = [Project::create(['name' => 'ب', 'company_id' => $this->b->id]), Project::create(['name' => 'أ', 'company_id' => $this->a->id])];
        $i = Incident::create(['title' => 'حادثة', 'severity' => 'متوسط', 'status' => 'مفتوح', 'project_id' => $pb->id, 'started_at' => now()]);
        $i->update(['project_id' => $pa->id]);
        $this->actingAs($this->person(['incidents', 'projects']))->post(route('m.version.restore', ['incidents', $i->id, 1]));
        $this->assertSame($pa->id, $i->fresh()->project_id);
    }

    /** سلطةُ الرابط تنتهي بطلبه، ولو رُمي فيه أو نودي طلبٌ داخلَه */
    public function test_the_authority_of_a_link_ends_with_it(): void
    {
        $theirs = Contract::create(['title' => 'عقد', 'type' => 'خدمات', 'status' => 'مسودة', 'company_id' => $this->b->id]);
        DB::table('inbound_hooks')->insert(['id' => (string) Str::uuid(), 'name' => 'خطّاف', 'token' => str_repeat('h', 40), 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $link = ByLink::of('hook', str_repeat('h', 40));
        $this->assertNotNull($link);
        $this->assertNull(ByLink::of('hook', str_repeat('H', 40)));
        $this->assertNull(ByLink::of('sign', str_repeat('h', 40)));
        $this->actingAs($this->person(['contracts']));
        $refused = function () use ($theirs): bool {
            try {
                $theirs->fresh()->forceFill(['title' => Str::random(8)])->save();
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                return true;
            }

            return false;
        };
        $this->assertTrue($refused());
        try {
            CompanyAuthority::through($link, function () use ($refused) {
                $this->assertFalse($refused());
                app()->instance('request', Request::create('/x', 'POST'));
                $this->assertTrue($refused(), 'طلبٌ داخليٌّ ورث سلطةَ الرابط');
                throw new \RuntimeException('عطل');
            });
        } catch (\RuntimeException) {
        }
        $this->assertTrue($refused(), 'بقيت سلطةُ الرابط بعد طلبه');
    }

    /** ما يُردّ في النموذج يُردّ في الواجهة، تعديلاً جزئيّاً وإضافةً، وباسم العمود لا المفتاح وحدَه؛ وما تعرضه القائمةُ يُحفظ فيها */
    public function test_the_api_asks_as_the_form_does(): void
    {
        [$pb, $pa] = [Project::create(['name' => 'ب', 'company_id' => $this->b->id]), Project::create(['name' => 'أ', 'company_id' => $this->a->id])];
        $i = Incident::create(['title' => 'حادثة', 'severity' => 'متوسط', 'status' => 'مفتوح', 'project_id' => $pa->id, 'started_at' => now()]);
        $t = \App\Models\Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'project_id' => $pb->id]);
        DB::table('tasks')->where('id', $t->id)->update(['company_id' => null]);
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($this->person(['incidents', 'projects', 'tasks']))];
        foreach (['projectId', 'project_id'] as $key) {
            $this->patchJson("/api/v1/incidents/{$i->id}", [$key => $pb->id], $h)->assertStatus(422);
            $this->postJson('/api/v1/incidents', ['title' => 'جديدة', 'severity' => 'متوسط', 'status' => 'مفتوح', $key => $pb->id], $h)->assertStatus(422);
        }
        $this->assertSame([$pa->id], Incident::pluck('project_id')->all());
        $this->patchJson("/api/v1/tasks/{$t->id}", ['status' => 'قيد التنفيذ'], $h)->assertOk();
    }

    public function test_bulk_saves_what_the_list_shows(): void
    {
        $t = \App\Models\Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'project_id' => Project::create(['name' => 'ب', 'company_id' => $this->b->id])->id]);
        DB::table('tasks')->where('id', $t->id)->update(['company_id' => null]);
        $this->actingAs($this->person(['tasks']))->post(route('m.bulk', 'tasks'), ['do' => 'status', 'ids' => [$t->id], 'status' => 'قيد التنفيذ']);
        $this->assertSame('قيد التنفيذ', $t->fresh()->status);
    }
}
