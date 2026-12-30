<?php

namespace App\Support\Connect\Registry;

use App\Support\Connect\Manifest\Manifest;

/**
 * ما يُعرف هنا عن مزوّد: ما يستطيع أن يقول، وما يطلبه من المالك، وإلى أين ثبت وبماذا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Registry/Connector.php
 */
final readonly class Connector
{
    public const CATALOGUED = 'catalogued';

    public const BLOCKED = 'blocked_external';

    public const IMPLEMENTED = 'implemented';

    public const FIXTURE_TESTED = 'fixture_tested';

    public const SANDBOX_VERIFIED = 'sandbox_verified';

    public const LIVE_VERIFIED = 'live_verified';

    public const DEGRADED = 'degraded';

    public const RETIRED = 'retired';

    public const STATES = [self::CATALOGUED, self::BLOCKED, self::IMPLEMENTED, self::FIXTURE_TESTED, self::SANDBOX_VERIFIED, self::LIVE_VERIFIED, self::DEGRADED, self::RETIRED];

    /**
     * @param  array{en: string, ar: string}  $names
     * @param  array<string, mixed>  $evidence  ما حُسبت منه الدرجة
     * @param  array{en: string, ar: string}|null  $why  لماذا لم يُبنَ، أو لم يعد يُستعمل
     * @param  list<string>  $byFile  ما يمكن أن يدخل ملفّاً بدلاً منه
     */
    public function __construct(public string $key, public array $names, public string $area, public string $origin, public string $state, public array $evidence, public ?Manifest $manifest = null, public ?array $why = null, public array $byFile = []) {}
}
