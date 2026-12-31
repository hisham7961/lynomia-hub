<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Shapes\MadeKey;
use App\Support\Fabric\Contracts\Row;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Arr;

/**
 * يقيس أرقامَ حركات الملفّ على ما دخل قبله.
 *
 * البنوكُ تعطي الرقمَ مرّتين: للأمر المستديم رقمٌ لكلِّ شهر، ولعكسِ الحركة رقمُها، وبعضُها يعدّ من جديدٍ في كلِّ كشف. فالرقمُ
 * وحدَه ليس حركة. وحيث تقوم تحته أخرى تقوم هذه برقمها ومبلغها ويومها، وحيث تقوم هي نفسُها تحت أحدهما تبقى به.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Numbered.php
 */
final class Numbered
{
    private const PAGE = 1_000;

    /** كم يوماً على الأكثر بين الإعلان عن شيءٍ وقيده. وما يلي كلَّ شهرٍ أبعدُ من هذا */
    private const BECOMES_BOOKED_WITHIN = 15;

    /** @var array<string, string> الرقمُ في الملفّ => ما تقوم به هنا */
    private array $are = [];

    /** @var array<string, true> أرقامٌ ممّا دخل قبله تقوم بها حركةٌ منه */
    private array $met = [];

    /** كم يوماً على الأكثر بين يوم قيد الحركة ويوم قيمتها حيث لا يُعرف أيُّهما كُتب. وما يلي كلَّ أسبوعٍ أبعدُ من هذا */
    private const DAYS_OF_ONE_WITHIN = 5;

    /** @var array<string, true> ما قامت به حركاتُ الملفّ التي لا رقمَ لها، علاماتٍ قصيرة */
    private array $places = [];

    /** @var array{rows: int, line: ?int} حركاتٌ برقم أخرى دخلت من قبلُ ومبلغِها، في يومٍ قريبٍ من يومها */
    private array $near = ['rows' => 0, 'line' => null];

    /** @var array{rows: int, line: ?int} حركاتٌ أرقامُها لغيرها ممّا دخل قبله */
    private array $again = ['rows' => 0, 'line' => null];

    /** @var array{rows: int, line: ?int} حركاتٌ هي بالرقم والمبلغ واليوم ما دخل قبلها، والرصيدُ يقول غيرَ ذلك */
    private array $apart = ['rows' => 0, 'line' => null];

    /** @param  array<array-key, string>  $taken  لجدول: أرقامٌ قالها ملفٌّ ينتهي حيث يبدأ هذا أو يبدأ حيث ينتهي، بمبالغها ({@see Touching::takenBy()}) */
    public function __construct(private readonly ConnectSource $source, private readonly Stands $stands, private readonly array $taken = []) {}

    /** @return array{rows: int, line: ?int} يُعرف متى قيلت الصفوف */
    public function apart(): array
    {
        return $this->apart;
    }

    /** @return array{rows: int, line: ?int} يُعرف متى قيلت الصفوف. وعكسُ الحركة يقول بنفسه رقمَ من هو */
    public function again(): array
    {
        return $this->again;
    }

    /** @return array{rows: int, line: ?int} يُعرف متى قيلت الصفوف. ولا يُعرف أهي هي بيومها الآخر، أم مثلُها */
    public function near(): array
    {
        return $this->near;
    }

    /**
     * @param  iterable<Found>  $all
     * @return Generator<int, Found>
     */
    public function settle(iterable $all): Generator
    {
        [$this->are, $this->met, $this->again, $this->places, $this->near, $this->apart] = [[], [], ['rows' => 0, 'line' => null], [], ['rows' => 0, 'line' => null], ['rows' => 0, 'line' => null]];
        $page = [];
        foreach ($all as $found) {
            $page[] = $found;
            if (count($page) === self::PAGE) {
                yield from $this->page($page);
                $page = [];
            }
        }

        yield from $this->page($page);
    }

