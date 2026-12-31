<?php

namespace Tests\Feature\Review21;

use App\Support\Fabric\Authority\Authorities;
use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Authority\WhatItWouldChange;
use App\Support\Fabric\Figures\StoreSales;

/** من يُعتمد قولُه كما يقرّره المالكُ من شاشته، والرقمُ كما يخرج منها */
trait SpeaksForTheStores
{
    private function twoShops(): void
    {
        $this->shop->update(['name' => 'المتجر', 'given_at' => '2026-01-01 08:00:00']);
        $this->other->update(['name' => 'السوق', 'kind' => 'marketplace', 'given_at' => '2026-01-01 08:00:00']);
    }

    private function speaks(string $from, ?string $to, array $sources): void
    {
        [$company, $ids] = [(string) $this->ours->id, array_map(static fn ($one): string => (string) $one->id, $sources)];
        $its = $this->app->make(WhatItWouldChange::class)->of($this->owner, $company, Facts::ORDERED, $from, $to, $ids);
        $this->app->make(Authorities::class)->decide($this->owner, $company, Facts::ORDERED, $from, $to, $ids, 'المتجرُ أصلُ الطلب', $its['seen'], $its['compared']);
    }

    /** @return array{amounts: array<string, string>, orders: int, missing: list<string>} */
    private function figure(string $from, string $to): array
    {
        $told = $this->app->make(StoreSales::class)->of($this->owner, (string) $this->ours->id, $from, $to);
        $this->assertSame('told', $told['total']['state']);

        return ['amounts' => array_column($told['total']['amounts'], 'amount', 'currency'), 'orders' => $told['total']['orders'], 'missing' => $told['missing']];
    }

    private function screen(string $from, string $to): string
    {
        return $this->actingAs($this->owner)->get(route('storesales.index', ['company' => (string) $this->ours->id, 'period' => 'custom', 'from' => $from, 'to' => $to]))->assertOk()->getContent();
    }
}
