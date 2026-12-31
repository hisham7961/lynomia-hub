<?php

namespace App\Support\Fabric\Intake;

use App\Models\Company;
use App\Models\Fabric\FabricPersonKey;
use App\Support\Sources\Odoo\CountryCodes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **ما يقوم مقامَ الشخص**: بصمةٌ لا تصنعها إلا هذه الشركة. والشخصُ نفسُه في الشركة الأخرى بصمةٌ أخرى.
 *
 * الحرفُ الأوّل يقول ممَّ صُنعت: `e` بريد، `t` هاتف، `a` حساب بنك، `n` رقمٌ في متجر، `x` لم يعد أحداً. ورقمُ المتجر لا يدلّ
 * على أحدٍ خارج متجره، فيجعله الإدخالُ رقمَ مصدره (`s`) قبل حفظه. والمفتاحُ مفتاحُ الشركة، مختومٌ بمفتاح التطبيق: من
 * بدّل مفتاحَ التطبيق أعاد ختمَه (`KeyRotation`)، ويبقى كلُّ شخصٍ من هو.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Intake/Persons.php
 */
final class Persons
{
    /** شكلُ البصمة المحفوظة */
    public const KEPT = '/^[etasx][0-9a-f]{64}$/';

    /** أقلُّ من هذا ليس هاتفَ أحد */
    private const LEAST_DIGITS = 7;

    /** ما تكتبه المتاجر حيث لم يُسمَّ أحد. ليس شخصاً، ولا هو واحدٌ في كلِّ مرّة */
    private const NOBODY = [
        'na', 'none', 'null', 'nil', 'no', 'not available', 'not applicable', 'unknown', 'undefined', 'guest', 'anonymous', 'nobody', 'empty', 'test',
        'لا يوجد', 'لايوجد', 'غير معروف', 'غير متوفر', 'غير محدد', 'زائر', 'ضيف', 'مجهول', 'بدون', 'لا شيء',
    ];

    /** بلدُ الشركة كما يُكتب في سجلّها. والاسمُ الإنجليزيُّ في `CountryCodes` */
    private const COUNTRIES = ['الكويت' => 'KW', 'السعودية' => 'SA', 'الإمارات' => 'AE', 'قطر' => 'QA', 'البحرين' => 'BH', 'عُمان' => 'OM', 'عمان' => 'OM', 'مصر' => 'EG', 'الأردن' => 'JO'];

    /** علامةُ البريد كما تقع في نصّ، وفي عنوان صفحة، وعريضة */
    private const AT = '(?:@|＠|﹫|%(?:25)*40|%(?:25)*EF%(?:25)*BC%(?:25)*A0|&#64;)';

    private const PLUS = '(?:\+|＋|﹢|%(?:25)*2B|&#43;)';

    /** @var array<string, string>|null */
    private static ?array $codes = null;

    /** @var array<string, string> */
    private array $keys = [];

    /** @var array<string, string> */
    private array $countries = [];

    /**
     * @param  string  $kind  `email` أو `phone` أو `account` أو `number`، أو كلمةٌ لمن هو (`customer`) فتقول القيمةُ نوعَها
     * @return ?string null حيث لا تدلّ القيمةُ على أحد: شرطةٌ أو صفرٌ أو «unknown»
     */
    public function digest(string $company, string $kind, string $value): ?string
    {
        [$letter, $plain] = $this->normal($company, $kind, $value);

        return $plain === null ? null : $letter . hash_hmac('sha256', "{$letter}|{$plain}", $this->key($company));
    }

    /** البصمةُ كما تُحفظ: من لا يُعرف إلا داخل متجرٍ يصير واحداً من ذلك المتجر */
    public function ofSource(string $company, string $source, string $digest): string
    {
        return $digest[0] === 'n' ? 's' . hash_hmac('sha256', "s|{$source}|{$digest}", $this->key($company)) : $digest;
    }

    /** ما يُحفظ من نصّ البنك في السجلّ: يُرى تغيّرُه ولا يُعاد نصُّه */
    public function ofText(string $company, string $text): string
    {
        return hash_hmac('sha256', "text|{$text}", $this->key($company));
    }

    /** معاملةٌ أُبطلت: مفتاحٌ صُنع فيها لم يعد موجوداً، وبصماتٌ به بعدها لا يعرفها أحد */
    public function forgetKeys(): void
    {
        $this->keys = [];
    }

