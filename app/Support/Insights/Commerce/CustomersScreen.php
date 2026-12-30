<?php

namespace App\Support\Insights\Commerce;

use App\Models\User;
use App\Support\Metrics\Commerce\CustomerBook;
use App\Support\Metrics\Commerce\RfmRules;
use App\Support\Metrics\Commerce\Subscriptions;
use App\Support\Metrics\Commerce\Warm;
use Illuminate\Pagination\LengthAwarePaginator;

/** «من عملاؤنا ومن نخسره» — قراءةٌ واحدةٌ للويب والجوال. الحسابُ في `CustomerBook` و`Subscriptions` */
final class CustomersScreen
{
    public const PER_PAGE = 50;
    public const TOP = 10;
    public const LAPSED = 'lapsed';
    private const SUBS = 'subs_';

    /** @return array<string, string> القوائمُ خلف أعداد الشاشة: الشرائح، ومن توقّف، والاشتراكات */
    public static function lists(): array
    {
        $out = array_map(fn (array $s) => $s['label'], RfmRules::SEGMENTS) + [CustomerBook::SUBSCRIBED => CustomerBook::SUBSCRIBED_SAYS['label'], self::LAPSED => 'توقّفوا عن الشراء بعد انتظام'];
        foreach (Subscriptions::LISTS as $k => $n) $out[self::SUBS . $k] = 'اشتراكات أودو: ' . $n;

        return $out;
    }

    /** @return array{names: bool, as_of: ?string, notes: list<string>, complete_through: ?string, segments: array<string, mixed>, lapsed: array<string, mixed>, subscriptions: array<string, mixed>} */
    public static function read(User $u, string $companyId): array
    {
        Warm::opened('customers', $companyId);
        $book = CustomerBook::forReader($u, $companyId);
        $seg = $book->segments();
        unset($seg['members']);
        $lapsed = $book->lapsed();
        $rows = $lapsed['rows'];

        return ['names' => $book->names] + $book->coverage->toArray() + [
            'segments' => $seg,
            'lapsed' => ['count' => count($rows), 'important' => count(array_filter($rows, fn (array $r) => $r['important'])),
                'rows' => $book->names ? self::named($book, array_slice($rows, 0, self::TOP, true)) : []] + $lapsed,
            'subscriptions' => Subscriptions::forReader($u, $companyId)->summary(),
        ];
    }

    /**
     * صفحةٌ من قائمة. null = قائمةٌ بأسماء العملاء لمن لا يراها، أو رقمٌ غيرُ متاحٍ اليوم.
     *
     * @return array{kind: string, title: string, names: bool, currency: ?string, window: ?array<string, mixed>, state: string, reason: ?string, rows: LengthAwarePaginator}|null
     *
     * @throws \InvalidArgumentException لقائمةٍ غير معروفة
     */
    public static function page(User $u, string $companyId, string $list, int $page): ?array
    {
        $title = self::lists()[$list] ?? throw new \InvalidArgumentException('قائمةٌ غيرُ معروفة');
        if (str_starts_with($list, self::SUBS)) {
            $s = Subscriptions::forReader($u, $companyId);
            $rows = $s->page(substr($list, strlen(self::SUBS)), $page);

            return $rows === null ? null : ['kind' => 'subscriptions', 'title' => $title, 'names' => $s->names(), 'currency' => null, 'window' => null, 'state' => 'ok', 'reason' => null, 'rows' => $rows];
        }
        $book = CustomerBook::forReader($u, $companyId);
        if (! $book->names) return null;
        $of = $list === self::LAPSED ? $book->lapsed() : $book->segments();
        // ما لم يكتمل استيرادُه يُقال سببُه: القائمةُ لصاحبها، والناقصُ هو المصدر
        $all = $of['state'] !== 'ok' ? [] : ($list === self::LAPSED ? $of['rows'] : array_filter($of['members'], fn (array $m) => $m['segment'] === $list));

        return ['kind' => $list === self::LAPSED ? 'lapsed' : 'segment', 'title' => $title, 'names' => true, 'currency' => $of['currency'], 'window' => $of['window'], 'state' => $of['state'], 'reason' => $of['reason'],
            'rows' => new LengthAwarePaginator(self::named($book, array_slice($all, ($page - 1) * self::PER_PAGE, self::PER_PAGE, true)), count($all), self::PER_PAGE, $page)];
    }

    /** @param array<string, array<string, mixed>> $rows @return list<array<string, mixed>> */
    private static function named(CustomerBook $book, array $rows): array
    {
        $names = $book->labels(array_keys($rows));

        return array_map(fn (string $k, array $r) => ['key' => $k, 'name' => $names[$k]] + $r, array_keys($rows), array_values($rows));
    }
}
