<?php

namespace App\Support\Security;

use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

/**
 * **لم يُكتب شيء: يؤكّد صاحبُ الطلب هويّتَه أوّلاً.** يرميه `StepUp::demand` من موضع الكتابة نفسِه، فتتراجع المعاملةُ
 * المفتوحة، ويحمل جوابَه معه: توجيهٌ إلى شاشة التأكيد في الويب، و428 في JSON والجوال.
 */
final class IdentityNeeded extends HttpResponseException
{
    /** يسبق غلافَ الـAPI الموحَّد (`Api::render`)، وإلا صار السؤالُ عطلاً داخلياً */
    public function render(): Response
    {
        return $this->getResponse();
    }
}
