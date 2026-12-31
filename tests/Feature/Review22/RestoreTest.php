<?php

namespace Tests\Feature\Review22;

use App\Models\Connect\ConnectSecret;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\SourceDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LivesWithAnAccount;
use Tests\TestCase;

/**
 * «استرجع نسخةَ الأمس» على قاعدةٍ فيها بيانات. جداولُ الموصلات وما قرأته تُكتب بمعرّفاتها وفيها فريدٌ آخر (`live_key`،
 * `live_source`…) يحمله اليومَ صفٌّ لم يكن في النسخة، والاستعادةُ كلُّها معاملةٌ واحدة.
 */
class RestoreTest extends TestCase
{
    use LivesWithAnAccount;
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
    }

    protected function tearDown(): void
    {
        isset($this->file) && @unlink($this->file);
        parent::tearDown();
    }

    private function backedUp(): void
    {
        $before = glob(storage_path('app/backups/hub-*')) ?: [];
        $this->artisan('hub:backup')->assertExitCode(0);
        $this->file = array_values(array_diff(glob(storage_path('app/backups/hub-*')) ?: [], $before))[0];
        // شاهد: قبل أن يتغيّر شيءٌ تُستعاد
        $this->artisan('hub:import', ['file' => $this->file])->assertExitCode(0);
    }

    private function restored(): void
    {
        DB::table('companies')->where('id', $this->ours->id)->update(['name_ar' => 'اسمٌ كُتب بعد النسخة']);

        try {
            $this->artisan('hub:import', ['file' => $this->file])->assertExitCode(0);
        } catch (\Illuminate\Database\QueryException $e) {
            $this->fail('لم يُستعد شيءٌ من النسخة كلِّها: '.mb_substr($e->getMessage(), 0, 160));
        }
        $this->assertNotSame('اسمٌ كُتب بعد النسخة', DB::table('companies')->where('id', $this->ours->id)->value('name_ar'));
    }

    /** أكثرُ الثلاثة وقوعاً: حالةُ الطلب صفٌّ جديدٌ في `fabric_records`، و`live_key` ينتقل إليه من الذي في النسخة */
    public function test_نسخة_الامس_لا_يستعاد_منها_شيء_ان_تغيرت_حالة_طلب_واحد_بعدها(): void
    {
        [, $source] = $this->shopThatIsRead();
        $order = static fn (string $at, string $state): array => ['key' => '1', 'seen_at' => $at, 'state' => $state, 'placed_at' => '2026-12-20T10:00:00Z', 'currency' => 'KWD', 'total' => '5'];
        $this->assertSame([], $this->takeIn($source, 'orders', [$order('2026-12-20T10:00:00Z', 'placed')])->refused);
        $this->backedUp();
        $this->assertSame([], $this->takeIn($source, 'orders', [$order('2026-12-21T10:00:00Z', 'shipped')])->refused);
        $this->restored();
        $this->assertSame('placed', DB::table('fabric_orders')->where('connect_source_id', $source->id)->value('state'));
    }

    public function test_نسخة_الامس_لا_يستعاد_منها_شيء_ان_بدل_مفتاح_موصل_بعدها(): void
    {
        [$account] = $this->shopThatIsRead();
        $this->backedUp();
        app(AccountDesk::class)->giveSecrets($account, ['token' => self::NEW_KEY], null, $this->lock($account), $this->owner);
        $this->restored();
        $this->assertSame(1, ConnectSecret::query()->where('connect_account_id', $account->id)->whereNull('ended_at')->count());
    }

    public function test_نسخة_الامس_لا_يستعاد_منها_شيء_ان_اسند_مصدر_الى_شركة_اخرى_بعدها(): void
    {
        [, $source] = $this->shopThatIsRead();
        $this->backedUp();
        app(SourceDesk::class)->give($source, (string) $this->ownBooks->id, 'Asia/Kuwait', 'KWD', $this->owner);
        $this->restored();
    }
}
