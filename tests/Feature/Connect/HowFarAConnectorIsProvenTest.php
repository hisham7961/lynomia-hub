<?php

namespace Tests\Feature\Connect;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectEvidence;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\ShippedManifests;
use App\Support\Connect\Registry\Connector;
use App\Support\Connect\Registry\Connectors;
use App\Support\Fabric\Datasets\Datasets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\TestCase;

/**
 * المصنوعُ وحسابُ التجربة والحسابُ الحقيقيّ ليست كلمةً واحدةً أبداً، ولا يكتب أحدٌ واحدةً منها بيده.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/HowFarAConnectorIsProvenTest.php
 */
class HowFarAConnectorIsProvenTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheWorld();
        $this->openTheWire();
    }

    #[Test]
    public function the_state_follows_the_evidence_and_begins_anew_with_another_manifest(): void
    {
        $shop = $this->shape('shape_shop');
        [$account] = $this->connected($shop, $this->ours);
        self::assertSame(Connector::IMPLEMENTED, $this->stateNow());

        $seen = fn (string $kind, string $digest): ConnectEvidence => ConnectEvidence::query()->create(['company_id' => $this->ours->id, 'connect_account_id' => $account->id, 'provider' => $shop->key, 'manifest_version' => 1, 'manifest_digest' => $digest, 'kind' => $kind, 'dataset' => 'orders', 'rows' => 12, 'seen_at' => now(), 'confirmed_by' => $this->owner->id]);
        $seen(ConnectEvidence::LIVE, str_repeat('0', 64));
        self::assertSame(Connector::IMPLEMENTED, $this->stateNow());
        $seen(ConnectEvidence::SANDBOX, $shop->digest());
        self::assertSame(Connector::SANDBOX_VERIFIED, $this->stateNow());
        $seen(ConnectEvidence::LIVE, $shop->digest());
        self::assertSame(Connector::LIVE_VERIFIED, $this->stateNow());

        self::assertSame(Connector::IMPLEMENTED, app(Connectors::class)->all([(string) $this->theirs->id])['shape_shop']->state);

        foreach ([Refused::AUTHORITY_ENDED => Connector::LIVE_VERIFIED, Refused::THEIR_FAULT => Connector::LIVE_VERIFIED, Refused::NOT_AN_ANSWER => Connector::DEGRADED] as $why => $state) {
            ConnectAccount::query()->whereKey($account->id)->update(['failing_since' => now(), 'failing_why' => $why]);
            self::assertSame($state, $this->stateNow(), $why);
        }

        $this->connected($shop, $this->ours);
        self::assertSame(Connector::LIVE_VERIFIED, $this->stateNow(), 'one account of two still reads');
    }

    #[Test]
    public function what_comes_with_the_platform_is_whole(): void
    {
        $shipped = new ShippedManifests(resource_path('connect'));

        foreach ($shipped->all() as $told) {
            self::assertSame([], ManifestCheck::problems($told), (string) ($told['key'] ?? '?'));
            self::assertStringStartsNotWith('shape_', $told['key']);
        }

        self::assertSame(count($shipped->all()), count((new Manifests([$shipped]))->all()));
        self::assertNull($shipped->find('../../config/app', null, 'x'));

        foreach (ShippedManifests::NO_CONNECTOR as $file) {
            self::assertNull($shipped->find($file, null, 'x'));
        }

        self::assertNull($shipped->find('nobody', 1, 'x'));
    }

    private function stateNow(): string
    {
        return app(Connectors::class)->all([(string) $this->ours->id])['shape_shop']->state;
    }
}
