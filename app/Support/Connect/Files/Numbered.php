<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectSource;
use App\Support\Fabric\Contracts\Row;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Generator;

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

    /** @var array{rows: int, line: ?int} حركاتٌ أرقامُها لغيرها ممّا دخل قبله */
    private array $again = ['rows' => 0, 'line' => null];

    public function __construct(private readonly ConnectSource $source, private readonly Stands $stands) {}

    /** @return array{rows: int, line: ?int} يُعرف متى قيلت الصفوف. وعكسُ الحركة يقول بنفسه رقمَ من هو */
    public function again(): array
    {
        return $this->again;
    }

    /**
     * @param  iterable<Found>  $all
     * @return Generator<int, Found>
     */
    public function settle(iterable $all): Generator
    {
        [$this->are, $this->met, $this->again] = [[], [], ['rows' => 0, 'line' => null]];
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
        foreach ($page as $found) if ($found->otherwise !== null && $found->row !== null) array_push($keys, $found->row->key, $found->otherwise);
        $stands = $this->stands->among($this->source, 'movements', array_values(array_unique($keys)));

        foreach ($page as $found) {
            $row = $found->row;
            if ($row === null || ($found->otherwise === null && $found->takesBack === null)) {
                yield $found;

                continue;
            }

            $key = $found->otherwise === null ? $row->key : $this->keyOf($found, $row, $found->otherwise, $stands);
            if ($key !== $row->key) $this->are[$row->key] = $key;
            $before = $found->takesBack === null ? [] : ['reverses_key' => $this->are[$found->takesBack] ?? $found->takesBack];
            $isTheSame = $key === $row->key && $before === [];

            yield $found->with($isTheSame ? $row : new Row($key, $row->seenAt, [...$row->values, ...$before], $row->children, $row->isGone), $found->otherwise !== null, $stands[$key] ?? null);
        }
    }

    /** @param  array<array-key, array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string}>  $stands */
    private function keyOf(Found $found, Row $row, string $otherwise, array $stands): string
    {
        foreach ([$row->key, $otherwise] as $key) {
            if (isset($stands[$key]) && ! isset($this->met[$key]) && self::isTheSame($stands[$key], $row->values)) {
                if ($key !== $row->key) $this->met[$key] = true;

                return $key;
            }
        }
        if (! isset($stands[$row->key])) return $row->key;
        if (! $found->isReversal && ! $stands[$row->key]['gone']) $this->again = ['rows' => $this->again['rows'] + 1, 'line' => $this->again['line'] ?? $found->line];

        return $otherwise;
    }

    /**
     * ما قُيّد هو نفسُه حيث المبلغُ واليومُ نفساهما. وما أُعلن قد يُقيَّد في يومٍ آخر وبأكثرَ قليلاً أو أقلّ، ولا يتبدّل اتّجاهُه.
     *
     * @param  array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string}  $was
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
