<?php

namespace App\Support\Fabric\Intake;

use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Field;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/**
 * **يقرأ الصفَّ بصرامةٍ على نوعه.** ما ليس مبلغاً يُردّ ولا يصير صفراً، وما لم يُقل ليس موجوداً، وما لا يسمّيه النوعُ يُترك،
 * والعنوانُ أو الهاتفُ داخل نصٍّ يُنزع منه. ولا كسرَ آلةٍ في الناتج: المبلغُ نصُّه كما قيل بلا أصفارٍ زائدة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Intake/Reads.php
 */
final class Reads
{
    /** بتوقيت UTC دائماً وبهذا الطول دائماً، فتُقارن اللحظتان نصّاً على المحرّكين */
    public const MOMENT = 'Y-m-d H:i:s.u';

    /** كم خانةً قبل الفاصلة وكم بعدها، كما تحملها الأعمدة */
    public const WHOLE = ['money' => [14, 6], 'rate' => [12, 12], 'quantity' => [14, 4], 'decimal' => [16, 8]];

    /** عملةُ كلِّ مبلغ. وما ليس هنا فبحقل `currency` في نوعه */
    public const IN = ['paid_amount' => 'paid_currency', 'cod_amount' => 'cod_currency', 'original_amount' => 'original_currency'];

    /** أسماءٌ ومبالغُها، بعملة الصفّ */
    public const PARTS_OF_AN_AMOUNT = ['price_parts'];

    /** جملٌ كتبها شخص: الرقمُ الطويلُ فيها هاتفُ أحد، وفي غيرها رقمُ شيء */
    private const SENTENCES = ['reason', 'cancel_reason', 'end_reason', 'failure', 'title', 'headline', 'query', 'city', 'from_city', 'origin', 'destination'];

    /** أرقامُ أشياء: قد تبدأ بصفرين وتطول كهاتف */
    private const NUMBERS = ['number', 'order_number', 'invoice_number', 'purchase_number', 'sku', 'barcode', 'lot', 'reference', 'bill', 'version'];

    /** يُحفظ من آخرها هذا القدرُ وحده: يُعرف به ولا يُكتب كلُّه */
    private const LAST = ['account_hint' => 4, 'declaration' => 6];

    private const MOST = 200;

    /** @var WeakMap<CarbonImmutable, string> لحظاتُ الحالات كما تُكتب: صفوفُ القائمة كثيراً ما تحمل لحظةً واحدة */
    private readonly WeakMap $seen;

    public function __construct(private readonly Persons $persons)
    {
        $this->seen = new WeakMap;
    }

    public function row(Dataset $set, Row $row, SourceScope $source, CarbonImmutable $now): Told
    {
        $key = self::key($row->key);
        $at = $row->seenAt === null ? null : $this->seen[$row->seenAt] ??= self::seen($row->seenAt->utc(), $now);
        if ($row->isGone) return new Told($key, $at, [], isGone: true);

        $sealed = [];
        [$body, $emptied, $assumed] = $this->fields($set, $row->values, $source, null, $sealed);
        foreach ($row->children as $name => $children) {
            $part = $set->children[$name] ?? throw new Broken('part_unknown', $name);
            // التوابعُ تأتي من جوابٍ لا نملك شكلَه
            if (! is_array($children)) throw new Broken('not_a_list', $name);
            $read = [];
            foreach ($children as $child) {
                try {
                    $its = self::key(is_array($child) ? $child['key'] ?? null : null);
                    if (isset($read[$its])) throw new Broken('key_twice', 'key');
                    [$read[$its], $emptied[$name][$its], $assumed[$name][$its]] = $this->fields($part, $child, $source, $body['currency'] ?? null, $sealed);
                } catch (Broken $broken) {
                    throw $broken->in($name);
                }
            }
            ksort($read, SORT_STRING);
            $body[$name] = array_map(static fn (string|int $its, array $one): array => ['key' => (string) $its] + $one, array_keys($read), $read);
        }

        return new Told($key, $at, $body, $sealed, emptied: $emptied, assumed: $assumed, workedOutFrom: $row->workedOutFrom);
    }

    /**
     * حالةٌ قُرئت من قبل. النصُّ المختومُ يبقى إن كان نصَّها، وإلا فالحالةُ بلاه: من قاله ثانيةً أعاده.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, ?string>  $words  مختومةً، كما تقوم بجانب الحقيقة الآن
     */
    public function again(Dataset $set, SourceScope $source, string $key, array $body, array $words): Told
    {
        $sealed = [];
        foreach ($words as $field => $closed) {
            if ($closed !== null && isset($body[$field]) && $this->persons->ofText($source->company, Crypt::decryptString($closed)) === $body[$field]) $sealed[$field] = $closed;
            else unset($body[$field]);
        }
        // ما لم يكن في الحالة يُقال فارغاً: الصفُّ الساكتُ عن حقلٍ يتركه كما هو
        $without = static fn (Dataset $one, array $its): array => array_fill_keys(array_keys(array_diff_key($one->fields, $its)), true);
        $emptied = $without($set, $body);
        foreach ($set->children as $name => $part) $emptied[$name] = array_map(static fn (array $one): array => $without($part, $one), array_column($body[$name] ?? [], null, 'key'));

        return new Told($key, null, $body, $sealed, emptied: $emptied);
    }

