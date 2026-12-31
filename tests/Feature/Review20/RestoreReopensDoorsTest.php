<?php

namespace Tests\Feature\Review20;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مراجعةٌ مستقلّة للدفعة ٢٠ — **استعادةُ نسخةٍ تعيد فتحَ ما أُغلق بعدها، ولا تقوله**.
 *
 * الأمرُ يسمّي الحسابَ الذي كان موقوفاً وعاد نشطاً، ولا يسمّي مفتاحَ API أُبطل لأنه تسرّب، ولا جلسةَ هاتفٍ ضاع
 * فأُنهيت. كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح.
 */
class RestoreReopensDoorsTest extends TestCase
{
    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $f) @unlink($f);
        parent::tearDown();
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $kept = $this->written[] = storage_path('app/backups/r20-' . Str::random(8) . '.json');
        rename($files[0], $kept);

        return $kept;
    }

    public function test_مفتاح_ابطل_بعد_النسخة_يعود_يعمل_ولا_يقال(): void
    {
        $this->seedCore();
        $token = $this->apiToken($this->owner);
        $get = function () use ($token) {
            app('auth')->forgetGuards();

            return $this->withToken($token)->getJson('/api/v1/projects')->status();
        };
        $this->assertSame(200, $get());
        $file = $this->backup();

        $id = (string) DB::table('api_tokens')->value('id');
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->actingAs($this->owner)->post('/admin/security/tokens/' . $id . '/revoke')->assertSessionHas('ok');
        $this->assertNotNull(DB::table('api_tokens')->where('id', $id)->value('revoked_at'), 'أُبطل');
        $this->flushSession();
        $this->assertSame(401, $get());

        Artisan::call('hub:import', ['file' => $file]);
        $said = Artisan::output();
        $this->assertTrue($get() === 401 || str_contains($said, 'مفتاح API') || str_contains($said, 'مفاتيح'), 'مفتاحٌ أُبطل عاد يعمل، والأمرُ لم يذكره');
    }

    /** كلمةُ مرورٍ بُدّلت بعد النسخة لأنها عُرفت: تعود القديمةُ، ولا سطرَ في المخرَج يسمّي الحساب */
    public function test_كلمة_مرور_بدلت_بعد_النسخة_تعود_ولا_يقال(): void
    {
        $this->seedCore();
        $file = $this->backup();
        $this->employee->update(['password' => 'Brand-new-2027!', 'password_changed_at' => now()]);

        Artisan::call('hub:import', ['file' => $file]);
        $said = Artisan::output();
        $back = \Illuminate\Support\Facades\Hash::check('Secret!2026x', (string) DB::table('users')->where('id', $this->employee->id)->value('password'));
        $this->assertTrue(! $back || str_contains($said, $this->employee->name), 'كلمةُ المرور القديمة عادت تفتح الحساب، والأمرُ لم يسمِّه');
    }
}
