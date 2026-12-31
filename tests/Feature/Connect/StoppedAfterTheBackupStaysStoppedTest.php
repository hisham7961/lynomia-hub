<?php

namespace Tests\Feature\Connect;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LivesWithAnAccount;
use Tests\TestCase;

/**
 * نسخةُ الأمس تعود إلى خادمٍ أُوقف فيه اليومَ حسابُ مزوّدٍ أو مصدرٌ أو نوعٌ منه: يبقى موقوفاً ويُسمّى. وحقٌّ سُحب اليومَ لا يعود
 * معها، ولا يحلّ مفتاحُ الأمس محلَّ مفتاحٍ بُدّل لأنه تسرّب.
 */
class StoppedAfterTheBackupStaysStoppedTest extends TestCase
{
    use LivesWithAnAccount;
    use RefreshDatabase;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    private function backup(): string
    {
        $before = glob(storage_path('app/backups/hub-*')) ?: [];
        $this->artisan('hub:backup')->assertExitCode(0);

        return $this->files[] = array_values(array_diff(glob(storage_path('app/backups/hub-*')) ?: [], $before))[0];
    }

    private function import(string $file): string
    {
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $file]));

        return Artisan::output();
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function stops(): iterable
    {
        yield 'حسابٌ فُصل' => ['connect_accounts', ['state' => 'disconnected', 'state_why' => 'leaked'], 'حسابات المزوّدين'];
        yield 'حسابٌ أُوقف مؤقتاً' => ['connect_accounts', ['state' => 'paused', 'state_why' => 'by_someone'], 'حسابات المزوّدين'];
        yield 'مصدرٌ أُنهي' => ['connect_sources', ['state' => 'ended', 'live_key' => null, 'ended_at' => '2026-12-23 12:00:00', 'ended_why' => 'taken_back'], 'مصادر المزوّدين'];
        yield 'مصدرٌ مُسنَدٌ لا يُقرأ حتى يُرى' => ['connect_sources', ['held_back_at' => '2026-12-23 12:00:00', 'held_back_why' => 'not_there'], 'مصادر المزوّدين'];
        yield 'نوعٌ أُطفئ' => ['connect_streams', ['is_on' => 0, 'next_at' => null], 'ما يُقرأ من المصادر'];
    }

    /** @param  array<string, mixed>  $off */
    #[DataProvider('stops')]
    public function test_ما_اوقف_بعد_النسخة_يبقى_موقوفا_ويسمى(string $table, array $off, string $called): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead();
        $file = $this->backup();
        $id = ['connect_accounts' => $account->id, 'connect_sources' => $source->id, 'connect_streams' => $stream->id][$table];
        DB::table($table)->where('id', $id)->update($off);

        $said = $this->import($file);

        $now = (array) DB::table($table)->where('id', $id)->first();
        foreach ($off as $column => $value) $this->assertEquals($value, $now[$column], $column);
        $this->assertStringContainsString("{$called}: أُوقف بعد النسخة فبقي موقوفاً", $said);
        $this->assertStringContainsString($table === 'connect_accounts' ? $account->name : $source->name, $said);
        $this->assertStringNotContainsString('وعاد', $said);
    }

    public function test_ما_لم_يوقف_يعود_يقرأ_ولا_يقال_شيء(): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead();
        $said = $this->import($this->backup());

        $this->assertSame([ConnectAccount::ACTIVE, ConnectSource::GIVEN, true], [ConnectAccount::query()->findOrFail($account->id)->state, ConnectSource::query()->findOrFail($source->id)->state, ConnectStream::query()->findOrFail($stream->id)->is_on]);
        $this->assertStringNotContainsString('فبقي موقوفاً', $said);
    }

    /** المفتاحُ والعنوانُ والمضيفُ والمخزنُ وحدُّ الكلفة: ما على الخادم الآن هو الصحيح */
    public function test_حق_سحب_بعد_النسخة_لا_يعود_معها(): void
    {
        [$account, $source] = $this->shopThatIsRead();
        $at = ['created_at' => now(), 'updated_at' => now()];
        $of = ['company_id' => $account->company_id, 'connect_account_id' => $account->id];
        $rows = [
            'connect_hosts' => DB::table('connect_hosts')->insertGetId(['company_id' => $account->company_id, 'host' => 'erp.example.com', 'live_host' => 'erp.example.com', 'why' => 'نظامُهم', 'state' => 'approved', 'asked_by' => $this->owner->id] + $at),
            'connect_storages' => DB::table('connect_storages')->insertGetId($of + ['host' => 'files.example.com', 'state' => 'approved'] + $at),
            'connect_budgets' => DB::table('connect_budgets')->insertGetId($of + ['version' => 1, 'amount' => 500, 'currency' => 'USD', 'state' => 'approved', 'live_state' => 'approved', 'why' => 'تقارير', 'proposed_by' => $this->owner->id] + $at),
            'connect_hooks' => DB::table('connect_hooks')->insertGetId(['company_id' => $account->company_id, 'connect_source_id' => $source->id, 'live_source' => $source->id, 'door' => str_repeat('a', 64), 'ends_with' => 'aaaa', 'state' => 'open', 'made_by' => $this->owner->id] + $at),
        ];
        DB::table('connect_spendings')->insert($of + ['month' => '2026-12-01', 'currency' => 'USD', 'questions' => 1, 'amount' => 1] + $at);
        $key = ConnectSecret::query()->where('connect_account_id', $account->id)->whereNull('ended_at')->orderBy('id')->firstOrFail();
        $file = $this->backup();

        $key->update(['ended_at' => now(), 'sealed' => null, 'ended_why' => 'leaked']);
        DB::table('connect_hosts')->where('id', $rows['connect_hosts'])->update(['state' => 'taken_back', 'live_host' => null]);
        DB::table('connect_storages')->where('id', $rows['connect_storages'])->update(['state' => 'taken_back']);
        DB::table('connect_budgets')->where('id', $rows['connect_budgets'])->update(['state' => 'ended', 'live_state' => null]);
        DB::table('connect_budgets')->insert($of + ['version' => 2, 'amount' => 5, 'currency' => 'USD', 'state' => 'approved', 'live_state' => 'approved', 'why' => 'أقلّ', 'proposed_by' => $this->owner->id] + $at);
        DB::table('connect_hooks')->where('id', $rows['connect_hooks'])->update(['state' => 'closed', 'live_source' => null]);
        DB::table('connect_spendings')->update(['questions' => 9, 'amount' => 4]);
        $this->import($file);

        $now = ConnectSecret::query()->findOrFail($key->id);
        $this->assertTrue($now->ended_at !== null && $now->live_key === null && $now->sealed === null);
        foreach (['connect_hosts' => 'taken_back', 'connect_storages' => 'taken_back', 'connect_budgets' => 'ended', 'connect_hooks' => 'closed'] as $table => $state) $this->assertSame($state, DB::table($table)->where('id', $rows[$table])->value('state'), $table);
        $this->assertSame([2], DB::table('connect_budgets')->where('live_state', 'approved')->pluck('version')->map(intval(...))->all());
        $this->assertEquals(4, DB::table('connect_spendings')->value('amount'));
    }

    /** حسابٌ أُعطي متجراً آخر ومفتاحَه بعد النسخة: مفتاحُ الثاني لا يُرسَل إلى عنوان الأوّل */
    public function test_اعدادات_الحساب_تبقى_مع_مفتاحها(): void
    {
        [$account] = $this->shopThatIsRead();
        $file = $this->backup();
        DB::table('connect_accounts')->where('id', $account->id)->update(['settings' => json_encode(['shop' => 'another'])]);

        $this->import($file);

        $this->assertSame(['shop' => 'another'], ConnectAccount::query()->findOrFail($account->id)->settings);
    }

    /** خادمٌ جديد: كلُّ شيءٍ كما في النسخة */
    public function test_على_خادم_جديد_يعود_كله(): void
    {
        [$account, $source, $stream] = $this->shopThatIsRead();
        $file = $this->backup();
        foreach (['connect_streams', 'connect_secrets', 'connect_sources', 'connect_accounts', 'connect_changes', 'audits'] as $table) DB::table($table)->delete();

        $said = $this->import($file);

        $this->assertSame(ConnectAccount::ACTIVE, ConnectAccount::query()->findOrFail($account->id)->state);
        $this->assertSame(1, ConnectSecret::query()->where('connect_account_id', $account->id)->whereNotNull('live_key')->count());
        $this->assertTrue(ConnectSource::query()->whereKey($source->id)->exists() && ConnectStream::query()->whereKey($stream->id)->exists());
        $this->assertStringNotContainsString('وعاد', $said);
    }
}
