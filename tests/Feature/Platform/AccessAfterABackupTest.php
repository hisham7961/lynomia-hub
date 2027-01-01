<?php

namespace Tests\Feature\Platform;

use App\Models\AccountRecovery;
use App\Models\Role;
use App\Models\SsoIdentity;
use App\Models\User;
use App\Support\Access\OneCompany;
use App\Support\Access\Recovery\Recoveries;
use App\Support\Access\Sso\SsoLinks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** ما تفعله استعادةُ نسخةٍ قديمة بالحساب الخارجي المربوط، وبالاسترداد المفتوح، وبراية الجمع. والمنحُ في `BackupKeepsStoppedTest`، والنطاقُ في `CompanyReachTest` */
class AccessAfterABackupTest extends TestCase
{
    private const AT = 'https://id.example.test';

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
    }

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
        rename($files[0], $kept = $this->written[] = storage_path('app/backups/access-' . Str::random(8) . '.json'));

        return $kept;
    }

    /** @param array<string, mixed> $with */
    private function import(string $file, array $with = []): string
    {
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $file] + $with));

        return Artisan::output();
    }

    private function linked(User $u, string $subject): SsoIdentity
    {
        return SsoIdentity::create(['user_id' => $u->id, 'issuer' => self::AT, 'subject_hash' => SsoIdentity::mark(self::AT, $subject)]);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function ways(): iterable
    {
        yield 'فوق ما هنا' => [[]];
        yield 'بعد إفراغ' => [['--truncate' => true]];
    }

    /** @param array<string, mixed> $with */
    #[DataProvider('ways')]
    public function test_a_link_ended_after_the_backup_stays_ended(array $with): void
    {
        $gone = $this->linked($this->viewer, 'p-1');
        $kept = $this->linked($this->owner, 'p-2');
        $file = $this->backup();
        $this->assertTrue(SsoLinks::unlink($this->viewer, $gone->id));
        $late = $this->linked($this->employee, 'p-3');

        $this->import($file, $with);

        $this->assertSame([[], [$kept->id], [$late->id]], array_map(fn (User $u) => SsoLinks::of($u)->pluck('id')->all(), [$this->viewer, $this->owner, $this->employee]));
        // وصاحبُه هناك صار لغيره بعدها: لا يعود إلى الأوّل
        $this->linked($this->viewer, 'p-1');
        $this->import($file, $with);
        $this->assertCount(1, SsoLinks::of($this->viewer));
    }

    /** خادمٌ جديدٌ ليس فيه الربطُ يأخذه من النسخة، كمفتاح المرور */
    public function test_a_new_server_takes_the_links_as_they_were(): void
    {
        $gone = $this->linked($this->viewer, 'p-1');
        SsoLinks::unlink($this->viewer, $gone->id);
        $kept = $this->linked($this->owner, 'p-2');
        $file = $this->backup();
        DB::table('sso_identities')->delete();
        $this->import($file);
        $this->assertSame([[], [$kept->id]], array_map(fn (User $u) => SsoLinks::of($u)->pluck('id')->all(), [$this->viewer, $this->owner]));
        $this->assertSame(2, SsoIdentity::query()->count());
    }

    /** @param array<string, mixed> $with */
    #[DataProvider('ways')]
    public function test_an_open_recovery_is_what_it_is_here_and_an_old_one_never_opens_again(array $with): void
    {
        $open = fn (User $u) => AccountRecovery::create(['user_id' => $u->id, 'state' => AccountRecovery::APPROVED, 'email' => $u->email, 'reason' => 'س', 'checked' => 'س',
            'secret' => 'SEKRETSEKRET', 'works_at' => now()->subMinute(), 'stands_until' => now()->addHour(), 'link_hash' => hash('sha256', str_pad($u->id, 48))]);
        // كان مفتوحاً يومها ثم أُوقف
        $was = $open($this->viewer);
        $this->viewer->forceFill(['recovering_until' => now()->addHour()])->saveQuietly();
        $file = $this->backup();
        $text = (string) file_get_contents($file);
        $this->assertStringNotContainsString((string) DB::table('account_recoveries')->where('id', $was->id)->value('link_hash'), $text);
        $this->assertStringNotContainsString('recovering_until":"', $text);
        $this->assertTrue(Recoveries::stop($was));
        // وفُتح بعدها لغيره
        $open($this->employee);
        $this->employee->forceFill(['recovering_until' => now()->addHour()])->saveQuietly();

        $this->import($file, $with);

        $this->assertNull(Recoveries::live($this->viewer));
        $this->assertFalse($this->viewer->fresh()->isRecovering());
        $this->assertNotNull(Recoveries::live($this->employee));
        $this->assertTrue($this->employee->fresh()->isRecovering());
    }

    /** الرايةُ تعود كما كانت يومها، والأقدمُ منها دورٌ يبقى كما كان قبلها: يجمع. ويُسمّى ليُراجَع */
    public function test_the_combine_flag_comes_back_as_it_was_and_is_named(): void
    {
        $two = Role::create(['name' => 'محاسبُ شركتين', 'scope' => 'all', 'flags' => ['exp' => 1], 'matrix' => ['fin' => ['v' => 1]]]);
        $old = $this->backup();
        $two->update(['flags' => ['exp' => 1, OneCompany::FLAG => 0]]);
        $new = $this->backup();
        $two->update(['flags' => ['exp' => 1, OneCompany::FLAG => 1]]);
        $this->import($new);
        $this->assertSame(0, (int) $two->fresh()->flags[OneCompany::FLAG]);
        $said = $this->import($old);
        $this->assertTrue((bool) ($two->fresh()->flags[OneCompany::FLAG] ?? true));
        $this->assertStringContainsString('راجِع الدور: «محاسبُ شركتين»', $said);
    }

    /** ونسخةٌ من قبل هذه الجداول كلِّها تُستعاد، ولا تمحو ما هنا */
    public function test_a_backup_older_than_the_tables_leaves_them(): void
    {
        $link = $this->linked($this->owner, 'p-2');
        $db = json_decode((string) file_get_contents($file = $this->backup()), true);
        foreach (['sso_identities', 'user_company_permissions'] as $t) unset($db[$t], $db['_meta']['columns'][$t]);
        file_put_contents($file, json_encode($db, JSON_UNESCAPED_UNICODE));
        $this->import($file);
        $this->assertSame([$link->id], SsoLinks::of($this->owner)->pluck('id')->all());
    }
}
