<?php

namespace App\Support\Connect\Adapters\Shapes;

use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonTimeZone;
use DateTimeZone;
use Illuminate\Support\Arr;

/**
 * ما تقوله كلُّ شركة شحنٍ بكلماتها وبالطريقة نفسِها: أشياءُ وقعت لطردٍ واحداً بعد واحد. وأيُّ كلماتها تعني أُخذ وحُوول
 * وسُلّم وعاد يقوله شكلُ كلِّ شركة، وما حالُه يبقى في البيان.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Parcels.php
 */
final class Parcels
{
    /** ما يقف قبل كلمةٍ بعد أن صار الطردُ في طريق العودة: «سُلّم» حينها تعني عاد إلى المرسل. */
    public const BACK = 'back:';

    /** مئةُ طنٍّ بالغرام. */
    private const HEAVIEST = 100_000_000;

    /** ساعةٌ واحدةٌ للبلد كلِّه وإن حملت قائمةُ المناطق أكثرَ من واحدة. */
    private const ONE_CLOCK = ['CN' => 'Asia/Shanghai'];

    /** آخرُ ما وقع ليست له لحظةٌ تُقرأ، فلا يعرف أحدٌ أكان الأخير. */
    public const WITHOUT_A_MOMENT = 'without-a-moment';

    /**
     * `turned` ترسل طرداً في طريق العودة، وما يُسلَّم بعدها عاد إلى المرسل. وكلمةٌ من `receiver` وحدها تنتهي بخلاف ذلك
     * لأنّها تسمّي من أخذه. وكلمةٌ من `settled` تغلق الدفاترَ على ما قبلها وتترك النهايةَ كما كانت.
     *
     * @param  list<array<string, mixed>>  $events  لكلٍّ `at` و`word` و`country` و`city`، بأيِّ ترتيب
     * @param  array{fetched?: list<string>, tried?: list<string>, handed?: list<string>, receiver?: list<string>, turned?: list<string>, over?: list<string>, settled?: list<string>}  $means
     * @param  ?string  $word  الحالُ كما تقولها الشركةُ وحدها، أو كلمةُ آخر ما وقع
     * @return array<string, mixed>
     */
    public static function of(array $events, array $means, ?string $word = null): array
    {
        $means += ['fetched' => [], 'tried' => [], 'handed' => [], 'receiver' => [], 'turned' => [], 'over' => [], 'settled' => []];
        $ends = [...$means['handed'], ...$means['over']];
        $events = array_filter($events, static fn (array $one): bool => is_string($one['word'] ?? null));
        $isUnsure = Arr::some($events, static fn (array $one): bool => ! is_string($one['at'] ?? null));
        $events = self::inOrder(array_filter($events, static fn (array $one): bool => is_string($one['at'] ?? null)), $ends);
        [$isBack, $isHanded, $isUncounted, $first, $tries, $bare] = [false, false, false, [], 0, array_column($events, 'word')];

        foreach ($events as $nth => $one) {
            $is = array_map(static fn (array $words): bool => in_array($one['word'], $words, true), $means);

            if ($isBack && $is['receiver']) {
                // خرج مرّةً أخرى. فقد سبقت محاولةٌ لم يقلها أحد حيث لم تُعدّ واحدة.
                $isUncounted = $isUncounted || $tries === 0;
                [$isBack, $isHanded] = [false, false];
                unset($first['handed']);
            }

            $isBack = $isBack || $is['turned'];
            $events[$nth]['word'] = $isBack ? self::BACK.$one['word'] : $one['word'];

            foreach (['fetched' => $is['fetched'], 'tried' => ! $isBack && ($is['tried'] || $is['handed']), 'handed' => ! $isBack && $is['handed']] as $what => $isSo) {
                $isSo && $first[$what] ??= $one['at'];
            }

            // قيل مرّتين إنّه سُلّم: محاولةٌ واحدة.
            $tries += ! $isBack && ($is['tried'] || ($is['handed'] && ! $isHanded)) ? 1 : 0;
            $isHanded = ! $is['tried'] && ($isHanded || (! $isBack && $is['handed']));
        }

        if ($word === null && $isUnsure) {
            $word = self::WITHOUT_A_MOMENT;
            $isBack = false;
        }

        $open = array_filter($bare, static fn (string $one): bool => ! in_array($one, $means['settled'], true));
        $last = array_key_last($open);
        $word ??= $last !== null && in_array($bare[$last], $ends, true) ? $bare[$last] : Arr::last($bare);
        $isUncounted = $isUncounted || $tries === 0;

        return [
            '@events' => $events, '@made' => $events[0]['at'] ?? null, '@picked' => $first['fetched'] ?? null, '@first_try' => $isUncounted ? null : $first['tried'] ?? null, '@tries' => $isUncounted ? null : $tries,
            '@delivered' => $first['handed'] ?? null, '@closed' => $word !== null && in_array($word, $ends, true) ? self::lastOf($events, $word) : null, '@now' => $word === null ? null : ($isBack ? self::BACK : '').$word,
        ];
    }

