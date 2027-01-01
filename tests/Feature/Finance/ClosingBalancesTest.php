<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use App\Support\Finance\Closing\ClosingBalances;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Books\BooksCase;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** E-070: ما أُقفلت عليه الفترةُ يبقى كما كان، ويُقابَل بما يقوله أودو بعدها */
class ClosingBalancesTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private User $asker;

    private User $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->story();
        foreach ([Closings::FEATURE, ClosingBalances::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, $this->co->id, true, 'تجربة');
        $this->asker = $this->person();
        $this->signer = $this->person(['approve' => 1]);
    }

    private function person(array $flags = [], array $rules = [], array $matrix = []): User
    {
        return $this->reader([$this->co->id], array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1, 'e' => 1]], $matrix), ['flags' => $flags, 'field_rules' => $rules]);
    }

    private function close(string $through = '2026-05-31'): string
    {
        $this->assertTrue(Closings::act($this->asker, $this->co->id, 'ask', ['through' => $through])['ok']);
        $id = (string) DB::table(PeriodLock::TABLE)->where('state', 'asked')->value('id');
        $r = Closings::act($this->signer, $this->co->id, 'approve', ['id' => $id]);
        $this->assertTrue($r['ok'], (string) $r['why']);

        return $id;
    }

    private function page(string $id, ?User $u = null): ?array
    {
        return ClosingBalances::page($u ?? $this->signer, $this->co->id, $id);
    }

    public function test_what_was_closed_stays_and_what_odoo_says_later_is_named(): void
    {
        $id = $this->close();
        $p = $this->page($id);
        $this->assertSame([1, true, [], null, 7], [$p['number'], $p['intact'], $p['differs'], $p['stop'], $p['accounts']]);
        $kept = $p['kept'];
        // قيدٌ في أودو بتاريخٍ داخل ما أُقفل
        $this->entry('2026-05-25', [[60, '40.125', '0'], [10, '0', '40.125']]);
        $this->entry('2026-06-02', [[60, '999', '0'], [10, '0', '999']]);
        $p = $this->page($id);
        $this->assertSame([['1010', '1850.000', '1809.875', '-40.125'], ['6000', '150.000', '190.125', '40.125']], array_map(fn ($d) => [$d['code'], $d['kept'], $d['now'], $d['difference']], $p['differs']));
        $this->assertSame([$kept, true], [$p['kept'], $p['intact']]);

        // أُعيد فتحُها وأُقفلت من جديد: نسختان، والأولى كما كانت
        $this->assertTrue(Closings::act($this->signer, $this->co->id, 'reopen', ['id' => $id, 'text' => 'فاتورةُ إيجارٍ نُسيت'])['ok']);
        $second = $this->close();
        $p = $this->page($second);
        $this->assertSame([2, [], ['number' => 1, 'count' => 2]], [$p['number'], $p['differs'], $p['before']]);
        $this->assertSame($kept, $this->page($id)['kept']);
        $this->assertCount(2, $this->page($id)['differs']);
        $this->actingAs($this->signer)->get('/finance-closing')->assertOk()->assertSee('النسخة 2')->assertSee("/finance-closing/{$id}/balances");
        $this->actingAs($this->signer)->get("/finance-closing/{$id}/balances")->assertOk()->assertSee('تبدّل رصيدُه')->assertSee('40.125');
        $h = $this->bearer($this->mobileLogin($this->signer)['access_token']);
        $r = $this->withHeaders($h)->getJson("/api/mobile/v1/ops/closing/{$id}/balances")->assertOk()->json('data');
        $this->assertSame(['-40.125', 1], [$r['differs'][0]['difference'], $r['number']]);

        DB::table(ClosingBalances::LINES)->where('code', '6000')->update(['balance' => '1']);
        $this->assertFalse($this->page($id)['intact'], 'ما مُسَّ يُقال');
    }

    public function test_an_unfinished_import_closes_and_says_no_balances_were_kept(): void
    {
        DB::table('odoo_sync_cursors')->where('entity', 'like', 'ledger%')->update(['complete_through_utc' => '2026-05-20 06:00:00']);
        $p = $this->page($this->close());
        $this->assertNull($p['accounts']);
        $this->assertStringContainsString('لم يكتمل استيرادُ', (string) $p['stop']);
        $this->assertSame(0, DB::table(ClosingBalances::LINES)->count());
    }

    public function test_hidden_cash_hidden_tax_other_companies_and_the_switch(): void
    {
        $id = $this->close();
        foreach ([['banks' => ['balance' => 'hide']], ['fin' => ['tax' => 'hide']]] as $rules) {
            $p = $this->page($id, $this->person(rules: $rules));
            $this->assertNotNull($p['stop']);
            $this->assertSame([[], null, null], [$p['kept'], $p['differs'], $p['accounts']]);
        }
        $no = $this->reader([$this->co->id], ['entries' => ['v' => 1]]);
        $this->assertSame([], $this->page($id, $no)['kept'] ?? []);
        $this->actingAs($no)->get('/finance-closing')->assertOk()->assertDontSee('/balances');
        $other = $this->company('باء');
        $this->booksOn($other, $this->source($other, 'KWD'), '2026-06-15 06:00:00');
        CompanyFeatures::set($this->owner, Closings::FEATURE, $other->id, true, 'تجربة');
        $far = $this->reader([$other->id], array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1]]));
        $this->actingAs($far)->get("/finance-closing/{$id}/balances")->assertNotFound();
        $this->assertNull(ClosingBalances::page($far, $this->co->id, $id));
        CompanyFeatures::set($this->owner, ClosingBalances::FEATURE, $this->co->id, false, 'إيقاف');
        $this->actingAs($this->signer)->get("/finance-closing/{$id}/balances")->assertNotFound();
        Closings::act($this->signer, $this->co->id, 'reopen', ['id' => $id, 'text' => 'تجربة']);
        $this->close();
        $this->assertSame(1, DB::table(ClosingBalances::VERSIONS)->count(), 'والقدرةُ مطفأةً لا تحفظ شيئاً');
    }

    public function test_a_source_that_left_is_unknown_and_not_zero(): void
    {
        $id = $this->close();
        DB::table('odoo_companies')->where('id', $this->src->id)->update(['odoo_id' => 99]);
        $p = $this->page($id);
        $this->assertNull($p['differs']);
        $this->assertNotNull($p['now']);
        $this->assertCount(7, $p['kept']);
    }
}
