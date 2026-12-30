<?php

namespace Tests\Unit\Ai;

use App\Support\Ai\Privacy\ContactDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ما يُعرف به شخصٌ في نصٍّ حرّ، ونظيرُه الذي ليس كذلك */
class ContactDetailsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function texts(): array
    {
        return [
            'بريد' => ['راسل سامر على samer.k@example.com اليوم', ['samer.k@example.com']],
            'هاتف بصفر' => ['اتصل على 0790001122', ['0790001122']],
            'بأرقام عربية' => ['اتصل على ٠٧٩٠٠٠١١٢٢', ['٠٧٩٠٠٠١١٢٢']],
            'بمفتاح دولة' => ['رقمي +965 2222 3333', ['+965 2222 3333']],
            'هاتف محلي بعد كلمته' => ['هاتف المدير: 22223333', ['22223333']],
            'هوية بعد كلمتها' => ['الهوية 1098765432 منتهية', ['1098765432']],
            'مقسّم كالهاتف' => ['2222 3333 لا يرد', ['2222 3333']],
            'آيبان' => ['حوّل إلى KW81 CBKU 0000 0000 0000 1234 5601 01 غداً', ['KW81 CBKU 0000 0000 0000 1234 5601 01']],
            'اثنان' => ['a@b.co ثم 0790001122', ['a@b.co', '0790001122']],

            'مبلغ بلا فواصل' => ['مشاريع ميزانيتها فوق 12500000', []],
            'مبلغ بفواصل' => ['بعنا 12,500,000.500 دينار', []],
            'مبلغ مقسّم بمسافات' => ['بعنا 12 500 000 دينار', []],
            'تاريخ' => ['من 2026-05-01 إلى 2026-12-31', []],
            'مرجع' => ['أين SO-00012345 و INV/2026/00012345 و #12345678؟', []],
            'معرّف' => ['{"id":"01234567-8901-4abc-8def-001122334455","projectId":"12345678-90ab-4c1d-8e2f-001122334455"}', []],
            'رقم فاتورة' => ['ما حالة الفاتورة 202600018822؟', []],
            'سنوات' => ['قارن 2025 مع 2026', []],
            'لا شيء' => ['كم مشروعاً متأخراً؟', []],
        ];
    }

    /** @param list<string> $want */
    #[DataProvider('texts')]
    public function test_يُعرف_ما_يخصّ_شخصاً_دون_سواه(string $text, array $want): void
    {
        $got = ContactDetails::in($text);
        $this->assertSame($want, array_column($got, 0));
        foreach ($got as [$v, $at]) $this->assertSame($v, substr($text, $at, strlen($v)), 'الموضعُ يصحّ للإبدال');
    }

    public function test_نصٌّ_فاسدُ_الترميز_لا_يُسقط_الفحص(): void
    {
        $this->assertSame(['0790001122'], array_column(ContactDetails::in("\xC3\x28 0790001122"), 0));
    }
}
