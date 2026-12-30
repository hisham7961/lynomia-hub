<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Contracts\MakesAReport;
use App\Support\Connect\Contracts\ReadsAFile;
use App\Support\Connect\Contracts\ShapesARow;
use App\Support\Connect\Contracts\SignsARequest;
use App\Support\Connect\Way\Signers;

/**
 * الأصنافُ القليلةُ لما لا يقوله بيانٌ كبيانات، بالمفتاح الذي يسمّيها به. يختار البيانُ من بينها ولا يستطيع أن يسمّي
 * صنفاً، ولا مخرجَ في أيٍّ منها.
 *
 * ما يوقّع يقف هنا لأنّ الحقَّ يمرّ به. والبقيّةُ تُربط في `ConnectServiceProvider`.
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
        'sigv4' => Signers\SigV4::class,
        'jwt_es256' => Signers\JwtEs256::class,
        'jwt_rs256' => Signers\JwtRs256::class,
        'hmac' => Signers\Hmac::class,
    ];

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
