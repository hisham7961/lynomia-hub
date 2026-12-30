<?php

namespace App\Support\Sources\Odoo;

/** سجلٌّ واحدٌ لا يُحفظ الآن. رمزُه يُسجَّل ورقمُه يُعاد، وبقيّةُ الصفحة تمضي */
final class RowRejected extends \RuntimeException
{
    public const LABELS = [
        'no_parent' => 'لم يصل المستندُ الذي يتبعه', 'no_company' => 'شركتُه غيرُ معروفة', 'no_currency' => 'بلا عملةٍ معروفة',
        'no_date' => 'بلا تاريخ', 'bad_amount' => 'مبلغٌ لم يُقرأ', 'bad_shape' => 'شكلٌ غيرُ متوقَّع', 'write' => 'رفضته قاعدةُ البيانات',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::LABELS[$reason] ?? $reason);
    }
}
