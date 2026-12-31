<?php

namespace App\Support\Platform;

/** الأرقامُ العربيةُ والفارسيةُ كما يكتبها الناس، بأرقامٍ يقرؤها الحساب */
final class Digits
{
    public static function latin(string $typed): string
    {
        return str_replace(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], $typed);
    }

    /** وبالعكس: كما قد يكتبها من يملأ ورقةً بيده */
    public static function arabic(string $digits): string
    {
        return str_replace(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], $digits);
    }
}
