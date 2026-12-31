<?php

namespace App\Support\Law\Rules;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Rules/RuleOutcome.php
 *
 * أنواعُ القواعد، وما تقوله كلٌّ منها حين تنطبق. حقولٌ لا قيم: لا رقمَ ولا مدّةَ هنا.
 *
 * @phpstan-type Kind array{label: string, fields: array<string, array{0: string, 1: string, 2: bool}>}
 */
final class RuleKinds
{
    /** بيانُ ما تغطّيه قواعدُ الدولة. لا يحكم على كيان، وبلا نسخةٍ معتمدةٍ منه لا يُقرأ من قواعدها حكم */
    public const COVERAGE = 'coverage';

    /** @var array<string, Kind> النوعُ ⇒ اسمُه، وحقولُ ما يقوله: [النوع، العنوان، مطلوب] */
    public const KINDS = [
        self::COVERAGE => ['label' => 'بيان التغطية', 'fields' => ['lacks' => ['text', 'ما لا تغطّيه هذه القواعد', true]]],
        'duty' => ['label' => 'واجب', 'fields' => ['what' => ['text', 'ما الذي يلزم', true], 'authority' => ['text', 'الجهة', false]]],
        'threshold' => ['label' => 'حدّ تسجيل', 'fields' => ['what' => ['text', 'ما الذي يُسجَّل فيه', true], 'amount' => ['amount', 'الحدّ', true], 'currency' => ['currency', 'عملته', true], 'authority' => ['text', 'الجهة', false]]],
        'rate' => ['label' => 'نسبة أو رسم', 'fields' => ['percent' => ['percent', 'النسبة ٪', true], 'of' => ['text', 'من ماذا', true], 'authority' => ['text', 'الجهة', false]]],
        'exemption' => ['label' => 'إعفاء', 'fields' => ['from' => ['text', 'من ماذا يُعفى', true]]],
        'deadline' => ['label' => 'موعد', 'fields' => ['what' => ['text', 'ما الذي يُنجز', true], 'days' => ['whole', 'خلال كم يوماً', true], 'after' => ['text', 'من أيِّ يومٍ تُعدّ', true]]],
        'filing' => ['label' => 'إقرار أو تقديم', 'fields' => ['form' => ['text', 'ما الذي يُقدَّم', true], 'authority' => ['text', 'إلى أيِّ جهة', true], 'every' => ['text', 'كلَّ كم', false]]],
        'penalty' => ['label' => 'جزاء', 'fields' => ['what' => ['text', 'على ماذا', true], 'amount' => ['amount', 'المبلغ', false], 'currency' => ['currency', 'عملته', false]]],
        'keeping' => ['label' => 'حفظ سجلات', 'fields' => ['what' => ['text', 'ما الذي يُحفظ', true], 'years' => ['whole', 'كم سنة', true]]],
        'quorum' => ['label' => 'نصاب', 'fields' => ['of' => ['text', 'لأيِّ اجتماعٍ أو قرار', true], 'percent' => ['percent', 'النسبة ٪', true]]],
    ];

    public static function label(string $kind): string
    {
        return self::KINDS[$kind]['label'] ?? $kind;
    }

    /** @param array<string, mixed> $in @return array{0: array<string, string>, 1: array<string, string>} ما يُحفظ، وما لا يصحّ */
    public static function outcome(string $kind, array $in): array
    {
        $out = $wrong = [];
        foreach (self::KINDS[$kind]['fields'] as $f => [$type, $label, $must]) {
            $typed = trim(hub_str($in[$f] ?? null));
            if ($typed === '') {
                if ($must) $wrong["outcome.$f"] = "اكتب «{$label}».";

                continue;
            }
            $v = RuleValue::read($type, $typed);
            $v === null ? $wrong["outcome.$f"] = "«{$label}» ليست " . RuleValue::TYPES[$type] . ' تُقرأ.' : $out[$f] = $v;
        }
        if (isset($out['amount']) && ! isset($out['currency'])) $wrong['outcome.currency'] ??= 'اكتب عملةَ المبلغ.';

        return [$out, $wrong];
    }

    /** @param array<string, string> $v @return array<string, string> العنوانُ ⇒ ما يُقرأ */
    public static function say(string $kind, array $v): array
    {
        $out = [];
        foreach (self::KINDS[$kind]['fields'] ?? [] as $f => [$type, $label]) if (isset($v[$f]) && $f !== 'currency') $out[$label] = RuleValue::say($type, $v[$f], $v['currency'] ?? null);

        return $out;
    }
}
