<?php

namespace App\Support\Connect\Files\Bank;

use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * كشوفُ حسابٍ واحدٍ مجتمعةً: أيُّ أيّامٍ قيل كلُّ ما فيها.
 *
 * - **الكشفُ الطويلُ أوراق**، في ملفٍّ واحدٍ أو كلٌّ في ملفّ، تبدأ كلٌّ منها بما انتهت به التي قبلها. فتُقال أيّامُه حيث جاءت كلُّها،
 *   ولا تُقال بورقةٍ منها.
 * - **وما بين كشفين** لم يقع فيه شيءٌ حيث يبدأ الثاني بالرصيد الذي انتهى به الأوّل وبينهما أيّامٌ قليلة: من البنوك من يؤرّخ ذلك الرصيدَ
 *   بيوم الكشف نفسِه، ومن لا يُصدر كشفاً ليوم عطلة.
 *
 * ليس في الأصل: كان يعدّ ما بين أوّل حركةٍ وآخرها كاملاً (backend/app/Domain/Connect/Runs/Coverage.php)، وكلَّ ورقةٍ كشفاً.
 *
 * @phpstan-type Statement array{from: string, to: string, is_read: bool, made_at: ?string, opens: ?string, closes: ?string, currency: ?string}
 */
final class OneAfterAnother
{
    /** أطولُ ما لا يُصدر فيه بنكٌ كشفاً: عطلةُ عيدٍ وما حولها */
    private const MOST_DAYS_BETWEEN = 10;

    /**
     * كلُّ كشفٍ بأوراقه التي جاءت، وأيّامُه.
     *
     * @param  list<array<string, mixed>>  $all  ما تقوله كلُّ ورقةٍ عن نفسها ({@see Section::told()})، ومعه `is_read`: أقُرئ كلُّ سطرٍ منها
     * @return list<Statement> بترتيب أيّامها، ولا يُذكر ما لا يسمّي يوماً. و`is_read` حيث جاءت أوراقُه كلُّها وقُرئت
     */
    public static function statements(array $all): array
    {
        // ورقةٌ جاءت مرّتين تكفي منهما التي قُرئت كلُّها
        usort($all, static fn (array $one, array $other): int => $other['is_read'] <=> $one['is_read']);
        $later = [];
        foreach ($all as $at => $one) {
            if ($one['is_first']) continue;
            foreach ([self::byBalance($one['opening'], $one['currency']), self::byPage($one, 0)] as $mark) if ($mark !== null) $later[$mark][] = $at;
        }

        [$told, $met] = [[], []];
        foreach ($all as $at => $one) {
            if (! $one['is_first']) continue;
            [$last, $isRead, $its] = [$one, $one['is_read'], [$at => true]];
            while (! $last['is_whole'] && ($next = self::next($last, $all, $later, $its)) !== null) {
                [$last, $its[$next]] = [$all[$next], true];
                $isRead = $isRead && $last['is_read'];
            }
            $met += $its;
            $told[] = self::statement($one, $last, $isRead && $last['is_whole']);
        }
        // أوراقٌ لم يأتِ ما قبلها
        foreach (array_diff_key($all, $met) as $one) $told[] = self::statement($one, $one, false);

        $told = array_values(array_filter($told));
        usort($told, static fn (array $one, array $other): int => [$one['from'], $one['to']] <=> [$other['from'], $other['to']]);

        return $told;
    }

    /**
     * والأيّامُ بين كشفين يتّصل رصيداهما من الثاني منهما.
     *
     * @param  list<array<string, mixed>>  $all  كما في {@see statements()}
     * @return list<Statement>
     */
    public static function days(array $all): array
    {
        [$told, $before] = [self::statements($all), null];
        foreach ($told as $at => $one) {
            if (! $one['is_read']) continue;
            if ($before !== null && $one['opens'] !== null && [$before['closes'], $before['currency']] === [$one['opens'], $one['currency']] && $one['from'] > $before['to']
                && self::isQuiet($before['to'], $one['from'], $one['opens'])) $told[$at]['from'] = $before['to'];
            if ($before === null || $one['to'] >= $before['to']) $before = $one;
        }

        return $told;
    }

