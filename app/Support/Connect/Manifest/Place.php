<?php

namespace App\Support\Connect\Manifest;

use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * أين تقف قيمةٌ فيما قاله مزوّد: `customer.email`، `items[0].sku`، `items[*].sku`، `items[-1].id` للأخير، `"Net, KWD"`
 * لاسمٍ فيه علامة، `^.id` لما يقف فيه الصفّ، `$.currency` للجواب كلِّه، و`sums[code=vat].value` لما يحمل هذه الكلمةَ في
 * قائمة. طريقُ مشيٍ لا غير: لا دالّةَ ولا حساب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Manifest/Place.php
 */
final readonly class Place
{
    private const STEP = '/\G(?:"((?:[^"\\\\]|\\\\.)+)"|([^.\[\]"{}]+)|\[(\d{1,4}|\*|-1)\]|\[([a-z_][a-z0-9_-]{0,40})=([^\[\]"{}=]{1,60})\])(?:\.(?=.)|(?=\[)|$)/iu';

    public const MOST_STEPS = 12;

    /** @param  list<string|int|array{0: string, 1: string}>  $steps  اسمٌ، أو رقمٌ، أو `*` ويُقال بـ`$every`، أو اسمٌ في قائمةٍ والكلمةُ التي تقف هناك */
    private function __construct(public string $written, public int $up, public bool $isOfTheWhole, public array $steps, private array $every) {}

    public static function read(string $written): self
    {
        [$rest, $up, $isWhole] = [$written, 0, false];

        while (str_starts_with($rest, '^')) {
            $rest = substr($rest, 1);
            $up++;
        }

        if ($up > 0) {
            $rest = $rest === '' ? '' : (str_starts_with($rest, '.') ? substr($rest, 1) : throw new InvalidArgumentException("The place {$written} cannot be read."));
        } elseif ($rest === '$' || str_starts_with($rest, '$.')) {
            [$rest, $isWhole] = [substr($rest, 2), true];
        }

        [$steps, $every, $at] = [[], [], 0];

        while ($at < strlen($rest)) {
            if (preg_match(self::STEP, $rest, $met, PREG_UNMATCHED_AS_NULL, $at) !== 1 || count($steps) >= self::MOST_STEPS) {
                throw new InvalidArgumentException("The place {$written} cannot be read.");
            }

            $every[] = ($met[3] ?? null) === '*';
            $steps[] = match (true) {
                ($met[1] ?? null) !== null => stripslashes($met[1]),
                ($met[2] ?? null) !== null => $met[2],
                ($met[4] ?? null) !== null => [$met[4], (string) $met[5]],
                $met[3] === '*' => '*',
                default => (int) $met[3],
            };
            $at += strlen((string) $met[0]);
        }

        return new self($written, $up, $isWhole, $steps, $every);
    }

    public static function isOne(mixed $written): bool
    {
        if (! is_string($written) || $written === '') {
            return false;
        }

        try {
            self::read($written);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** هل يبحث عن واحدٍ في قائمةٍ بكلمةٍ يحملها. */
    public function looksForAWord(): bool
    {
        return Arr::some($this->steps, static fn (mixed $step): bool => is_array($step));
    }

    /** هل يدخل في قوائمَ فيجد أكثرَ من واحد. */
    public function findsSeveral(): bool
    {
        return in_array(true, $this->every, true);
    }

    /**
     * @param  list<mixed>  $around  ما يقف فيه الصفّ، الأقربُ أوّلاً
     * @return array{0: bool, 1: mixed} هل الموضعُ موجود، وما يقف فيه؛ والموجودُ الفارغُ غيرُ الغائب
     */
    public function in(mixed $row, array $around = [], mixed $whole = null): array
    {
        if ($this->isOfTheWhole) {
            return $this->walk($whole, 0);
        }

        if ($this->up > 0) {
            return array_key_exists($this->up - 1, $around) ? $this->walk($around[$this->up - 1], 0) : [false, null];
        }

        return $this->walk($row, 0);
    }

    /** @return array{0: bool, 1: mixed} */
    private function walk(mixed $in, int $from): array
    {
        for ($nth = $from, $steps = count($this->steps); $nth < $steps; $nth++) {
            if ($this->every[$nth]) {
                if (! is_array($in) || ! array_is_list($in)) {
                    return [false, null];
                }

                $found = array_filter(array_map(fn (mixed $one): array => $this->walk($one, $nth + 1), $in), static fn (array $one): bool => $one[0]);

                return [$found !== [] || $in === [], array_values(array_column($found, 1))];
            }

            if (is_array($this->steps[$nth])) {
                $these = self::bearing($in, $this->steps[$nth]);

                // أيُّ الاثنين مقصودٌ لا يستطيع أحدٌ أن يقوله، فهو موجودٌ وغيرُ معروف.
                if (count($these) !== 1) {
                    return [count($these) > 1, null];
                }

                $in = $these[0];

                continue;
            }

            // الأخيرُ في قائمة، مهما كان عددُها.
            $step = $this->steps[$nth] === -1 && is_array($in) && array_is_list($in) ? array_key_last($in) : $this->steps[$nth];

            if (! is_array($in) || $step === null || ! array_key_exists($step, $in)) {
                return [false, null];
            }

            $in = $in[$step];
        }

        return [true, $in];
    }

    /**
     * أشياءُ قائمةٍ تحمل كلمةً تحت اسم.
     *
     * @param  array{0: string, 1: string}  $step
     * @return list<mixed>
     */
    private static function bearing(mixed $in, array $step): array
    {
        return ! is_array($in) || ! array_is_list($in) ? [] : array_values(array_filter($in, static fn (mixed $one): bool => is_array($one) && is_scalar($one[$step[0]] ?? null) && FieldTold::plain($one[$step[0]]) === FieldTold::plain($step[1])));
    }

    /**
     * ما يقف في هذا الموضع في كلِّ شيءٍ من القوائم التي يدخلها، أو null حيث لا يملكه واحدٌ منها: مجموعُ البقيّة أصغرُ من
     * الحقّ ويبدو مجموعاً.
     *
     * @param  list<mixed>  $around
     * @return list<mixed>|null
     */
    public function inEach(mixed $row, array $around = [], mixed $whole = null): ?array
    {
        $first = array_search(true, $this->every, true);
        [$lists, $rest] = [new self($this->written, $this->up, $this->isOfTheWhole, array_slice($this->steps, 0, $first), array_slice($this->every, 0, $first)), new self($this->written, 0, false, array_slice($this->steps, $first + 1), array_slice($this->every, $first + 1))];
        $list = $lists->in($row, $around, $whole)[1];

        if (! is_array($list) || ! array_is_list($list)) {
            return null;
        }

        $all = [];

        foreach ($list as $one) {
            $below = $rest->findsSeveral() ? $rest->inEach($one) : (($at = $rest->in($one))[0] ? [$at[1]] : null);

            if ($below === null) {
                return null;
            }

            $all = [...$all, ...$below];
        }

        return $all;
    }

    /**
     * الصفوفُ في هذا الموضع، وكلٌّ مع ما يقف فيه.
     *
     * @return list<array{0: mixed, 1: list<mixed>}>|null null حيث لا قائمةَ في الموضع
     */
    public function rowsIn(mixed $answer): ?array
    {
        $rows = [[$answer, []]];

        foreach ($this->steps as $nth => $step) {
            $next = [];

            foreach ($rows as [$in, $around]) {
                if ($this->every[$nth]) {
                    if (! is_array($in) || ! array_is_list($in)) {
                        return null;
                    }

                    foreach ($in as $one) {
                        $next[] = [$one, $around];
                    }

                    continue;
                }

                if (is_array($step)) {
                    $these = self::bearing($in, $step);
                    [$in, $step] = [count($these) === 1 ? $these : [], 0];
                }

                if (! is_array($in) || ! array_key_exists($step, $in)) {
                    // تحت قائمةٍ: ما ليس عنده شيءٌ فليس عنده. وفي الأعلى هو شكلٌ آخر.
                    if (in_array(true, array_slice($this->every, 0, $nth), true)) {
                        continue;
                    }

                    return null;
                }

                $next[] = [$in[$step], [$in, ...$around]];
            }

            $rows = $next;
        }

        $all = [];

        foreach ($rows as [$list, $around]) {
            if ($list === null && $this->findsSeveral()) {
                continue;
            }

            if (! is_array($list) || ! array_is_list($list)) {
                return null;
            }

            foreach ($list as $one) {
                $all[] = [$one, $around];
            }
        }

        return $all;
    }
}