    /** المفتاحُ نصّاً، وما فيه من فراغٍ أو علامةٍ لا تُرى فراغٌ واحدٌ أو لا شيء. وما يُوصَل به إلى أحدٍ ليس مفتاحاً */
    public static function key(mixed $told): string
    {
        $key = is_int($told) || is_string($told) ? (string) $told : '';
        // أكثرُها علاماتٌ بسيطةٌ لا شيءَ بينها
        if (preg_match('/^[\x21-\x3f\x41-\x7e]{1,191}$/D', $key) === 1) return Persons::isReachedBy($key) ? throw new Broken('key_not_usable', 'key') : $key;
        if (! mb_check_encoding($key, 'UTF-8')) throw new Broken('key_not_usable', 'key');

        $key = trim((string) preg_replace(['/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]+/u', '/\p{Zs}/u'], ['', ' '], $key));

        return match (true) {
            $key === '' => throw new Broken('key_missing', 'key'),
            mb_strlen($key) > 191, preg_match('/[\x00-\x1f\x7f]/', $key) === 1, str_contains($key, '@'), Persons::isReachedBy($key) => throw new Broken('key_not_usable', 'key'),
            default => $key,
        };
    }

    /** الحقلُ الذي يقول عملةَ هذا، أو null لما ليس مبلغاً */
    public static function currencyOf(Field $field): ?string
    {
        return $field->type === 'money' || in_array($field->key, self::PARTS_OF_AN_AMOUNT, true) ? self::IN[$field->key] ?? 'currency' : null;
    }

    /** أيومُ اللحظة من أيّام التقويم؟ */
    public static function isADay(mixed $moment): bool
    {
        return ! is_string($moment) || (preg_match('/^\s*(\d{4})-(\d{2})-(\d{2})/', $moment, $of) === 1 && checkdate((int) $of[2], (int) $of[3], (int) $of[1]));
    }

    private static function seen(CarbonImmutable $seen, CarbonImmutable $now): string
    {
        if ($seen->year < 1900 || $seen->year > 2200) throw new Broken('not_a_moment', 'seen_at');
        // ساعةٌ متقدّمةٌ كانت ستمنع كلَّ ما يأتي بعدها
        if ($seen->getTimestamp() > $now->getTimestamp() + 86_400) throw new Broken('moment_ahead', 'seen_at');

        return $seen->format(self::MOMENT);
    }

    /**
     * @param  array<array-key, mixed>  $told
     * @param  array<string, string>  $sealed
     * @return array{0: array<string, mixed>, 1: array<string, true>, 2: array<string, true>} ما قيل، وما قيل فارغاً، وما يجيب عنه المصدر
     */
    private function fields(Dataset $set, array $told, SourceScope $source, ?string $above, array &$sealed): array
    {
        [$read, $emptied] = [[], []];
        foreach ($set->fields as $name => $field) {
            // ما ليس هنا لم يُقل عنه شيء. وما هنا فارغاً لم يعد معروفاً
            if (! array_key_exists($name, $told)) continue;
            $value = is_string($told[$name]) ? trim($told[$name]) : $told[$name];
            if ($value === null || $value === '') {
                $emptied[$name] = true;

                continue;
            }
            try {
                $one = $this->value($field, $value, $source, $sealed);
            } catch (Broken $broken) {
                throw new Broken($broken->why, $name);
            }
            if ($one !== null && $one !== []) $read[$name] = $one;
            else $emptied[$name] = true;
        }

        $before = $read;
        if (isset($set->fields['is_tax_inside']) && $source->isTaxInside !== null) $read['is_tax_inside'] ??= $source->isTaxInside;
        $read = self::withItsCurrency($set, $read, $source, $above);
        $assumed = array_fill_keys(array_keys(array_diff_key($read, $before, $emptied)), true);

        foreach ($set->required() as $name) if (! isset($read[$name])) throw new Broken($set->fields[$name]->type === 'currency' ? 'currency_unknown' : 'field_missing', $name);

        return [$read, $emptied, $assumed];
    }

