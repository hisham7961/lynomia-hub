<?php

namespace Tests\Feature\Platform;

use App\Models\Client;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\CompanyGrants;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** الرجوعُ عن المنح المؤرَّخة: الجدولُ يُحذف، وما أُغلق به يبقى مغلقاً حتى يكتب المديرُ قائمتَه */
class CompanyGrantRollbackTest extends TestCase
{
    private Company $a;

    private Company $b;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف']);
        Client::create(['name' => 'عميل النخيل', 'company_id' => $this->a->id]);
        $this->role = Role::create(['name' => 'محاسب', 'scope' => 'all', 'flags' => [], 'matrix' => ['clients' => ['v' => 1]]]);
    }

    /** @param array<string,mixed> $grant */
    private function person(string $name, array $grant = [], mixed $companies = null): User
    {
        $u = User::create(['name' => $name, 'email' => $name . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $this->role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
        DB::table('user_company_grants')->insert($grant + ['id' => (string) Str::uuid(), 'user_id' => $u->id, 'company_id' => $this->a->id,
            'starts_at' => now()->subDays(9), 'ends_at' => now()->subDay(), 'reason' => 'تدقيقٌ سنوي', 'granted_by' => $this->owner->id]);

        return $u;
    }

    private function sees(User $u): ?array
    {
        CompanyGrants::forget();

        return hub_company_ids($u->fresh());
    }

    /** على SQLite الهجرةُ نفسُها. وعلى MySQL حذفُ جدولٍ يُثبّت معاملةَ الاختبار، فتُجرَّب خطوتُها ثم تُفرَّغ صفوفُه */
    private function undo(): void
    {
        $m = require database_path('migrations/2027_01_02_000302_create_user_company_grants.php');
        if (DB::getDriverName() === 'sqlite') {
            $m->down();
            $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('user_company_grants'));
            $m->down();       // ومرّةً أخرى لا تسقط
        } else {
            $m->shut();
            DB::table('user_company_grants')->delete();
        }
        SchemaCache::flush();
    }

    public function test_undoing_the_grants_opens_nothing_that_was_shut(): void
    {
        $shut = [
            'ended' => $this->person('ended'),
            'open' => $this->person('open', ['ends_at' => now()->addDays(3)]),
            'taken' => $this->person('taken', ['ends_at' => now()->addDays(3), 'revoked_at' => now()->subDays(2)]),
            'emptied' => $this->person('emptied', [], []),
        ];
        $free = [
            'later' => $this->person('later', ['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(3)]),
            'cancelled' => $this->person('cancelled', ['revoked_at' => now()->subDays(10)]),
            'lifted' => $this->person('lifted', ['lifted_at' => now()->subHour()]),
        ];
        $listed = $this->person('listed', [], [$this->b->id]);
        foreach ($shut as $k => $u) $this->assertNotNull($this->sees($u), "المقدّمة: $k مقيَّد");
        foreach ($free as $k => $u) $this->assertNull($this->sees($u), "المقدّمة: $k لا قيدَ عليه");

        $this->undo();

        $known = Company::query()->pluck('id')->all();
        foreach ($shut as $k => $u) {
            $this->assertNotNull($now = $this->sees($u), "$k صار يرى كلَّ الشركات");
            $this->assertSame([], array_values(array_intersect($now, $known)), "$k يرى شركةً على الدوام");
            $this->actingAs($u->fresh())->get('/m/clients')->assertOk()->assertDontSee('عميل النخيل');
        }
        foreach ($free as $k => $u) $this->assertNull($this->sees($u), "$k قُيّد وما كان مقيَّداً");
        $this->assertSame([$this->b->id], $this->sees($listed), 'والقائمةُ المكتوبة كما هي');
    }

    /** حفظُ هاتفه من مديرٍ لا قيدَ عليه لا يفتحه، وكتابةُ قائمته تفتح ما فيها وحدَه */
    public function test_it_stays_shut_until_a_list_is_written(): void
    {
        $u = $this->person('ended');
        $this->undo();
        $save = fn (array $more) => $this->actingAs($this->owner)->put(route('users.update', $u), $more + ['name' => $u->name, 'email' => $u->email,
            'role_id' => $u->role_id, 'status' => 'نشط'])->assertSessionHasNoErrors();

        $save(['phone' => '55512345']);
        $this->assertSame('55512345', $u->fresh()->phone);
        $this->assertNotNull($now = $this->sees($u), 'حفظُ الهاتف فتح له كلَّ الشركات');
        $this->assertSame(0, Company::query()->whereIn('id', $now)->count());

        $save(['companies' => [$this->b->id]]);
        $this->assertSame([$this->b->id], $this->sees($u));
    }

    /** ولا يُترك أثرٌ حيث لم يُقيَّد أحد */
    public function test_with_nobody_limited_nothing_is_written(): void
    {
        $u = $this->person('later', ['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(3)]);
        $n = Company::withTrashed()->count();
        $this->undo();
        $this->assertSame([$n, null], [Company::withTrashed()->count(), $this->sees($u)]);
    }
}
