<?php

namespace App\Providers;

use App\Support\Connect\Adapters;
use App\Support\Connect\Adapters\Known;
use App\Support\Connect\Adapters\OneOfEach;
use App\Support\Connect\Adapters\Shapes;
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
 * كيف يُسأل مصدرٌ ويُقرأ: بوّابةٌ واحدة، وقارئٌ واحد، ومن أين تأتي البيانات. ومعها الأصنافُ القليلةُ لما لا يقوله بيانٌ
 * كبيانات، بالمفتاح الذي يسمّيها به.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Providers/Enterprise/{Wire,Shops,Pay,Ship,Ads,Cloud}Provider.php
 */
class ConnectServiceProvider extends ServiceProvider
{
    /** ما يقوله مزوّدٌ في أماكنَ عدّةٍ عن شيءٍ واحد */
    private const SHAPES = [
        'woocommerce_order' => Adapters\WooCommerceOrder::class, 'amazon_seller' => Adapters\AmazonSeller::class, 'noon_order' => Adapters\NoonOrder::class,
        'magento_order' => Adapters\MagentoOrder::class, 'shopify_payout' => Adapters\ShopifyPayout::class, 'trendyol_seller' => Adapters\TrendyolSeller::class,
        'stripe' => Shapes\Stripe::class, 'paypal' => Shapes\PayPal::class, 'myfatoorah' => Shapes\MyFatoorah::class, 'tabby' => Shapes\Tabby::class, 'tamara' => Shapes\Tamara::class,
        'fedex' => Shapes\FedEx::class, 'dhl' => Shapes\Dhl::class, 'ups' => Shapes\Ups::class, 'logestechs' => Shapes\LogesTechs::class,
        'meta_creative' => Shapes\MetaCreative::class, 'google_ads' => Shapes\GoogleAds::class, 'snapchat_ads' => Shapes\SnapchatAds::class, 'microsoft_ads' => Shapes\MicrosoftAds::class,
        'amazon_ads' => Shapes\AmazonAds::class, 'ga4' => Shapes\GoogleAnalytics::class, 'search_console' => Shapes\SearchConsole::class, 'apple_ads' => Shapes\AppleAds::class,
        'github' => Shapes\GitHub::class, 'aws' => Shapes\Aws::class, 'hetzner' => Shapes\Hetzner::class, 'digitalocean' => Shapes\DigitalOcean::class, 'google_cloud' => Shapes\GoogleCloud::class,
        'azure' => Shapes\Azure::class, 'litellm' => Shapes\LiteLlm::class, 'app_store_connect' => Shapes\AppSales::class, 'stripe_billing' => Shapes\StripeBilling::class,
        'grafana' => Shapes\Grafana::class, 'own_telemetry' => Shapes\Prometheus::class,
    ];

    /** صفٌّ لكلِّ واحدٍ في قائمةٍ داخل ما جاء */
    private const ONE_OF_EACH = ['zid_refunds' => '@refunds', 'shopify_refunds' => '@refunds', 'bigcommerce_refunds' => '@refunds', 'bigcommerce_variants' => 'variants'];

    /** أين يقول حسابٌ أنواعَ رصيده جنباً إلى جنب */
    private const HOLDINGS = [
        'wise' => ['available' => 'amount', 'booked' => 'cashAmount', 'reserved' => 'reservedAmount'],
        'mercury' => ['available' => 'availableBalance', 'booked' => 'currentBalance'],
    ];

    /** أين تسمّي سحابةٌ الخدمةَ التي تحاسب عليها، ووحدتَها، وكلَّ ما يميّز سطراً عن آخر */
    private const CHARGES = [
        'cloudflare' => [['ServiceFamilyName', 'ServiceName'], ['ConsumedUnit', 'PricingUnit'], ['ServiceName', 'ConsumedUnit', 'PricingUnit', 'ChargeDescription', 'SubscriptionId', 'ZoneId']],
    ];

    /** ما يعدّه مزوّدٌ وأين يقف، وما يسمّي المبلغ، وكلُّ ما يميّز صفّاً عن آخر */
    private const COUNTED = [
        'google_play' => [
            [
                'installs' => [['Daily Device Installs'], 'devices'], 'removals' => [['Daily Device Uninstalls'], 'devices'], 'updates' => [['Daily Device Upgrades'], 'devices'],
                'crashes' => [['Daily Crashes'], 'crashes'], 'not_answering' => [['Daily ANRs'], 'crashes'],
            ],
            [], ['Package Name', 'Country', 'App Version Code'],
        ],
        'openai' => [
            [
                'tokens_in' => [['input_uncached_tokens'], 'tokens'], 'cache_read_tokens' => [['input_cached_tokens'], 'tokens'], 'cache_write_tokens' => [['input_cache_write_tokens'], 'tokens'], 'tokens_out' => [['output_tokens'], 'tokens'],
                'images' => [['images'], 'images'], 'spoken_characters' => [['characters'], 'characters'], 'heard_seconds' => [['seconds'], 'seconds'], 'calls' => [['num_model_requests'], 'requests'],
            ],
            ['line_item'], ['object', 'line_item', 'project_id', 'model'],
        ],
        'openai_embeddings' => [['embedded_tokens' => [['input_tokens'], 'tokens'], 'calls' => [['num_model_requests'], 'requests']], [], ['object', 'project_id', 'model']],
        'anthropic' => [
            [
                'tokens_in' => [['usage.uncached_input_tokens'], 'tokens'], 'cache_read_tokens' => [['usage.cache_read_input_tokens'], 'tokens'],
                'cache_write_tokens' => [['usage.cache_creation.ephemeral_1h_input_tokens', 'usage.cache_creation.ephemeral_5m_input_tokens'], 'tokens'],
                'tokens_out' => [['usage.output_tokens'], 'tokens'], 'web_searches' => [['usage.server_tool_use.web_search_requests'], 'requests'], 'calls' => [['usage.requests'], 'requests'],
            ],
            ['group.model', 'group.cost_type', 'group.token_type'], ['group.product', 'group.model', 'group.cost_type', 'group.token_type'],
        ],
    ];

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

        foreach (self::SHAPES as $key => $shape) $this->app->bind(Known::SHAPE.$key, $shape);
        foreach (self::ONE_OF_EACH as $key => $list) $this->app->bind(Known::SHAPE.$key, static fn (): OneOfEach => new OneOfEach($list));
        foreach (self::HOLDINGS as $key => $kinds) $this->app->bind(Known::SHAPE.$key, static fn (): Shapes\Holdings => new Shapes\Holdings($kinds));
        foreach (self::CHARGES as $key => $how) $this->app->bind(Known::SHAPE.$key, static fn (): Shapes\Charge => new Shapes\Charge(...$how));
        foreach (self::COUNTED as $key => $how) $this->app->bind(Known::SHAPE.$key, static fn (): Shapes\Counted => new Shapes\Counted(...$how));
    }
}
