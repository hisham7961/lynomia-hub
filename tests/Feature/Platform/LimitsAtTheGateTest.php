<?php

namespace Tests\Feature\Platform;

use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Incident;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserCompanyGrant;
use App\Support\Access\CompanyAuthority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** حدودُ الشخص كلُّها عند الكتابة: شركاتُه ومشاريعُه وعملاؤه، وما يُنقل إليه السجلّ، وما يُسمّى بمعرّفه وهو محجوب */
class LimitsAtTheGateTest extends TestCase
{
    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    /** @param array<string, mixed> $with */
    private function person(array $with = [], string $scope = 'all'): User
    {
        $role = Role::create(['name' => 'دور ' . Str::random(4), 'scope' => $scope, 'flags' => ['combine' => 1, 'secrets' => 1, 'secOps' => 1], 'matrix' => array_fill_keys(array_keys(hub_modules()),
            ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'docsec' => 1, 'lawPrivate' => 1])]);

        return User::create($with + ['name' => 'شخص', 'email' => Str::random(6) . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'company_reach' => 'all']);
    }

    private function limited(): User
    {
        return $this->person(['companies' => [$this->a->id], 'company_reach' => 'listed']);
    }

    /** @param array<string, mixed> $with */
    private function row(string $table, array $with): string
    {
        $row = ['id' => (string) Str::uuid()];
        foreach (Schema::getColumns($table) as $c) {
            if ($c['name'] === 'id' || $c['nullable'] || $c['default'] !== null || $c['auto_increment']) continue;
            $type = strtolower($c['type_name']);
            $row[$c['name']] = match (true) {
                str_contains($type, 'date') || str_contains($type, 'time') => now()->toDateTimeString(),
                (bool) preg_match('/int|dec|num|double|float|real|bool/', $type) => 1,
                str_contains($type, 'json') => '[]',
                default => mb_substr('س' . Str::random(8), 0, 8),
            };
        }
        DB::table($table)->insert(array_intersect_key($with + $row, array_flip(Schema::getColumnListing($table))));

        return $row['id'];
    }

    private function saved(string $model, string $id): bool
    {
        $class = 'App\\Models\\' . class_basename($model);
        $m = $class::query()->withoutGlobalScopes()->findOrFail($id);
        $m->timestamps = false;
        $m->setRawAttributes(['created_at' => '2026-01-01 00:00:00'] + $m->getAttributes());
        try {
            return $m->saveQuietly();
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode(), $model);

            return false;
        }
    }

    // ── المشاريعُ والعملاء ──

    /** ما تعرضه القائمةُ يُحفظ، وما هو لمشروعِ غيره أو عميلِ غيره لا يُحفظ، وما ليس لأحدٍ كما كان */
    public function test_project_and_client_limits_are_asked_where_it_is_saved(): void
    {
        [$mine, $theirs] = [$this->row('projects', []), $this->row('projects', [])];
        [$kid, $other] = [$this->row('clients', []), $this->row('clients', [])];
        $scoped = $this->person([], 'proj');
        DB::table('projects')->where('id', $mine)->update(['manager_id' => $scoped->id]);
        $counted = 0;
        foreach ([[$scoped, fn ($m) => hub_project_col($m), $mine, $theirs, 'projects'], [$this->person(['clients' => [$kid]]), fn ($m) => hub_client_col($m), $kid, $other, 'clients']] as [$u, $of, $his, $not, $self]) {
            $this->actingAs($u);
            foreach (hub_modules() as $module => $def) {
                if (in_array($module, ['users', $self], true) || ($col = $of((string) $module)) === null) continue;
                $rows = ['له' => $this->row($def['table'], [$col => $his]), 'لغيره' => $this->row($def['table'], [$col => $not])];
                if (collect(Schema::getColumns($def['table']))->firstWhere('name', $col)['nullable']) $rows['لا لأحد'] = $this->row($def['table'], [$col => null]);
                $shown = hub_scope(DB::table($def['table'])->whereIn($def['table'] . '.id', $rows), (string) $module)->pluck('id')->map('strval')->all();
                foreach ($rows as $what => $id) {
                    $ok = $this->saved($def['model'], $id);
                    $this->assertSame($what !== 'لغيره', $ok, "{$self} · {$module} · {$what}");
                    if (in_array($id, $shown, true)) $this->assertTrue($ok, "{$module} · {$what}: تعرضه القائمةُ ولا يُحفظ");
                    $counted++;
                }
            }
            $this->assertTrue($this->saved(hub_mod($self)['model'], $his), $self);
            $this->assertFalse($this->saved(hub_mod($self)['model'], $not), $self);
        }
        $this->assertGreaterThan(60, $counted);
    }

    /** ومن أُسندت إليه مهمّةٌ في مشروعٍ ليس من مشاريعه يُتمّها، ومن بابها، وما كتبه بلا مشروعٍ له */
    public function test_own_records_only_still_saves_what_is_his(): void
    {
        $u = $this->person([], 'proj');
        Project::create(['name' => 'مشروعي', 'manager_id' => $u->id]);
        $far = Project::create(['name' => 'بعيد']);
        $t = Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'project_id' => $far->id, 'assignee_id' => $u->id]);
        $not = Task::create(['title' => 'لغيره', 'status' => 'جديدة', 'project_id' => $far->id]);
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        $this->actingAs($u)->post(route('m.status', ['tasks', $t->id]), ['status' => 'مكتملة', 'value' => 'مكتملة'])->assertSessionMissing('err');
        $this->assertNotSame('جديدة', $t->fresh()->status);
        $this->patchJson("/api/v1/tasks/{$not->id}", ['status' => 'قيد التنفيذ'], $h)->assertNotFound();
        $mine = $this->row('tasks', ['title' => 'بلا مشروع', 'project_id' => null, 'created_by' => $u->id]);
        $this->patchJson("/api/v1/tasks/{$mine}", ['title' => 'عُدّلت'], $h)->assertOk();
        // وعملُه لا يغيّر سجلَّ مشروعٍ لا يبلغه بأثرٍ جانبيّ، ولا ينقل سجلَّه إليه
        $this->actingAs($u);
        $this->assertFalse($this->saved('Task', $not->id));
        $own = Task::create(['title' => 'لي', 'status' => 'جديدة', 'project_id' => $u->visibleProjectIds()[0]]);
        $this->refused(fn () => $own->update(['project_id' => $far->id]));
    }

    /** أصلٌ على مشروعٍ لا يبلغه يعرضه عليه نموذجُ الصيانة: يسجّل صيانتَه وتتبدّل حالُه كما كانت */
    public function test_a_repair_of_an_asset_the_form_offers_still_changes_it(): void
    {
        $u = $this->person([], 'proj');
        $mine = Project::create(['name' => 'مشروعي', 'manager_id' => $u->id]);
        $asset = Asset::create(['name' => 'أصل', 'status' => 'قيد الاستخدام', 'project_id' => Project::create(['name' => 'بعيد'])->id]);
        $this->actingAs($u);
        $this->assertArrayHasKey($asset->id, hub_ref_options_scoped('assets'));
        $this->post(route('m.store', 'assetlog'), ['title' => 'صيانة', 'assetId' => $asset->id, 'projectId' => $mine->id, 'companyId' => $this->a->id, 'kind' => 'فحص', 'status' => 'قيد التنفيذ', 'date' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(1, AssetMaintenance::count());
        $this->assertNotSame('قيد الاستخدام', $asset->fresh()->status);
    }

    private function refused(\Closure $do): void
    {
        try {
            $do();
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertStringNotContainsString('الصفصاف', $e->getMessage());

            return;
        }
        $this->fail('كُتب خارج ما فُتح له');
    }

    // ── ما يُنقل إليه ──

    /** استعادةُ نسخةٍ لا تنقل السجلَّ: بالشركة وبالأب الذي يحملها */
    public function test_an_old_version_moves_nothing_out(): void
    {
        $u = $this->limited();
        [$pb, $pa] = [Project::create(['name' => 'ب', 'company_id' => $this->b->id]), Project::create(['name' => 'أ', 'company_id' => $this->a->id])];
        $c = Contract::create(['title' => 'عقد', 'type' => 'خدمات', 'status' => 'مسودة', 'company_id' => $this->b->id]);
        $c->update(['company_id' => $this->a->id]);
        foreach (array_keys((array) config('hub_tenancy.via')) as $module) {
            if (config("hub_tenancy.via.{$module}.table") !== 'projects') continue;
            $class = 'App\\Models\\' . hub_mod($module)['model'];
            if (! method_exists($class, 'versions')) continue;
            $m = $class::query()->findOrFail($this->row(hub_mod($module)['table'], ['project_id' => $pb->id]));
            DB::table('record_versions')->insert(['module' => $module, 'record_id' => $m->id, 'version' => 91, 'snapshot' => json_encode(['project_id' => $pb->id]), 'created_at' => now()]);
            DB::table(hub_mod($module)['table'])->where('id', $m->id)->update(['project_id' => $pa->id]);
            $this->actingAs($u)->post(route('m.version.restore', [$module, $m->id, 91]))->assertSessionHas('err');
            $this->assertSame($pa->id, DB::table(hub_mod($module)['table'])->where('id', $m->id)->value('project_id'), $module);
        }
        $this->post(route('m.version.restore', ['contracts', $c->id, 1]))->assertSessionHas('err');
        $this->assertSame($this->a->id, $c->fresh()->company_id);
    }

    /** وعند الحفظ نفسِه، أيّاً كان البابُ: ملفُّ استيرادٍ، ومسارُ عمل، وكتابةٌ صامتة، وإضافةٌ لما شركتُه من أبيه */
    public function test_the_parent_is_asked_where_it_is_saved(): void
    {
        [$pb, $pa] = [Project::create(['name' => 'ب', 'company_id' => $this->b->id]), Project::create(['name' => 'أ', 'company_id' => $this->a->id])];
        $i = Incident::create(['title' => 'حادثة', 'severity' => 'متوسط', 'status' => 'مفتوح', 'project_id' => $pa->id, 'started_at' => now()]);
        $c = Contract::create(['title' => 'عقد', 'type' => 'خدمات', 'status' => 'مسودة', 'company_id' => $this->a->id]);
        $this->actingAs($this->limited());
        $this->refused(fn () => $i->fresh()->update(['project_id' => $pb->id]));
        $this->refused(fn () => $i->fresh()->forceFill(['project_id' => $pb->id])->saveQuietly());
        $this->refused(fn () => Incident::create(['title' => 'جديدة', 'severity' => 'متوسط', 'status' => 'مفتوح', 'project_id' => $pb->id, 'started_at' => now()]));
        $this->refused(fn () => $c->fresh()->update(['company_id' => $this->b->id]));
        $this->assertSame([$pa->id], Incident::pluck('project_id')->all());
        $i->fresh()->update(['project_id' => null]);      // بلا أب: كما كان
        $this->assertNull($i->fresh()->project_id);
        $this->actingAs($this->owner);
        $this->assertTrue($i->fresh()->update(['project_id' => $pb->id]));
    }

    // ── ما يُسمّى بمعرّفه ──

    /** كلُّ حقلِ علاقةٍ في كلِّ وحدة: ما هو لشركةٍ أخرى يُردّ بجواب ما لا وجودَ له، وما يعرضه المنتقي يُقبل */
    public function test_every_relation_refuses_a_hidden_record_as_if_it_did_not_exist(): void
    {
        $u = $this->limited();
        $ids = [];
        foreach (hub_modules() as $m => $def) {
            if (in_array($m, ['users', 'companies'], true)) continue;
            $via = hub_company_via((string) $m);
            $col = hub_company_col((string) $m);
            if ($via === null && $col === null) continue;
            foreach (['his' => $this->a->id, 'not' => $this->b->id] as $k => $c) $ids[$m][$k] = $this->row($def['table'], $via ? [$via['col'] => $this->row($via['table'], [$via['ref'] => $c])] : [$col => $c]);
        }
        $this->actingAs($u);
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        $asked = 0;
        foreach (hub_modules() as $module => $def) {
            foreach ($def['fields'] as $f) {
                if (($f['type'] ?? '') !== 'ref' || ! isset($ids[$f['ref']]) || ! empty($f['locked'])) continue;
                $say = function (string $id) use ($def, $module, $f): array {
                    $rules = array_intersect_key(\App\Support\Platform\Modules\ModuleValidation::rules(['key' => $module] + $def), [$f['key'] => 1]);

                    return validator([$f['key'] => empty($f['multi']) ? $id : [$id]], $rules)->errors()->all();
                };
                $at = "{$module}.{$f['key']}";
                $no = $say($ids[$f['ref']]['not']);
                $this->assertNotSame([], $no, $at);
                if (empty($f['multi'])) $this->assertSame($say((string) Str::uuid()), $no, "{$at}: يقول إنّه موجود");
                if (isset(hub_ref_options_scoped($f['ref'])[$ids[$f['ref']]['his']])) $this->assertSame([], $say($ids[$f['ref']]['his']), "{$at}: يعرضه ولا يقبله");
                $asked++;
            }
        }
        $this->assertGreaterThan(80, $asked);
        $before = AssetMaintenance::count();
        $r = $this->postJson('/api/v1/assetlog', ['title' => 'صيانة', 'assetId' => $ids['assets']['not'], 'companyId' => $this->a->id, 'kind' => 'فحص', 'date' => now()->toDateString()], $h)->assertStatus(422);
        $this->assertStringNotContainsString('خارج', $r->getContent());
        $this->assertSame($before, AssetMaintenance::count());
    }

    /** رابطٌ قديمٌ بسجلٍّ محجوبٍ لا يحبس حفظَ غيره، ولا يُبدّل بمحجوبٍ آخر */
    public function test_an_old_link_to_a_hidden_record_does_not_block_the_form(): void
    {
        [$x, $y] = [Client::create(['name' => 'س', 'company_id' => $this->b->id]), Client::create(['name' => 'ص', 'company_id' => $this->b->id])];
        $t = Ticket::create(['subject' => 'تذكرة', 'company_id' => $this->a->id, 'client_id' => $x->id, 'status' => 'جديدة', 'priority' => 'متوسطة']);
        $u = $this->limited();
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        $this->patchJson("/api/v1/tickets/{$t->id}", ['clientId' => $x->id, 'subject' => 'عنوانٌ آخر'], $h)->assertOk();
        $this->patchJson("/api/v1/tickets/{$t->id}", ['clientId' => $y->id], $h)->assertStatus(422);
        $this->assertSame([$x->id, 'عنوانٌ آخر'], [$t->fresh()->client_id, $t->fresh()->subject]);
    }

    // ── منحةٌ بموعد، وشركةٌ محذوفة، والحسابات ──

    public function test_a_grant_that_ended_ends_at_the_gate_too(): void
    {
        $u = $this->limited();
        UserCompanyGrant::create(['user_id' => $u->id, 'company_id' => $this->b->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(2), 'reason' => 'تغطيةُ زميل', 'granted_by' => $this->owner->id]);
        $t = Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'company_id' => $this->b->id]);
        $i = Incident::create(['title' => 'حادثة', 'severity' => 'متوسط', 'status' => 'مفتوح', 'started_at' => now()]);
        $pb = Project::create(['name' => 'ب', 'company_id' => $this->b->id]);
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        $this->patchJson("/api/v1/tasks/{$t->id}", ['title' => 'في المدّة'], $h)->assertOk();
        $this->patchJson("/api/v1/incidents/{$i->id}", ['projectId' => $pb->id], $h)->assertOk();
        $i->forceFill(['project_id' => null])->saveQuietly();

        $this->travel(3)->days();
        $this->patchJson("/api/v1/tasks/{$t->id}", ['title' => 'بعدها'], $h)->assertNotFound();
        $this->patchJson("/api/v1/incidents/{$i->id}", ['projectId' => $pb->id], $h)->assertStatus(422);
        $this->actingAs($u->fresh());
        $this->assertFalse($this->saved('Task', $t->id));
        $this->refused(fn () => $i->fresh()->update(['project_id' => $pb->id]));
        $this->assertSame('في المدّة', $t->fresh()->title);
    }

    /** شركةٌ محذوفة لا تفتح سجلَّها لأحدٍ ليس منها، ولا تُغلقه على من هي في شركاته */
    public function test_a_deleted_company_changes_nobody_reach(): void
    {
        [$mine, $theirs] = [$this->row('tasks', ['company_id' => $this->a->id]), $this->row('tasks', ['company_id' => $this->b->id])];
        $asset = $this->row('assets', ['project_id' => $this->row('projects', ['company_id' => $this->b->id])]);
        $this->a->delete();
        $this->b->delete();
        $this->actingAs($this->limited());
        foreach ([$mine, $theirs] as $id) $this->assertSame(hub_scope(DB::table('tasks')->where('id', $id), 'tasks')->exists(), $this->saved('Task', $id));
        $this->assertFalse($this->saved('Task', $theirs));
        $this->assertFalse($this->saved('Asset', $asset));
    }

    /** الحساباتُ يضبطها بابُها: لا يُسأل عن شركةٍ في صفِّها، والإسنادُ إلى زميلٍ من شركةٍ أخرى كما كان */
    public function test_accounts_are_not_asked_as_records(): void
    {
        $u = $this->limited();
        $far = $this->person(['companies' => [$this->b->id], 'company_reach' => 'listed', 'name' => 'زميل']);
        $this->actingAs($u);
        $this->assertTrue($this->saved('User', $far->id));
        $this->assertTrue($this->saved('User', $u->id));
        $this->post(route('m.store', 'tasks'), ['title' => 'مهمة', 'status' => 'جديدة', 'assigneeId' => $far->id, 'companyId' => $this->a->id])->assertSessionDoesntHaveErrors('assigneeId');
        $this->assertSame($far->id, Task::sole()->assignee_id);
        $this->get(route('m.index', 'users'))->assertNotFound();
        CompanyAuthority::touching('users', $far->id);
    }
}
