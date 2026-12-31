<?php

namespace Tests\Feature\Review14;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\CompanyGrants;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** مراجعةٌ مستقلة للهجرات: ما يصير إليه من كانت شركاتُه بموعدٍ إن رُجع عنها */
class MigrationReviewTest extends TestCase
{
    public function test_التراجع_عن_هجرة_المنح_يفتح_كل_الشركات_لمن_انتهت_منحته(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('حذفُ جدولٍ على MariaDB يُثبّت معاملةَ الاختبار');
        $this->seedCore();
        $a = Company::create(['name_ar' => 'ألف']);
        $role = Role::create(['name' => 'محاسب', 'scope' => 'all', 'flags' => [], 'matrix' => ['fin' => ['v' => 1]]]);
        $u = User::create(['name' => 'مدققة بموعد', 'email' => 'dated@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now()]);
        DB::table('user_company_grants')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'company_id' => $a->id,
            'starts_at' => now()->subDays(9), 'ends_at' => now()->subDay(), 'reason' => 'تدقيقٌ سنوي', 'granted_by' => $this->owner->id]);
        CompanyGrants::forget();
        $this->assertSame([], hub_company_ids($u->fresh()), 'انتهت منحتُها فلا شركةَ لها');

        (require database_path('migrations/2027_01_02_000302_create_user_company_grants.php'))->down();
        SchemaCache::flush();
        CompanyGrants::forget();

        $this->assertNotNull(hub_company_ids($u->fresh()), 'بعد التراجع: بلا قيد، فترى كلَّ الشركات');
    }
}
