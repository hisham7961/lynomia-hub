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
        ] as [$m, $key, $action, $name]) {
            $this->assertSame($name, FieldMask::entry($m, $action, $name, $this->reader()), "$action لمن يرى");
            $this->assertSame(FieldMask::TEXT, FieldMask::entry($m, $action, $name, $this->reader([$m => [$key]])), "$action لمن حُجب عنه $key");
        }
    }

    /** قيودُ الموظف الرقميّ الثلاثةُ عنوانُها عنوانُ المهمّة، واسمُه في تفاصيلها وحدَها (`AssigneeMaskTest` يقرؤها من كلِّ مخرج) */
    public function test_قيد_الموظف_الرقمي_باسم_المهمة_لمن_حُجب_عنه_المسؤول(): void
    {
        $u = $this->reader(['tasks' => ['assigneeId']]);
        foreach ([\App\Support\Ai\Workforce\Orders::AUDIT_GIVE, \App\Support\Ai\Workforce\Orders::AUDIT_TAKE, \App\Support\Ai\Workforce\Orders::AUDIT_AGAIN] as $action) {
            $this->assertSame('مهمة', FieldMask::entry('tasks', $action, 'مهمة', $u));
        }
        $this->assertSame(FieldMask::TEXT, FieldMask::entry('tasks', \App\Support\Ai\Workforce\Orders::AUDIT_GIVE, 'مهمة', $this->reader(['tasks' => ['title']])));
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
