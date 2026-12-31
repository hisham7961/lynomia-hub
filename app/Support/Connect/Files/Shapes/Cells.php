<?php

namespace App\Support\Connect\Files\Shapes;

use App\Support\Connect\Files\TableFile;
use App\Support\Connect\Files\Unwelcome;
use App\Support\Connect\Files\Written\Amounts;
use App\Support\Connect\Files\Written\Digits;
use App\Support\Connect\Files\Written\WrittenDays;
use App\Support\Fabric\Datasets\Field;
use App\Support\Fabric\Intake\Reads;
use Closure;
use DateTimeZone;

/**
 * ما تقوله خليّةٌ بنوع الحقل الذي هي له. الفارغةُ لا شيء، والتي تقول غيرَ ما ينبغي تُردّ: لا تُجعل صفراً ولا أقربَ ما يصحّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Shapes/Cells.php
 */
final readonly class Cells
{
    private const LONGEST_TEXT = 500;

    private const YES = ['yes', 'y', 'true', '1', 'نعم', 'صح'];

    private const NO = ['no', 'n', 'false', '0', 'لا', 'خطا'];

    /**
     * @param  string  $zone  ساعةُ الجدول، لوقتٍ لم تُقل منطقتُه
     * @param  Closure(string): ?string  $person  ما يُحفظ من شخص، ولا شيءَ حيث لم يُسمَّ أحد
     * @param  ?string  $home  منطقةُ المصدر: فيها يقع يومُ لحظةٍ قيلت منطقتُها. وnull حيث هي ساعةُ الجدول
     */
    public function __construct(private ?string $days, private ?string $amounts, private string $zone, private Closure $person, private ?string $home = null) {}

    /** @return array{0: mixed, 1: ?string} القيمة، وnull لا شيء، والعملةُ التي وقفت بجانب المبلغ */
    public function read(Field $field, string $said): array
    {
        $said = $field->type === 'key' ? TableFile::seen($said) : trim($said);
        if ($said === '') return [null, null];

        if ($field->type === 'money') {
            [$amount, $currency] = Amounts::read($said, (string) $this->amounts);

            return [self::kept($field, $amount ?? throw new Unreadable('not_an_amount', $field->key)), $currency];
        }

        return [match ($field->type) {
            'text' => $this->text($field, $said),
            'private' => mb_substr(Unwelcome::without($said), 0, 1000),
            'key' => $this->key($field, $said),
            'code' => $this->code($field, $said),
            'country' => KnownCodes::isACountry(strtoupper($said)) ? strtoupper($said) : throw new Unreadable('not_a_country', $field->key),
            'currency' => KnownCodes::exists(strtoupper($said)) ? strtoupper($said) : throw new Unreadable('not_a_currency', $field->key),
            'rate', 'quantity', 'decimal' => self::kept($field, Amounts::read((string) preg_replace('/[\s%٪]+$/u', '', $said), (string) $this->amounts)[0] ?? throw new Unreadable('not_a_number', $field->key)),
            'integer' => $this->whole($field, $said),
            'flag' => $this->flag($field, $said),
            'day' => WrittenDays::dayIn($said, (string) $this->days, $this->home ?? $this->zone, $this->zone) ?? throw new Unreadable('not_a_day', $field->key),
            'moment' => $this->moment($field, $said),
            'one_of' => $this->word($field, $said),
            'person' => ($this->person)($said),
            'list' => array_values(array_unique(array_filter(array_map(trim(...), preg_split('/[,;،|]/u', $said) ?: []), static fn (string $one): bool => $one !== ''))),
            default => throw new Unreadable('not_from_a_table', $field->key),
        }, null];
    }

    /** كسرٌ أطولُ ممّا يُحفظ كانت قاعدةُ البيانات تقرّبه بلا كلمة. وأصفارُ آخره لا تُعدّ */
    private static function kept(Field $field, string $read): string
    {
        $places = strlen(rtrim(explode('.', $read, 2)[1] ?? '', '0'));

        return $places > Reads::WHOLE[$field->type][1] ? throw new Unreadable('more_decimals_than_kept', $field->key) : $read;
    }

    private function text(Field $field, string $said): string
    {
        if (Unwelcome::isACard($said)) throw new Unreadable('card_number', $field->key);

        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', Unwelcome::without($said)), 0, self::LONGEST_TEXT);
    }

    /**
     * رقمُ المصدر يدخل كما هو. وبرنامجُ جداولَ جعل منه `1.0E+15` أضاع ما كان. والعمودُ الذي يحمل أرقامَ بطاقاتٍ يُترك كلُّه؛
     * هنا تُلقى واحدةٌ بين كلام.
     */
    private function key(Field $field, string $said): string
    {
        return match (true) {
            preg_match('/^\d(?:\.\d+)?[eE]\+?\d+$/D', $said) === 1 => throw new Unreadable('number_lost_its_digits', $field->key),
            ! Unwelcome::isACard($said) && Unwelcome::without($said) !== $said => throw new Unreadable('card_number', $field->key),
            mb_strlen($said) > 191 => throw new Unreadable('too_long', $field->key),
            default => $said,
        };
    }

    private function code(Field $field, string $said): string
    {
        $code = str_replace([' ', '/'], ['_', '-'], mb_strtolower(Digits::of($said)));

        return preg_match('/^[a-z0-9_.:-]{1,64}$/D', $code) === 1 ? $code : throw new Unreadable('not_a_code', $field->key);
    }

    private function whole(Field $field, string $said): int
    {
        $read = Amounts::read($said, $this->amounts ?? Amounts::POINT)[0];

        return $read !== null && preg_match('/^(-?\d{1,18})(?:\.0*)?$/D', $read, $whole) === 1 ? (int) $whole[1] : throw new Unreadable('not_a_whole_number', $field->key);
    }

    private function flag(Field $field, string $said): bool
    {
        $said = TableFile::plain(Digits::of($said));

        return match (true) {
            in_array($said, self::YES, true) => true,
            in_array($said, self::NO, true) => false,
            default => throw new Unreadable('not_yes_or_no', $field->key),
        };
    }

    private function moment(Field $field, string $said): string
    {
        $moment = WrittenDays::moment($said, (string) $this->days, $this->zone) ?? throw new Unreadable('not_a_day', $field->key);

        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** إحدى كلماتنا كيفما فُصلت. وما يقوله عمودٌ بغيرها يقوله الشكل */
    private function word(Field $field, string $said): string
    {
        $word = str_replace([' ', '-'], '_', mb_strtolower($said));

        return in_array($word, $field->words, true) ? $word : throw new Unreadable('word_not_known', $field->key);
    }
}