    /** أفي النصّ عنوانٌ أو رقمٌ يُوصَل به إلى أحد؟ */
    public static function isReachedBy(string $text): bool
    {
        return self::withoutThem($text, isNumber: true) !== $text;
    }

    /**
     * @param  bool  $isSentence  في جملةٍ يُؤخذ كلُّ رقمٍ طويلٍ على أنه هاتف، وفي غيرها ما كُتب كهاتفٍ وحده
     * @param  bool  $isNumber  النصُّ رقمُ شيء، وقد يبدأ بصفرين ويطول كهاتف
     */
    public static function withoutThem(string $text, bool $isSentence = false, bool $isNumber = false): string
    {
        // سبعُ خاناتٍ أقلُّ الهاتف، وخمسَ عشرةَ علامةً فيها رقمان أقلُّ الحساب، وللعنوان علامتُه
        if (preg_match(strlen($text) < 15 ? '/^[A-Za-z ._-]*(?:[0-9][A-Za-z ._-]*){0,6}$/D' : '/^[A-Za-z ._-]*(?:[0-9][A-Za-z ._-]*)?$/D', $text) === 1) return $text;

        $part = '[^\s@<>"\',;:()\[\]]';
        $between = '(?:[\s().-]|%(?:25)*20)*';
        $text = (string) preg_replace("/{$part}+" . self::AT . "{$part}+/iu", '[…]', $text);
        $text = (string) preg_replace('/' . self::PLUS . "{$between}\\p{Nd}(?:{$between}\\p{Nd}){7,14}/iu", '[…]', $text);
        $text = (string) preg_replace_callback('/(?<![\p{L}\p{Nd}])[A-Z]{2}\d{2}(?:[ -]?[A-Z0-9]){11,30}(?![\p{L}\p{Nd}])/iu', static fn (array $found): string => self::isAnAccount($found[0]) ? '[…]' : $found[0], $text);
        // بصفرين قبل البلد، وفي مجموعاتٍ كما يُكتب الهاتف، أو في نصٍّ ليس رقمَ شيء
        $text = (string) preg_replace_callback('/(?<![\p{L}\p{Nd}])[0٠۰]{2}\p{Nd}+(?:[\s().-]+\p{Nd}+)*(?![\p{L}\p{Nd}])/u', static function (array $found) use ($isNumber): string {
            $digits = (string) preg_replace('/\D+/', '', self::inOurDigits($found[0]));

            return strlen($digits) >= 10 && strlen($digits) <= 17 && self::codeOf(substr($digits, 2)) !== '' && (! $isNumber || preg_match_all('/\s+\p{Nd}/u', $found[0]) >= 2) ? '[…]' : $found[0];
        }, $text);

        // رقمُ فاتورةٍ أو باركود قد يبدأ بأصفارٍ ويطول كهاتف
        return $isSentence ? (string) preg_replace('/(?<![\p{Nd}\p{L}])\p{Nd}(?:[\s().-]*\p{Nd}){6,16}(?![\p{Nd}\p{L}])/u', '[…]', $text) : $text;
    }

    /** أيمكن أن تكون القيمةُ أحداً من هذا النوع أصلاً، أيّاً كانت الشركة؟ */
    public static function canBe(string $kind, string $value): bool
    {
        return self::plain($kind, $value) !== null;
    }

    private static function inOurDigits(string $text): string
    {
        return strtr($text, array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹＠＋'), str_split('01234567890123456789@+')));
    }

    /** رقمُ حساب البنك يقول عن نفسه أصحيحٌ هو: باقيه على 97 واحد */
    private static function isAnAccount(string $text): bool
    {
        $text = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $text));
        $rest = 0;
        foreach (str_split(substr($text, 4) . substr($text, 0, 4)) as $sign) {
            foreach (str_split(ctype_alpha($sign) ? (string) (ord($sign) - 55) : $sign) as $digit) $rest = ($rest * 10 + (int) $digit) % 97;
        }

