<?php

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;

/**
 * لحظةٌ تُكتب بتوقيت التطبيق كما تُكتب بقيّةُ أعمدته، من أيِّ توقيتٍ جاءت.
 *
 * `immutable_datetime` يكتب اللحظةَ بتوقيتها هي بلا تحويل: لحظةٌ من مزوّدٍ بتوقيت UTC تُحفظ متأخّرةً ثلاثَ ساعات.
 *
 * @implements CastsAttributes<CarbonImmutable, mixed>
 */
final class Moment implements CastsAttributes
{
    public function get($model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value, config('app.timezone'));
    }

    public function set($model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : self::of($value);
    }

    /** ما يُقارَن به في استعلام: الربطُ أيضاً يكتب اللحظةَ بتوقيتها */
    public static function of(DateTimeInterface|string $value): string
    {
        return CarbonImmutable::parse($value, config('app.timezone'))->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