    /**
     * عملةُ المبلغ ما قاله صفُّه، وإلا ما هو تابعٌ له، وإلا عملةُ المصدر. وبلا واحدةٍ ليس مبلغاً. وما دُفع أو سيُحصَّل قد يكون
     * بعملةٍ غير عملة الصفّ: فإن لم يكن الصفُّ بعملة مصدره لم يُعرف بأيِّهما هو، فلا بدّ أن يُقال.
     *
     * @param  array<string, mixed>  $read
     * @return array<string, mixed>
     */
    private static function withItsCurrency(Dataset $set, array $read, SourceScope $source, ?string $above): array
    {
        foreach ($set->fields as $name => $field) {
            if (! isset($read[$name]) || ($in = self::currencyOf($field)) === null) continue;
            // نوعٌ لا مكانَ فيه للعملة: بعملة أصله
            if (isset($set->fields[$in])) {
                // ما دُفع بعملةٍ أخرى فبعملةٍ أخرى: عملةُ المصدر لا تقول عنه شيئاً
                $read[$in] ??= $above ?? match (true) {
                    $in === 'original_currency', $in !== 'currency' && isset($read['currency']) && $read['currency'] !== $source->currency => null,
                    default => $source->currency,
                } ?? throw new Broken('currency_unknown', $in);
            }
        }

        return $read;
    }

    /** @param array<string, string> $sealed */
    private function value(Field $field, mixed $value, SourceScope $source, array &$sealed): mixed
    {
        return match ($field->type) {
            'text' => self::cut(Persons::withoutThem(self::text($value), in_array($field->key, self::SENTENCES, true), in_array($field->key, self::NUMBERS, true)), 500),
            'code' => self::code(self::lastOf($field->key, self::text($value))),
            'key' => self::keyOf($value),
            'country' => preg_match('/^[a-z]{2}$/iD', $code = self::text($value)) === 1 ? strtoupper($code) : throw new Broken('not_a_country'),
            'currency' => preg_match('/^[a-z]{3}$/iD', $code = self::text($value)) === 1 ? strtoupper($code) : throw new Broken('not_a_currency'),
            'money' => self::number($value, self::WHOLE['money'][0], self::WHOLE['money'][1], 'not_an_amount'),
            'rate', 'quantity', 'decimal' => self::number($value, self::WHOLE[$field->type][0], self::WHOLE[$field->type][1], 'not_a_number'),
            'integer' => self::integer($value),
            'flag' => match (is_string($value) ? strtolower($value) : $value) {
                true, 1, '1', 'true', 'yes' => true,
                false, 0, '0', 'false', 'no' => false,
                default => throw new Broken('not_a_flag'),
            },
            'moment' => self::moment($value, $source->zone),
            'day' => self::day($value),
            'one_of' => is_string($value) && in_array($value, $field->words, true) ? $value : throw new Broken('word_unknown'),
            'person' => is_string($value) && preg_match('/^[etasnx][0-9a-f]{64}$/D', $value) === 1 ? $this->persons->ofSource($source->company, $source->source, $value) : throw new Broken('person_in_clear'),
            'private' => $this->sealed($field->key, self::text($value), $source, $sealed),
            'list' => self::list($value),
            'map' => self::map($value, in_array($field->key, self::PARTS_OF_AN_AMOUNT, true)),
            default => throw new Broken('word_unknown'),
        };
    }

    private static function text(mixed $value): string
    {
        if (is_int($value) || is_float($value)) return (string) json_encode($value);
        // كلماتٌ بسيطةٌ بينها فراغٌ واحد: كما ينبغي
        if (is_string($value) && preg_match('/^[\x21-\x7e]+(?: [\x21-\x7e]+)*$/D', $value) === 1) return $value;
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) throw new Broken('not_a_text');

