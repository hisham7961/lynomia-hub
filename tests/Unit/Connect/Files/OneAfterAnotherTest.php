<?php

namespace Tests\Unit\Connect\Files;

use App\Support\Connect\Files\Bank\OneAfterAnother;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** أوراقُ الكشف الواحد، والأيّامُ بين كشفين. وكيف يقولها كلُّ ملفٍّ في HowFarAFileGoesTest */
class OneAfterAnotherTest extends TestCase
{
    #[Test]
    public function pages_make_one_statement_in_whatever_order_they_came(): void
    {
        $pages = [
            self::page('01-01', '01-10', ['100.0', '12-31'], ['110', '01-10'], page: 1, isWhole: false),
            self::page('01-11', '01-20', ['110.000', '01-10'], ['105.00', '01-20'], page: 2, isFirst: false, isWhole: false),
            self::page('01-21', '01-31', ['105', '01-20'], ['120.000', '01-31'], page: 3, isFirst: false),
        ];
        foreach ([[0, 1, 2], [2, 1, 0], [1, 2, 0], [2, 0, 1]] as $order) {
            self::assertSame([['2026-01-01', '2026-01-31', true]], self::told(array_map(static fn (int $at): array => $pages[$at], $order)), implode(',', $order));
        }

        // تنقصها ورقة، أو لم تُقرأ إحداها كلُّها: لا يُقال عن أيّامه إنّها كاملة، ولا يُسكت عنها
        self::assertSame([['2026-01-01', '2026-01-10', false], ['2026-01-21', '2026-01-31', false]], self::told([$pages[0], $pages[2]]));
        self::assertSame([['2026-01-01', '2026-01-20', false]], self::told([$pages[0], $pages[1]]));
        self::assertSame([['2026-01-01', '2026-01-31', false]], self::told([$pages[0], ['is_read' => false] + $pages[1], $pages[2]]));
        // وورقةٌ أُعيدت بعد أن رُدَّ منها سطرٌ تكفي منهما التي قُرئت كلُّها
        self::assertContains(['2026-01-01', '2026-01-31', true], self::told([$pages[0], ['is_read' => false] + $pages[1], $pages[2], $pages[1]]));
    }

    /** خرج في الورقة الناقصة ما دخل فيها، فاتّصل ما قبلها بما بعدها */
    #[Test]
    public function a_page_that_is_missing_is_missed_even_where_the_balances_meet(): void
    {
        $first = self::page('03-05', '03-05', ['100', '03-04'], ['110', '03-05'], page: 1, isWhole: false);
        $second = self::page('03-05', '03-05', ['110', '03-05'], ['110', '03-05'], page: 2, isFirst: false, isWhole: false);
        $third = self::page('03-05', '03-05', ['110', '03-05'], ['130', '03-05'], page: 3, isFirst: false);

        self::assertSame([['2026-03-05', '2026-03-05', false], ['2026-03-05', '2026-03-05', false]], self::told([$first, $third]));
        self::assertSame([['2026-03-05', '2026-03-05', true]], self::told([$first, $third, $second]));
        // ومن لا يرقّم أوراقه لا يُعرف عنه إلا رصيداها
        self::assertSame([['2026-03-05', '2026-03-05', true]], self::told([['page' => null] + $first, ['page' => null] + $third]));
    }

