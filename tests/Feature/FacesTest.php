<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Support\Platform\Modules\Face;
use Tests\TestCase;

/** أشكالُ العرض: لكلِّ وحدةٍ شكلُها، ولا شكلَ يُظهر ما يحجبه الجدول */
class FacesTest extends TestCase
{
    private function reader(string $module, array $hide = []): User
    {
        $role = Role::create(['name' => 'قارئ ' . uniqid(), 'scope' => 'all', 'flags' => [], 'matrix' => [$module => ['v' => 1]],
            'field_rules' => [$module => array_fill_keys($hide, 'hide')]]);

        return User::create(['name' => 'قارئ', 'email' => uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    /** كلُّ وحدةٍ لها شكلٌ، وكلُّ دورٍ فيه حقلٌ قائمٌ في سجلّها — وإلا رُسم فارغاً بصمت */
    public function test_every_module_has_a_face_and_every_role_names_a_real_field(): void
    {
        $bad = [];
        foreach (config('hub.modules') as $k => $def) {
            if (! isset(Face::MAP[$k])) { $bad[] = $k; continue; }
            [$face, $roles] = Face::MAP[$k];
            if (! view()->exists("modules.faces.$face") || ! isset(Face::NAMES[$face])) $bad[] = "$k:$face";
            $keys = array_column($def['fields'], 'key');
            foreach ($roles as $r => $f) if (! in_array($f, $keys, true)) $bad[] = "$k.$r=$f";
        }
        $this->assertSame([], $bad);
    }

    public function test_a_hidden_field_is_absent_from_the_list_face_and_the_record_face(): void
    {
        $this->seedCore();
        $c = Client::create(['name' => 'عميل الشكل', 'stage' => 'تفاوض', 'value' => 918273.0]);
        foreach (['/m/clients', "/m/clients/{$c->id}"] as $url) {
            $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('918,273')->assertSee('data-face="lane"', false);
        }
        $u = $this->reader('clients', ['value']);
        foreach (['/m/clients', "/m/clients/{$c->id}"] as $url) {
            $html = $this->actingAs($u)->get($url)->assertOk()->assertSee('عميل الشكل')->getContent();
            $this->assertMaskedValueAbsent($html, '918,273');
            $this->assertMaskedValueAbsent($html, '918273');
        }
    }

    /** عمودٌ في الجدول لا يرسمه الشكلُ يُعاد في سطر البقيّة: لا معلومةَ تضيع بتغيير الشكل */
    public function test_a_table_column_the_face_does_not_draw_is_still_printed(): void
    {
        $this->seedCore();
        Task::create(['title' => 'مهمة', 'est_h' => 37, 'due' => now()->addDays(3)->toDateString()]);
        $this->owner->forceFill(['prefs' => ['cols' => ['tasks' => ['title', 'estH']]]])->save();
        $this->actingAs($this->owner)->get('/m/tasks')->assertOk()->assertDontSee('data-face=', false);
        $this->actingAs($this->owner)->get('/m/tasks?shape=face')->assertOk()->assertSee('data-face="work"', false)
            ->assertSee('class="fx-rest"', false)->assertSee('37.00');
    }

    public function test_the_chosen_shape_is_remembered_and_needs_view_permission(): void
    {
        $this->seedCore();
        Task::create(['title' => 'مهمة']);
        $this->actingAs($this->owner)->get('/m/tasks')->assertSee('data-face="work"', false);
        $this->actingAs($this->owner)->post('/personalize/shape', ['module' => 'tasks', 'shape' => 'table'])->assertRedirect();
        $this->actingAs($this->owner->fresh())->get('/m/tasks')->assertDontSee('data-face=', false)->assertSee('<table class="tbl">', false);
        $this->actingAs($this->owner)->post('/personalize/shape', ['module' => 'tasks', 'shape' => 'x'])->assertSessionHasErrors('shape');
        $this->actingAs($this->reader('clients'))->post('/personalize/shape', ['module' => 'tasks', 'shape' => 'face'])->assertNotFound();
    }

    /** أدواتُ الصفّ بحرّاس الجدول نفسِها: من لا يملك التعديلَ والحذفَ لا يراهما في الشكل */
    public function test_row_tools_follow_the_same_permissions(): void
    {
        $this->seedCore();
        $t = Task::create(['title' => 'مهمة']);
        $this->actingAs($this->owner)->get('/m/tasks')->assertSee("/m/tasks/{$t->id}/edit", false)->assertSee('نقل السجل إلى السلة؟');
        $this->actingAs($this->reader('tasks'))->get('/m/tasks')->assertOk()->assertSee('data-face="work"', false)
            ->assertDontSee("/m/tasks/{$t->id}/edit", false)->assertDontSee('نقل السجل إلى السلة؟')->assertDontSee('class="brow"', false);
    }

    public function test_a_secret_never_reaches_a_face(): void
    {
        $this->seedCore();
        $s = \App\Models\VaultSecret::create(['title' => 'مفتاح', 'type' => 'مفتاح API', 'secret' => 'S3CR3T-918273']);
        foreach (['/m/vault', "/m/vault/{$s->id}"] as $u) $this->actingAs($this->owner)->get($u)->assertOk()->assertDontSee('S3CR3T-918273');
    }
}
