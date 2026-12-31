<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * جرافانا لا تحفظ حوادثَ بل كلَّ خطوةٍ خطاها شيءٌ تحت قاعدة: من سليمٍ إلى منذرٍ والعودة. والحادثةُ شيءٌ واحدٌ تحت قاعدةٍ
 * واحدة، من خطوة الإنذار إلى خطوةٍ رُئي فيها سليماً، فهي نفسُها مهما وقف تحت القاعدة وأينما بدأ الزمنُ المطلوب. وخطوةٌ
 * إلى «لا بيانات» أو خطأٍ لا تبدأ حادثةً ولا تنهيها: لم يكن أحدٌ يراقب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Grafana.php
 */
final class Grafana implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $things = [];

        foreach ($told as $step) {
            if (is_array($step) && is_string($step['alertUID'] ?? null) && $step['alertUID'] !== '' && is_int($step['time'] ?? null)) {
                $things[$step['alertUID']][self::thing($step)][] = $step;
            }
        }

        $all = [];

        foreach ($things as $uid => $ofRule) {
            foreach ($ofRule as $of => $steps) {
                usort($steps, static fn (array $one, array $other): int => [$one['time'], $one['id'] ?? 0] <=> [$other['time'], $other['id'] ?? 0]);
                $all = [...$all, ...self::incidents(['uid' => $uid, 'of' => $of], $steps)];
            }
        }

        return $all;
    }

    /**
     * @param  array<string, string>  $of
     * @param  list<array<string, mixed>>  $steps  لشيءٍ واحد، أو لكلِّ ما تحت القاعدة حيث لا تقول جرافانا أيّاً هو، بترتيبها
     * @return list<array<string, mixed>>
     */
    private static function incidents(array $of, array $steps): array
    {
        [$all, $open, $alerting] = [[], null, 0];

        foreach ($steps as $step) {
            $is = self::plain($step['newState'] ?? null);

            if ($is === 'alerting') {
                $open ??= $of + ['name' => Charge::code((string) ($step['alertName'] ?? '')), 'number' => implode('|', array_filter([$of['of'], (string) $step['time']])), 'began' => $step['time'], 'ended' => null, 'state' => 'open'];
                // حيث لا يُميَّز بين الأشياء فكلُّ من يترك السلامةَ واحدٌ آخرُ لا بدّ أن يعود.
                $alerting = $of['of'] !== '' ? 1 : $alerting + (in_array(self::plain($step['prevState'] ?? null), ['normal', 'pending'], true) || $alerting === 0 ? 1 : 0);
            } elseif ($open !== null && $is === 'normal' && --$alerting === 0) {
                $all[] = ['ended' => $step['time'], 'state' => 'closed'] + $open;
                $open = null;
            } elseif ($open !== null && $of['of'] !== '' && str_starts_with((string) $is, 'normal ')) {
                // سُمّي سليماً لأنّ الشيءَ أو قاعدتَه لم يعودا. وهل عاد سليماً لم يره أحد.
                $all[] = ['state' => 'unknown'] + $open;
                $open = null;
            }
        }

        return $open === null ? $all : [...$all, $open];
    }

    /** أيُّ الأشياء تحت القاعدة كان، ببصمة الوسوم التي في جملة الخطوة. والوسومُ نفسُها لا تُحفظ. */
    private static function thing(array $step): string
    {
        [$text, $name] = [is_string($step['text'] ?? null) ? $step['text'] : '', (string) ($step['alertName'] ?? '')];
        $text = $name !== '' && str_starts_with($text, $name) ? substr($text, strlen($name)) : $text;

        return preg_match('/^\s*\{(.*)\}(?:\s+-\s|\s*$)/s', $text, $labels) === 1 ? substr(hash('sha256', $labels[1]), 0, 12) : '';
    }

    /** `Normal`، `Alerting`؛ وبسببٍ خلفها، `Alerting (NoData)`، ليست أيّاً منهما. */
    private static function plain(mixed $state): ?string
    {
        return is_string($state) ? strtolower(trim($state)) : null;
    }
}
