<?php

namespace Tests\Feature\Review20;

use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مراجعةٌ مستقلّة للدفعة ٢٠ — **نصٌّ كتبه إنسانٌ يعود من النسخة غيرَ ما كتب** حين يكون شكلُه JSON:
 * `HubBackup` يفكّ كلَّ نصٍّ أوّلُه `[` أو `{` ولو كان ملاحظةً، والاستعادةُ تعيد ترميزَه بلا أسطره ولا كسوره.
 *
 * عيبٌ قائم، ويفشل حتى يُصلَح.
 */
class BackupTextTest extends TestCase
{
    public function test_ملاحظة_نصها_json_تعود_بغير_ما_كتب(): void
    {
        $this->seedCore();
        $note = "{\n  \"timeout\": 1.0,\n  \"headers\": {}\n}";
        $t = Task::create(['title' => 'ضبطُ الخادم', 'status' => 'جديدة', 'description' => $note]);

        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $kept = storage_path('app/backups/r20-' . Str::random(8) . '.json');
        rename($files[0], $kept);
        try {
            $this->artisan('hub:import', ['file' => $kept])->assertExitCode(0);
        } finally {
            @unlink($kept);
        }

        $this->assertSame($note, (string) DB::table('tasks')->where('id', $t->id)->value('description'));
    }
}
