<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * ما ترسم عنه سحابة، بكلماتنا بجانب كلماتها: نوعُ الكلفة باسم الخدمة، والوحدةُ رمزاً. `service` و`unit` أين يقفان، أوّلُ
 * ما يحمل شيئاً. وحيث لا رقمَ للسطر يسمّي `of` كلَّ ما يميّزه عن جيرانه، و`@what` اختصارُه: فسطرٌ يشبه غيرَه يأخذ مكانَه
 * ومعه مبلغُه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Charge.php
 */
final readonly class Charge implements ShapesARow
{
    /**
     * @param  list<string>  $service  أسماءٌ بينها نقاطٌ لما يقف أعمق
     * @param  list<string>  $unit
     * @param  list<string>  $of
     */
    public function __construct(private array $service, private array $unit = [], private array $of = []) {}

    public function shape(string $dataset, array $told): array
    {
        $service = self::first($told, $this->service);
        $unit = self::first($told, $this->unit);
        $told['@category'] = $service === null ? 'other' : ByName::of($service);
        $told['@unit'] = $unit === null ? null : self::code($unit);

        if ($this->of !== []) {
            $told['@what'] = substr(hash('sha256', implode("\x1f", array_map(static fn (string $place): string => (string) self::first($told, [$place]), $this->of))), 0, 24);
        }

        return [$told];
    }

    public static function code(string $said): ?string
    {
        $code = trim((string) preg_replace('/[^a-z0-9_.:-]+/', '_', strtolower($said)), '_');

        return $code === '' ? null : mb_substr($code, 0, 60);
    }

    /**
     * @param  array<array-key, mixed>  $told
     * @param  list<string>  $places
     */
    private static function first(array $told, array $places): ?string
    {
        foreach ($places as $place) {
            $at = $told;

            foreach (explode('.', $place) as $name) {
                $at = is_array($at) ? $at[$name] ?? null : null;
            }

            if (is_scalar($at) && trim((string) $at) !== '') {
                return (string) $at;
            }
        }

        return null;
    }
}
