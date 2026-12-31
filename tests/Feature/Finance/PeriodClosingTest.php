<?php

namespace Tests\Feature\Finance;

use App\Models\Company;
use App\Models\FinDocument;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\RecurringDoc;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Finance\JournalPosting;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** E-070: يُقفل بتوقيع شخصين ويُعاد فتحُه بسبب، وما أُقفل لا يُكتب فيه من أيّ باب */
class PeriodClosingTest extends TestCase
{
    use InteractsWithMobileAuth;

    private Company $co;

    private User $asker;

    private User $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-02-10 10:00:00');
        $this->co = $this->company('ألِف');
        $this->asker = $this->person('asker');
        $this->signer = $this->person('signer', ['approve' => 1]);
        LedgerAccount::create(['code' => '1010', 'name' => 'البنك', 'type' => 'أصول']);
        LedgerAccount::create(['code' => '4100', 'name' => 'إيراد', 'type' => 'إيرادات']);
    }

    private function company(string $name, bool $on = true): Company
    {
        $c = Company::create(['name_ar' => $name]);
        if ($on) CompanyFeatures::set($this->owner, Closings::FEATURE, (string) $c->id, true, 'تجربة');

        return $c;
    }

    private function person(string $name, array $flags = [], ?array $matrix = null, ?Company $of = null): User
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];
        $role = Role::create(['name' => $name . uniqid(), 'scope' => 'all', 'flags' => $flags + [AskPolicy::FLAG => 1], 'matrix' => $matrix ?? ['entries' => $all, 'fin' => $all]]);

        return User::create(['name' => $name, 'email' => uniqid($name) . '@c.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [($of ?? $this->co)->id]]);
    }

    private function sure(User $u): static
    {
        return $this->actingAs($u)->identityConfirmed();
    }

    private function close(string $through = '2026-01-31'): void
    {
        $this->assertSame([true, 'asked'], array_slice(array_values(Closings::act($this->asker, $this->co->id, 'ask', ['through' => $through])), 0, 2));
        $r = Closings::act($this->signer, $this->co->id, 'approve', ['id' => $this->waiting()]);
        $this->assertTrue($r['ok'], (string) $r['why']);
    }

    private function waiting(): string
    {
        return (string) DB::table(PeriodLock::TABLE)->where('state', 'asked')->value('id');
    }

    private function doc(string $day, array $x = []): FinDocument
    {
        return FinDocument::create($x + ['doc_no' => 'D-' . uniqid(), 'kind' => 'فاتورة مبيعات', 'date' => $day, 'total' => 100, 'paid' => 0, 'state' => 'مرسلة', 'company_id' => $this->co->id]);
    }

    private function refused(\Closure $do, string $why): void
    {
        try {
            $do();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('مقفلةٌ حتى', (string) collect($e->errors())->flatten()->first(), $why);

            return;
        }
        $this->fail($why . ': كُتب في فترةٍ مقفلة');
    }

    public function test_two_real_people_close_it_and_never_one(): void
    {
        $r = Closings::act($this->owner, $this->co->id, 'ask', ['through' => '2026-01-31']);
        $this->assertTrue($r['ok']);
        $r = Closings::act($this->owner, $this->co->id, 'approve', ['id' => $this->waiting()]);
        $this->assertSame([false, 'second'], [$r['ok'], $r['code']], 'ولو كان المالك');
        // حسابان بيد شخصٍ واحد
        $this->signer->forceFill(['password_set_by' => $this->owner->id])->saveQuietly();
        $this->assertSame('second', Closings::act($this->signer->fresh(), $this->co->id, 'approve', ['id' => $this->waiting()])['code']);
        $this->signer->forceFill(['password_set_by' => null])->saveQuietly();
        $this->assertSame('forbidden', Closings::act($this->asker, $this->co->id, 'approve', ['id' => $this->waiting()])['code']);
        $this->assertNull(JournalPosting::closedThrough($this->co->id));
        $this->assertTrue(Closings::act($this->signer->fresh(), $this->co->id, 'approve', ['id' => $this->waiting()])['ok']);
        $this->assertSame('2026-01-31', JournalPosting::closedThrough($this->co->id));
        $this->assertNull(JournalPosting::closedThrough(), 'ليس لكلِّ الشركات');
        $this->assertSame([Closings::AUDIT_ASKED, Closings::AUDIT_CLOSED], DB::table('audits')->whereIn('action', [Closings::AUDIT_ASKED, Closings::AUDIT_CLOSED])->orderBy('id')->pluck('action')->all());
    }

    public function test_right_then_identity_then_the_write(): void
    {
        $post = ['company' => $this->co->id, 'do' => 'ask', 'through' => '2026-01-31'];
        $this->actingAs($this->person('reader', [], ['entries' => ['v' => 1], 'fin' => ['v' => 1]]))->post('/finance-closing', $post)->assertForbidden();
        $this->actingAs($this->person('nobody', [], ['fin' => ['v' => 1]]))->get('/finance-closing')->assertForbidden();
        $this->actingAs($this->asker)->post('/finance-closing', $post)->assertRedirectContains('stepup');
        $this->assertSame(0, DB::table(PeriodLock::TABLE)->count());
        $this->sure($this->asker)->post('/finance-closing', $post)->assertSessionHas('ok');
        $this->sure($this->asker)->post('/finance-closing', ['do' => 'approve', 'id' => $this->waiting()] + $post)->assertForbidden();
        $this->sure($this->signer)->get('/finance-closing')->assertOk()->assertSee('أقفل الفترة');
        $this->sure($this->signer)->post('/finance-closing', ['do' => 'approve', 'id' => $this->waiting()] + $post)->assertSessionHas('ok');
        $this->actingAs($this->asker)->get('/finance-closing')->assertOk()->assertSee('2026-01-31')->assertSee('signer');
        // شركةٌ ليست له، وشركةٌ لم تُفعَّل لها
        $other = $this->company('باء');
        $off = $this->company('جيم', false);
        foreach ([$other, $off] as $c) {
            $this->sure($this->asker)->post('/finance-closing', ['company' => $c->id] + $post)->assertNotFound();
            $this->actingAs($this->asker)->get("/finance-closing?company={$c->id}")->assertNotFound();
        }
        $this->sure($this->owner)->post('/finance-closing', ['company' => $off->id] + $post)->assertNotFound();
    }

    public function test_what_is_closed_is_refused_on_the_model_itself(): void
    {
        $old = $this->doc('2026-01-20');
        $new = $this->doc('2026-02-05');
        $gone = $this->doc('2026-01-21');
        $gone->delete();
        $e = JournalEntry::create(['doc_no' => 'OPEN', 'date' => '2026-02-03', 'state' => 'مسودة', 'company_id' => $this->co->id]);
        $this->close();
        $this->refused(fn () => $this->doc('2026-01-31'), 'مستندٌ جديد');
        $this->refused(fn () => $this->doc('2026-01-31', ['state' => 'مسودة']), 'مسودة');
        $this->refused(fn () => $old->fresh()->update(['total' => 90]), 'مبلغٌ يُبدَّل');
        $this->refused(fn () => $old->fresh()->update(['date' => '2026-02-01']), 'تاريخٌ يُخرجه');
        $this->refused(fn () => $new->fresh()->update(['date' => '2026-01-15']), 'تاريخٌ يُدخله');
        $this->refused(fn () => $old->fresh()->update(['state' => 'ملغاة']), 'إلغاء');
        $this->refused(fn () => $old->fresh()->update(['company_id' => null]), 'نقلُ شركته');
        $this->refused(fn () => $old->fresh()->delete(), 'حذف');
        $this->refused(fn () => FinDocument::withTrashed()->find($gone->id)->restore(), 'استعادة');
        $this->refused(fn () => JournalEntry::create(['doc_no' => 'JE-1', 'date' => '2026-01-10', 'state' => 'مسودة', 'company_id' => $this->co->id]), 'قيد');
        $this->refused(fn () => $e->fresh()->update(['date' => '2026-01-10']), 'قيدٌ يُنقل');
        // وما بعدها، وما لشركةٍ أخرى، يُكتب
        $this->assertTrue($new->fresh()->update(['total' => 90]));
        $this->assertNotNull($this->doc('2026-01-31', ['company_id' => $this->company('باء')->id])->id);
        $this->assertSame('100.000', (string) $old->fresh()->total);
    }

    public function test_a_payment_today_on_an_old_invoice_goes_on_and_its_entry_is_in_an_open_day(): void
    {
        $old = $this->doc('2026-01-20');
        $this->close();
        DB::table('settings')->updateOrInsert(['key' => 'finance.auto_journal'], ['value' => json_encode('1'), 'updated_at' => now()]);
        DB::table('settings')->updateOrInsert(['key' => 'finance.accounts'], ['value' => json_encode(['bank' => '1010', 'sales' => '4100', 'receivable' => '4100', 'expense' => '4100', 'purchases' => '4100']), 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($this->owner)->post("/fin/{$old->id}/act", ['do' => 'pay', 'amount' => 40, 'payDate' => '2026-01-28'])->assertRedirect();
        $this->assertSame('40.000', (string) $old->fresh()->paid);
        foreach (JournalEntry::where('fin_id', $old->id)->get() as $e) $this->assertSame('2026-02-01', $e->date->toDateString());
    }

    public function test_every_door_refuses(): void
    {
        $old = $this->doc('2026-01-20');
        $this->close();
        $n = FinDocument::withTrashed()->count();
        $form = ['no' => 'WEB-1', 'kind' => 'فاتورة مبيعات', 'date' => '2026-01-15', 'total' => 5, 'state' => 'مرسلة', 'companyId' => $this->co->id, 'currency' => 'د.ك'];
        $this->actingAs($this->asker)->from('/m/fin/create')->post('/m/fin', $form)->assertSessionHasErrors('date');
        $this->actingAs($this->asker)->from("/m/fin/{$old->id}/edit")->put("/m/fin/{$old->id}", ['total' => 7] + $form)->assertRedirect();
        $this->actingAs($this->asker)->from('/m/entries/create')->post('/m/entries', ['no' => 'JE-W', 'date' => '2026-01-15', 'projectId' => \App\Models\Project::create(['name' => 'م', 'company_id' => $this->co->id])->id, 'companyId' => $this->co->id, 'state' => 'مسودة'])->assertSessionHasErrors('date');
        $this->actingAs($this->asker)->delete("/m/fin/{$old->id}");
        // الجوال
        $h = $this->bearer($this->mobileLogin($this->asker)['access_token']);
        $say = fn ($x) => $this->assertStringContainsString('مقفلةٌ حتى', (string) json_encode($x->assertStatus(422)->json(), JSON_UNESCAPED_UNICODE));
        $say($this->postJson('/api/mobile/v1/fin', $form, $h));
        // وواجهةُ البرمجة
        $say($this->postJson('/api/v1/fin', ['no' => 'API-1'] + $form, ['Authorization' => 'Bearer ' . $this->apiToken($this->asker)]));
        // والاستيراد: صفٌّ في المقفل يُتخطّى باسمه، وصفٌّ بعده يدخل
        $csv = "no,kind,date,total\nCSV-1,فاتورة مبيعات,2026-01-15,5\nCSV-2,فاتورة مبيعات,2026-02-05,5\n";
        $this->actingAs($this->asker)->post('/m/fin/import', ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('f.csv', $csv)])->assertOk();
        $res = $this->actingAs($this->asker)->post('/m/fin/import/run', ['map' => ['no', 'kind', 'date', 'total']])->assertOk();
        $this->assertStringContainsString('مقفلةٌ حتى', implode(' ', $res->viewData('skipped')));
        $this->assertSame(['CSV-2'], FinDocument::where('doc_no', 'like', 'CSV-%')->pluck('doc_no')->all());
        $n++;
        // وتنفيذُ موافقةٍ على تعديل
        $ap = \App\Models\Approval::create(['mod' => 'fin', 'type' => 'تعديل', 'title' => 'تعديل', 'record_id' => $old->id, 'op' => 'e', 'payload' => ['total' => 7], 'status' => 'معلّق', 'requested_by' => $this->asker->id, 'company_id' => $this->co->id, 'meta' => ['ver' => $old->fresh()->version]]);
        $this->sure($this->signer)->post("/approvals/{$ap->id}/approve");
        $this->assertNotSame('معتمد', $ap->fresh()->status, 'لا يُقال اعتُمد وهو لم يُنفَّذ');
        // المجدول: لا يُولَّد، ويُقال لمن يراقب
        $rec = RecurringDoc::create(['name' => 'إيجار المكتب', 'kind' => 'مصروف', 'amount' => 10, 'currency' => 'د.ك', 'cycle' => 'شهري', 'next' => '2026-01-25', 'auto_post' => true, 'company_id' => $this->co->id, 'status' => 'مفعّل']);
        $this->artisan('hub:automation');
        $this->assertSame(0, FinDocument::where('description', 'like', '%إيجار المكتب%')->where('date', '<', '2026-02-01')->count());
        $this->assertSame('2026-01-25', substr((string) $rec->fresh()->next, 0, 10), 'يبقى مستحقّاً حتى تُفتح الفترة أو يُنقل موعدُه');
        $this->assertGreaterThan(0, DB::table('notifications_hub')->where('text', 'like', '%لم يُولَّد مستندُ%')->count());
        $this->assertSame($n, FinDocument::withTrashed()->count());
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(['100.000', null], [(string) $old->fresh()->total, $old->fresh()->deleted_at]);
    }

    public function test_drafts_inside_stop_it_and_lines_of_a_closed_entry_are_refused(): void
    {
        $e = JournalEntry::create(['doc_no' => 'DRAFT', 'date' => '2026-01-31', 'state' => 'مسودة', 'company_id' => $this->co->id]);
        $r = Closings::act($this->asker, $this->co->id, 'ask', ['through' => '2026-01-31']);
        $this->assertSame([false, 'blocked'], [$r['ok'], $r['code']]);
        $this->assertTrue(Closings::act($this->asker, $this->co->id, 'ask', ['through' => '2026-01-30'])['ok']);
        $this->assertTrue(Closings::act($this->signer, $this->co->id, 'approve', ['id' => $this->waiting()])['ok']);
        DB::table('journal_entries')->where('id', $e->id)->update(['date' => '2026-01-29']);
        $this->refused(fn () => JournalLine::create(['entry_id' => $e->id, 'acc_id' => LedgerAccount::first()->id, 'debit' => 5, 'credit' => 0]), 'سطر');
        // ومسودةٌ دخلت بين الطلب والاعتماد
        $this->assertTrue(Closings::act($this->asker, $this->co->id, 'ask', ['through' => '2026-02-05'])['ok'] === false);
        foreach (['2026-02-10' => 'through', '2026-01-30' => 'through', 'x' => 'through', '2026-02-31' => 'through'] as $day => $code) $this->assertSame($code, Closings::act($this->asker, $this->co->id, 'ask', ['through' => $day])['code'], $day);
    }

    public function test_it_reopens_with_a_reason_by_who_may_and_the_lock_outlives_the_feature(): void
    {
        $this->close('2025-12-31');
        $this->close('2026-01-31');
        $last = (string) DB::table(PeriodLock::TABLE)->where('through', 'like', '2026-01-31%')->value('id');
        $this->assertSame('forbidden', Closings::act($this->asker, $this->co->id, 'reopen', ['id' => $last, 'text' => 'خطأ'])['code']);
        $this->assertSame('text', Closings::act($this->signer, $this->co->id, 'reopen', ['id' => $last])['code']);
        $first = (string) DB::table(PeriodLock::TABLE)->where('id', '!=', $last)->value('id');
        $this->assertSame('changed', Closings::act($this->signer, $this->co->id, 'reopen', ['id' => $first, 'text' => 'خطأ'])['code'], 'الأخيرُ أوّلاً');
        CompanyFeatures::set($this->owner, Closings::FEATURE, (string) $this->co->id, false, 'إيقاف');
        $this->refused(fn () => $this->doc('2026-01-15'), 'إيقافُ القدرة ليس بابَ فتح');
        $this->assertSame('missing', Closings::act($this->signer, $this->co->id, 'reopen', ['id' => $last, 'text' => 'خطأ'])['code']);
        CompanyFeatures::set($this->owner, Closings::FEATURE, (string) $this->co->id, true, 'تشغيل');
        $this->sure($this->signer)->post('/finance-closing', ['company' => $this->co->id, 'do' => 'reopen', 'id' => $last, 'text' => 'فاتورةُ مورّدٍ وصلت متأخّرة'])->assertSessionHas('ok');
        $this->assertSame('2025-12-31', JournalPosting::closedThrough($this->co->id));
        $this->assertNotNull($this->doc('2026-01-15')->id);
        $this->assertSame('فاتورةُ مورّدٍ وصلت متأخّرة', DB::table('audits')->where('action', Closings::AUDIT_REOPENED)->value('reason'));
        $this->actingAs($this->asker)->get('/finance-closing')->assertOk()->assertSee('فاتورةُ مورّدٍ وصلت متأخّرة');
    }

    public function test_the_phone_and_ask_say_the_same(): void
    {
        $h = $this->bearer($this->mobileLogin($this->asker)['access_token']);
        $this->getJson('/api/mobile/v1/ops/closing', $h)->assertOk()->assertJsonPath('data.closed_through', null)->assertJsonPath('data.can.ask', true)->assertJsonPath('data.can.approve', false);
        $this->postJson('/api/mobile/v1/ops/closing', ['company' => $this->co->id, 'do' => 'ask', 'through' => '2026-01-31'], $h)->assertStatus(428);
        $this->postJson('/api/mobile/v1/ops/closing', ['company' => $this->co->id, 'do' => 'approve', 'id' => 'x'], $h)->assertForbidden();
        $this->postJson('/api/mobile/v1/ops/closing', ['company' => $this->company('باء')->id, 'do' => 'ask'], $h)->assertNotFound();
        $this->close();
        $this->getJson('/api/mobile/v1/ops/closing', $h)->assertOk()->assertJsonPath('data.closed_through', '2026-01-31')->assertJsonPath('data.history.0.decided_by', 'signer');
        $a = AskTools::run('hub_closed_periods', [], $this->asker);
        $this->assertSame([['ألِف', '2026-01-31', 'signer']], array_map(fn ($r) => [$r['company'], $r['closed_through'], $r['approved_by']], $a['rows']));
        $this->assertFalse(AskTools::run('hub_closed_periods', [], $this->person('fin', [], ['fin' => ['v' => 1]]))['ok']);
    }
}
