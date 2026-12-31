<?php

namespace App\Support\Connect\Files\Bank;

use App\Support\Connect\Files\Ceiling;
use App\Support\Connect\Files\FileRefused;
use App\Support\Connect\Files\Found;
use App\Support\Connect\Files\Shapes\KnownCodes;
use App\Support\Connect\Files\Shapes\MadeKey;
use App\Support\Connect\Files\Stands;
use App\Support\Connect\Files\Unwelcome;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Intake\Intake;
use App\Support\Fabric\Intake\Persons;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Support\Arr;

/**
 * كشوفُ ملفٍّ تصير حركاتٍ وأرصدة، في قراءتين له.
 *
 * الأولى تقيس كلَّ كشفٍ على نفسه وتعرف أيَّ رقمٍ أعطاه البنكُ مرّتين، والثانيةُ تقول الصفوف. والحركةُ تقوم برقم البنك حيث لها
 * رقمُها، وإلا فبيومها ومبلغها ومرجعها وموضعها بين مثيلاتها، فكشفان يشتركان في أسبوعٍ يأتيان بكلِّ حركةٍ مرّة. ورقمٌ أعطاه
 * البنكُ لحركتين يميّزهما المبلغُ واليوم، هنا وبجانب ما دخل من قبل ({@see \App\Support\Connect\Files\Numbered}).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Bank/Statements.php
 */
final class Statements
{
    /** أطولُ رقمٍ يبقى كما هو، ومعه مكانٌ للمبلغ واليوم ({@see MadeKey::apart()}) */
    private const LONGEST_NUMBER = 150;

    /** أين قد يكتب البنكُ رقمَ الحساب نفسَه */
    private const MAY_NAME_IT = [Said::ACCOUNT => ['statement'], Said::ENTRY => ['number', 'instead_of', 'reference', 'about']];

    /** @var list<Section>|null */
    private ?array $sections = null;

    /** @var array<string, string> أرقامُ البنك علاماتٍ قصيرة => علامةُ المبلغ واليوم، وفراغٌ حيث أعطى الرقمَ لحركتين */
    private array $numbers = [];

    /** @var array<string, true> ما تعكسه حركاتُ هذا الملفّ: مرجعُه أو رقمُه، والمبلغُ معكوساً */
    private array $wanted = [];

    /** حركاتٌ تقف في أكثرَ من كشفٍ في الملفّ وهي واحدة */
    private int $repeated = 0;

    /** @var array<string, true> بمَ يُعرف رقمُ كلِّ حسابٍ في الملفّ حيث وقف في كلام. لا يُكتب، ويُنسى مع هذه القراءة */
    private array $signs = [];

    /** @var array<int, array<array-key, string>> بالكشف، أرقامٌ قالها كشفٌ يليه أو يسبقه في اليوم نفسِه فليست له، ومبلغُ كلٍّ منها */
    private array $taken = [];

    /** @var array<int, array<string, bool>> بالكشف: أفي ما قبلها ما ليس له؟ */
    private array $after = [];

    /**
     * @param  Closure(): iterable<int, array<string, mixed>>  $read  الملفُّ من أوّله كما في {@see Said}
     * @param  Closure(string): string  $account  ما يُحفظ من رقم الحساب
     * @param  Closure(string): ?string  $person  ما يُحفظ ممّن يقف في الجهة الأخرى
     * @param  Closure(list<array{by: string, name: string, amount: string}>): array<int, list<string>>  $earlier  مفاتيحُ ما دخل من قبل، برقم البنك (`number`) أو بالمرجع (`reference`) والمبلغ، بترتيب ما سُئل
     * @param  Closure(Section, list<Section>): array<array-key, string>  $touching  {@see \App\Support\Connect\Files\Touching::takenBy()}
     */
    public function __construct(
        private readonly Closure $read,
        private readonly Closure $account,
        private readonly string $zone,
        private readonly ?string $currency,
        private readonly Closure $person,
        private readonly Closure $earlier,
        private readonly Closure $touching,
    ) {}

