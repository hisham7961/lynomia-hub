<?php

namespace App\Support\Platform;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator as Rules;
use Illuminate\Validation\Validator;

/** التاريخُ في رسائل التحقّق بالعربية: «قبل اليوم» لا «قبل today»، والصيغةُ بمثالٍ منها لا برموزها، والحقلُ الآخر باسمه */
final class DateWords
{
    private const WORDS = ['today' => 'اليوم', 'tomorrow' => 'الغد', 'yesterday' => 'أمس', 'now' => 'الآن'];

    public static function register(): void
    {
        foreach (['after', 'after_or_equal', 'before', 'before_or_equal', 'date_equals'] as $rule) {
            Rules::replacer($rule, fn (string $says, string $field, string $r, array $p, Validator $v) => str_replace(':date', self::than((string) $p[0], $v), $says));
        }
        Rules::replacer('date_format', fn (string $says, string $field, string $r, array $p) => str_replace(':format', Carbon::create(2026, 12, 31, 14, 30)->format((string) $p[0]), $says));
    }

    /** ما قِيس عليه التاريخ: يومٌ بكلمته، أو حقلٌ في النموذج نفسِه باسمه، أو تاريخٌ كما كُتب */
    private static function than(string $what, Validator $v): string
    {
        $field = isset($v->getRules()[$what]) || Arr::has($v->getData(), $what) || strtotime($what) === false;

        return self::WORDS[$what] ?? ($field ? $v->getDisplayableAttribute($what) : $what);
    }
}