        return $rest === 1;
    }

    /**
     * ما أُعطي، بخاناتٍ من نوعٍ واحد وبلا ما حوله.
     *
     * @return ?array{0: string, 1: string} الحرفُ والنصّ؛ null حيث لا يدلّ على أحد
     */
    private static function plain(string $kind, string $value): ?array
    {
        $value = trim(Str::squish(self::inOurDigits($value)));
        $signs = trim((string) preg_replace('/[^\p{L}\p{Nd}]+/u', '', $value));
        // شرطاتٌ أو أصفارٌ وحدها، أو كلمةٌ لـ«لا أحد»
        if (ltrim($signs, '0') === '' || in_array(mb_strtolower($value), self::NOBODY, true) || in_array(mb_strtolower($signs), self::NOBODY, true)) return null;

        $isAddress = preg_match('/^[^\s@]+@[^\s@]+\.[^\s@.]+$/u', $value) === 1;

        return match (true) {
            $kind === 'email' || $isAddress => $isAddress ? ['e', mb_strtolower($value)] : null,
            $kind === 'phone' || (! in_array($kind, ['number', 'account'], true) && preg_match('/^(?:\+|00)[\s\d().-]{8,}$/', $value) === 1) => strlen(ltrim((string) preg_replace('/\D+/', '', $value), '0')) >= self::LEAST_DIGITS ? ['t', $value] : null,
            $kind === 'account' || preg_match('/^[A-Z]{2}\d{2}(?:\s?[A-Z0-9]){11,30}$/', $value) === 1 => preg_match_all('/\d/', $value) >= 4 ? ['a', mb_strtoupper((string) preg_replace('/[\s-]+/', '', $value))] : null,
            default => ['n', mb_strtolower($value)],
        };
    }

    /** @return array{0: string, 1: ?string} */
    private function normal(string $company, string $kind, string $value): array
    {
        [$letter, $plain] = self::plain($kind, $value) ?? ['', null];

        return [$letter, $letter === 't' ? $this->telephone($company, (string) $plain) : $plain];
    }

    /** الرقمُ يُكتب ببلده، أو بأصفار، أو كما يُطلب في بلده. والصفرُ الذي يُطلب به داخل البلد لا يبقى في واحدٍ منها */
    private function telephone(string $company, string $value): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', $value);
        $home = self::codes()[$this->country($company)] ?? '';
        $whole = match (true) {
            str_starts_with($value, '+') => $digits,
            str_starts_with($digits, '00') => substr($digits, 2),
            // ببلده بلا علامةٍ له: ما بقي رقمٌ كامل
            $home === '' || (str_starts_with($digits, $home) && strlen($digits) - strlen($home) >= self::LEAST_DIGITS) => $digits,
            default => $home . ltrim($digits, '0'),
        };
        $code = self::codeOf($whole);
        $whole = $code . ltrim(substr($whole, strlen($code)), '0');

        return strlen($whole) >= self::LEAST_DIGITS ? $whole : null;
    }

    /** ما يسبق للبلد، أطولُ ما يصدق، أو لا شيء */
    private static function codeOf(string $digits): string
    {
        foreach ([3, 2, 1] as $long) if (in_array($code = substr($digits, 0, $long), self::codes(), true)) return $code;

        return '';
    }

    /** @return array<string, string> */
    private static function codes(): array
    {
        return self::$codes ??= require resource_path('data/calling_codes.php');
    }

    /** رمزُ بلد الشركة، أو فراغٌ حيث لا يُعرف: الرقمُ عندها كما كُتب، ولا يُخمَّن بلد */
    private function country(string $company): string
    {
        return $this->countries[$company] ??= (function () use ($company): string {
            $told = trim((string) Company::withTrashed()->whereKey($company)->value('country'));

            return self::COUNTRIES[$told] ?? CountryCodes::fromName($told) ?? (preg_match('/^[A-Za-z]{2}$/', $told) === 1 ? strtoupper($told) : '');
        })();
    }

    private function key(string $company): string
    {
        return $this->keys[$company] ??= (function () use ($company): string {
            $kept = FabricPersonKey::query()->where('company_id', $company)->orderBy('id')->first();
            if ($kept === null) {
                $new = new FabricPersonKey(['company_id' => $company, 'secret' => bin2hex(random_bytes(32))]);
                DB::table('fabric_person_keys')->insertOrIgnore($new->getAttributes() + ['created_at' => now(), 'updated_at' => now()]);
                // من سبق صنعه. ومفتاحان = شخصان لواحد؛ والقراءةُ مقفلةٌ فترى ما أودعه غيرُنا للتوّ
                $kept = FabricPersonKey::query()->where('company_id', $company)->lockForUpdate()->firstOrFail();
            }

            return (string) $kept->secret;
        })();
    }
}
