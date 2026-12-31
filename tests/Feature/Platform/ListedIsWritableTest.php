<?php

namespace Tests\Feature\Platform;

use App\Models\Company;
use App\Models\Project;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\Modules\ModuleTenancy;
use App\Support\Platform\RecordCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** ما تعرضه القائمةُ لمن تحدّه شركاتُه يُحفظ، وما لا تعرضه لا يُحفظ: قاعدةٌ واحدة (`ModuleTenancy`)، على كلِّ وحدةٍ في السجلّ */
class ListedIsWritableTest extends TestCase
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

    private function person(string ...$modules): User
    {
        $role = Role::create(['name' => 'دور', 'scope' => 'all', 'flags' => ['combine' => 1, 'secrets' => 1, 'secOps' => 1], 'matrix' => array_fill_keys($modules ?: array_keys(hub_modules()),
            ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'docsec' => 1, 'lawPrivate' => 1])]);

        return User::create(['name' => 'شخص', 'email' => 'p@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => [$this->a->id], 'company_reach' => 'listed']);
    }

    /** صفٌّ بأقلِّ ما يقبله جدولُه، بلا نموذجٍ يكمل له شركة @param array<string, mixed> $with */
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
        $have = Schema::getColumnListing($table);
        DB::table($table)->insert(array_intersect_key($with + $row, array_flip($have)));

        return $row['id'];
    }

    /** @return array<string, string> صفوفُ وحدة: ما لكلِّ شركة، وما لا شركةَ له بوجوهه */
    private function rows(string $module, string $table): array
    {
        if ($module === 'companies') return ['له' => $this->a->id, 'لغيره' => $this->b->id];
        $make = fn (array $w) => $this->row($table, $w);
        if ($via = hub_company_via($module)) {
            $up = fn (?string $c) => ['project_id' => null, $via['col'] => $this->row($via['table'], [$via['ref'] => $c])];

            return ['له' => $make($up($this->a->id)), 'لغيره' => $make($up($this->b->id)), 'أبوه بلا شركة' => $make($up(null)), 'بلا أب' => $make([$via['col'] => null])];
        }
        if (($col = hub_company_col($module)) === null) return ['معفاة' => $make([])];
        $of = fn (?string $c) => [$col => $c];
        $out = ['له' => $make($of($this->a->id)), 'لغيره' => $make($of($this->b->id))];
        if (collect(Schema::getColumns($table))->firstWhere('name', $col)['nullable']) $out += ['بلا شركة' => $make($of(null)),
            'بلا شركة ومشروعُه لغيره' => $make($of(null) + ['project_id' => $this->row('projects', ['company_id' => $this->b->id])])];

        return $out;
    }

    public function test_every_module_saves_what_its_list_shows_and_nothing_of_another_company(): void
    {
        foreach (hub_modules() as $module => $def) if (($f = ModuleGate::feature((string) $module)) !== null) foreach ([$this->a, $this->b] as $c) CompanyFeatures::set($this->owner, $f, $c->id, true, 'تُفتح للاختبار');
        $u = $this->person();
        $rows = [];
        foreach (hub_modules() as $module => $def) $rows[$module] = $this->rows((string) $module, $def['table']);
        $this->actingAs($u);
        [$seen, $counted] = [[], 0];
        foreach (hub_modules() as $module => $def) {
            if ($module === 'users') continue;      // الحساباتُ يضبطها بابُها لا شركةٌ في صفِّها
            $shown = hub_scope(DB::table($def['table'])->whereIn($def['table'] . '.id', $rows[$module]), (string) $module)->pluck('id')->map('strval')->all();
            foreach ($rows[$module] as $what => $id) {
                $row = DB::table($def['table'])->where('id', $id)->first();
                $isShown = in_array($id, $shown, true);
                $at = "{$module} · {$what}";
                $this->assertSame($isShown, ModuleTenancy::holds((string) $module, $row, [$this->a->id]), "{$at}: القائمةُ والكتابةُ قاعدتان");
                // بلا شركةٍ مكتوبة ومشروعُه لغيره، ولا تعرضه القائمة: لغيره هو أيضاً
                $this->assertSame($what === 'لغيره' || (! $isShown && $what === 'بلا شركة ومشروعُه لغيره' && RecordCompany::of((string) $module, $row) !== null), ! $this->saved($def['model'], $id), $at);
                $seen[$isShown ? 'shown' : 'hidden'][$what] = true;
                $counted++;
            }
            $this->assertContains($rows[$module]['له'] ?? $rows[$module]['معفاة'], $shown, $module);
        }
        $this->assertGreaterThan(3 * (count(hub_modules()) - 5), $counted);
        $this->assertArrayHasKey('بلا شركة ومشروعُه لغيره', $seen['shown']);
        $this->assertArrayHasKey('أبوه بلا شركة', $seen['hidden']);
    }

    /** أيمرّ حفظُه؟ بلا أحداثِ النموذج: ما يشترطه غيرُ الشركة ليس هذا موضعَه */
    private function saved(string $model, string $id): bool
    {
        $class = 'App\\Models\\' . class_basename($model);
        /** @var Model $m */
        $m = $class::query()->withoutGlobalScopes()->findOrFail($id);
        $m->timestamps = false;
        $m->setRawAttributes(['created_at' => '2026-01-01 00:00:00'] + $m->getAttributes());
        try {
            $m->saveQuietly();
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode(), $model);
            $this->assertStringContainsString('خارج الشركات المفتوحة لك', $e->getMessage());

            return false;
        }
        $this->assertTrue($m->wasChanged(), $model . ' لم يُكتب شيء');

        return true;
    }

    /** ومن الباب: ما تعرضه يُعدَّل، وما لا تعرضه غيرُ موجود */
    public function test_the_door_agrees_with_the_list(): void
    {
        $u = $this->person();
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        foreach (['tickets' => ['subject', true], 'tasks' => ['title', true], 'issues' => ['title', true], 'clients' => ['name', true], 'incidents' => ['title', true], 'requests' => ['title', true],
            'ideas' => ['title', true], 'stock' => ['name', false], 'assets' => ['name', false], 'projects' => ['name', false]] as $module => [$key, $open]) {
            $rows = $this->rows($module, hub_mod($module)['table']);
            foreach ($rows as $what => $id) {
                $shown = $what === 'له' || ($open && str_starts_with($what, 'بلا'));
                $r = $this->patchJson("/api/v1/{$module}/{$id}", [$key => 'اسمٌ آخر'], $h);
                $this->assertSame($shown ? 200 : 404, $r->getStatusCode(), "{$module} · {$what}: " . $r->getContent());
            }
        }
    }

    // ── شركةُ السجلّ من أبيه ──

    public function test_a_record_owned_through_its_parent_is_not_put_in_another_company(): void
    {
        $u = $this->person();
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        foreach ((array) config('hub_tenancy.via') as $module => $via) {
            $up = [];
            foreach ([$this->a->id, $this->b->id, null] as $i => $c) $up[$i] = $via['table'] === 'projects' ? Project::create(['name' => "مشروع {$i}", 'company_id' => $c])->id : Service::create(['name' => "خدمة {$i}", 'company_id' => $c])->id;
            $table = hub_mod($module)['table'];
            $key = collect(hub_mod($module)['fields'])->firstWhere('col', $via['col'])['key'];
            $mine = $this->row($table, [$via['col'] => $up[0]]);
            $of = fn () => DB::table($table)->where('id', $mine)->value($via['col']);

            $this->patchJson("/api/v1/{$module}/{$mine}", [$key => $up[1]], $h)->assertStatus(422)->assertDontSee('الصفصاف');
            $this->assertSame($up[0], $of(), "{$module}: نُقل بـPATCH");
            $before = DB::table($table)->count();
            $this->postJson("/api/v1/{$module}", [$key => $up[1]], $h)->assertStatus(422);
            $this->actingAs($u)->post(route('m.store', $module), $this->form($module, [$key => $up[1]]))->assertSessionHasErrors($key);
            $this->put(route('m.update', [$module, $mine]), $this->form($module, [$key => $up[1]]))->assertSessionHasErrors($key);
            $this->assertSame([$before, $up[0]], [DB::table($table)->count(), $of()], $module);

            // أبٌ في شركته، وأبٌ لا شركةَ له، وبلا أب: كما كان
            foreach ([$up[0], $up[2]] as $ok) $this->post(route('m.store', $module), $this->form($module, [$key => $ok]))->assertSessionDoesntHaveErrors($key);
            if ($via['table'] === 'projects') $this->post(route('m.store', $module), $this->form($module, [$key => '']))->assertSessionDoesntHaveErrors($key);
        }
        // ومن لا تحدّه شركةٌ يضيف حيث شاء
        $this->actingAs($this->owner)->post(route('m.store', 'ideas'), $this->form('ideas', ['projectId' => Project::create(['name' => 'م', 'company_id' => $this->b->id])->id]))->assertSessionHasNoErrors();
    }

    /** @param array<string, mixed> $with */
    private function form(string $module, array $with): array
    {
        $out = [];
        foreach (hub_mod($module)['fields'] as $f) {
            if (empty($f['required'])) continue;
            $out[$f['key']] = match ($f['type'] ?? '') {
                'sel', 'status' => array_values((array) (is_array($f['opts'] ?? null) ? $f['opts'] : hub_options((string) ($f['opts'] ?? ''))))[0] ?? 'نص',
                'date' => now()->toDateString(), 'dt', 'datetime' => now()->toDateTimeString(), 'num', 'money' => 1, default => 'نص',
            };
        }

        return $with + $out;
    }
}
