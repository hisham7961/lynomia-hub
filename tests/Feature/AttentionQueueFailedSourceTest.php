<?php

namespace Tests\Feature;

use App\Support\Insights\ActionCenter;
use App\Support\Insights\AttentionQueue;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** مصدرٌ سقط من صفّ التنبيهات يُسمّى لمن يقرؤه، ولا تسقط أخواتُه */
class AttentionQueueFailedSourceTest extends TestCase
{
    public function test_كلُّ_طبقةٍ_تسمّي_ما_سقط_منها(): void
    {
        $this->seedCore();
        $this->actingAs($this->owner);
        $whole = ActionCenter::signals(true);
        $this->assertSame([], $whole['failed']);

        foreach (['objectives' => 'الأهداف', 'alert_instances' => 'التنبيهات المفتوحة'] as $table => $named) {
            $down = true;
            DB::connection()->beforeExecuting(function (string $sql) use (&$down, $table) {
                if ($down && str_contains($sql, $table)) throw new \RuntimeException('القاعدةُ لا تجيب');
            });
            $part = ActionCenter::signals(true);
            $down = false;
            $this->assertContains($named, $part['failed'], $table);
            $this->assertNotContains('حالة النظام', $part['failed'], 'سقط مصدرٌ لا الصفُّ كلُّه');
        }
        $this->assertSame([], AttentionQueue::read($this->owner, true)['failed'], 'وإن عاد المصدرُ لم يبقَ اسمُه');
    }
}
