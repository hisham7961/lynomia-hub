<?php

namespace App\Support\Fabric\Intake;

use RuntimeException;

/**
 * صفٌّ لا يمكن إدخالُه: رمزُ السبب والحقل. وما كان في الحقل لا يُعاد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Intake/Broken.php
 */
final class Broken extends RuntimeException
{
    /** لماذا يُردّ صفّ. والكلامُ العربيُّ في `Datasets\Words::refused` */
    public const REASONS = [
        'key_missing', 'key_not_usable', 'key_twice', 'name_twice', 'field_missing', 'part_unknown', 'not_a_text', 'not_an_amount', 'not_a_number', 'not_a_flag', 'not_a_moment', 'not_a_day',
        'not_a_country', 'not_a_currency', 'not_a_list', 'not_a_map', 'word_unknown', 'too_long', 'too_large', 'currency_unknown', 'person_in_clear', 'moment_ahead', 'past_keeping', 'source_not_given', 'not_open', 'not_a_row',
        // ما سُئل عنه برقمه فعاد شيئاً آخر، أو اثنين
        'another_number', 'number_twice',
    ];

    public function __construct(public readonly string $why, public readonly ?string $field = null)
    {
        parent::__construct($field === null ? $why : "{$why}: {$field}");
    }

    public function in(string $part): self
    {
        return new self($this->why, "{$part}.{$this->field}");
    }
}
