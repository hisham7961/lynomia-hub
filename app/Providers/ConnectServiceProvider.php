<?php

namespace App\Providers;

use App\Support\Connect\Adapters\Known;
use App\Support\Connect\Contracts\AsksAProvider;
use App\Support\Connect\Contracts\FetchesWhatWasMade;
use App\Support\Connect\Contracts\KnowsTheNumbers;
use App\Support\Connect\Contracts\ReadsASource;
use App\Support\Connect\Contracts\SaysWhetherItMayCost;
use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Connect\Life\Spending;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\ShippedManifests;
use App\Support\Connect\Reading\NumbersOfParcels;
use App\Support\Connect\Reading\Reader;
use App\Support\Connect\Runs\Coverage;
use App\Support\Connect\Runs\MayRead;
use App\Support\Connect\Way\Gate;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * كيف يُسأل مصدرٌ ويُقرأ: بوّابةٌ واحدة، وقارئٌ واحد، ومن أين تأتي البيانات. ومعها ما في {@see Known}.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Providers/Enterprise/{Wire,Shops,Pay,Ship,Ads,Cloud}Provider.php
 */
class ConnectServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AsksAProvider::class, Gate::class);
        $this->app->bind(FetchesWhatWasMade::class, Gate::class);
        $this->app->bind(ReadsASource::class, Reader::class);
        $this->app->bind(KnowsTheNumbers::class, NumbersOfParcels::class);
        $this->app->bind(SaysWhetherToRead::class, MayRead::class);
        $this->app->bind(SaysWhetherItMayCost::class, Spending::class);
        $this->app->scoped(TellsHowFarASourceGoes::class, Coverage::class);
        $this->app->bind(ShippedManifests::class, static fn (): ShippedManifests => new ShippedManifests(resource_path('connect')));
        $this->app->tag(ShippedManifests::class, Manifests::TAG);
        $this->app->scoped(Manifests::class, static fn (Application $app): Manifests => new Manifests($app->tagged(Manifests::TAG)));

        Known::bind($this->app);
    }
}
