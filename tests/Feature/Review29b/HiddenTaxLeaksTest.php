<?php

namespace Tests\Feature\Review29b;

use App\Models\User;
use App\Support\Ai\Ask\Tools\RunReportTool;
use App\Support\Insights\Books\Audit\BooksAudit;
use App\Support\Insights\Books\Audit\BooksFindings;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Books\BooksCase;

/** مراجعة 29ب: أبوابٌ بقيت تقول الضريبةَ لمن حُجبت عنه */
class HiddenTaxLeaksTest extends BooksCase
{
    private const TAX = ['tax_odoo_id' => 1, 'tax_name' => 'ض', 'tax_group_odoo_id' => 7, 'tax_group_name' => 'أساسية'];

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->story();
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, $this->co->id, true, 'تجربة');
        $this->u = $this->reader([$this->co->id], $this->booksMatrix(cash: true));
    }

    private function hidden(): User
    {
        $this->u->role->forceFill(['field_rules' => ['fin' => ['tax' => 'hide']]])->save();

        return $this->u->fresh();
    }

    private function taxed(?string $kind): void
    {
        $this->account(70, '2300', 'ضريبة', $kind);
        $this->entry('2026-05-04', [[12, '117.351', '0'], [40, '0', '100'], [70, '0', '17.351', self::TAX]], ['move_type' => 'out_invoice']);
    }

    /** الإجماليُّ حُجب من المستند وحقائقِه، وبقي مبلغَ الملاحظة نفسِها فوق «ما قبل الضريبة»: 117.351 − 100 */
    public function test_مبلغُ_الملاحظة_هو_الإجماليّ_فتُعرف_الضريبةُ_بالطرح_في_الشاشة_نفسِها(): void
    {
        $this->taxed('liability_current');
        $x = ['move_type' => 'out_invoice', 'amount_tax' => '17.351', 'amount_total' => '117.351'];
        $this->invoice('2026-05-04', '100', [], $x + ['odoo_id' => 500, 'name' => 'INV/500', 'payment_state' => 'not_paid', 'amount_residual' => '0']);
        $this->invoice('2026-05-05', '100', [], ['move_type' => 'out_refund'] + $x + ['odoo_id' => 501, 'name' => 'RINV/501', 'payment_state' => 'not_paid', 'amount_residual' => '117.351']);
        BooksAudit::run($this->co->id, 120);
        $u = $this->hidden();
        $bad = [];
        foreach (['open_without_balance' => 500, 'no_original' => 501] as $as => $record) {
            $id = (string) DB::table('books_findings')->where('found_as', $as)->where('record', $record)->value('id');
            $this->assertNotSame('', $id, $as);
            $html = (string) $this->actingAs($u)->get("/company-books/audit/{$id}")->assertOk()->getContent();
            $one = BooksFindings::one($u, $id);
            $said = (string) json_encode([$one['finding'], $one['document']], JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('ما قبل الضريبة', $said);
            if (str_contains($html, '117.351') || str_contains($said, '117.351')) $bad[] = $as;
        }
        $this->assertSame([], $bad, 'الإجماليُّ وما قبل الضريبة معاً');
    }

    /** حسابُ ضريبةٍ لا يُعرف نوعُه: قائمةُ الدخل تعرضه باسمه ومبلغه تحت «بلا موضع» */
    public function test_قائمةُ_الدخل_لا_تعرض_حسابَ_ضريبةٍ_بلا_موضع(): void
    {
        $this->taxed(null);
        $p = Statements::of(Books::for($this->hidden(), $this->co->id), 'profit', DateRange::of('2026-05-01', '2026-05-31'));
        $this->assertStringNotContainsString('17.351', (string) json_encode($p, JSON_UNESCAPED_UNICODE));
    }

    /** نوعٌ من أودو لا نعرفه: الميزانيةُ تُحجب، وحركةُ النقد تقول الضريبةَ وحدَها */
    public function test_حركةُ_النقد_لا_تعرض_ضريبةً_نوعُ_حسابها_غيرُ_معروف(): void
    {
        $this->taxed('liability_new_in_odoo');
        $this->entry('2026-05-25', [[70, '4.321', '0', self::TAX], [10, '0', '4.321']]);
        $b = Books::for($this->hidden(), $this->co->id);
        $r = DateRange::of('2026-05-01', '2026-05-31');
        $this->assertSame(Unavailable::TAX_HIDDEN, Statements::of($b, 'balance', $r)['state']);
        $this->assertStringNotContainsString('4.321', (string) json_encode(Statements::of($b, 'cashflow', $r), JSON_UNESCAPED_UNICODE));
    }

    /** جوابٌ محفوظٌ في «اسأل Hub» فيه رصيدُ الضريبة، ثم حُجبت: الحقُّ يُسأل عند كلِّ عرض */
    public function test_جوابُ_اسأل_المحفوظُ_برصيد_الضريبة_يُخفى_بعد_حجبها(): void
    {
        $this->taxed('liability_current');
        $tool = new RunReportTool();
        $r = $tool->run($this->u, ['report' => 'trial', 'period' => 'last_month']);
        $this->assertStringContainsString('17.351', (string) json_encode($r->rows));
        $this->assertTrue($tool->stillVisible($this->u, $r->seen));
        $this->assertFalse($tool->stillVisible($this->hidden(), $r->seen));
    }
}