    /** ما بين كشفين يتّصل رصيداهما: أيُعدّ بلا حركة؟ والصفرُ لا يشهد بذلك: حسابٌ يُفرَّغ كلَّ ليلةٍ يبدأ به دائماً */
    public static function isQuiet(string $day, string $next, string $balance): bool
    {
        return (new DateTimeImmutable($day))->diff(new DateTimeImmutable($next))->days <= self::MOST_DAYS_BETWEEN + 1 && ! BigDecimal::of($balance)->isZero();
    }

    /**
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $last
     * @return ?Statement
     */
    private static function statement(array $first, array $last, bool $isRead): ?array
    {
        [$from, $to] = [$first['days'][0], $last['days'][1]];
        if ($from === null && $to === null) return null;

        return [
            'from' => $from ?? $to, 'to' => $to ?? $from, 'is_read' => $isRead && $from !== null && $to !== null, 'made_at' => $last['made_at'],
            'opens' => self::amount($first['opening']), 'closes' => self::amount($last['closing']), 'currency' => $last['currency'],
        ];
    }

    /**
     * الورقةُ التي تلي هذه: تبدأ برصيدها، أو تحمل الرقمَ التاليَ من الكشف نفسِه حيث لا تقول إحداهما رصيداً.
     *
     * @param  array<string, mixed>  $last
     * @param  array<int, array<string, mixed>>  $all
     * @param  array<string, list<int>>  $later
     * @param  array<int, true>  $its  أوراقُ هذا الكشف حتى الآن
     */
    private static function next(array $last, array $all, array $later, array $its): ?int
    {
        foreach ($later[self::byBalance($last['closing'], $last['currency']) ?? ''] ?? [] as $at) if (! isset($its[$at]) && ! self::leavesOneOut($last, $all[$at])) return $at;
        foreach ($later[self::byPage($last, 1) ?? ''] ?? [] as $at) if (! isset($its[$at]) && ($last['closing'] === null || $all[$at]['opening'] === null)) return $at;

        return null;
    }

    /**
     * ورقتان من كشفٍ واحدٍ بينهما ورقةٌ لم تأتِ، ولو اتّصل رصيداهما: قد يخرج فيها ما دخل فيها.
     *
     * @param  array<string, mixed>  $one
     * @param  array<string, mixed>  $next
     */
    private static function leavesOneOut(array $one, array $next): bool
    {
        return $one['page'] !== null && $next['page'] !== null && $next['page'] !== $one['page'] + 1 && self::numberOf($one) === self::numberOf($next);
    }

    /** @param  ?array{amount: string, on: string}  $balance */
    private static function byBalance(?array $balance, ?string $currency): ?string
    {
        return $balance === null ? null : implode('|', [$balance['on'], self::amount($balance), $currency]);
    }

    /** @param  array<string, mixed>  $one */
    private static function byPage(array $one, int $after): ?string
    {
        return $one['page'] === null || $one['statement'] === null ? null : '#' . ($one['page'] + $after) . '|' . self::numberOf($one);
    }

    /**
     * رقمُ الكشف بلا رقم الورقة: `12/1` و`12/2` ورقتان من كشفٍ واحد.
     *
     * @param  array<string, mixed>  $one
     */
    private static function numberOf(array $one): string
    {
        return (string) preg_replace('~/0*' . $one['page'] . '$~D', '', (string) $one['statement']);
    }

    /** @param  ?array{amount: string, on: string}  $balance */
    private static function amount(?array $balance): ?string
    {
        return $balance === null ? null : (string) BigDecimal::of($balance['amount'])->strippedOfTrailingZeros();
    }
}
