<?php

namespace App\Support\Law\Facts;

use App\Support\Law\Countries;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/FactField.php
 *
 * قيمةُ الحقيقة: ما يُقبل في كلِّ حقلٍ من `FactKey`، وكيف يُحفظ نصّاً، وكيف يُقال. الأرقامُ عشريّةٌ نصّاً، ولا عددَ عائماً
 */
final class FactShape
{
    public const MONTHS = [1 => 'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];

    /** @param array<string, mixed> $in @return array<string, string> ما يُحفظ: حقولُ المفتاح المعلنة وحدَها، بلا فراغ */
    public static function read(string $key, array $in): array
    {
        $fields = FactKey::KEYS[$key]['fields'] ?? [];
        $out = $wrong = [];
        if (array_diff_key($in, $fields) !== []) $wrong['value'] = 'في الطلب حقلٌ لا يعرفه «' . FactKey::label($key) . '».';
        foreach ($fields as $f => $spec) {
            [$type, $label] = $spec;
            $v = trim(hub_str($in[$f] ?? null));
            if (! in_array($type, ['text', 'choice', 'entity'], true)) $v = str_replace('٫', '.', Digits::latin($v));
            if ($v === '') {
                if ($spec[2] ?? false) $wrong["value.$f"] = "اكتب «{$label}».";

                continue;
            }
            [$kept, $why] = self::one($type, $v, $spec[3] ?? []);
            $kept === null ? $wrong["value.$f"] = "«{$label}»: {$why}" : $out[$f] = $kept;
        }
        if ($wrong === []) $wrong = self::together($key, $out);
        if ($wrong !== []) throw ValidationException::withMessages($wrong);

        return $out;
    }

    /** @param array<string, string> $choices @return array{0: ?string, 1: string} ما يُحفظ، أو لماذا لا */
    private static function one(string $type, string $v, array $choices): array
    {
        $yes = fn (bool $ok, string $kept, string $why) => $ok ? [$kept, ''] : [null, $why];
        $d = in_array($type, ['percent', 'amount'], true) ? self::decimal($v) : null;

        return match ($type) {
            'percent' => $yes($d !== null && $d->isPositive() && ! $d->isGreaterThan(100) && $d->getScale() <= 6, self::plain($d), 'رقمٌ أكبر من صفر حتى 100، بستّ منازل على الأكثر.'),
            'amount' => $yes($d !== null && ! $d->isNegative() && $d->getScale() <= 6, self::plain($d), 'رقمٌ موجب بلا فواصل آلاف، مثل 2500.000.'),
            'whole' => $yes(preg_match('/^\d{1,12}$/D', $v) === 1, ltrim($v, '0') ?: '0', 'عددٌ صحيح بالأرقام.'),
            'country' => $yes(isset(Countries::NAMES[$v]), $v, 'اختر دولةً من القائمة.'),
            'currency' => $yes(preg_match('/^[A-Z]{3}$/D', (string) CurrencyCode::iso($v)) === 1, (string) CurrencyCode::iso($v), 'رمزُ العملة بثلاثة أحرف، مثل KWD.'),
            'date' => $yes(self::isDay($v), $v, 'تاريخٌ صحيح.'),
            'month' => $yes(isset(self::MONTHS[(int) $v]) && ctype_digit($v), (string) (int) $v, 'شهرٌ من 1 إلى 12.'),
            'day' => $yes(ctype_digit($v) && (int) $v >= 1 && (int) $v <= 31, (string) (int) $v, 'يومٌ من 1 إلى 31.'),
            'four' => $yes(preg_match('/^\d{4}$/D', $v) === 1, $v, 'أربعةُ أرقامٍ لا أكثر.'),
            'email' => $yes(filter_var($v, FILTER_VALIDATE_EMAIL) !== false, $v, 'بريدٌ صحيح.'),
            'choice' => $yes(isset($choices[$v]), $v, 'اختر من القائمة.'),
            'entity' => $yes(preg_match('/^[0-9a-f-]{36}$/iD', $v) === 1, strtolower($v), 'اختر كياناً من القائمة.'),
            default => $yes(mb_strlen($v) <= 500, hub_fit($v, 500) ?? '', 'حتى 500 حرف.'),
        };
    }

    /** ما لا يصحّ مجتمعاً @param array<string, string> $v @return array<string, string> */
    private static function together(string $key, array $v): array
    {
        $n = fn (string $f): ?BigDecimal => isset($v[$f]) ? BigDecimal::of($v[$f]) : null;

        return array_filter(match ($key) {
            'director' => ['value.term_ends_on' => isset($v['appointed_on'], $v['term_ends_on']) && $v['term_ends_on'] < $v['appointed_on'] ? 'نهايةُ الولاية قبل يوم التعيين.' : null],
            'share_capital' => [
                'value.paid_up' => $n('paid_up')?->isGreaterThan($n('amount') ?? 0) ? 'المدفوعُ أكبرُ من المصدَر.' : null,
                'value.authorised' => $n('authorised')?->isLessThan($n('amount') ?? 0) ? 'المصدَرُ أكبرُ من المصرَّح به.' : null],
            'limit' => ['value.currency' => isset($v['amount']) && ! isset($v['currency']) ? 'اكتب عملةَ المبلغ.' : null],
            'fiscal_year' => ['value.day' => isset($v['month'], $v['day']) && ! checkdate((int) $v['month'], (int) $v['day'], 2001) ? 'لا يومَ بهذا الرقم في ذلك الشهر من كلِّ سنة.' : null],
            default => [],
        });
    }

    /** نصٌّ عشريّ، أو null لما ليس رقماً */
    public static function decimal(?string $v): ?BigDecimal
    {
        return $v !== null && preg_match('/^\d{1,18}(\.\d{1,12})?$/D', $v) === 1 ? BigDecimal::of($v) : null;
    }

    public static function plain(?BigDecimal $d): string
    {
        return $d === null ? '' : (string) $d->strippedOfTrailingZeros();
    }

    /** يومٌ مضى يُقرأ الملفُّ فيه، وإلا فاليوم */
    public static function day(string $asked): string
    {
        return self::isDay($asked) && $asked < today()->toDateString() ? $asked : today()->toDateString();
    }

    public static function isDay(?string $v): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', (string) $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $m[1] >= '1700';
    }

