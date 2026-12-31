<?php

namespace App\Support\Insights\Strategy;

use Illuminate\Validation\ValidationException;

/** ما يُردّ من كتابةٍ يُقال على الحقل نفسِه وبما يُصلحه */
trait Refuses
{
    private static function refuse(bool $when, string $why, string $field = 'item'): void
    {
        if ($when) throw self::no($why, $field);
    }

    private static function no(string $why, string $field = 'item'): ValidationException
    {
        return ValidationException::withMessages([$field => $why]);
    }
}
