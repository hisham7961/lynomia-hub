<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** «تاريخ الوثيقة يجب أن يكون تاريخاً قبل today أو مساوياً له»: نصفُ الرسالة كان إنجليزياً في كلِّ نموذجٍ له موعد */
class DateWordsTest extends TestCase
{
    /** @return list<string> */
    private function says(array $in, array $rules, array $names = []): array
    {
        return Validator::make($in, $rules, [], $names)->errors()->all();
    }

    public function test_كلمةُ_اليوم_بالعربية_في_قواعد_التاريخ_كلِّها(): void
    {
        $this->travelTo('2026-07-02 09:00');
        $n = ['d' => 'الموعد'];
        $this->assertSame(['الموعد يجب أن يكون تاريخاً بعد اليوم.'], $this->says(['d' => '2026-07-01'], ['d' => 'after:today'], $n));
        $this->assertSame(['الموعد يجب أن يكون تاريخاً بعد اليوم أو مساوياً له.'], $this->says(['d' => '2026-07-01'], ['d' => 'after_or_equal:today'], $n));
        $this->assertSame(['الموعد يجب أن يكون تاريخاً قبل اليوم أو مساوياً له.'], $this->says(['d' => '2026-07-09'], ['d' => 'before_or_equal:today'], $n));
        $this->assertSame(['الموعد يجب أن يكون تاريخاً قبل الغد.'], $this->says(['d' => '2026-07-09'], ['d' => 'before:tomorrow'], $n));
        $this->assertSame(['الموعد يجب أن يكون تاريخاً مساوياً لـأمس.'], $this->says(['d' => '2026-07-09'], ['d' => 'date_equals:yesterday'], $n));
    }

    public function test_الحقلُ_الآخرُ_باسمه_والتاريخُ_المكتوبُ_كما_هو_والصيغةُ_بمثالها(): void
    {
        $this->assertSame(['النهاية يجب أن يكون تاريخاً بعد البداية.'], $this->says(['a' => '2026-07-09', 'b' => '2026-07-01'], ['b' => 'after:a'], ['a' => 'البداية', 'b' => 'النهاية']));
        $this->assertSame(['النهاية يجب أن يكون تاريخاً بعد 2026-01-01.'], $this->says(['b' => '2025-07-01'], ['b' => 'after:2026-01-01'], ['b' => 'النهاية']));
        $this->assertSame(['الموعد يُكتب هكذا: 2026-12-31.'], $this->says(['d' => '31/12'], ['d' => 'date_format:Y-m-d'], ['d' => 'الموعد']));
        $this->assertSame(['الوقت يُكتب هكذا: 14:30.'], $this->says(['d' => '2'], ['d' => 'date_format:H:i'], ['d' => 'الوقت']));
        // وما صحّ لا يقول شيئاً
        $this->assertSame([], $this->says(['d' => '2026-07-01'], ['d' => 'date_format:Y-m-d|after:2026-01-01']));
    }
}