    /**
     * @param  list<Found>  $page
     * @return Generator<int, Found>
     */
    private function page(array $page): Generator
    {
        $keys = [];
        foreach ($page as $found) {
            if ($found->otherwise !== null && $found->row !== null) array_push($keys, $found->row->key, $found->otherwise);
            elseif (self::hasItsBalance($found)) $keys[] = self::madeOf($found);
        }
        $stands = $this->stands->among($this->source, 'movements', array_values(array_unique($keys))) + array_fill_keys($keys, null);

        foreach ($page as $found) {
            $row = $found->row;
            if (self::hasItsBalance($found)) {
                yield $this->byItsBalance($found, $stands);

                continue;
            }
            if ($row === null || ($found->otherwise === null && $found->takesBack === null)) {
                yield $found;

                continue;
            }

            $key = $found->otherwise === null ? $row->key : $this->keyOf($found, $row, $found->otherwise, $stands);
            if ($key !== $row->key) $this->are[$row->key] = $key;
            $before = $found->takesBack === null ? [] : ['reverses_key' => $this->are[$found->takesBack] ?? $found->takesBack];
            $day = $found->otherwise === null || ! isset($stands[$key]) ? [] : self::itsDay($stands[$key], $row->values);
            $isTheSame = $key === $row->key && $before === [] && $day === [];

            yield $found->with($isTheSame ? $row : new Row($key, $row->seenAt, [...$row->values, ...$day, ...$before], $row->children, $row->isGone), $found->otherwise !== null, $stands[$key] ?? null);
        }
    }

    /** @param  array<array-key, ?array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}>  $stands */
    private function keyOf(Found $found, Row $row, string $otherwise, array $stands): string
    {
        foreach ([$row->key, $otherwise] as $key) {
            if (isset($stands[$key]) && ! isset($this->met[$key]) && self::isTheSame($stands[$key], $row->values)) {
                if ($key !== $row->key) $this->met[$key] = true;
                if (isset($this->taken[$key]) || self::isAtAnotherBalance($stands[$key], $row->values)) $this->apart = ['rows' => $this->apart['rows'] + 1, 'line' => $this->apart['line'] ?? $found->line];

                return $key;
            }
        }
        foreach ([$row->key, $otherwise] as $key) {
            if (isset($stands[$key]) && ! isset($this->met[$key]) && self::isTheSameByItsValue($stands[$key], $row->values)) {
                $this->met[$key] = true;

                return $key;
            }
        }
        $isNear = ! $found->isReversal && Arr::some([$row->key, $otherwise], fn (string $key): bool => isset($stands[$key]) && ! isset($this->met[$key]) && self::isNear($stands[$key], $row->values));
        if ($isNear) $this->near = ['rows' => $this->near['rows'] + 1, 'line' => $this->near['line'] ?? $found->line];
        if (! isset($stands[$row->key])) return $row->key;
        if (! $isNear && ! $found->isReversal && ! $stands[$row->key]['gone']) $this->again = ['rows' => $this->again['rows'] + 1, 'line' => $this->again['line'] ?? $found->line];

        return $otherwise;
    }

    private static function hasItsBalance(Found $found): bool
    {
        return $found->dataset === 'movements' && $found->otherwise === null && $found->takesBack === null && isset($found->row?->values['balance_after']) && MadeKey::isMade($found->row->key);
    }

    private static function madeOf(Found $found): string
    {
        return MadeKey::withoutItsPlace((string) $found->row?->key);
    }

    /**
     * حركةٌ لا رقمَ لها وبجانبها رصيدُها: هي التي تقوم بالرصيد نفسِه من مثيلاتها. وحيث لا تقوم بغير أرصدةٍ أخرى فهي غيرُها كلِّها.
     *
     * @param  array<array-key, ?array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}>  $stands
     */
    private function byItsBalance(Found $found, array &$stands): Found
    {
        /** @var Row $row */
        $row = $found->row;
        [$made, $balance] = [self::madeOf($found), BigDecimal::of((string) $row->values['balance_after'])];
        [$open, $first, $others] = [null, null, 0];
        for ($place = 1; ; $place++) {
            $key = MadeKey::placed($made, $place);
            if (isset($this->places[hash('xxh128', $key, true)])) continue;
            if (! array_key_exists($key, $stands)) $stands[$key] = $this->stands->among($this->source, 'movements', [$key])[$key] ?? null;
            $its = $stands[$key];
            if ($its !== null && isset($this->taken[$key])) {
                $others++;

                continue;
            }
            if ($its === null || $its['gone']) {
                $first ??= $key;
                if ($its === null) break;

                continue;
            }
            if ($its['balance'] !== null && $balance->isEqualTo($its['balance'])) return $this->placed($found, $row, $key, $its, isProven: true);
            if ($its['balance'] === null) $open ??= $key;
            else $others++;
        }
        $key = $open ?? $first;

        return $this->placed($found, $row, $key, $stands[$key], isApart: $open === null && $others > 0);
    }

