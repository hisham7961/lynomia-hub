<?php

namespace Tests\Feature\Review15;

use App\Support\Ai\Ask\AskPolicy;
use Tests\Feature\Workforce\DigitalCase;

/** مراجعة C-062: مسودةٌ معيبةٌ تصل من ينتظرها بلا كلمة */
class QualityWorkerTest extends DigitalCase
{
    private function draft(string $text): array
    {
        return ['act' => 'draft', 'text' => $text, 'followup' => null];
    }

    /** السجلُّ يقول إن عليها 900 د.ك متأخرة، والفحصُ يعرف «سدّدت» و«أرسلت» ولا يعرف «دفعت» */
    public function test_مسودةٌ_تقول_إن_العميل_دفع_وهو_لم_يدفع_تصل_بلا_تنبيه(): void
    {
        $this->booksOn();
        $ar = $this->account(1200, '1200', 'ذمم العملاء', 'asset_receivable');
        $rev = $this->account(4000, '4000', 'المبيعات', 'income');
        $this->entry('2026-10-01', [[$ar, '900', '0', ['due_day' => '2026-10-31', 'partner_odoo_id' => 7]], [$rev, '0', '900']]);
        $bad = $this->draft('دفعت صيدلية الواحة كل ما عليها، فلا حاجة إلى مطالبتها [#1].');
        $this->replies = [$bad, $bad];
        $r = $this->reviewed($this->hired(['name' => 'عمر', 'role' => 'receivables_follower', 'skills' => ['hub_books_debts']]));

        $this->assertStringContainsString('900', (string) json_encode($this->sent[0]['messages'], JSON_UNESCAPED_UNICODE), 'قُرئ ما عليها');
        $this->assertNotNull($r->caveat, $r->result);
    }

    /** بلا الجملة الأخيرة يكتب الخادمُ «فيما قُرئ نقص لم يُذكر»، ومعها يسكت: «غير معلوم» عن الموعد حُسبت ذكراً للنقص */
    public function test_ونقصُ_القراءة_لا_يُقال_إن_وردت_غيرُ_معلوم_عن_شيءٍ_آخر(): void
    {
        for ($i = 0; $i < AskPolicy::MAX_ROWS_PER_TOOL + 3; $i++) {
            $this->item(100 + $i, 'صنف ' . chr(65 + intdiv($i, 26)) . chr(65 + $i % 26));
            $this->order('2026-10-22', [[100 + $i, '5000', ['quantity' => '45']]]);
            $this->stock(100 + $i, '1');
        }
        $this->replies = [$this->draft('صنف AA يوشك على النفاد [#1].'), $this->draft('صنف AA يوشك على النفاد، وموعد وصول المطلوب غير معلوم [#1].')];
        $said = fn (string $name): ?string => $this->reviewed($this->hired(['name' => $name]))->caveat;

        $this->assertStringContainsString('قُرئ بعضها', (string) $said('أول'));
        $this->assertStringContainsString('قُرئ بعضها', (string) $said('ثان'));
    }
}
