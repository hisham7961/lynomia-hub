<?php

namespace Tests\Feature\Review217;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** ما يرسله الجوال فعلاً: PATCH بالقيمة المقروءة نفسها بصيغة Dart (ثلاث خانات و«Z») */
class DtPatchTest extends TestCase
{
    use InteractsWithMobileAuth;

    public function test_patch_with_the_value_just_read_keeps_the_time(): void
    {
        $this->seedCore();
        $h = ['Authorization' => 'Bearer ' . $this->mobileLogin($this->owner)['access_token']];
        $out = [];
        foreach ([['incidents', 'startedAt', 'started_at', ['title' => 'عطل']], ['meetings', 'dt', 'dt', ['title' => 'اجتماع']]] as [$mk, $key, $col, $x]) {
            $id = (string) Str::uuid();
            DB::table(hub_mod($mk)['table'])->insert(['id' => $id, $col => '2026-03-04 01:15:00', 'version' => 1, 'created_at' => now(), 'updated_at' => now()] + $x);
            $d = $this->getJson("/api/mobile/v1/{$mk}/{$id}", $h)->assertOk()->json('data');
            if (! isset($d[$key])) { $out[] = "$mk: المفتاح غائب"; continue; }
            $dart = \Illuminate\Support\Carbon::parse($d[$key])->utc()->format('Y-m-d\TH:i:s.v\Z');
            $s = $this->patchJson("/api/mobile/v1/{$mk}/{$id}", [$key => $dart], $h + ['If-Match' => '"1"'])->status();
            $now = (string) DB::table(hub_mod($mk)['table'])->where('id', $id)->value($col);
            if ($now !== '2026-03-04 01:15:00') $out[] = "$mk ($s): read {$d[$key]} sent $dart stored $now";
        }
        $this->assertSame([], $out);
    }
}
