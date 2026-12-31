<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Role;
use App\Models\User;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** أداةُ الحجب عند القراءة: المحجوبُ يُفرَّغ من صفّ العرض ولا يمسّ القاعدة */
class FieldMaskTest extends TestCase
{
    private User $clerk;
    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $role = Role::create(['name' => 'كاتب', 'scope' => 'all', 'matrix' => ['contracts' => ['v' => 1, 'e' => 1]],
            'field_rules' => ['contracts' => ['value' => 'hide', 'notes' => 'ro']]]);
        $this->clerk = User::create(['name' => 'كاتب', 'email' => 'clerk@t.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط']);
        $this->contract = Contract::create(['title' => 'عقد التوريد', 'type' => 'توريد', 'value' => 48123.5, 'notes' => 'ملاحظة', 'status' => 'ساري']);
        $this->actingAs($this->clerk);
    }

    public function test_hide_is_a_mask_and_read_only_is_not(): void
    {
        $this->assertTrue(FieldMask::hidden('contracts', 'value'));
        $this->assertFalse(FieldMask::hidden('contracts', 'notes'), '«قراءة فقط» ليست حجباً');
        $this->assertTrue(FieldMask::hidden('contracts', ['notes', 'value']), 'المشتقُّ محجوبٌ إن حُجب أحدُ أصليه');
        $this->assertSame(['value'], FieldMask::columns('contracts'));
        $this->assertSame(FieldMask::TEXT, FieldMask::text('contracts', 'value', '48,123.5'));
        $this->assertSame('ملاحظة', FieldMask::text('contracts', 'notes', 'ملاحظة'));

        $this->assertFalse(FieldMask::hidden('contracts', 'value', $this->owner), 'المالكُ لا يُحجَب عنه');
        auth()->logout();
        $this->assertFalse(FieldMask::hidden('contracts', 'value'), 'والمهمّةُ المجدولةُ بلا قارئٍ لا حجبَ فيها');
    }

    public function test_display_rows_lose_the_hidden_value_whatever_their_shape(): void
    {
        $plain = FieldMask::rows('contracts', DB::table('contracts')->get());
        $this->assertNull($plain[0]->value);
        $this->assertSame('ملاحظة', $plain[0]->notes);

        $this->assertNull(FieldMask::rows('contracts', DB::table('contracts')->first())->value, 'صفٌّ واحد');
        $this->assertNull(FieldMask::rows('contracts', null), 'ولا صفَّ أصلاً');

        $models = FieldMask::rows('contracts', Contract::query()->get());
        $this->assertNull($models[0]->value);
        $this->assertArrayNotHasKey('value', $models[0]->toArray());
        $this->assertSame('عقد التوريد', $models[0]->title);

        // صفٌّ اختير بعضُ أعمدته لا يكتسب عموداً لم يُطلَب
        $few = FieldMask::rows('contracts', DB::table('contracts')->get(['id', 'title']));
        $this->assertObjectNotHasProperty('value', $few[0]);
    }

    public function test_one_decision_serves_the_whole_set_without_a_query_per_row(): void
    {
        for ($i = 0; $i < 30; $i++) Contract::create(['title' => "عقد $i", 'type' => 'توريد', 'value' => 100 + $i, 'status' => 'ساري']);
        $rows = DB::table('contracts')->get();
        $this->clerk->load('role');   // الدورُ يُحمَّل مرّةً مع الجلسة
        DB::enableQueryLog();
        FieldMask::rows('contracts', $rows);
        $this->assertSame([], DB::getQueryLog());
        $this->assertSame([], $rows->pluck('value')->filter()->all());
    }

    public function test_saving_a_blanked_model_never_erases_the_value(): void
    {
        $m = FieldMask::rows('contracts', Contract::find($this->contract->id));
        $this->assertNull($m->value);
        $this->assertFalse($m->isDirty(), 'التفريغُ ليس تعديلاً');

        $m->notes = 'ملاحظة جديدة';
        $m->save();

        $this->assertEquals(48123.5, DB::table('contracts')->where('id', $m->id)->value('value'));
        // ولقطةُ الإصدار لا تحمل فراغاً مكان القيمة: فاستعادتُها لاحقاً لا تمحوها
        $snap = json_decode((string) DB::table('record_versions')->where('module', 'contracts')->where('record_id', $m->id)
            ->orderByDesc('version')->value('snapshot'), true);
        $this->assertSame('ملاحظة جديدة', $snap['notes']);
        $this->assertArrayNotHasKey('value', $snap);
        $blank = (int) DB::table('contracts')->where('id', $m->id)->value('version');
        $this->actingAs($this->owner);
        Contract::find($m->id)->update(['notes' => 'ملاحظة بعدها']);
        $this->post(route('m.version.restore', ['contracts', $m->id, $blank]))->assertSessionHas('ok');
        $this->assertSame('ملاحظة جديدة', DB::table('contracts')->where('id', $m->id)->value('notes'));
        $this->assertEquals(48123.5, DB::table('contracts')->where('id', $m->id)->value('value'));
    }

    public function test_an_edit_made_before_blanking_survives_it(): void
    {
        $m = Contract::find($this->contract->id);
        $m->notes = 'تعديلٌ لم يُحفظ بعد';
        FieldMask::rows('contracts', $m);
        $this->assertSame(['notes'], array_keys($m->getDirty()));
        $m->save();
        $this->assertSame('تعديلٌ لم يُحفظ بعد', DB::table('contracts')->where('id', $m->id)->value('notes'));
        $this->assertEquals(48123.5, DB::table('contracts')->where('id', $m->id)->value('value'));
    }
}
