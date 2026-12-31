<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * بروميثيوس يجيب برقمٍ لكلِّ شيءٍ مراقَبٍ ولكلِّ سؤال. وهنا ما رُوقب من شيءٍ في يومٍ وكم منه سليمٌ يقفان في صفٍّ واحد.
 * وما بينهما توقّف، وما لم يراقبه أحدٌ ليس في أيٍّ منهما. واثنان يراقبان شيئاً باسمٍ واحدٍ اثنان.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Prometheus.php
 */
final class Prometheus implements ShapesARow
{
    /** السؤالُ ينظر مرّةً في الدقيقة. */
    private const STEP = 60;

    public function shape(string $dataset, array $told): array
    {
        $all = [];

        foreach ((array) ($told['result'] ?? []) as $one) {
            [$job, $instance, $what] = [$one['metric']['job'] ?? null, $one['metric']['instance'] ?? '', $one['metric']['told'] ?? null];

            if (! is_string($job) || ! in_array($what, ['watched', 'up'], true) || ! is_numeric($one['value'][0] ?? null)) {
                $all[] = ['service' => null];

                continue;
            }

            [$monitor, $project] = [$one['metric']['monitor_name'] ?? '', $one['metric']['project'] ?? null];
            $of = json_encode([$job, $instance, $monitor, $project]);
            $all[$of] = [$what => self::whole($one['value'][1] ?? null)] + ($all[$of] ?? []) + [
                'service' => self::named($job, $monitor, self::bare((string) $instance), $project), 'name' => self::named($job, $monitor === '' ? self::bare((string) $instance) : $monitor), 'project' => $project, 'at' => (string) (int) $one['value'][0],
            ];
        }

        $names = array_count_values(array_column($all, 'name'));
        $numbers = array_count_values(array_filter(array_column($all, 'service')));

        return array_values(array_map(static function (array $one) use ($names, $numbers): array {
            // لا يميّزهما إلا ما لا يُحفظ من عنوان. فلا يؤخذ أحدُهما عن الآخر، ويُنحّى كلاهما.
            if ($one['service'] === null || $numbers[$one['service']] > 1) {
                return ['service' => null];
            }

            $one['name'] = $names[$one['name']] > 1 ? $one['service'] : $one['name'];
            [$watched, $up] = [$one['watched'] ?? null, $one['up'] ?? null];

            return $watched === null || $up === null || $up > $watched ? $one : [
                'checks' => $watched, 'failed' => $watched - $up, 'watched_seconds' => $watched * self::STEP, 'up_seconds' => $up * self::STEP, 'down_seconds' => ($watched - $up) * self::STEP,
            ] + $one;
        }, $all));
    }

    private static function named(mixed ...$parts): string
    {
        return implode(' ', array_filter($parts, static fn (mixed $one): bool => is_string($one) && $one !== ''));
    }

    /** قد يحمل عنوانٌ اسماً أو كلمةَ مرورٍ أو مفتاحاً: ما قبل المضيف وما بعد علامة السؤال لا يُحفظ. */
    private static function bare(string $instance): string
    {
        [$address, $asked] = explode('?', $instance, 2) + [1 => null];

        return preg_replace('~^([a-z][a-z0-9+.-]*://)?[^/@]*@~i', '$1', $address).($asked === null ? '' : '?'.substr(hash('sha256', $asked), 0, 6));
    }

    private static function whole(mixed $given): ?int
    {
        try {
            return Amounts::number($given)->toScale(0, RoundingMode::HalfUp)->toInt();
        } catch (MathException) {
            return null;
        }
    }
}
