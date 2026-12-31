<?php

namespace App\Support\Money;

use App\Support\Finance\Currency;
use App\Support\Metrics\Metric;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Support\Htmlable;

/**
 * **الرقمُ كما يُكتب للعين** — أربعُ حالاتٍ لا خامسةَ لها: معلومٌ، وتقديرٌ يُسمَّى تقديراً، ومدىً بين حدّين، ومجهولٌ بسببه.
 *
 * المبلغُ بمنازل عملته، وأرقامُه معزولةُ الاتجاه (`bdi`) فلا تنتقل الإشارةُ ولا «٪» إلى الطرف الآخر في العربية ولا الإنجليزية.
 * والمجهولُ لا يُكتب صفراً ولا شرطةً بلا كلام: يقول لماذا.
 *
 * في القالب `@money($مبلغ, $عملة, $لماذا؟)`، أو `{{ $figure }}` لما حالتُه أكثرُ من مبلغ.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/components/ui/FigureText.vue وlib/metric.js
 */
final readonly class Figure implements Htmlable, \Stringable
{
    public const KNOWN = 'known';

    public const ESTIMATED = 'estimated';

    public const RANGE = 'range';

    public const UNKNOWN = 'unknown';

    private function __construct(public string $state, private string $digits, private ?string $high, private string $unit, public ?string $why, private bool $short = false)
    {
    }

    /** مبلغٌ في Hub كما هو في عموده. وnull مجهولٌ لا صفر */
    public static function amount(float|int|string|null $amount, ?string $currency = null, ?string $why = null, bool $signed = false): self
    {
        if ($amount === null || $amount === '') return self::unknown($why);

        return new self(self::KNOWN, self::signs(self::written($amount, $currency), $signed), null, trim((string) $currency), null);
    }

    /** رقمُ سجلِّ المقاييس أو مبلغٌ عشريّ، بسببه إن غاب */
    public static function of(Metric|Money|null $figure, bool $signed = false): self
    {
        $money = $figure instanceof Metric ? $figure->value : $figure;
        if ($money === null) return self::unknown($figure instanceof Metric ? $figure->why() : null);

        return new self(self::KNOWN, $money->forHumans($signed), null, CurrencyCode::label($money->currency), null);
    }

    /** ما نعرف حدَّيه ولا نعرف أين هو بينهما: لا يُعرض وسطُه رقماً */
    public static function range(float|int|string $low, float|int|string $high, ?string $currency = null, ?string $basis = null): self
    {
        return new self(self::RANGE, self::signs(self::written($low, $currency)), self::signs(self::written($high, $currency)), trim((string) $currency), $basis);
    }

    public static function unknown(?string $why = null): self
    {
        return new self(self::UNKNOWN, '', null, '', filled($why) ? $why : null);
    }

    /** الرقمُ نفسُه، مع القول إنه تقديرٌ وعلامَ بُني */
    public function estimated(string $basis): self
    {
        return $this->state === self::KNOWN ? new self(self::ESTIMATED, $this->digits, null, $this->unit, $basis) : $this;
    }

    /** **للبطاقة وحدَها**: المبلغُ مختصراً (`ShortAmount`) وكاملُه مكتوبٌ تحته. وما لا يقصر يبقى كما هو */
    public function card(): self
    {
        if ($this->state === self::UNKNOWN || (self::brief($this->digits)['unit'] === '' && ($this->high === null || self::brief($this->high)['unit'] === ''))) return $this;

        return new self($this->state, $this->digits, $this->high, $this->unit, $this->why, true);
    }

    /** الأرقامُ وحدَها حيث العملةُ في رأس العمود: كاملةٌ أبداً، والمجهولُ كلمة. نصٌّ عشريٌّ بمنازل عملته */
    public static function digits(?string $decimal, bool $signed = false): string
    {
        return $decimal === null ? 'غير معلوم' : Money::group($decimal, $signed);
    }

    public function isKnown(): bool
    {
        return $this->state !== self::UNKNOWN;
    }

    /** حيث لا ترميز: إشعارٌ أو سجلٌّ أو ملفّ */
    public function text(): string
    {
        if ($this->short) return $this->shortText();

        return match ($this->state) {
            self::UNKNOWN => 'غير معلوم' . ($this->why === null ? '' : ': ' . $this->why),
            self::RANGE => "بين {$this->digits} و{$this->high}" . $this->after(),
            self::ESTIMATED => $this->digits . $this->after() . ' (تقدير: ' . $this->why . ')',
            default => $this->digits . $this->after(),
        };
    }

    public function toHtml(): string
    {
        $unit = $this->unit === '' ? '' : ' <small>' . e($this->unit) . '</small>';
        $why = $this->why === null ? '' : '<small>' . e($this->why) . '</small>';
        if ($this->short) return $this->shortHtml($unit, $why);

        return match ($this->state) {
            self::UNKNOWN => '<span class="fig nil">غير معلوم' . ($why === '' ? '' : ' ' . $why) . '</span>',
            self::RANGE => '<span class="fig">بين ' . self::run($this->digits) . ' و' . self::run((string) $this->high) . $unit . ($why === '' ? '' : ' ' . $why) . '</span>',
            self::ESTIMATED => '<span class="fig">' . self::run($this->digits) . $unit . ' <small>تقدير: ' . e((string) $this->why) . '</small></span>',
            default => '<span class="fig">' . self::run($this->digits) . $unit . '</span>',
        };
    }

    public function __toString(): string
    {
        return $this->text();
    }

    private function shortText(): string
    {
        $say = function (string $digits): string {
            $p = self::brief($digits);

            return ($p['about'] ? ShortAmount::ABOUT . ' ' : '') . $p['number'] . ($p['unit'] === '' ? '' : ' ' . $p['unit']);
        };

        return ($this->high === null ? $say($this->digits) : 'بين ' . $say($this->digits) . ' و' . $say($this->high)) . $this->after()
            . ' (' . $this->digits . ($this->high === null ? '' : ' إلى ' . $this->high) . ($this->state === self::ESTIMATED ? '، تقدير: ' . $this->why : '') . ')';
    }

    private function shortHtml(string $unit, string $why): string
    {
        $say = function (string $digits): string {
            $p = self::brief($digits);

            return ($p['about'] ? ShortAmount::ABOUT . ' ' : '') . self::run($p['number']) . ($p['unit'] === '' ? '' : ' ' . $p['unit']);
        };
        $exact = ' <small class="ex">' . self::run($this->digits) . ($this->high === null ? '' : ' إلى ' . self::run($this->high)) . '</small>';

        return '<span class="fig sh">' . ($this->high === null ? $say($this->digits) : 'بين ' . $say($this->digits) . ' و' . $say($this->high)) . $unit . $exact
            . ($this->state === self::ESTIMATED ? ' <small>تقدير: ' . e((string) $this->why) . '</small>' : ($why === '' ? '' : ' ' . $why)) . '</span>';
    }

    /** @return array{about: bool, number: string, unit: string} */
    private static function brief(string $digits): array
    {
        $plain = strtr($digits, [',' => '', '−' => '-', '+' => '']);

        return ShortAmount::parts($plain, strlen((string) strrchr($plain, '.')) - (str_contains($plain, '.') ? 1 : 0), str_starts_with($digits, '+'));
    }

    /** النصُّ العشريُّ يُكتب كما هو بلا مرورٍ بعائم؛ وعمودٌ عائمٌ في الوحدات القديمة من مُنسِّقه القائم */
    private static function written(float|int|string $amount, ?string $currency): string
    {
        if (is_float($amount) || CurrencyCode::iso(filled($currency) ? $currency : Currency::base()) === null || preg_match('/^[+-]?\d+(\.\d+)?$/D', (string) $amount) !== 1) return Currency::format($amount, $currency);

        return strtr(Money::group((string) BigDecimal::of((string) $amount)->toScale(Currency::decimals($currency), RoundingMode::HalfUp)), ['−' => '-']);
    }

    private function after(): string
    {
        return $this->unit === '' ? '' : ' ' . $this->unit;
    }

    private static function run(string $digits): string
    {
        return '<bdi dir="ltr">' . e($digits) . '</bdi>';
    }

    /** السالبُ بعلامة الطرح لا بشرطةٍ تنكسر في آخر السطر، والموجبُ بعلامته حيث يُطلب */
    private static function signs(string $digits, bool $signed = false): string
    {
        if (str_starts_with($digits, '-')) return trim($digits, '-0.,') === '' ? ltrim($digits, '-') : '−' . substr($digits, 1);

        return $signed && trim($digits, '0.,') !== '' ? '+' . $digits : $digits;
    }
}
