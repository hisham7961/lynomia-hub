<?php

namespace Tests\Feature\HiddenFields;

use App\Support\Finance\Currency;
use App\Support\Platform\Audit;
use App\Support\Platform\Modules\FieldMask;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** ما تكتبه شاشاتُ القرار والموافقة والموظف الرقمي في السجلّ لا يقول حقلاً محجوباً */
class PremierEntriesTest extends TestCase
{
    use MasksReader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    public function test_اسم_القيد_لا_يقول_ما_حُجب(): void
    {
        foreach ([
            ['decisions', 'status', \App\Support\Insights\Decisions\DecisionCase::AUDIT_ACTION, 'اعتماد: قرار'],
            ['policies', 'status', \App\Support\Insights\Duties\Written::AUDIT_ACTION, 'نشر: سياسة'],
            ['approvals', 'chain', \App\Support\Platform\Approvals\ApprovalChain::IN_PLACE, 'طلب'],
            ['approvals', 'status', 'رفض موافقة عبر التوقيع الإلكتروني', 'طلب — سبب'],
            ['tasks', 'assigneeId', \App\Support\Ai\Workforce\Orders::AUDIT_GIVE, 'مهمة'],
            ['tasks', 'assigneeId', \App\Support\Ai\Workforce\Orders::AUDIT_TAKE, 'مهمة'],
            ['tasks', 'assigneeId', \App\Support\Ai\Workforce\Orders::AUDIT_AGAIN, 'موظف رقمي'],
        ] as [$m, $key, $action, $name]) {
            $this->assertSame($name, FieldMask::entry($m, $action, $name, $this->reader()), "$action لمن يرى");
            $this->assertSame(FieldMask::TEXT, FieldMask::entry($m, $action, $name, $this->reader([$m => [$key]])), "$action لمن حُجب عنه $key");
        }
    }

    public function test_نص_الإشعار_يُحجب_فيه_المبلغ_بأي_عملة(): void
    {
        $u = $this->reader(['quotes' => ['total']]);
        foreach ([[1250.5, 'د.ك'], [1250.5, 'USD'], [98765, 'JPY'], [12, 'KRW']] as [$n, $cur]) {
            $said = 'فاز العرض بقيمة ' . Currency::text($n, $cur) . ' اليوم';
            $this->assertStringNotContainsString(Currency::format($n, $cur), FieldMask::note('quotes', 'quote.won', $said, $u), $cur);
            $this->assertSame($said, FieldMask::note('quotes', 'quote.won', $said, $this->reader()));
        }
    }
}
