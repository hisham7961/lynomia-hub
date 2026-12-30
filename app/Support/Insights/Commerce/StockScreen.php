<?php

namespace App\Support\Insights\Commerce;

use App\Models\Company;
use App\Models\User;
use App\Support\Metrics\Commerce\ProductClasses;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Metrics\Commerce\Warm;
use App\Support\Sources\MirrorScope;
use Illuminate\Pagination\LengthAwarePaginator;

/** «ماذا سينفد ومتى» — قراءةٌ واحدةٌ للويب والجوال. الحسابُ في `StockBook`، وفئةُ الصنف لمن يقرأ المبيعات */
final class StockScreen
{
    public const PER_PAGE = 50;

    /** ما يحتاج قراراً أوّلاً، ثم كلُّ حالةٍ وحدَها */
    public const NEEDS = ['out', 'short', 'reorder'];

    /** @return array<string, string> */
    public static function filters(): array
    {
        return ['needs' => 'يحتاج قراراً'] + StockBook::STATES + ['all' => 'كلُّ الأصناف'];
    }

    /** @return array<string, string> معرّفُ الشركة ⇒ اسمُها، ممّا يُقرأ مخزونُه لهذا القارئ */
    public static function companies(User $u): array
    {
        return Company::query()->whereIn('id', MirrorScope::areaCompanies('stock', $u))->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /** @return array{state: string, reason: ?string, stock: array<string, mixed>, sales: array<string, mixed>, purchases: array<string, mixed>, policy: array<string, ?int>, unclassified: int, counts: array<string, int>, filter: string, rows: LengthAwarePaginator} */
    public static function read(User $u, string $companyId, string $filter, int $page, string $find = '', int $per = self::PER_PAGE): array
    {
        foreach (['stock', 'classes'] as $what) Warm::opened($what, $companyId);
        $book = StockBook::forReader($u, $companyId);
        $all = $book->rows();
        $counts = array_fill_keys(array_keys(StockBook::STATES), 0);
        foreach ($all as $r) $counts[$r['state']]++;
        $counts = ['needs' => $counts['out'] + $counts['short'] + $counts['reorder']] + $counts + ['all' => count($all)];
        if (! isset(self::filters()[$filter])) $filter = 'needs';
        $of = match ($filter) {
            'all' => $all,
            'needs' => array_filter($all, fn (array $r) => in_array($r['state'], self::NEEDS, true)),
            default => array_filter($all, fn (array $r) => $r['state'] === $filter),
        };
        if ($find !== '') {
            $names = $book->labels(array_keys($of));
            $of = array_filter($of, fn (string $k) => mb_stripos($names[$k], $find) !== false, ARRAY_FILTER_USE_KEY);
        }
        $rows = array_slice($of, ($page - 1) * $per, $per, true);
        $names = $book->labels(array_keys($rows));
        $class = $rows === [] ? [] : ProductClasses::forReader($u, $companyId)['entries'];

        return ['state' => $book->stock->state, 'reason' => $book->stock->reason] + self::coverage($book) + ['policy' => $book->policy, 'unclassified' => $book->unclassified(), 'counts' => $counts, 'filter' => $filter,
            'rows' => new LengthAwarePaginator(array_map(fn (string $k, array $r) => ['key' => $k, 'name' => $names[$k], 'class' => $class[$k]['class'] ?? null] + $r, array_keys($rows), array_values($rows)), count($of), $per, $page)];
    }

    /** صنفٌ واحدٌ وسجلاتُه. null = ليس في مخزون هذه الشركة لهذا القارئ @return array<string, mixed>|null */
    public static function item(User $u, string $companyId, string $key): ?array
    {
        $book = StockBook::forReader($u, $companyId);
        $records = $book->records($key, MirrorScope::seesVendors($u));
        if ($records === null) return null;
        $row = $book->rows()[$key];

        return ['key' => $key, 'name' => $book->labels([$key])[$key], 'class' => ProductClasses::forReader($u, $companyId)['entries'][$key]['class'] ?? null, 'sold_in' => $book->ratePeriod($row['rate_days'])]
            + $row + self::coverage($book) + ['policy' => $book->policy, 'records' => $records];
    }

    /** @return array{stock: array<string, mixed>, sales: array<string, mixed>, purchases: array<string, mixed>} */
    private static function coverage(StockBook $book): array
    {
        $of = fn ($c) => ['state' => $c->state, 'reason' => $c->reason] + $c->toArray();

        return ['stock' => $of($book->stock), 'sales' => $of($book->sales), 'purchases' => $of($book->purchases)];
    }
}
