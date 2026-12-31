<?php

namespace App\Support\Marketing;

use App\Models\MarketingExperiment;
use App\Support\Platform\BusinessDate;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Marketing/ExperimentReading.php
 *
 * **ماذا تقول التجربة؟** مجموعتان تُقابَل نسبتاهما، بعد أن تنتهي وبعد أن تبلغ الحدَّ الذي كُتب قبل أن تبدأ. قبل ذلك «لا يكفي بعد»
 * ولا تُقال نسبة: من ينظر كلَّ يومٍ يجد يوماً يعجبه. ولا يُنسب الفرقُ إلى ما تغيّر إلا إن قسمت القرعةُ الناس، وجاء حجمُ المجموعتين كما قُسم.
 */
final class ExperimentReading
{
    /** أقلُّ من هذا لا يُكتب حدّاً: القرعةُ وحدَها تصنع فرقاً في كلِّ يوم */
    public const LEAST_PEOPLE = 100;

    /** من فعل ومن لم يفعل في كلِّ مجموعة */
    public const LEAST_RESULTS = 10;

    /** ٩٥ من مئة في الوسط */
    private const WIDE = 1.959964;

    /** مجموعتان من قرعةٍ تبعدان عن قسمتهما أكثرَ من هذا مرّةً في الألف */
    private const OFF = 10.828;

    public const VERDICTS = ['planned' => 'لم تبدأ', 'running' => 'لا يكفي بعد', 'uncounted' => 'لا يكفي بعد', 'too_little' => 'لا يكفي بعد', 'more' => 'زاد', 'less' => 'نقص', 'no_difference' => 'لا فرقَ يُرى'];

    /**
     * @return array{verdict: string, label: string, why: ?string, rates: ?array{shown: string, out: string, difference: string, from: string, to: string}, by_chance: bool, why_not_chance: ?string}
     */
    public static function of(MarketingExperiment $e): array
    {
        $no = fn (string $verdict, ?string $why) => ['verdict' => $verdict, 'label' => self::VERDICTS[$verdict], 'why' => $why, 'rates' => null, 'by_chance' => false, 'why_not_chance' => null];
        if ($e->state === 'draft') return $no('planned', null);
        $counted = $e->shown_people !== null && $e->shown_results !== null && $e->out_people !== null && $e->out_results !== null;
        if (! $counted) return $no('uncounted', 'لم يُكتب ما عُدّ في المجموعتين');
        [$sp, $sr, $op, $or] = [(int) $e->shown_people, (int) $e->shown_results, (int) $e->out_people, (int) $e->out_results];
        $few = min($sp, $op);
        if ($few < $e->least_people) return $no('too_little', "في أصغر المجموعتين {$few}، والحدُّ الذي كُتب قبل البدء {$e->least_people}");
        if (min($sr, $or, $sp - $sr, $op - $or) < self::LEAST_RESULTS) return $no('too_little', 'يلزم في كلِّ مجموعةٍ ' . self::LEAST_RESULTS . ' فعلوا و' . self::LEAST_RESULTS . ' لم يفعلوا على الأقلّ');
        if ($e->state === 'running') return $no('running', 'بلغت الحدّ، وتُقرأ بعد أن تنتهي في ' . $e->ends_on->toDateString());

        [$with, $without] = [$sr / $sp, $or / $op];
        $apart = $with - $without;
        $off = self::WIDE * sqrt($with * (1 - $with) / $sp + $without * (1 - $without) / $op);
        $verdict = $apart - $off > 0 ? 'more' : ($apart + $off < 0 ? 'less' : 'no_difference');
        $why = match (true) {
            $e->control !== 'chance' => 'اختار إنسانٌ من تُرك، وقد يختلف عن غيره أصلاً',
            $e->planned_at === null || (string) BusinessDate::of($e->planned_at) > $e->starts_on->toDateString() => 'كُتبت خطّتُها بعد يومها الأوّل',
            ! self::isAsDrawn($sp, $op, (int) $e->left_out_percent) => 'حجمُ المجموعتين ليس كما قسمتهما القرعة',
            default => null,
        };

        return ['verdict' => $verdict, 'label' => self::VERDICTS[$verdict], 'why' => null, 'by_chance' => $why === null, 'why_not_chance' => $why,
            'rates' => ['shown' => self::told($with), 'out' => self::told($without), 'difference' => self::told($apart), 'from' => self::told($apart - $off), 'to' => self::told($apart + $off)]];
    }

    private static function isAsDrawn(int $shown, int $out, int $percent): bool
    {
        if ($percent < 1 || $percent > 99) return false;
        $all = $shown + $out;
        [$mustOut, $mustShown] = [$all * $percent / 100, $all * (100 - $percent) / 100];

        return ($out - $mustOut) ** 2 / $mustOut + ($shown - $mustShown) ** 2 / $mustShown <= self::OFF;
    }

    private static function told(float $n): string
    {
        $s = number_format($n * 100, 2, '.', '');

        return $s === '-0.00' ? '0.00' : $s;
    }
}
