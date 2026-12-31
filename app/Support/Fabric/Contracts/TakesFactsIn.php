<?php

namespace App\Support\Fabric\Contracts;

use Carbon\CarbonImmutable;

/**
 * **البابُ الوحيد لدخول حقيقة**، من موصلٍ أو ملفٍّ أو رسالة.
 *
 * الصفحةُ تدخل كلُّها أو لا يدخل منها شيء. الصفُّ نفسُه ثانيةً لا يغيّر شيئاً، والأقدمُ لا يحلّ محلَّ الأحدث،
 * وصفٌّ يخالف نوعَه يُردّ بسببه ولا يوقف غيرَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/TakesFactsIn.php
 */
interface TakesFactsIn
{
    /** @param iterable<Row> $rows */
    public function take(SourceScope $source, string $dataset, iterable $rows, Taking $how): Taken;

    /**
     * ما في هذه الأيّام عند المصدر وليس بين مفاتيحه يُعلَّم «ذهب». لقراءةٍ أدخلت صفحاتِها واحدةً واحدةً وبلغت نهايتَها:
     * حينها وحدها تعرف أنّ شيئاً غاب.
     *
     * @param  list<string>  $there  كلُّ مفتاحٍ أعطاه المصدرُ لهذه الأيّام، ومنها ما رُدّ
     * @param  ?CarbonImmutable  $began  متى سُئل: ما دخل بعده برسالةٍ أو ملفٍّ لا يُحكم بغيابه
     */
    public function missing(SourceScope $source, string $dataset, Span $whole, array $there, Taking $how, ?CarbonImmutable $began = null): Taken;

    /**
     * حالةٌ سابقةٌ تعود، لأنّ ما جاء بعدها سُحب (ملفٌّ أُلغي).
     *
     * @param  array<array-key, ?int>  $states  المفتاحُ ⇐ رقمُ الحالة، وnull حيث لا يبقى شيء
     */
    public function bringBack(SourceScope $source, string $dataset, array $states, Taking $how): Taken;
}