    /** @param  ?array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}  $its */
    private function placed(Found $found, Row $row, string $key, ?array $its, bool $isApart = false, bool $isProven = false): Found
    {
        $this->places[hash('xxh128', $key, true)] = true;

        return $found->with($key === $row->key ? $row : new Row($key, $row->seenAt, $row->values, $row->children, $row->isGone), true, $its, $isApart, $isProven);
    }

    /**
     * الرقمُ والمبلغُ نفساهما، ويومُ إحداهما يومُ قيمة الأخرى التي لا تذكر غيرَه: صيغةٌ تكتب يومَ القيمة وحدَه وأخرى تكتب اليومين.
     *
     * @param  array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}  $was
     * @param  array<string, mixed>  $is
     */
    private static function isTheSameByItsValue(array $was, array $is): bool
    {
        if (! self::isOfOneAmount($was, $is)) return false;
        [$day, $value] = [$is['booked_on'] ?? null, $is['value_on'] ?? null];

        return ($was['day'] === $value && in_array($was['value'], [null, $was['day']], true)) || ($was['value'] !== null && $was['value'] === $day && in_array($value, [null, $day], true));
    }

    /**
     * يومُ القيد الذي قيل من قبلُ يبقى حيث لا يذكر هذا إلا يومَ القيمة.
     *
     * @param  array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}  $was
     * @param  array<string, mixed>  $is
     * @return array{booked_on?: string, value_on?: string}
     */
    private static function itsDay(array $was, array $is): array
    {
        $day = $is['booked_on'] ?? null;

        return self::isOfOneAmount($was, $is) && $was['day'] !== null && $was['day'] !== $day && $was['value'] === $day && in_array($is['value_on'] ?? null, [null, $day], true) ? ['booked_on' => $was['day'], 'value_on' => $was['value']] : [];
    }

    /**
     * @param  array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}  $was
     * @param  array<string, mixed>  $is
     */
    private static function isNear(array $was, array $is): bool
    {
        return ! $was['gone'] && self::isOfOneAmount($was, $is) && isset($is['booked_on']) && abs(CarbonImmutable::parse((string) $was['day'])->diffInDays(CarbonImmutable::parse((string) $is['booked_on']))) <= self::DAYS_OF_ONE_WITHIN;
    }

    /**
     * @param  array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}  $was
     * @param  array<string, mixed>  $is
     */
    private static function isOfOneAmount(array $was, array $is): bool
    {
        return $was['state'] !== 'pending' && ($is['state'] ?? null) !== 'pending' && $was['amount'] !== null && isset($is['amount']) && (! isset($is['currency']) || $is['currency'] === $was['currency']) && BigDecimal::of($was['amount'])->isEqualTo((string) $is['amount']);
    }

    /**
     * @param  array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}  $was
     * @param  array<string, mixed>  $is
     */
    private static function isAtAnotherBalance(array $was, array $is): bool
    {
        return ! $was['gone'] && $was['state'] !== 'pending' && ($is['state'] ?? null) !== 'pending' && $was['balance'] !== null && isset($is['balance_after']) && ! BigDecimal::of($was['balance'])->isEqualTo((string) $is['balance_after']);
    }

    /**
     * ما قُيّد هو نفسُه حيث المبلغُ واليومُ نفساهما. وما أُعلن قد يُقيَّد في يومٍ آخر وبأكثرَ قليلاً أو أقلّ، ولا يتبدّل اتّجاهُه.
     *
     * @param  array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string, value: ?string, balance: ?string}  $was
     * @param  array<string, mixed>  $is
     */
    private static function isTheSame(array $was, array $is): bool
    {
        [$before, $now] = [BigDecimal::of((string) $was['amount']), BigDecimal::of((string) ($is['amount'] ?? '0'))];
        if (isset($is['currency']) && $is['currency'] !== $was['currency']) return false;
        if ($was['state'] !== 'pending' && ($is['state'] ?? null) !== 'pending') return $before->isEqualTo($now) && $was['day'] === ($is['booked_on'] ?? null);

        return $before->getSign() === $now->getSign() && abs(CarbonImmutable::parse((string) $was['day'])->diffInDays(CarbonImmutable::parse((string) ($is['booked_on'] ?? $was['day'])))) <= self::BECOMES_BOOKED_WITHIN;
    }
}
