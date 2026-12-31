<?php

namespace App\Support\Connect\Contracts;

/**
 * سؤالٌ واحدٌ لمزوّد كما يسمّيه بيانُه. لا عنوانَ فيه ولا سرّ: البوّابةُ تجد المضيفَ في البيان وتضع الحقَّ في آخر لحظة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/Call.php
 */
final readonly class Call
{
    /**
     * @param  string  $of  مفتاحُ السؤال في البيان: `probe`، `granted`، نوعٌ أو `نوع.تابع`
     * @param  array<string, scalar|list<scalar>>  $query
     * @param  array<string, mixed>|null  $body  لسؤالٍ يقول البيانُ إنّه يقرأ بـPOST وحده
     * @param  string  $bodyAs  كيف يُكتب: ما يُوقَّع هو ما يُرسَل
     * @param  array<string, string>  $headers  رؤوسُ البيان التي تسمّي حساباً أو مصدراً، مملوءة
     */
    public function __construct(public string $of, public string $method, public string $host, public string $path, public array $query = [], public ?array $body = null, public int $ceiling = 8_388_608, public string $bodyAs = 'json', public array $headers = []) {}
}