        return Str::squish((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value));
    }

    private static function cut(string $text, int $most): string
    {
        return mb_strlen($text) > $most ? mb_substr($text, 0, $most - 1) . '…' : $text;
    }

    /** آخرُ رقمٍ يُحفظ بعضُه. وما ليس أطولَ من ذلك يبقى */
    private static function lastOf(string $field, string $text): string
    {
        $signs = (string) preg_replace('/[^\p{L}\p{Nd}]+/u', '', $text);

        return isset(self::LAST[$field]) && mb_strlen($signs) > self::LAST[$field] ? mb_substr($signs, -self::LAST[$field]) : $text;
    }

    /** رمزٌ يسمّي أحداً يُترك. ورمزٌ بخطٍّ آخر يُكتب بخطّنا، فيبقى الاثنان اثنين */
    private static function code(string $text): ?string
    {
        if (Persons::isReachedBy($text)) return null;
        $code = trim((string) preg_replace('/[^a-z0-9_.:-]+/', '_', strtolower(Str::ascii($text))), '_');

        return match (true) {
            strlen($code) > 120 => throw new Broken('too_long'),
            $code === '' => throw new Broken('not_a_text'),
            default => $code,
        };
    }

    private static function keyOf(mixed $value): string
    {
        try {
            return self::key($value);
        } catch (Broken) {
            throw new Broken('key_not_usable');
        }
    }

    private static function number(mixed $value, int $whole, int $places, string $why): string
    {
        // الكسرُ من JSON يُكتب كما كان فيه
        $text = is_int($value) || is_float($value) ? (string) json_encode($value) : $value;
        // رقمٌ بسيطٌ يتّسع له العمود: تُنزع أصفارُ آخره وحدها
        if (is_string($text) && strlen($text) <= 60 && preg_match('/^(-?)(0|[1-9]\d*)(?:\.(\d+))?$/D', $text, $of) === 1 && strlen($of[2]) < $whole) {
            $after = rtrim($of[3] ?? '', '0');

            return $after === '' ? ($of[2] === '0' ? '0' : $of[1] . $of[2]) : $of[1] . $of[2] . '.' . $after;
        }
        if (! is_string($text) || strlen($text) > 60 || preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:e[+-]?\d{1,2})?$/iD', $text) !== 1) throw new Broken($why);

        $number = BigDecimal::of($text)->strippedOfTrailingZeros();
        // العمودُ يقرّب، وما يُقرَّب إلى أعلى قد يزيد خانة
        if (strlen(ltrim((string) $number->abs()->toScale($places, RoundingMode::HALF_UP)->toScale(0, RoundingMode::DOWN), '0')) > $whole) throw new Broken('too_large');

        return (string) $number;
    }

    private static function integer(mixed $value): int
    {
        $number = self::number($value, 18, 0, 'not_a_number');

        return str_contains($number, '.') ? throw new Broken('not_a_number') : (int) $number;
    }

    private static function moment(mixed $value, string $zone): string
    {
        try {
            $moment = match (true) {
                $value instanceof DateTimeInterface => CarbonImmutable::instance($value),
                // بلا منطقةٍ: بساعة المصدر. ويومٌ وحدَه ليس لحظة
                is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?\s?(Z|[+-]\d{2}:?\d{2})?$/D', $value) === 1 => CarbonImmutable::parse($value, $zone),
                default => null,
            };
        } catch (Throwable) {
            $moment = null;
        }
        // الحادي والثلاثون من فبراير ليس الثالثَ من مارس
        if ($moment === null || ! self::isADay($value) || $moment->year < 1900 || $moment->year > 2200) throw new Broken('not_a_moment');

        return $moment->utc()->format(self::MOMENT);
    }

    private static function day(mixed $value): string
    {
        $day = $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
        if (! is_string($day) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $of) !== 1 || ! checkdate((int) $of[2], (int) $of[3], (int) $of[1]) || $of[1] < '1900' || $of[1] > '2200') throw new Broken('not_a_day');

        return $day;
    }

    /** @param array<string, string> $sealed */
    private function sealed(string $field, string $text, SourceScope $source, array &$sealed): string
    {
        $sealed[$field] = Crypt::encryptString(self::cut($text, 2000));

        return $this->persons->ofText($source->company, $text);
    }

    /** @return list<string> */
    private static function list(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > self::MOST) throw new Broken('not_a_list');

        return array_values(array_unique(array_filter(array_map(static fn (mixed $one): string => self::inside($one, 'not_a_list'), $value), static fn (string $one): bool => $one !== '')));
    }

    /**
     * @param  bool  $isOfAmounts  كلُّ قيمةٍ مبلغ، ولا يُترك منها شيءٌ بلا كلمة
     * @return array<string, string>
     */
    private static function map(mixed $value, bool $isOfAmounts): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value)) || count($value) > self::MOST) throw new Broken('not_a_map');

        $read = [];
        foreach ($value as $name => $one) {
            $code = self::code(self::text($name));
            if ($one === null || $one === '' || ($code === null && ! $isOfAmounts)) continue;
            $one = $isOfAmounts ? self::number($one, self::WHOLE['money'][0], self::WHOLE['money'][1], 'not_an_amount') : self::inside($one, 'not_a_map');
            // اسمان صارا رمزاً واحداً: لا يقوم الثاني مكانَ الأوّل
            if ($code === null || (isset($read[$code]) && ($isOfAmounts || $read[$code] !== $one))) throw new Broken($code === null ? 'not_a_map' : 'name_twice');
            $read[$code] = $one;
        }
        ksort($read, SORT_STRING);

        return $read;
    }

    private static function inside(mixed $value, string $why): string
    {
        return is_array($value) || is_object($value) ? throw new Broken($why) : self::cut(Persons::withoutThem(self::text(is_bool($value) ? ($value ? 'yes' : 'no') : $value)), 200);
    }
}
