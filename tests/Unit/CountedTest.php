<?php

namespace Tests\Unit;

use App\Support\Platform\Counted;
use PHPUnit\Framework\TestCase;

class CountedTest extends TestCase
{
    public function test_the_noun_follows_its_number(): void
    {
        foreach ([0 => '0 يوماً', 1 => 'يوم واحد', 2 => 'يومين', 3 => '3 أيّام', 10 => '10 أيّام', 11 => '11 يوماً', 99 => '99 يوماً',
            100 => '100 يوم', 102 => '102 يوم', 105 => '105 أيّام', 168 => '168 يوماً'] as $n => $text) {
            $this->assertSame($text, Counted::of($n, 'day'));
        }
        $this->assertSame('5 عملاء', Counted::of(5, 'customer'));
        $this->assertSame('صنفان', Counted::of(2, 'item'));
        foreach (['source' => ['مصدر واحد', 'مصدران', '4 مصادر', '12 مصدراً'], 'kind' => ['نوع واحد', 'نوعان', '4 أنواع', '12 نوعاً'], 'span' => ['فترة واحدة', 'فترتان', '4 فترات', '12 فترةً'],
            'row' => ['صف واحد', 'صفّان', '4 صفوف', '12 صفاً'], 'page' => ['صفحة واحدة', 'صفحتان', '4 صفحات', '12 صفحةً'], 'question' => ['سؤال واحد', 'سؤالان', '4 أسئلة', '12 سؤالاً'],
            'account' => ['حساب واحد', 'حسابان', '4 حسابات', '12 حساباً'], 'year' => ['سنة واحدة', 'سنتان', '4 سنوات', '12 سنةً'],
            'time' => ['مرة واحدة', 'مرتين', '4 مرات', '12 مرةً'], 'message' => ['رسالة واحدة', 'رسالتان', '4 رسائل', '12 رسالةً']] as $what => $texts) {
            $this->assertSame($texts, [Counted::of(1, $what), Counted::of(2, $what), Counted::of(4, $what), Counted::of(12, $what)]);
        }
    }
}