    /**
     * بترتيب وقوعها. وما كان للحظةٍ واحدةٍ تعرف القائمةُ نفسُها أيُّه أوّلاً متى عُرف من أيِّ طرفٍ تُقال؛ وحيث لا يظهر ذلك
     * تأتي النهايةُ بعد ما ليس نهاية.
     *
     * @param  array<array-key, array<string, mixed>>  $events
     * @param  list<string>  $ends
     * @return list<array<string, mixed>>
     */
    private static function inOrder(array $events, array $ends): array
    {
        $events = array_map(static fn (array $one): array => [CarbonImmutable::parse($one['at']), $one], array_values($events));
        $way = $events === [] ? 0 : $events[0][0] <=> Arr::last($events)[0];
        $events = $way > 0 ? array_reverse($events) : $events;
        $end = static fn (array $one): int => $way === 0 && in_array($one[1]['word'], $ends, true) ? 1 : 0;
        usort($events, static fn (array $one, array $other): int => [$one[0], $end($one)] <=> [$other[0], $end($other)]);

        return array_column($events, 1);
    }

    /**
     * حالُ كلمةٍ والطردُ عائد: «سُلّم» عاد إلى المرسل، و«انتهى» كما هو، وكلُّ ما عداهما طريقُ العودة.
     *
     * @param  array<string, string>  $states
     * @return array<string, string>
     */
    public static function alsoBack(array $states): array
    {
        foreach ($states as $word => $state) {
            $states[self::BACK.$word] = match ($state) {
                'delivered', 'returned' => 'returned',
                'lost', 'cancelled', 'unknown' => $state,
                default => 'returning',
            };
        }

        return $states;
    }

    public static function grams(mixed $weight, mixed $unit): ?int
    {
        $grams = ['kg' => '1000', 'kgs' => '1000', 'g' => '1', 'lb' => '453.59237', 'lbs' => '453.59237'][is_string($unit) ? strtolower(trim($unit)) : ''] ?? null;

        $weight = is_int($weight) || is_float($weight) ? (string) $weight : (is_string($weight) ? trim($weight) : '');

        // ما ليس رقماً صريحاً أو يزيد على ما يُرسَل لا يقول شيئاً. ووزنٌ صفرٌ لم يزنه أحد.
        if ($grams === null || preg_match('/^\d{1,7}(?:\.\d{1,12})?$/D', $weight) !== 1) {
            return null;
        }

        $grams = Amounts::number($weight)->multipliedBy($grams)->toScale(0, RoundingMode::HalfUp)->toInt();

        return $grams > 0 && $grams <= self::HEAVIEST ? $grams : null;
    }

    /**
     * لحظةٌ كما قيلت، أو كما أظهرتها ساعةُ المكان حيث تأتي بلا منطقة. وبلدٌ له ساعاتٌ لا يقول شيئاً: ساعةٌ لا يعرفها أحدٌ لا
     * تُقال معروفة.
     */
    public static function moment(mixed $at, mixed $country = null): ?string
    {
        $form = '/^(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,9})?)?(Z|[+-](?:0\d|1[0-4]):?[0-5]\d)?$/D';

        // يومٌ ليس في التقويم يُقرأ غيرَه.
        if (! is_string($at) || preg_match($form, $at, $met) !== 1 || ! checkdate((int) $met[2], (int) $met[3], (int) $met[1])) {
            return null;
        }

        if (isset($met[4])) {
            return $at;
        }

        $zone = self::zone($country, $at);

        return $zone === null ? null : CarbonImmutable::parse($at, $zone)->toIso8601String();
    }

    /** ساعةُ البلد الواحدةُ في ذلك اليوم، إن كانت واحدة. */
    public static function zone(mixed $country, string $at): ?string
    {
        if (! is_string($country) || preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            return null;
        }

        if (isset(self::ONE_CLOCK[$country])) {
            return self::ONE_CLOCK[$country];
        }

        $zones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country);
        $offsets = array_unique(array_map(static fn (string $zone): int => CarbonImmutable::parse($at, new CarbonTimeZone($zone))->offset, $zones));

        return count($offsets) === 1 ? $zones[0] : null;
    }

    /** @param  list<array<string, mixed>>  $events */
    private static function lastOf(array $events, string $word): ?string
    {
        $these = array_filter($events, static fn (array $one): bool => in_array($one['word'], [$word, self::BACK.$word], true));

        return Arr::last($these)['at'] ?? null;
    }
}