    #[Test]
    public function pages_that_tell_no_balance_are_told_apart_by_their_numbers(): void
    {
        $pages = [
            self::page('01-01', null, ['100', '12-31'], null, page: 1, isWhole: false, statement: 'JAN'),
            self::page(null, null, null, null, page: 2, isFirst: false, isWhole: false, statement: 'JAN'),
            self::page(null, '01-31', null, ['120', '01-31'], page: 3, isFirst: false, statement: 'JAN'),
        ];
        self::assertSame([['2026-01-01', '2026-01-31', true]], self::told($pages));
        self::assertSame([['2026-01-01', '2026-01-01', false], ['2026-01-31', '2026-01-31', false]], self::told([$pages[0], $pages[2]]), 'the second is missing');
        self::assertSame([['2026-01-01', '2026-01-01', false], ['2026-01-31', '2026-01-31', false]], self::told([$pages[0], $pages[1], ['statement' => 'FEB'] + $pages[2]]), 'it is a page of another one');
        self::assertSame([], self::told([$pages[1]]), 'it names no day');

        // والأرقامُ تُعاد كلَّ شهرٍ أو كلَّ سنة: حيث يقولان رصيديهما يُسألان عنهما
        $february = self::page('02-11', '02-28', ['300', '02-10'], ['320', '02-28'], page: 2, isFirst: false);
        self::assertSame([['2026-01-01', '2026-01-10', false], ['2026-02-11', '2026-02-28', false]], self::told([self::page('01-01', '01-10', ['100', '12-31'], ['110', '01-10'], page: 1, isWhole: false), $february]));
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, string}> */
    public static function neighbours(): array
    {
        $one = static fn (string $amount = '110.000', string $currency = 'KWD', bool $isRead = true): array => ['is_read' => $isRead] + self::page('03-01', '03-05', ['100', '02-28'], [$amount, '03-05'], currency: $currency);
        $other = static fn (string $on, string $amount = '110', string $currency = 'KWD'): array => self::page($on, '03-31', [$amount, $on], ['150', '03-31'], currency: $currency);

        return [
            'after a week end' => [$one(), $other('03-08'), '2026-03-05'],
            'ten days without one' => [$one(), $other('03-16'), '2026-03-05'],
            'eleven' => [$one(), $other('03-17'), '2026-03-17'],
            'another balance' => [$one(), $other('03-08', '110.001'), '2026-03-08'],
            'nothing is left in it every evening' => [$one('0.000'), $other('03-08', '0'), '2026-03-08'],
            'another currency' => [$one(), $other('03-08', '110', 'USD'), '2026-03-08'],
            'one that was not read to its end' => [$one(isRead: false), $other('03-08'), '2026-03-08'],
        ];
    }

    /**
     * @param  array<string, mixed>  $one
     * @param  array<string, mixed>  $other
     */
    #[Test]
    #[DataProvider('neighbours')]
    public function days_between_two_statements_are_quiet_where_their_balances_meet(array $one, array $other, string $from): void
    {
        self::assertSame(['2026-03-01', $from], array_column(OneAfterAnother::days([$other, $one]), 'from'));
    }

    /**
     * @param  list<array<string, mixed>>  $all
     * @return list<array{string, string, bool}>
     */
    private static function told(array $all): array
    {
        return array_map(static fn (array $one): array => [$one['from'], $one['to'], $one['is_read']], OneAfterAnother::statements($all));
    }

    /**
     * @param  array{string, string}|null  $opening
     * @param  array{string, string}|null  $closing
     * @return array<string, mixed> كما في Section::told()
     */
    private static function page(?string $from, ?string $to, ?array $opening, ?array $closing, ?int $page = null, bool $isFirst = true, bool $isWhole = true, string $statement = '12', string $currency = 'KWD'): array
    {
        $day = static fn (?string $on): ?string => $on === null ? null : ($on[0] === '1' ? '2025-' : '2026-') . $on;
        $balance = static fn (?array $one): ?array => $one === null ? null : ['amount' => $one[0], 'on' => $day($one[1])];

        return [
            'statement' => $statement === '12' && $page !== null ? "{$statement}/00{$page}" : $statement, 'page' => $page, 'currency' => $currency, 'made_at' => null, 'days' => [$day($from), $day($to)],
            'opening' => $balance($opening), 'closing' => $balance($closing), 'is_first' => $isFirst, 'is_whole' => $isWhole, 'is_read' => true,
        ];
    }
}