    /** قيمةُ حقلٍ كما تُقرأ. والكيانُ يُسمّيه القارئُ لمن يصله وحدَه @param array<string, string> $v */
    public static function say(string $key, string $field, array $v): string
    {
        $x = $v[$field] ?? '';
        $spec = FactKey::KEYS[$key]['fields'][$field] ?? ['text', $field];
        $coin = CurrencyCode::label($v['currency'] ?? '');

        return match ($spec[0]) {
            'percent' => $x . '٪',
            'amount' => trim(Money::group($x) . ' ' . $coin),
            'whole' => Money::group($x),
            'country' => Countries::name($x) ?? $x,
            'currency' => CurrencyCode::label($x),
            'month' => self::MONTHS[(int) $x] ?? $x,
            'choice' => $spec[3][$x] ?? $x,
            'entity' => 'كيانٌ عندنا',
            default => $x,
        };
    }

    /** الحقيقةُ في سطر @param array<string, string> $v */
    public static function headline(string $key, array $v): string
    {
        $say = fn (string $f) => isset($v[$f]) ? self::say($key, $f, $v) : '';
        $join = fn (string ...$p) => implode('، ', array_filter($p, fn ($x) => $x !== ''));

        return match ($key) {
            'share_capital' => $say('amount') . ($say('share_class') === '' ? '' : ' (' . $say('share_class') . ')'),
            'registered_address' => $join($say('address'), $say('country')),
            'branch', 'market' => $join($say('label'), $say('country')),
            'employee_count' => $say('count'),
            'fiscal_year' => 'تبدأ ' . $say('day') . ' ' . $say('month'),
            'bank_account' => $join($say('bank'), $say('label')),
            'has_none', 'has_none_private' => 'ليس له ' . $say('what') . ($say('where') === '' ? '' : ' في ' . $say('where')),
            'office' => $say('role') . ($say('seat') === '' ? '' : ' (' . $say('seat') . ')') . ': ' . $say('name'),
            'life_stage' => $say('stage'),
            'successor' => $join($say('side') . ' ' . $say('name'), $say('how')),
            'business_model', 'channel' => $say('kind') . ($say('text') . $say('label') === '' ? '' : ': ' . $say('text') . $say('label')),
            'positioning' => $say('text'),
            'limit' => $say('kind') . ': ' . $say('text'),
            'exclusion' => $say('kind') . ': ' . $say('label'),
            default => $say('name') ?: $say('label'),
        };
    }

    /** ما لم يقله السطر: عنوانُ الحقل وقيمتُه @param array<string, string> $v @return array<string, string> */
    public static function details(string $key, array $v): array
    {
        $said = ['share_capital' => ['amount', 'share_class', 'currency'], 'registered_address' => ['address', 'country'], 'branch' => ['label', 'country'], 'market' => ['country'], 'employee_count' => ['count'], 'fiscal_year' => ['month', 'day'],
            'bank_account' => ['bank', 'label'], 'has_none' => ['what', 'where'], 'has_none_private' => ['what', 'where'], 'business_model' => ['kind', 'text'], 'channel' => ['kind', 'label'], 'office' => ['role', 'seat', 'name'], 'life_stage' => ['stage'], 'successor' => ['side', 'name', 'how'], 'positioning' => ['text'], 'limit' => ['kind', 'text', 'currency'], 'exclusion' => ['kind', 'label']][$key] ?? ['name', 'label'];
        $out = [];
        foreach (FactKey::KEYS[$key]['fields'] ?? [] as $f => $spec) {
            if (isset($v[$f]) && ! in_array($f, $said, true) && $spec[0] !== 'entity') $out[$spec[1]] = self::say($key, $f, $v);
        }

        return $out;
    }
}
