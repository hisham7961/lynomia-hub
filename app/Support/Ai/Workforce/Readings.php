<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiRunStep;
use App\Support\Platform\BusinessDate;
use Illuminate\Support\Collection;

/** **ما قرأته الجولةُ حالاً لا نصّاً:** أهي قراءةُ اليوم، وأتغيّرت الحال، وإلى أيِّ يومٍ أرقامُها */
final class Readings
{
    /** يزيد كلَّ يومٍ بمرور الوقت وحدَه، فلا يدلّ على حالٍ تغيّرت */
    private const AGES = ['silent_days', 'days_late', 'days_left'];

    /** @param Collection<int, AiRunStep> $steps @return Collection<int, AiRunStep> */
    private static function done(Collection $steps): Collection
    {
        return $steps->where('kind', 'read')->where('state', 'done')->filter(fn (AiRunStep $s) => $s->result['ok'] ?? false)->values();
    }

    /** أفيها ما قُرئ في يومٍ سابق؟ @param Collection<int, AiRunStep> $steps */
    public static function old(Collection $steps): bool
    {
        $today = BusinessDate::today();

        return self::done($steps)->contains(fn (AiRunStep $s) => (string) BusinessDate::of($s->done_at) < $today);
    }

    /** بصمةُ الأرقام نفسِها بلا تواريخَ ولا أعمار @param Collection<int, AiRunStep> $steps */
    public static function digest(Collection $steps): string
    {
        return self::seal(self::done($steps)->map(fn (AiRunStep $s) => [$s->skill, self::rows($s, fn (string $v, string $k) => ! in_array($k, self::AGES, true)),
            array_map(fn ($m) => [$m['label'] ?? '', $m['value'] ?? null], (array) ($s->result['measured'] ?? []))])->all());
    }

    /** بصمةُ الحال التي يُقترح لها شيء: مَن وما وُصف به، لا كم @param Collection<int, AiRunStep> $steps */
    public static function state(string $deploymentId, Collection $steps): string
    {
        return $deploymentId . ':' . self::seal(self::done($steps)->map(fn (AiRunStep $s) => [$s->skill, self::rows($s, fn (string $v) => ! is_numeric($v))])->all());
    }

    /** @param \Closure(string, string): bool $keep @return list<string> */
    private static function rows(AiRunStep $s, \Closure $keep): array
    {
        $out = [];
        foreach ((array) ($s->result['rows'] ?? []) as $row) {
            $r = array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', (array) $row), fn (string $v, $k) => $v !== '' && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) !== 1 && $keep($v, (string) $k), ARRAY_FILTER_USE_BOTH);
            ksort($r);
            $out[] = (string) json_encode($r, JSON_UNESCAPED_UNICODE);
        }
        sort($out);

        return $out;
    }

    private static function seal(mixed $x): string
    {
        return hash('sha256', (string) json_encode($x, JSON_UNESCAPED_UNICODE));
    }

    /** أقدمُ يومٍ تنتهي عنده أرقامُها، ولا يتجاوز يومَ قراءتها @param Collection<int, AiRunStep> $steps */
    public static function until(Collection $steps): ?string
    {
        $days = [];
        foreach (self::done($steps) as $s) {
            $days[] = (string) BusinessDate::of($s->done_at);
            foreach ((array) ($s->result['measured'] ?? []) as $m) if (preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($m['as_of'] ?? ''), $d) === 1) $days[] = $d[0];
        }

        return $days === [] ? null : min($days);
    }
}
