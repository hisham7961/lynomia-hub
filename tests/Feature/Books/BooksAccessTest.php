<?php

namespace Tests\Feature\Books;

use App\Models\User;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;

class BooksAccessTest extends BooksCase
{
    private function profit(?User $u, ?string $company = null): array
    {
        return Statements::profit(Books::for($u, $company ?? $this->co->id), DateRange::of('2026-05-01', '2026-05-31', 'month'));
    }

    public function test_only_who_reads_entries_and_accounts_in_that_company(): void
    {
        $this->story();
        $other = $this->company('شركة باء');
        $full = $this->booksMatrix();
        $this->assertSame('450.150', $this->profit($this->reader([$this->co->id], $full))['figures']['net']);

        foreach ([
            'شركةٌ أخرى' => [$this->reader([$other->id], $full), Unavailable::NO_BOOKS],
            'بلا قيود' => [$this->reader([$this->co->id], ['entries' => []] + $full), Unavailable::NOT_PERMITTED],
            'بلا دليل الحسابات' => [$this->reader([$this->co->id], ['accounts2' => []] + $full), Unavailable::NOT_PERMITTED],
            'بلا ماليّة' => [$this->reader([$this->co->id], ['fin' => []] + $full), Unavailable::NOT_PERMITTED],
            'بلا هويّة' => [null, Unavailable::NOT_PERMITTED],
        ] as $who => [$u, $state]) {
            $s = $this->profit($u);
            $this->assertSame([$state, null, []], [$s['state'], $s['figures'], $s['lines']], $who);
            $b = Books::for($u, $this->co->id);
            $this->assertNull(LedgerEvidence::page($b, ['section' => 'income', 'to' => '2026-05-31']), $who);
            $this->assertNull(Aging::documents($b, 'receivable', '2026-05-31'), $who);
            $this->assertNull(Aging::summary($b, 'receivable', '2026-05-31')['total'], $who);
        }
    }

    public function test_the_books_feature_off_closes_every_reader_and_the_scheduled_door(): void
    {
        $this->story();
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], $this->co->id, false, 'x');
        $this->assertSame(Unavailable::NO_BOOKS, $this->profit($this->owner)['state']);
        $this->assertSame(Unavailable::NO_BOOKS, Books::forCompany($this->co->id)->stop);
    }

    public function test_two_accounts_with_the_same_ids_never_mix(): void
    {
        $this->story();
        $other = $this->company('شركة باء');
        $twin = $this->source($other, 'KWD');
        $this->synced($twin);
        $this->booksOn($other, $twin, '2026-06-15 06:00:00');
        // الأرقامُ نفسُها: حسابٌ 40 وسطورٌ وتسوياتٌ بالمعرّفات ذاتِها في حسابٍ آخر
        $this->account(40, '4000', 'إيرادٌ غيرُنا', 'income', $twin);
        $this->account(12, '1200', 'ذممٌ غيرُنا', 'asset_receivable', $twin);
        foreach (\DB::table('odoo_ledger_lines')->whereIn('account_odoo_id', [12, 40])->get() as $l) {
            \DB::table('odoo_ledger_lines')->insert(['id' => (string) \Str::uuid(), 'connection_id' => $twin->connection_id, 'odoo_company_id' => $twin->id, 'debit' => $l->debit * 3, 'credit' => $l->credit * 3, 'move_name' => 'TWIN'] + (array) $l);
        }
        foreach (\DB::table('odoo_reconciles')->get() as $r) \DB::table('odoo_reconciles')->insert(['id' => (string) \Str::uuid(), 'connection_id' => $twin->connection_id, 'odoo_company_id' => $twin->id, 'amount' => '777'] + (array) $r);

        $ours = $this->reader([$this->co->id], $this->booksMatrix());
        $b = Books::for($ours, $this->co->id);
        $this->assertSame('1000.250', $this->profit($ours)['figures']['income']);
        $this->assertSame(['700.250', []], array_values(array_intersect_key(Aging::summary($b, 'receivable', '2026-05-31'), ['total' => 1, 'gaps' => 1])));
        // مفتاحُ حساب الشركة الأخرى لا يفتح شيئاً هنا
        $p = LedgerEvidence::page($b, ['account' => $twin->id . ':40', 'to' => '2026-05-31']);
        $this->assertSame([0, '0.000'], [$p['rows']->total(), $p['total']]);
        $this->assertStringNotContainsString('غيرُنا', json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, Aging::documents($b, 'receivable', '2026-05-31', $twin->id . ':7')->total());
    }

    public function test_names_only_for_who_sees_customers(): void
    {
        $this->story();
        $this->partner(7, 'عميلٌ سرّيّ');
        $u = $this->reader([$this->co->id], $this->booksMatrix(false));
        $b = Books::for($u, $this->co->id);
        $this->assertNull(Aging::parties($b, 'receivable', '2026-05-31'));
        $this->assertNull(Aging::documents($b, 'receivable', '2026-05-31', $this->src->id . ':7'), 'ولا التصفيةُ بطرف');
        $all = json_encode([Aging::documents($b, 'receivable', '2026-05-31')->items(), LedgerEvidence::page($b, ['section' => 'income', 'to' => '2026-05-31'])['rows']->items()], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('سرّيّ', $all);
        $this->assertSame('700.250', Aging::summary($b, 'receivable', '2026-05-31')['total'], 'والمجموعُ يُقرأ');
        $this->assertStringContainsString('سرّيّ', json_encode(Aging::parties(Books::for($this->owner, $this->co->id), 'receivable', '2026-05-31')->items(), JSON_UNESCAPED_UNICODE));
    }
}
