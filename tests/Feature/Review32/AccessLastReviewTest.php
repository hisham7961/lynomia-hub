<?php

namespace Tests\Feature\Review32;

use App\Models\Client;
use App\Models\Company;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** المراجعةُ السادسة: يومُ عملٍ كامل لكلِّ صنفٍ من الناس على الأبواب الثلاثة، وما بقي مغلقاً على من تحدّه مشاريعُه وعملاؤه */
class AccessLastReviewTest extends TestCase
{
    use InteractsWithMobileAuth;

    private Company $co;

    private Client $client;

    private Project $far;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->co = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->client = Client::create(['name' => 'عميلي', 'stage' => 'عميل حالي', 'company_id' => $this->co->id]);
        $this->far = Project::create(['name' => 'مشروع غيري', 'company_id' => $this->co->id, 'client_id' => Client::create(['name' => 'عميل غيري', 'stage' => 'عميل حالي', 'company_id' => $this->co->id])->id]);
    }

    /** @return array{0: User, 1: Project} */
    private function person(string $kind): array
    {
        $u = $this->owner;
        if ($kind !== 'owner') {
            $role = Role::create(['name' => 'دور ' . $kind, 'scope' => $kind === 'projects' ? 'proj' : 'all', 'flags' => ['combine' => 1, 'bulk' => 1, 'import' => 1, 'export' => 1, 'fin' => 1],
                'matrix' => array_fill_keys(['tasks', 'projects', 'quotes', 'clients'], ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1])]);
            $u = User::create(['name' => 'شخص', 'email' => "$kind@test.local", 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]
                + ($kind === 'companies' ? ['companies' => [$this->co->id], 'company_reach' => 'listed'] : []) + ($kind === 'clients' ? ['clients' => [$this->client->id]] : []));
        }

        return [$u, Project::create(['name' => 'مشروعي', 'manager_id' => $u->id, 'company_id' => $this->co->id, 'client_id' => $this->client->id])];
    }

    private function import(string $project): void
    {
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('t.csv', "العنوان,الحالة,المشروع\nمدسوسة,جديدة,$project\n");
        $this->post(route('m.import.map', 'tasks'), ['file' => $file])->assertOk();
        $this->post(route('m.import.run', 'tasks'), ['map' => [0 => 'title', 1 => 'status', 2 => 'projectId']])->assertOk();
    }

    /** @return array<string, array{0: string}> */
    public static function people(): array
    {
        return ['شركاته' => ['companies'], 'مشاريعه' => ['projects'], 'عملاؤه' => ['clients'], 'المالك' => ['owner']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('people')]
    public function test_a_day_on_the_web(string $kind): void
    {
        [$u, $p] = $this->person($kind);
        $this->actingAs($u)->post(route('m.store', 'tasks'), ['title' => 'أولى', 'status' => 'جديدة', 'projectId' => $p->id])->assertSessionHasNoErrors()->assertSessionMissing('err');
        $t = Task::firstOrFail();
        $this->put(route('m.update', ['tasks', $t->id]), ['title' => 'معدّلة', 'status' => 'جديدة', 'projectId' => $p->id])->assertSessionHasNoErrors()->assertSessionMissing('err');
        $this->assertSame('معدّلة', $t->fresh()->title);
        $this->post(route('m.bulk', 'tasks'), ['do' => 'status', 'ids' => [$t->id], 'status' => 'قيد التنفيذ']);
        $this->assertSame('قيد التنفيذ', $t->fresh()->status);
        $this->post(route('m.version.restore', ['tasks', $t->id, 1]))->assertSessionMissing('err');
        $this->assertSame('أولى', $t->fresh()->title);
        $this->delete(route('m.destroy', ['tasks', $t->id]));
        $this->assertSoftDeleted($t);
        $this->post(route('m.restore', ['tasks', $t->id]))->assertSessionMissing('err');
        $this->assertNull($t->fresh()->deleted_at);
        if ($kind === 'projects') return;      // الاستيرادُ لمن نطاقُه كامل، من قبل هذه الدفعة
        $this->import('مشروعي');
        $this->assertSame($p->id, Task::where('title', 'مدسوسة')->value('project_id'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('people')]
    public function test_a_day_on_both_apis(string $kind): void
    {
        [$u, $p] = $this->person($kind);
        $doors = ['/api/v1' => $this->apiToken($u), '/api/mobile/v1' => $this->mobileLogin($u)['access_token']];
        foreach ($doors as $at => $token) {
            auth()->forgetGuards();
            $h = ['Authorization' => 'Bearer ' . $token];
            $this->postJson("$at/tasks", ['title' => $at, 'status' => 'جديدة', 'projectId' => $p->id], $h)->assertCreated();
            $t = Task::where('title', $at)->firstOrFail();
            $this->patchJson("$at/tasks/{$t->id}", ['status' => 'قيد التنفيذ'], $h)->assertOk();
            $this->assertSame('قيد التنفيذ', $t->fresh()->status);
            $this->deleteJson("$at/tasks/{$t->id}", [], $h)->assertSuccessful();
            $this->assertSoftDeleted($t);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('people')]
    public function test_a_quote_is_copied(string $kind): void
    {
        [$u, $p] = $this->person($kind);
        $q = Quote::create(['title' => 'عرض', 'total' => 0, 'company_id' => $this->co->id, 'client_id' => $this->client->id, 'project_id' => $p->id, 'owner_id' => $u->id]);
        $this->actingAs($u)->post(route('quotes.act', $q->id), ['do' => 'clone'])->assertSessionMissing('err');
        $this->assertCount(2, Quote::pluck('doc_no')->unique());
    }

    /** البوّابةُ لم تعُد تسأل عن المشاريع والعملاء: فالأبوابُ وحدَها تردّ */
    public function test_the_doors_still_refuse_a_far_project(): void
    {
        [$u, $p] = $this->person('projects');
        $t = Task::create(['title' => 'مهمتي', 'status' => 'جديدة', 'project_id' => $p->id]);
        $theirs = Task::create(['title' => 'مهمتهم', 'status' => 'جديدة', 'project_id' => $this->far->id]);
        $let = [];
        $doors = ['web' => null, '/api/v1' => $this->apiToken($u), '/api/mobile/v1' => $this->mobileLogin($u)['access_token']];
        foreach ($doors as $at => $token) {
            auth()->forgetGuards();
            $h = $token ? ['Authorization' => 'Bearer ' . $token] : [];
            if (! $token) {
                $this->actingAs($u);
                $this->post(route('m.store', 'tasks'), ['title' => 'مدسوسة', 'status' => 'جديدة', 'projectId' => $this->far->id]);
                $this->put(route('m.update', ['tasks', $t->id]), ['title' => 'مهمتي', 'status' => 'جديدة', 'projectId' => $this->far->id]);
                $this->put(route('m.update', ['tasks', $theirs->id]), ['title' => 'عُبث', 'status' => 'جديدة']);
                $this->post(route('m.bulk', 'tasks'), ['do' => 'status', 'ids' => [$theirs->id], 'status' => 'مكتملة']);
                auth()->logout();
            } else {
                $this->postJson("$at/tasks", ['title' => 'مدسوسة', 'status' => 'جديدة', 'projectId' => $this->far->id], $h);
                $this->patchJson("$at/tasks/{$t->id}", ['projectId' => $this->far->id], $h);
                $this->patchJson("$at/tasks/{$theirs->id}", ['title' => 'عُبث'], $h);
            }
            if (Task::where('title', 'مدسوسة')->where('project_id', $this->far->id)->exists()) $let[] = "$at أضاف";
            if ($t->fresh()->project_id !== $p->id) $let[] = "$at نقل";
            if ($theirs->fresh()->only('title', 'status') !== ['title' => 'مهمتهم', 'status' => 'جديدة']) $let[] = "$at عدّل";
            Task::where('title', 'مدسوسة')->forceDelete();
            $t->fresh()->forceFill(['project_id' => $p->id])->save();
        }
        $this->assertSame([], $let);
    }

    /** ومن يحدّه عملاؤه: ما يخصّ عميلَ غيره (المهمّةُ لا عميلَ لها فلا حدَّ عليها) */
    public function test_the_doors_still_refuse_a_far_client(): void
    {
        [$u, $p] = $this->person('clients');
        $far = $this->far->client_id;
        $let = [];
        $doors = ['web' => null, '/api/v1' => $this->apiToken($u), '/api/mobile/v1' => $this->mobileLogin($u)['access_token']];
        foreach ($doors as $at => $token) {
            auth()->forgetGuards();
            $h = $token ? ['Authorization' => 'Bearer ' . $token] : [];
            $new = ['name' => 'مدسوس', 'status' => $p->fresh()->status, 'clientId' => $far, 'companyId' => $this->co->id];
            if (! $token) {
                $this->actingAs($u);
                $this->post(route('m.store', 'projects'), $new);
                $this->put(route('m.update', ['projects', $p->id]), ['name' => 'مشروعي'] + $new);
                $this->put(route('m.update', ['projects', $this->far->id]), ['name' => 'عُبث'] + $new);
                auth()->logout();
            } else {
                $this->postJson("$at/projects", $new, $h);
                $this->patchJson("$at/projects/{$p->id}", ['clientId' => $far], $h);
                $this->patchJson("$at/projects/{$this->far->id}", ['name' => 'عُبث'], $h);
            }
            if (Project::where('name', 'مدسوس')->where('client_id', $far)->exists()) $let[] = "$at أضاف";
            if ($p->fresh()->client_id !== $this->client->id) $let[] = "$at نقل";
            if ($this->far->fresh()->name !== 'مشروع غيري') $let[] = "$at عدّل";
            Project::where('name', 'مدسوس')->forceDelete();
            $p->fresh()->forceFill(['client_id' => $this->client->id])->save();
        }
        $this->assertSame([], $let);
    }
}