    /** @return list<Section> */
    public function sections(): array
    {
        if ($this->sections !== null) return $this->sections;

        $this->sections = [];
        foreach ($this->said() as $line => $said) {
            if ($said['what'] === Said::ACCOUNT) {
                if (count($this->sections) >= Ceiling::MOST_STATEMENTS) throw new FileRefused(FileRefused::TOO_MANY_STATEMENTS, $line);
                $number = $said['number'];
                // رقمُ بطاقةٍ لا يُحفظ بأيِّ شكل: تكفي أرقامُه الأخيرة
                $digest = $number === null || $said['is_card'] ? null : ($this->account)($number);
                $this->sections[] = new Section($digest, $number === null ? null : Account::hint($number), $said['currency'] ?? $this->currency, $said['statement'], $said['made_at'], $said['is_whole'], $said['from'], $said['to'], $said['is_notice'] ?? false, $said['is_first'], $said['page'] ?? null);

                continue;
            }

            $section = end($this->sections);
            $isEntry = $said['what'] === Said::ENTRY;
            $number = $isEntry ? self::numberOf($said) : null;
            if ($section !== false) $section->hear($said, $isEntry && $number === null ? Steps::wordsOf(...self::itsWords($said)) : null);
            if (! $isEntry) continue;

            if ($number !== null) {
                $mark = hash('xxh128', $number, true);
                $its = hash('xxh128', MadeKey::apart('', $said), true);
                $this->numbers[$mark] = ($this->numbers[$mark] ?? $its) === $its ? $its : '';
            }
            foreach ($said['is_reversal'] ? self::namesOf($said) : [] as $name) $this->wanted[self::pair($name, Said::minus((string) $said['amount']))] = true;
        }

        return $this->sections;
    }

    /** كلامٌ عن الملفّ (اسمُه مثلاً) ولم يبقَ من أرقام حساباته فيه إلا آخرُها */
    public function without(string $said): string
    {
        $this->sections();

        return array_reduce(array_keys($this->signs), Account::without(...), $said);
    }

    /** كم حركةً وقفت في أكثرَ من كشف، متى قيلت الصفوف */
    public function repeated(): int
    {
        return $this->repeated;
    }

    /**
     * @param  ?string  $account  بصمةُ الحساب المطلوب وحدَه، حيث في الملفّ حساباتٌ عدّة
     * @return Generator<int, Found>
     */
    public function rows(?string $account = null): Generator
    {
        $sections = $this->sections();
        [$this->repeated, $this->after] = [0, []];
        $at = -1;
        /** @var array<int, array<string, int>> $places بالكشف */
        $places = [];
        [$others, $rest] = $this->besideEachOther($account);
        $balances = $reversals = [];
        /** @var array<string, array<string, string>> $answers */
        $answers = [];
        $section = $seen = null;

        foreach ($this->said() as $line => $said) {
            if ($said['what'] === Said::ACCOUNT) {
                // ما لُقي يلزم ما دام كشفٌ آخر يشاركه أيّامَه
                if (! isset($rest[$at])) unset($places[$at]);
                $section = $sections[++$at] ?? null;
                if ($account !== null && $section?->digest !== $account) $section = null;
                $seen = $section === null ? null : $this->seenAt($section);
                if ($section !== null) $this->taken[$at] ??= ($this->touching)($section, $account === null ? $sections : array_values(array_filter($sections, static fn (Section $one): bool => $one->digest === $account)));

                continue;
            }
            if ($section === null) continue;

            if ($said['what'] === Said::REFUSED) {
                yield Found::unread('movements', $line, $said['why'], $said['field']);
            } elseif ($said['what'] === Said::BALANCE) {
                if ($said['when'] !== 'opening') $balances[] = [$line, $said, $seen];
            } elseif ($said['what'] === Said::ENTRY) {
                if ($said['instead_of'] !== null) {
                    $before = self::usable($said['instead_of']);
                    yield $before === null ? Found::unread('movements', $line, 'key_not_usable', 'key') : Found::row('movements', $line, new Row($before, $seen, [], isGone: true));
                }
                if ($said['takes_back']) continue;

                $values = $this->movement($said, $section);
                if (is_string($values)) {
                    yield Found::unread('movements', $line, $values, 'currency');

                    continue;
                }
                [$key, $otherwise, $isApart] = $this->keysOf($said, $values, $places, $at, $others[$at] ?? []);
                if ($said['is_reversal']) {
                    $reversals[] = [$line, $key, $values, $seen, $otherwise, self::namesOf($said), $isApart];

                    continue;
                }

                foreach ($this->wanted === [] ? [] : self::namesOf($said) as $name) {
                    if (isset($this->wanted[$pair = self::pair($name, (string) $said['amount'])])) $answers[$pair][$key] = $key;
                }

                yield Found::row('movements', $line, new Row($key, $seen, $values), $otherwise, isApart: $isApart);
            }
        }

        $before = $this->beforeThis($reversals, $answers);
        foreach ($reversals as $nth => [$line, $key, $values, $seen, $otherwise, $names, $isApart]) {
            [$here, $earlier] = self::takesBack($names, Said::minus((string) $values['amount']), $answers, $before[$nth] ?? []);

            yield Found::row('movements', $line, new Row($key, $seen, $earlier === null ? $values : [...$values, 'reverses_key' => $earlier]), $otherwise, isReversal: true, takesBack: $here, isApart: $isApart);
        }

        yield from $this->balances($balances);
    }

