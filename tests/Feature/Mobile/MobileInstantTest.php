<?php

namespace Tests\Feature\Mobile;

use App\Models\Comment;
use App\Models\Task;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * **اللحظةُ لحظةٌ واحدةٌ بأيّ صيغةٍ كُتبت.** الخادمُ يعيد حقلَ التاريخِ والوقت بـ«Z»، وكان يخزّن ما يعود
 * إليه بحروفه: كلُّ حفظٍ من الجوال يؤخّر الموعدَ فرقَ المنطقة، ثم يؤخّره الحفظُ التالي مثلَه.
 */
class MobileInstantTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const AT = '2026-03-04 01:15:00';

    public function test_every_datetime_field_survives_being_sent_back(): void
    {
        $this->seedCore();
        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);
        $read = 0;
        foreach (hub_modules() as $mk => $def) {
            foreach ($def['fields'] as $f) {
                if (($f['type'] ?? '') !== 'dt' || hub_field_mode($this->owner, $mk, $f['key']) !== '') continue;
                $id = (string) Str::uuid();
                $row = ['id' => $id, $f['col'] => self::AT, 'created_at' => now(), 'updated_at' => now()];
                foreach ($def['fields'] as $x) {
                    if (! empty($x['required'])) $row[$x['col']] ??= match ($x['type']) { 'num', 'big' => 1, 'bool' => 0, 'date' => '2026-03-04', 'sel' => $x['options'][0], default => 'سجل' };
                }
                // وما يملؤه النموذجُ وحدَه عند الحفظ (عمودٌ إلزاميٌّ بلا حقلٍ في النموذج)
                foreach (\Illuminate\Support\Facades\Schema::getColumns($def['table']) as $col) {
                    if (! $col['nullable'] && $col['default'] === null && ! $col['auto_increment']) $row[$col['name']] ??= str_contains($col['type_name'], 'int') || str_contains($col['type_name'], 'dec') ? 0 : 'سجل';
                }
                DB::table($def['table'])->insert($row);
                $r = $this->withHeaders($h)->getJson("/api/mobile/v1/{$mk}/{$id}");
                if ($r->status() !== 200 || ($v = $r->json("data.{$f['key']}")) === null) continue;
                $read++;
                foreach ([$v, Carbon::parse($v)->utc()->format('Y-m-d\TH:i:s.v\Z'), Carbon::parse($v)->setTimezone('Asia/Kuwait')->format('Y-m-d\TH:i:sP'), Carbon::parse($v)->setTimezone('America/New_York')->format('Y-m-d\TH:i:sO')] as $sent) {
                    $this->withHeaders($h)->patchJson("/api/mobile/v1/{$mk}/{$id}", [$f['key'] => $sent])->assertOk();
                    $this->assertSame(self::AT, substr((string) DB::table($def['table'])->where('id', $id)->value($f['col']), 0, 19), "{$mk}.{$f['key']} ← {$sent}");
                }
            }
        }
        $this->assertGreaterThanOrEqual(3, $read);
    }

    public function test_a_time_without_a_zone_is_the_systems_own(): void
    {
        $this->seedCore();
        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);
        $id = $this->withHeaders($h)->postJson('/api/mobile/v1/meetings', ['title' => 'اجتماع', 'dt' => '2026-03-04T01:15'])->assertCreated()->json('data.id');
        $this->assertSame(self::AT, substr((string) DB::table('meetings')->where('id', $id)->value('dt'), 0, 19));
    }

    public function test_the_thread_says_what_was_edited_and_what_became_a_task(): void
    {
        $this->seedCore();
        $task = Task::create(['title' => 'من تعليق']);
        $on = Task::create(['title' => 'هدف']);
        Comment::create(['module' => 'tasks', 'record_id' => $on->id, 'user_id' => $this->owner->id, 'body' => 'كما كُتب', 'created_at' => now()]);
        $c = Comment::create(['module' => 'tasks', 'record_id' => $on->id, 'user_id' => $this->owner->id, 'body' => 'عُدّل وحُوّل', 'created_at' => now()]);
        $c->forceFill(['edited_at' => now(), 'task_id' => $task->id])->save();
        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);
        $rows = collect($this->withHeaders($h)->getJson('/api/mobile/v1/comments?module=tasks&record=' . $on->id)->assertOk()->json('data.comments'))->keyBy('body');
        $this->assertSame([false, null], [$rows['كما كُتب']['edited'], $rows['كما كُتب']['task_id']]);
        $this->assertSame([true, (string) $task->id], [$rows['عُدّل وحُوّل']['edited'], $rows['عُدّل وحُوّل']['task_id']]);
    }
}
