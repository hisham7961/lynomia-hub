<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Contracts\MakesAReport;
use App\Support\Connect\Contracts\ReadsAFile;
use App\Support\Connect\Contracts\ShapesARow;
use App\Support\Connect\Contracts\SignsARequest;
use App\Support\Connect\Way\Signers\Hmac;
use App\Support\Connect\Way\Signers\JwtEs256;
use App\Support\Connect\Way\Signers\JwtRs256;
use App\Support\Connect\Way\Signers\SigV4;
use Illuminate\Contracts\Foundation\Application;

/**
 * الأصنافُ القليلةُ لما لا يقوله بيانٌ كبيانات، بالمفتاح الذي يسمّيها به. يختار البيانُ من بينها ولا يستطيع أن يسمّي
 * صنفاً، ولا مخرجَ في أيٍّ منها.
 *
 * ما يوقّع يُسمّى هنا بصنفه لأنّ الحقَّ يمرّ به. والبقيّةُ تُربط بمفاتيحها ({@see self::bind()}).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Known.php
 */
final class Known
{
    /** يتبعه المفتاح: صنفٌ {@see MakesAReport}. */
    public const REPORT = 'connect.report.';

    /** يتبعه المفتاح: صنفٌ {@see ReadsAFile}. */
    public const FORMAT = 'connect.format.';

    /** يتبعه المفتاح: صنفٌ {@see ShapesARow}. */
    public const SHAPE = 'connect.shape.';

    /** @var array<string, class-string<SignsARequest>> */
    private const SIGNERS = [
        'sigv4' => SigV4::class,
        'jwt_es256' => JwtEs256::class,
        'jwt_rs256' => JwtRs256::class,
        'hmac' => Hmac::class,
    ];

    /** ما يقوله مزوّدٌ في أماكنَ عدّةٍ عن شيءٍ واحد */
    private const SHAPES = [
        'woocommerce_order' => WooCommerceOrder::class, 'amazon_seller' => AmazonSeller::class, 'noon_order' => NoonOrder::class,
        'magento_order' => MagentoOrder::class, 'shopify_payout' => ShopifyPayout::class, 'trendyol_seller' => TrendyolSeller::class,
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

    /** مرّةً واحدةً عند إقلاع التطبيق */
    public static function bind(Application $app): void
    {
        foreach (self::SHAPES as $key => $shape) $app->bind(self::SHAPE.$key, $shape);
        foreach (self::ONE_OF_EACH as $key => $list) $app->bind(self::SHAPE.$key, static fn (): OneOfEach => new OneOfEach($list));
        foreach (self::HOLDINGS as $key => $kinds) $app->bind(self::SHAPE.$key, static fn (): Shapes\Holdings => new Shapes\Holdings($kinds));
        foreach (self::CHARGES as $key => $how) $app->bind(self::SHAPE.$key, static fn (): Shapes\Charge => new Shapes\Charge(...$how));
        // أسماءُ المزوّدين بياناتٌ: في `resources` لا في الشيفرة
        foreach (require resource_path('data/connect_counted.php') as $key => $how) $app->bind(self::SHAPE.$key, static fn (): Shapes\Counted => new Shapes\Counted(...$how));
    }

    public static function signs(mixed $key): bool
    {
        return is_string($key) && isset(self::SIGNERS[$key]);
    }

    /** هل يوجد صنفٌ كهذا لمفتاحٍ من بيان. */
    public static function has(string $of, mixed $key): bool
    {
        return is_string($key) && preg_match('/^[a-z][a-z0-9_]{0,38}$/D', $key) === 1 && app()->bound($of.$key);
    }

    public static function signer(string $key): SignsARequest
    {
        return app(self::SIGNERS[$key]);
    }

    public static function report(string $key): MakesAReport
    {
        return app(self::REPORT.$key);
    }

    public static function format(string $key): ReadsAFile
    {
        return app(self::FORMAT.$key);
    }

    public static function shape(string $key): ShapesARow
    {
        return app(self::SHAPE.$key);
    }
}
