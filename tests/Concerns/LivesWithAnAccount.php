<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Life\Moves;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\ShippedManifests;
use Carbon\CarbonImmutable;

/**
 * حسابُ متجرٍ مخترعٍ وكلُّ ما قد يصير إليه. يجيب المتجرُ من ملفّاته تحت `tests/Fixtures/connect/_shape`، وكلُّ اسمٍ ومفتاحٍ
 * وعنوانٍ فيه مخترع.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Support/LivesWithAnAccount.php
 */
trait LivesWithAnAccount
{
    use ConnectWorld;
    use PlaysAProvider;

    private const NEW_KEY = 'shp_invented_second_7d2e';

    private const NOON = '2026-12-23 12:00:00';

    private function openTheLife(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::NOON, 'UTC'));
        $this->openTheWorld();
        $this->openTheWire();
    }

    /**
     * حسابٌ يُقرأ، ومعه المتجرُ الذي يسمّيه مزوّدُه، وطلباتُه تُقرأ كلَّ ساعة.
     *
     * @return array{0: ConnectAccount, 1: ConnectSource, 2: ConnectStream}
     */
    private function shopThatIsRead(?Company $company = null, ?Company $to = null, ?Manifest $manifest = null): array
    {
        $manifest ??= $this->shape('shape_shop');
        [$account, $source] = $this->connected($manifest, $company ?? $this->ours, to: $to, key: '9001');
        ConnectChange::query()->create(['company_id' => $account->company_id, 'connect_account_id' => $account->id, 'what' => 'activated', 'state_before' => ConnectAccount::TESTED, 'state_after' => ConnectAccount::ACTIVE, 'facts' => [], 'by' => $this->owner->id, 'at' => now()->subDay()]);
        $account->update(['proven_at' => now()->subDay()]);
        $source->update(['is_tax_inside' => true]);
        $stream = ConnectStream::query()->create([
            'company_id' => $source->company_id, 'connect_source_id' => $source->id, 'dataset' => 'orders', 'is_on' => true, 'every_minutes' => 60, 'on_since' => now(), 'mark_at' => now()->subHour(), 'next_at' => now()->addHour(),
        ])->refresh();

        return [$account->refresh(), $source->refresh(), $stream];
    }

    /** بجانب نسخة الحساب نسخةٌ أحدث @param  callable(array<string, mixed>): array<string, mixed>  $changed */
    private function aNewerVersion(callable $changed): Manifest
    {
        $folder = sys_get_temp_dir().'/connect-life-'.getmypid().'-'.bin2hex(random_bytes(4));
        $of = base_path('tests/Fixtures/connect/_shape');
        mkdir($folder);
        $told = ['version' => 2] + $changed(require "{$of}/shape_shop.php");
        copy("{$of}/shape_shop.php", "{$folder}/shape_shop.v1.php");
        copy("{$of}/shape_ads.php", "{$folder}/shape_ads.php");
        file_put_contents("{$folder}/shape_shop.php", '<?php return '.var_export($told, true).';');
        $this->app->instance(Manifests::class, new Manifests([new ShippedManifests($folder)]));
        $this->beforeApplicationDestroyed(static function () use ($folder): void {
            array_map(unlink(...), glob("{$folder}/*") ?: []);
            rmdir($folder);
        });

        return Manifest::of($told);
    }

    private function moves(): Moves
    {
        return app(Moves::class);
    }

    private function again(ConnectAccount $account): ConnectAccount
    {
        return ConnectAccount::query()->findOrFail($account->id);
    }

    private function lock(ConnectAccount $account): int
    {
        return $this->again($account)->lock_version;
    }

    /** @return list<string> */
    private function linesOf(ConnectAccount $account): array
    {
        return ConnectChange::query()->where('connect_account_id', $account->id)->orderBy('id')->pluck('what')->all();
    }

    /** في شركتنا، وله حقُّ الربط والنظر لا غير: لا يرى صفّاً من حقائقها */
    private function onlyConnects(): User
    {
        return $this->personWith(['v' => 1, 'connect' => 1], [$this->ours]);
    }
}
