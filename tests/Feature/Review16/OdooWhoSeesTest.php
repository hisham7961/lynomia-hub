<?php

namespace Tests\Feature\Review16;

use App\Http\Controllers\Web\OdooConnectionController;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** مراجعةُ «اتصالات أودو»: من يرى ماذا. كلُّ اختبارٍ هنا عيبٌ يسقط به. */
class OdooWhoSeesTest extends TestCase
{
    use FakesOdooServer;

    /** شاشةُ الاتصالات «للمالكين فقط»، وقبل الفرع كان القيدُ اسمَ الاتصال وحدَه */
    public function test_قارئُ_السجلّ_غيرُ_المالك_يقرأ_قاعدةَ_أودو_ومستخدمَها(): void
    {
        $this->seedCore();
        $this->bootOdooServer();
        $c = $this->odooHost('a.example.com');
        $this->actingAs($this->owner)->put(route('integrations.odoo.update', $c->id), ['name' => $c->name, 'url' => $c->url, 'db' => 'prod-db-440917', 'username' => 'reader-440917@example.test'])->assertSessionHasNoErrors();
        $edit = DB::table('audits')->where('action', OdooConnectionController::AUDIT_EDIT)->sole();

        $role = Role::create(['name' => 'مدقّق', 'is_owner' => false, 'scope' => 'all', 'flags' => ['audit' => 1], 'matrix' => []]);
        $u = User::create(['name' => 'مدقّق', 'email' => 'aud@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->actingAs($u)->get(route('integrations.odoo'))->assertForbidden();
        $seen = (string) $this->get(route('audit.show', $edit->id))->getContent();
        $this->assertStringNotContainsString('prod-db-440917', $seen);
        $this->assertStringNotContainsString('reader-440917', $seen);
    }
}
