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

    /** ما لا رقمَ له وبجانبه رصيدُه */
    private ?LookAlikes $alike = null;

    private ?Ceiling $ceiling = null;

    /** @var array{rows: int, line: ?int} حركاتٌ برقم أخرى دخلت من قبلُ ومبلغِها، في يومٍ قريبٍ من يومها */
    private array $near = ['rows' => 0, 'line' => null];

    /** @var array{rows: int, line: ?int} حركاتٌ أرقامُها لغيرها ممّا دخل قبله */
    private array $again = ['rows' => 0, 'line' => null];

    /** @var array{rows: int, line: ?int} حركاتٌ هي بالرقم والمبلغ واليوم ما دخل قبلها، والرصيدُ يقول غيرَ ذلك */
    private array $apart = ['rows' => 0, 'line' => null];

    /**
     * @param  array<array-key, string>  $taken  لجدول: أرقامٌ قالها ملفٌّ ينتهي حيث يبدأ هذا أو يبدأ حيث ينتهي، بمبالغها ({@see Touching::takenBy()})
     * @param  array<array-key, string>  $doubted  وما لا يُعرف منها أهو له ({@see Touching::doubtedOf()})
     */
    public function __construct(private readonly ConnectSource $source, private readonly Stands $stands, private readonly array $taken = [], private readonly array $doubted = []) {}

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

    /** @return array<string, int> أسطرٌ عاد رصيدُها إلى ما كان فلا يُعرف أيُّ القائمات هي، بيومها. يُعرف متى قيلت الصفوف */
    public function unsure(): array
    {
        return $this->alike?->unsure() ?? [];
    }

    /**
     * @param  iterable<Found>  $all
     * @return Generator<int, Found>
     */
    public function settle(iterable $all): Generator
    {
        [$this->are, $this->met, $this->again, $this->near, $this->apart] = [[], [], ['rows' => 0, 'line' => null], ['rows' => 0, 'line' => null], ['rows' => 0, 'line' => null]];
        [$this->alike, $this->ceiling] = [new LookAlikes($this->source, $this->stands, $this->taken, $this->doubted), new Ceiling];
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
        $keys = $lines = [];
        foreach ($page as $at => $found) {
            if ($found->otherwise !== null && $found->row !== null) array_push($keys, $found->row->key, $found->otherwise);
            elseif (self::hasItsBalance($found)) $lines[$at] = ['made' => MadeKey::withoutItsPlace((string) $found->row?->key), 'balance' => Stands::plain((string) ($found->row->values['balance_after'] ?? '')), 'day' => (string) ($found->row->values['booked_on'] ?? '')];
        }
        $settled = $this->alike?->settle($lines) ?? [];
        $keys = [...$keys, ...array_column($settled, 'key')];
        $stands = $this->stands->among($this->source, 'movements', array_values(array_unique($keys)), $this->ceiling) + array_fill_keys($keys, null);

        foreach ($page as $at => $found) {
            $this->ceiling?->step($found->line);
            $row = $found->row;
            if ($row !== null && isset($settled[$at])) {
                ['key' => $key, 'isApart' => $isApart, 'isProven' => $isProven] = $settled[$at];
                yield $found->with($key === $row->key ? $row : new Row($key, $row->seenAt, $row->values, $row->children, $row->isGone), true, $stands[$key], $isApart, $isProven);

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