    /**
     * ما دخل من قبلُ ويجيب لاسم ما تعكسه كلُّ واحدة، حيث لا شيءَ في هذا الملفّ يجيب له. يُسأل عنه كلُّه معاً.
     *
     * @param  list<array{0: int, 1: string, 2: array<string, mixed>, 3: ?CarbonImmutable, 4: ?string, 5: array<string, string>, 6: bool}>  $reversals
     * @param  array<string, array<string, string>>  $answers
     * @return array<int, array<string, list<string>>> بترتيبها، ثم بالاسم الذي سُئل به
     */
    private function beforeThis(array $reversals, array $answers): array
    {
        $asked = $of = [];
        foreach ($reversals as $nth => [, , $values, , , $names]) {
            $amount = Said::minus((string) $values['amount']);
            foreach ($names as $by => $name) {
                if (isset($answers[self::pair($name, $amount)])) continue;
                $asked[] = ['by' => $by, 'name' => $name, 'amount' => $amount];
                $of[] = [$nth, $by];
            }
        }

        $told = [];
        foreach ($asked === [] ? [] : ($this->earlier)($asked) as $at => $keys) $told[$of[$at][0]][$of[$at][1]] = $keys;

        return $told;
    }

    /**
     * ما تعكسه حركة، حيث تجيب لرقمها ومبلغها حركةٌ واحدةٌ لا غير، وإلا فلمرجعها. وأكثرُ من واحدةٍ لا يُخمَّن بينها.
     *
     * @param  array<string, string>  $names
     * @param  array<string, array<string, string>>  $answers
     * @param  array<string, list<string>>  $before
     * @return array{?string, ?string} رقمُ التي في هذا الملفّ، أو التي دخلت من قبل
     */
    private static function takesBack(array $names, string $amount, array $answers, array $before): array
    {
        foreach ($names as $by => $name) {
            $here = $answers[self::pair($name, $amount)] ?? [];
            if (count($here) === 1) return [(string) array_key_first($here), null];
            if ($here === [] && count($before[$by] ?? []) === 1) return [null, $before[$by][0]];
        }

        return [null, null];
    }

