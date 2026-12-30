<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * ما استُعمل من شيءٍ يقف عند كلِّ مزوّدٍ صفّاً بأرقامٍ كثيرةٍ لكلٍّ اسمُه. وهنا كلُّ رقمٍ صفٌّ وحده وباسمٍ واحدٍ في كلِّ
 * مكان. ولنموذجٍ يقف ما قُرئ جديداً وما جاء من المخبّأ وما كُتب فيه كلٌّ وحده، فلا يُعدّ شيءٌ مرّتين.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Counted.php
 */
final readonly class Counted implements ShapesARow
{
    /**
     * @param  array<string, array{0: list<string>, 1: string}>  $measures  اسمُنا => [أين يقف، ويُجمع حيث يقف في مواضع، ووحدتُه]
     * @param  list<string>  $service  الكلماتُ التي تسمّي ما يُرسم عنه
     * @param  list<string>  $of  كلُّ ما يميّز صفّاً عن جيرانه
     */
    public function __construct(private array $measures, private array $service, private array $of) {}

    public function shape(string $dataset, array $told): array
    {
        $told['@what'] = substr(hash('sha256', implode("\x1f", array_map(static fn (string $place): string => (string) self::at($told, $place), $this->of))), 0, 24);

        if ($dataset === 'cost_lines') {
            $told['@service'] = implode(', ', array_filter(array_map(static fn (string $place): string => (string) self::at($told, $place), $this->service))) ?: 'Not told';

            return [$told];
        }

        $rows = [];

        foreach ($this->measures as $measure => [$places, $unit]) {
            $values = array_filter(array_map(static fn (string $place): mixed => self::at($told, $place), $places), static fn (mixed $value): bool => $value !== null);

            if ($values !== []) {
                $rows[] = ['@measure' => $measure, '@unit' => $unit, '@value' => count($values) === 1 ? reset($values) : (string) array_sum($values)] + $told;
            }
        }

        // صفٌّ لا يُعدّ فيه شيءٌ يمضي فيُنحّى علناً: المزوّدُ غيّر أسماءه.
        return $rows === [] ? [$told] : $rows;
    }

    /** @param  array<array-key, mixed>  $told */
    private static function at(array $told, string $place): string|int|float|null
    {
        $at = $told;

        foreach (explode('.', $place) as $name) {
            $at = is_array($at) ? $at[$name] ?? null : null;
        }

        return is_scalar($at) && ! is_bool($at) && $at !== '' ? $at : null;
    }
}
