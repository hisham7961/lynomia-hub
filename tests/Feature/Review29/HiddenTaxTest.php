<?php

namespace Tests\Feature\Review29;

use App\Models\User;
use App\Support\Insights\Books\Audit\BooksAudit;
use App\Support\Insights\Books\Audit\BooksFindings;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Books\BooksCase;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** مراجعة 29: من حُجب عنه حقلُ الضريبة لا يقرؤها من المستند خلف ملاحظة التدقيق */
class HiddenTaxTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private User $u;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chart();
        $this->account(70, '2300', 'ضريبة', 'liability_current');
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, $this->co->id, true, 'تجربة');
        // الإجماليُّ لا يساوي أجزاءَه: ملاحظةٌ يُفتح مستندُها
        $this->invoice('2026-05-02', '100', [], ['odoo_id' => 500, 'name' => 'INV/500', 'move_type' => 'out_invoice', 'amount_tax' => '17.351', 'amount_total' => '120']);
        $this->entry('2026-05-02', [[12, '117.351', '0'], [40, '0', '100'], [70, '0', '17.351', ['tax_odoo_id' => 1, 'tax_name' => 'ض', 'tax_group_odoo_id' => 7, 'tax_group_name' => 'أساسية']]], ['move_odoo_id' => 500, 'move_type' => 'out_invoice', 'move_name' => 'INV/500']);
        BooksAudit::run($this->co->id, 120);
        $this->id = (string) DB::table('books_findings')->where('check_key', 'document_totals')->where('record', 500)->value('id');
        $this->u = $this->reader([$this->co->id], $this->booksMatrix(cash: true));
    }

    public function test_سطرُ_الضريبة_في_قيد_المستند_محجوبٌ_بحجب_حقلها(): void
    {
        $see = fn (User $u) => (string) json_encode(BooksFindings::one($u, $this->id)['document'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('17.351', $see($this->u));
        $this->u->role->forceFill(['field_rules' => ['fin' => ['tax' => 'hide']]])->save();
        $u = $this->u->fresh();
        $this->assertStringNotContainsString('17.351', $see($u), 'خرجت من سطور القيد');
        foreach (['117.351', 'الإجماليّ', 'المتبقّي'] as $x) $this->assertStringNotContainsString($x, $see($u), 'تُعرف بالطرح');
        // دفترٌ لم يُعَد استيرادُه: لا يُعرف أيُّ سطرٍ ضريبة
        DB::table('odoo_ledger_lines')->update(['tax_odoo_id' => null]);
        DB::table('odoo_sync_cursors')->update(['transform_version' => 1]);
        $this->assertStringNotContainsString('17.351', $see($u));
    }

    public function test_ولا_تخرج_من_الشاشة_ولا_من_الجوال(): void
    {
        $this->u->role->forceFill(['field_rules' => ['fin' => ['tax' => 'hide']]])->save();
        $u = $this->u->fresh();
        $web = $this->actingAs($u)->get("/company-books/audit/{$this->id}")->assertOk()->getContent();
        $api = $this->getJson("/api/mobile/v1/ops/books/audit/{$this->id}", $this->bearer($this->mobileLogin($u)['access_token']))->assertOk()->getContent();
        $this->assertSame([false, false], [str_contains((string) $web, '17.351'), str_contains((string) $api, '17.351')]);
    }
}
