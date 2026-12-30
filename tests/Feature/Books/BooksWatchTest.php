<?php

namespace Tests\Feature\Books;

use App\Models\HubNotification;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class BooksWatchTest extends BooksCase
{
    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chart();
        $this->account(15, '1500', 'حساب وسيط للبنك', 'asset_current');
        $this->account(16, '1600', 'ضريبة مدفوعة', 'asset_current');
        DB::table('odoo_accounts')->where('odoo_id', 16)->update(['reconcile' => false]);   // كما يقول أودو عن حساب ضريبة
        DB::table('odoo_journals')->insert(['id' => (string) \Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $this->src->id, 'odoo_id' => 5, 'name' => 'البنك', 'type' => 'bank']);
        CompanyFeatures::set($this->owner, BooksWatch::FEATURE, $this->co->id, true, 'تجربة');
        $this->entry('2026-01-02', [[10, '1000', '0'], [30, '0', '1000']]);
        $this->u = $this->reader([$this->co->id], $this->booksMatrix(cash: true));
    }

    /** @return array<string, string> */
    private function check(): array
    {
        return BooksWatch::check($this->co->id);
    }

    private function stateOf(string $kind): ?string
    {
        return DB::table('alert_instances')->where('dedup_key', BooksWatch::key($kind, $this->co->id))->value('status');
    }

    private function visible(User $u): int
    {
        return AlertFindings::visible(DB::table('alert_instances')->where('status', '!=', 'resolved'), $u)->count();
    }

    public function test_healthy_books_raise_nothing_and_the_feature_is_off_by_default(): void
    {
        $this->assertSame(['overdue' => 'fine', 'unbalanced' => 'fine', 'suspense' => 'fine', 'cash_negative' => 'fine'], $this->check());
        $this->assertSame(0, DB::table('alert_instances')->where('domain', BooksWatch::DOMAIN)->count());
        $this->assertFalse(CompanyFeatures::on(BooksWatch::FEATURE, $this->company('شركة باء')->id));
    }

    public function test_overdue_receivables_are_said_once_and_closed_when_paid(): void
    {
        [$inv] = $this->entry('2026-02-01', [[12, '300', '0', ['due_day' => '2026-03-01']], [40, '0', '300']]);
        $this->entry('2026-06-01', [[12, '700', '0', ['due_day' => '2026-07-01']], [40, '0', '700']]);
        $this->assertSame('raised', $this->check()['overdue']);
        $this->assertSame('updated', $this->check()['overdue']);
        $n = HubNotification::where('user_id', $this->u->id)->get();
        $this->assertCount(1, $n);
        $this->assertStringContainsString('30.0%', json_encode($n[0], JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('300.', (string) DB::table('alert_instances')->where('domain', 'books')->value('body'), 'بلا مبالغ');

        // العتبةُ إعداد
        \App\Models\Setting::updateOrCreate(['key' => 'books.watch_overdue_pct'], ['value' => '31']);
        Cache::forget('settings:all');
        $this->assertSame('fine', $this->check()['overdue']);
        Cache::forget('settings:all');
        \App\Models\Setting::where('key', 'books.watch_overdue_pct')->delete();
        Cache::forget('settings:all');
        $this->assertContains($this->check()['overdue'], ['raised', 'reopened']);

        [, $pay] = $this->entry('2026-06-10', [[10, '300', '0'], [12, '0', '300']]);
        $this->reconcile($inv, $pay, '300', '2026-06-10');
        $this->assertSame('fine', $this->check()['overdue']);
        $this->assertSame('resolved', $this->stateOf('overdue'));
    }

    public function test_an_unbalanced_entry_is_named_unless_the_source_still_holds_rows(): void
    {
        $this->entry('2026-05-02', [[10, '50', '0'], [40, '0', '49']], ['move_name' => 'BNK/7']);
        $this->entry('2026-05-02', [[10, '50.0004', '0'], [40, '0', '50']], ['move_name' => 'ROUND']);
        DB::table('odoo_sync_rejects')->insert(['id' => (string) \Str::uuid(), 'connection_id' => $this->src->connection_id, 'entity' => 'ledger', 'odoo_id' => 1, 'code' => 'x', 'last_tried_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('unknown', $this->check()['unbalanced'], 'قد يكون وصل بعضُه');
        DB::table('odoo_sync_rejects')->delete();
        $this->assertSame('raised', $this->check()['unbalanced']);
        $body = (string) DB::table('alert_instances')->where('dedup_key', BooksWatch::key('unbalanced', $this->co->id))->value('body');
        $this->assertStringContainsString('BNK/7', $body);
        $this->assertStringNotContainsString('ROUND', $body);
        DB::table('odoo_ledger_lines')->where('move_name', 'BNK/7')->update(['state' => 'cancel']);
        $this->assertSame('fine', $this->check()['unbalanced']);
    }

    public function test_old_open_bank_items_on_a_clearing_account_are_said(): void
    {
        $bank = ['journal_odoo_id' => 5];
        [, $a] = $this->entry('2026-03-01', [[12, '0', '10'], [15, '10', '0']], $bank);
        [$b2] = $this->entry('2026-03-03', [[15, '0', '10'], [10, '10', '0']], $bank);
        $this->reconcile($a, $b2, '10', '2026-03-03');
        $this->entry('2026-03-05', [[16, '3', '0'], [10, '0', '3']], $bank);   // ضريبةٌ لا تُطابَق أبداً: ليست معلَّقة
        $this->entry('2026-06-01', [[15, '20', '0'], [12, '0', '20']], $bank);  // قريب
        $this->assertSame('fine', $this->check()['suspense']);
        [$old] = $this->entry('2026-04-01', [[15, '30', '0'], [12, '0', '30']], $bank);
        $this->assertSame('raised', $this->check()['suspense']);
        $this->assertStringContainsString('حساب وسيط للبنك', (string) DB::table('alert_instances')->where('dedup_key', BooksWatch::key('suspense', $this->co->id))->value('body'));
        [$fix] = $this->entry('2026-06-12', [[15, '0', '30'], [10, '30', '0']], $bank);
        $this->reconcile($old, $fix, '30', '2026-06-12');
        $this->assertSame('fine', $this->check()['suspense']);

        // دفترُ يوميةٍ لا نعرفه: لا يُنبّه ولا يُشفي
        $this->entry('2026-04-02', [[15, '8', '0'], [12, '0', '8']], ['journal_odoo_id' => 99]);
        $this->assertSame('unknown', $this->check()['suspense']);
    }

    public function test_negative_cash_is_said_and_a_stopped_source_neither_raises_nor_settles(): void
    {
        $this->entry('2026-05-02', [[60, '1500', '0'], [10, '0', '1500']]);
        // توقّف الاستيرادُ قبل نهاية أمس: لا حكم
        $this->booksOn(throughUtc: '2026-06-14 09:00:00');
        $this->assertSame(array_fill_keys(BooksWatch::KINDS, 'unknown'), $this->check());
        $this->booksOn(throughUtc: '2026-06-15 06:00:00');
        $this->assertSame('raised', $this->check()['cash_negative']);
        $this->entry('2026-06-10', [[10, '900', '0'], [30, '0', '900']]);
        $this->booksOn(throughUtc: '2026-06-14 09:00:00');
        $this->assertSame('unknown', $this->check()['cash_negative']);
        $this->assertSame('triggered', $this->stateOf('cash_negative'));
        $this->booksOn(throughUtc: '2026-06-15 06:00:00');
        $this->assertSame('fine', $this->check()['cash_negative']);
        $this->assertSame('resolved', $this->stateOf('cash_negative'));
    }

    public function test_switching_off_or_unlinking_closes_what_was_open(): void
    {
        $this->entry('2026-05-02', [[60, '1500', '0'], [10, '0', '1500']]);
        foreach ([BooksWatch::FEATURE, MirrorScope::AREAS['books']['feature'], MirrorScope::FEATURE] as $f) {
            $this->artisan('hub:books-watch')->assertSuccessful();
            $this->assertNotSame('resolved', $this->stateOf('cash_negative'), $f);
            CompanyFeatures::set($this->owner, $f, $this->co->id, false, 'x');
            $this->artisan('hub:books-watch')->assertSuccessful();
            $this->assertSame('resolved', $this->stateOf('cash_negative'), $f);
            CompanyFeatures::set($this->owner, $f, $this->co->id, true, 'x');
        }
        $this->artisan('hub:books-watch');
        $this->src->forceFill(['company_id' => null])->save();
        $this->artisan('hub:books-watch');
        $this->assertSame('resolved', $this->stateOf('cash_negative'));
        $this->assertArrayHasKey('books-watch', \App\Support\Ops\Health::JOBS);
    }

    public function test_the_alert_reaches_and_stays_with_readers_of_these_books_only(): void
    {
        $other = $this->company('شركة باء');
        $stranger = $this->reader([$other->id], $this->booksMatrix(cash: true));
        $noEntries = $this->reader([$this->co->id], ['entries' => []] + $this->booksMatrix(cash: true));
        $noChart = $this->reader([$this->co->id], ['accounts2' => []] + $this->booksMatrix(cash: true));
        $this->entry('2026-05-02', [[60, '1500', '0'], [10, '0', '1500']]);
        $this->check();
        $told = HubNotification::pluck('user_id')->map('strval')->all();
        $this->assertContains((string) $this->u->id, $told);
        foreach (['شركةٌ أخرى' => $stranger, 'بلا قيود' => $noEntries, 'بلا دليل' => $noChart] as $who => $x) {
            $this->assertNotContains((string) $x->id, $told, $who);
            $this->assertSame(0, $this->visible($x), $who);
        }
        $this->assertSame(1, $this->visible($this->u));

        $n = HubNotification::where('user_id', $this->u->id)->sole();
        $this->assertSame(['books', 'lines', $this->co->id], [NotificationLink::screen($n)['name'], NotificationLink::screen($n)['params']['view'], NotificationLink::screen($n)['params']['company']]);
        $this->assertFalse(NotificationLink::withheld($this->u, $n));
        $this->actingAs($this->u)->get($n->link)->assertOk()->assertSee('البنك');
        // نُزع حقُّه أو أُطفئ العرض: النصُّ يُحجب والتنبيهُ يختفي
        $this->u->role->update(['matrix' => ['accounts2' => []] + $this->booksMatrix(cash: true)]);
        $u = User::find($this->u->id);
        $this->assertTrue(NotificationLink::withheld($u, $n));
        $this->assertSame(0, $this->visible($u));
    }
}