    /**
     * @param  array<string, mixed>  $said
     * @return array<string, mixed>|string قيمُها، أو لماذا ليست حركة
     */
    private function movement(array $said, Section $section): array|string
    {
        $currency = $said['currency'] ?? $section->currency;
        if ($currency === null || ! KnownCodes::exists($currency)) return $currency === null ? 'currency_unknown' : 'not_a_currency';
        $isElsewhere = $said['original_currency'] !== null && KnownCodes::exists($said['original_currency']);

        return array_filter([
            'state' => $said['state'], 'booked_on' => $said['booked_on'], 'value_on' => $said['value_on'], 'amount' => $said['amount'], 'currency' => $currency, 'kind' => $said['kind'],
            ...self::itsWords($said),
            'other_side' => $said['other_side'] === null ? null : ($this->person)($said['other_side']), 'fee' => $said['fee'],
            'original_amount' => $isElsewhere ? $said['original_amount'] : null, 'original_currency' => $isElsewhere ? $said['original_currency'] : null, 'rate' => $isElsewhere ? $said['rate'] : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * الرقمُ الذي تقوم به الحركة، والآخرُ الذي لها حيث يعرف ملفٌّ آخرُ رقمَها أحسن.
     *
     * @param  array<string, mixed>  $said
     * @param  array<string, mixed>  $values
     * @param  array<int, array<string, int>>  $places
     * @param  array<int, bool>  $others  كشوفٌ قبل هذا تشاركه أيّامَه => أيمضي هذا من حيث انتهت
     * @return array{0: string, 1: ?string, 2: bool} وأمثلُها عند كشفٍ يليه أو يسبقه في اليوم نفسِه، فهي غيرُها
     */
    private function keysOf(array $said, array $values, array &$places, int $at, array $others): array
    {
        $number = self::numberOf($said);
        if ($number === null) {
            $made = MadeKey::of('movements', $values);

            [$place, $isApart] = $this->placeOf($made, $places, $at, $others);

            return [MadeKey::placed($made, $place), null, $isApart];
        }

        // بعضُ البنوك تعطي الدفعةَ ورسومَها رقماً واحداً، أو إيجارَ كلِّ شهر. يميّزها المبلغُ واليوم
        $both = MadeKey::apart($number, $values);
        [$place, $isApart] = $this->placeOf($both, $places, $at, $others, $number, Stands::plain((string) $values['amount']));
        $keys = [MadeKey::placed($number, $place), MadeKey::placed($both, $place)];

        return [...($this->numbers[hash('xxh128', $number, true)] === '' ? array_reverse($keys) : $keys), $isApart];
    }

    /**
     * أيُّ واحدةٍ من متساوياتٍ هي. وكشفان في الملفّ يشتركان في يومٍ يقولان الحركاتِ نفسَها، ما لم يمضِ أحدُهما من حيث انتهى
     * الآخر.
     *
     * @param  array<int, array<string, int>>  $places
     * @param  array<int, bool>  $others
     * @param  ?string  $number  رقمُ البنك حيث هو، ومبلغُها: ورقمٌ لحركةٍ بمبلغٍ آخرَ يُعرف في {@see \App\Support\Connect\Files\Numbered}
     * @return array{int, bool}
     */
    private function placeOf(string $made, array &$places, int $at, array $others, ?string $number = null, string $amount = ''): array
    {
        $mark = hash('xxh128', $made, true);
        $before = 0;
        foreach ($others as $other => $goesOn) if ($goesOn) $before = max($before, $places[$other][$mark] ?? 0);

        $place = max($before, $places[$at][$mark] ?? 0) + 1;
        $isTaken = fn (int $one): bool => isset($this->taken[$at][MadeKey::placed($made, $one)]) || ($number !== null && ($this->taken[$at][MadeKey::placed($number, $one)] ?? null) === $amount);
        // يُذكر ما لُقي منها فلا يُمرّ على ما قبله لكلِّ مثيلة
        $isAfter = $this->after[$at][$mark] ?? ($this->taken[$at] !== [] && $before > 0 && Arr::some(range(1, $before), $isTaken));
        for (; $isTaken($place); $place++) $isAfter = true;
        $this->after[$at][$mark] = $isAfter;
        $places[$at][$mark] = $place;
        if (Arr::some(array_keys($others, false, true), static fn (int $other): bool => ($places[$other][$mark] ?? 0) >= $place)) $this->repeated++;

        return [$place, $isAfter];
    }

    /**
     * أيُّ كشوف الحساب يشارك ما قبله أيّاماً، وأيُّها يُذكر لما بعده.
     *
     * @return array{array<int, array<int, bool>>, array<int, true>}
     */
    private function besideEachOther(?string $account): array
    {
        $sections = array_filter($this->sections(), static fn (Section $one): bool => $account === null || $one->digest === $account);
        uasort($sections, static fn (Section $one, Section $other): int => $one->from <=> $other->from);
        $open = $others = $rest = [];

        foreach ($sections as $at => $section) {
            // بترتيب أيّامها، فلا تُقاس سنةٌ من الكشوف اليوميّة كلٌّ على كلّ
            $open = array_filter($open, static fn (int $one): bool => $sections[$one]->to >= $section->from);
            foreach ($open as $one) {
                if (! $section->sharesDaysWith($sections[$one])) continue;
                [$first, $second] = [min($at, $one), max($at, $one)];
                $others[$second][$first] = $sections[$second]->goesOnFrom($sections[$first]) || $sections[$first]->goesOnFrom($sections[$second]);
                $rest[$first] = true;
            }
            $open[] = $at;
        }

        return [$others, $rest];
    }

    /**
     * ما في الملفّ من أوّله. ورقمُ الحساب لا يُحفظ، والبنوكُ تكتبه في أرقام الحركات ومراجعها وكلامها: يذهب منها هنا قبل أن
     * يُقاس عليها شيء.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function said(): Generator
    {
        $signs = null;
        foreach (($this->read)() as $line => $said) {
            if ($said['what'] === Said::ACCOUNT) {
                $signs = $said['number'] === null ? null : Account::signs($said['number']);
                if ($signs !== null) $this->signs[$signs] = true;
            }
            // لحظةٌ قيلت منطقتُها بجانبها: يومُها بمنطقة المصدر، كما يضعها قارئُ الأنظمة ({@see \App\Support\Connect\Reading\Words})
            foreach ($said['placed'] ?? [] as $field => $moment) $said[$field] = CarbonImmutable::parse($moment)->setTimezone($this->zone)->toDateString();
            if ($signs !== null) {
                foreach (self::MAY_NAME_IT[$said['what']] ?? [] as $field) if ($said[$field] !== null) $said[$field] = Account::without($said[$field], $signs);
            }

            yield $line => $said;
        }
    }

    /**
     * الرقمُ الذي أعطاه البنك، كما يقوم به هنا.
     *
     * @param  array<string, mixed>  $said
     */
    private static function numberOf(array $said): ?string
    {
        return $said['number'] === null ? null : self::usable($said['number']);
    }

    /**
     * @param  array<string, mixed>  $said
     * @return array{reference: ?string, about: ?string}
     */
    private static function itsWords(array $said): array
    {
        // مرجعٌ هو عنوانُ أحدٍ ليس مرجعاً
        return ['reference' => $said['reference'] === null || str_contains($said['reference'], '@') ? null : Unwelcome::without($said['reference']), 'about' => $said['about'] === null ? null : Unwelcome::without($said['about'])];
    }

    /** وnull لما هو عنوانُ أحدٍ أو حسابُه، أو فيه رقمُ بطاقة. والطويلُ تقوم بصمتُه مكانَه: ما يُقطع آخرُه قد يصير رقمَ غيره */
    private static function usable(string $number): ?string
    {
        if (Unwelcome::without($number) !== $number) return null;
        if (mb_strlen($number) > self::LONGEST_NUMBER) return Persons::isReachedBy($number) ? null : 'd:' . hash('sha256', $number);

        return Intake::keyOf($number);
    }

    /**
     * بمَ تعرف الحركةُ وعكسُها أحدُهما الآخر.
     *
     * @param  array<string, mixed>  $said
     * @return array<string, string> `number` ثم `reference`
     */
    private static function namesOf(array $said): array
    {
        return array_filter(['number' => self::numberOf($said), 'reference' => $said['reference'] === null ? null : Unwelcome::without($said['reference'])], static fn (?string $one): bool => $one !== null);
    }

    /**
     * ما يقوله الملفُّ عن رصيد كلِّ يوم: ما انتهى به اليومُ حيث قيل، والكلمةُ الأخيرةُ فيه.
     *
     * @param  list<array{int, array<string, mixed>, ?CarbonImmutable}>  $told
     * @return Generator<int, Found>
     */
    private function balances(array $told): Generator
    {
        $last = [];
        foreach ($told as [$line, $said, $seen]) {
            $currency = $said['currency'] ?? $this->currency;
            if ($currency === null || ! KnownCodes::exists($currency)) {
                yield Found::unread('balances', $line, 'currency_unknown', 'currency');

                continue;
            }

            $key = "{$said['kind']}:{$currency}:{$said['on']}";
            $at = ($said['at'] === null ? $this->endOf((string) $said['on']) : CarbonImmutable::parse($said['at'], $this->zone))->utc();
            $rank = [$said['when'] === 'closing' && ($said['is_inside'] ?? false) === false, $seen?->getTimestamp() ?? 0];
            // ما انتهى به اليومُ لا يغيّره ما وقف في وسطه، أينما كُتب
            if (($last[$key][2] ?? $rank) <= $rank) $last[$key] = [$line, new Row($key, $seen, ['at' => $at->format('Y-m-d\TH:i:s\Z'), 'kind' => $said['kind'], 'amount' => $said['amount'], 'currency' => $currency]), $rank];
        }

        foreach ($last as [$line, $row]) yield Found::row('balances', $line, $row);
    }

    /** ما يقوله كشفٌ يصحّ للحظة صنعه، أو لنهاية آخر أيّامه */
    private function seenAt(Section $section): ?CarbonImmutable
    {
        return match (true) {
            $section->madeAt !== null => CarbonImmutable::parse($section->madeAt, $this->zone)->utc(),
            $section->to !== null || $section->closing !== null => $this->endOf($section->closing['on'] ?? (string) $section->to)->utc(),
            default => null,
        };
    }

    private function endOf(string $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day, $this->zone)->setTime(23, 59, 59);
    }

    private static function pair(string $reference, string $amount): string
    {
        return hash('xxh128', $reference . "\x1f" . rtrim(rtrim(str_contains($amount, '.') ? $amount : $amount . '.', '0'), '.'), true);
    }
}
