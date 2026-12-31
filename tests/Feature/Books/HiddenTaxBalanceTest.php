<?php

namespace Tests\Feature\Books;

use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** قرارُ المالك: من حُجبت عنه الضريبةُ لا يرى رصيدَ حسابها في الدفاتر، ولا يستخرجه بالطرح */
class HiddenTaxBalanceTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private const TAX = ['tax_odoo_id' => 1, 'tax_name' => 'ض', 'tax_group_odoo_id' => 7, 'tax_group_name' => 'أساسية'];
    private const SHEETS = ['balance', 'trial', 'cashflow'];

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->story();
        $this->account(70, '2300', 'ضريبة', 'liability_current');
        $this->account(71, '2400', 'مستحقّات', 'liability_current');
        $this->entry('2026-05-04', [[12, '117.351', '0'], [40, '0', '100'], [70, '0', '17.351', self::TAX]], ['move_type' => 'out_invoice']);
        $this->entry('2026-05-25', [[70, '4.321', '0', self::TAX], [10, '0', '4.321']]);
        $this->entry('2026-05-06', [[60, '50', '0'], [71, '0', '50']]);
        $this->entry('2026-05-26', [[71, '20', '0'], [10, '0', '20']]);
        $this->u = $this->reader([$this->co->id], $this->booksMatrix(cash: true));
    }

    private function hidden(): User
    {
        $this->u->role->forceFill(['field_rules' => ['fin' => ['tax' => 'hide']]])->save();

        return $this->u->fresh();
    }

    private function sheet(User $u, string $kind): array
    {
        return Statements::of(Books::for($u, $this->co->id), $kind, DateRange::of('2026-05-01', '2026-05-31'));
    }

    private function lines(User $u, array $open): array
    {
        return (array) LedgerEvidence::page(Books::for($u, $this->co->id), $open + ['to' => '2026-05-31']);
    }

    public function test_حسابُ_الضريبة_يُجمع_مع_نوعه_والمجاميعُ_صحيحة(): void
    {
        $all = array_map(fn ($k) => $this->sheet($this->u, $k), array_combine(self::SHEETS, self::SHEETS));
        $this->assertStringContainsString('13.030', (string) json_encode($all['balance']));
        $u = $this->hidden();
        foreach (self::SHEETS as $k) {
            $s = $this->sheet($u, $k);
            $this->assertSame(['ok', $all[$k]['figures'], []], [$s['state'], $s['figures'], $s['gaps']], $k);
            $said = (string) json_encode($s, JSON_UNESCAPED_UNICODE);
            foreach (['13.030', '17.351', '4.321', '2300', '2400', '30.000'] as $x) $this->assertStringNotContainsString("\"{$x}\"", $said, "{$k}: {$x}");
        }
        $row = collect($this->sheet($u, 'balance')['lines'])->firstWhere('key', 'account:kind:liability_current');
        $this->assertSame(['43.030', null], [$row['amounts']['amount'], $row['open']]);
    }

    public function test_وسطورُ_نوعه_مغلقة_وما_عداها_مفتوح(): void
    {
        $id = $this->src->id;
        $this->assertSame('ok', $this->lines($this->u, ['account' => "{$id}:70"])['state']);
        $u = $this->hidden();
        foreach ([['account' => "{$id}:70"], ['account' => "{$id}:71"], ['section' => 'kind:liability_current'], ['section' => 'liabilities'], ['section' => 'kind:liability_current', 'cash' => '1', 'from' => '2026-05-01']] as $open) {
            $e = $this->lines($u, $open);
            $this->assertSame([Unavailable::TAX_HIDDEN, null, 0], [$e['state'], $e['total'], $e['rows']->total()], (string) json_encode($open));
        }
        foreach ([['account' => "{$id}:40"], ['section' => 'income'], ['account' => "{$id}:12"]] as $open) $this->assertSame('ok', $this->lines($u, $open)['state']);
    }

    /** لا غيرَ الضريبة في النوع: مجموعُه هو هي */
    public function test_والضريبةُ_وحدَها_في_نوعها_تحجب_القائمة(): void
    {
        DB::table('odoo_accounts')->where('odoo_id', 71)->update(['kind' => 'liability_non_current']);
        $u = $this->hidden();
        foreach (self::SHEETS as $k) {
            $s = $this->sheet($u, $k);
            $this->assertSame([Unavailable::TAX_HIDDEN, null, []], [$s['state'], $s['figures'], $s['lines']], $k);
        }
        $this->assertSame('ok', $this->sheet($u, 'profit')['state']);
        $this->assertSame('ok', $this->sheet($this->owner, 'balance')['state']);
    }

    /** لغيرها رصيدٌ قديمٌ ولا حركة: عمودُ الحركة يقولها وحدَها */
    public function test_ولا_تُعرف_من_عمودٍ_لم_يتحرّك_فيه_غيرُها(): void
    {
        DB::table('odoo_ledger_lines')->whereIn('move_odoo_id', DB::table('odoo_ledger_lines')->where('account_odoo_id', 71)->pluck('move_odoo_id'))->update(['entry_day' => '2026-04-20']);
        $u = $this->hidden();
        $this->assertSame([Unavailable::TAX_HIDDEN, 'ok'], [$this->sheet($u, 'trial')['state'], $this->sheet($u, 'balance')['state']]);
    }

    public function test_وما_لم_يُعَد_استيرادُه_لا_يُعرف_حسابُه_فيُحجب(): void
    {
        DB::table('odoo_sync_cursors')->where('entity', 'ledger@' . $this->src->odoo_id)->update(['transform_version' => 1]);
        $u = $this->hidden();
        foreach (self::SHEETS as $k) $this->assertSame(Unavailable::TAX_HIDDEN, $this->sheet($u, $k)['state']);
        $this->assertSame(Unavailable::TAX_HIDDEN, $this->lines($u, ['account' => $this->src->id . ':70'])['state']);
        $this->assertSame('ok', $this->sheet($this->owner, 'trial')['state']);
    }

    public function test_وعلى_الشاشة_والجوال_كذلك(): void
    {
        $u = $this->hidden();
        $q = "company={$this->co->id}&period=custom&from=2026-05-01&to=2026-05-31";
        $phone = $this->bearer($this->mobileLogin($u)['access_token']);
        foreach (self::SHEETS as $k) {
            $api = $this->getJson("/api/mobile/v1/ops/books/statement/{$k}?{$q}", $phone)->assertOk()->getContent();
            $this->assertStringContainsString('"state":"ok"', (string) $api);
            $this->assertStringNotContainsString('13.030', (string) $api);
            $web = $this->actingAs($u)->get("/company-books/statement/{$k}?{$q}")->assertOk()->getContent();
            $this->assertStringNotContainsString('13.030', (string) $web);
        }
        $this->actingAs($u)->get("/company-books/lines?company={$this->co->id}&account={$this->src->id}:70&to=2026-05-31")->assertOk()->assertSee('الضريبةُ لا تظهر لحسابك')->assertDontSee('17.351');
    }
}
