<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\FinDocument;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\Role;
use App\Models\User;
use App\Support\Finance\FinPayment;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * **العكسُ يخصم من البنك الذي دُفعت منه الدفعة — لا من بنكِ المستند الحاليّ.**
 *
 * `bank_id` آخرُ بنكٍ اختير على المستند. فمستندٌ دُفع ستّون من الوطنيّ ثمّ أربعون من بيتك،
 * وعُكست ستّونُه، كان يخصم الستّين من بيتك: رصيدان خاطئان في ضغطةٍ واحدة. والحقيقةُ في
 * `meta.payments` — كلُّ صفٍّ ببنكه.
 */
class FinReverseBankTest extends TestCase
{
    private function invoice(array $extra = []): FinDocument
    {
        return FinDocument::create(array_merge([
            'doc_no' => 'RB-' . strtoupper(substr(uniqid(), -6)), 'kind' => 'فاتورة مبيعات',
            'date' => now()->toDateString(), 'total' => 100, 'paid' => 0, 'state' => 'مرسلة',
        ], $extra));
    }

    private function bank(string $name, array $extra = []): BankAccount
    {
        return BankAccount::create($extra + ['name' => $name, 'balance' => 0]);
    }

    private function act(FinDocument $doc, array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post('/fin/' . $doc->id . '/act', $body);
    }

    private function pay(FinDocument $doc, float $amount, ?BankAccount $bank = null): void
    {
        $this->act($doc, ['do' => 'pay', 'amount' => $amount, 'bankId' => $bank?->id])->assertRedirect();
    }

    private function balance(BankAccount $b): float
    {
        return round((float) $b->fresh()->balance, 3);
    }

    /** آخرُ صفٍّ في السجلّ — قائمةٌ مرقَّمة فترتيبُها محفوظٌ على المحرّكين */
    private function lastRecord(FinDocument $doc): array
    {
        $rows = (array) ((array) $doc->fresh()->meta)['payments'];

        return (array) end($rows);
    }

    private function ledger(): void
    {
        foreach (['1010' => 'الصندوق', '1020' => 'البنك', '4100' => 'المبيعات', '5200' => 'مصروفات'] as $c => $n) {
            LedgerAccount::create(['code' => $c, 'name' => $n, 'type' => 'أصول']);
        }
        $this->artisan('hub:set', ['key' => 'finance.accounts', 'value' => json_encode(
            ['cash' => '1010', 'bank' => '1020', 'sales' => '4100', 'exp' => '5200'])]);
        $this->artisan('hub:set', ['key' => 'finance.auto_journal', 'value' => '1']);
    }

    public function test_دفعتان_من_بنكين_والعكسُ_من_الأوّل_يخصم_منه_وحدَه(): void
    {
        $this->seedCore();
        [$a, $b] = [$this->bank('الوطني'), $this->bank('بيتك')];
        $doc = $this->invoice();
        $this->pay($doc, 60, $a);
        $this->pay($doc, 40, $b);

        $this->act($doc, ['do' => 'reverse', 'amount' => 60, 'reason' => 'خطأ', 'bankId' => $a->id])->assertRedirect();

        $this->assertSame(0.0, $this->balance($a), 'العكسُ لم يخصم من البنك الذي دخله المبلغ');
        $this->assertSame(40.0, $this->balance($b), 'العكسُ خصم من بنكٍ لم تدخله هذه الدفعة');
        $this->assertSame((string) $a->id, (string) $this->lastRecord($doc)['bank'], 'سجلُّ العكس يحمل بنكاً غيرَ الذي تحرّك');
        $this->assertEquals(40.0, (float) $doc->fresh()->paid);
    }

    public function test_بنكٌ_واحدٌ_بقي_صافيه_موجباً_فهو_المقصودُ_بلا_سؤال(): void
    {
        $this->seedCore();
        [$a, $b] = [$this->bank('الوطني'), $this->bank('بيتك')];
        $doc = $this->invoice();
        $this->pay($doc, 60, $a);
        $this->pay($doc, 40, $b);
        $this->act($doc, ['do' => 'reverse', 'amount' => 40, 'reason' => 'خطأ', 'bankId' => $b->id])->assertRedirect();

        // صافي بيتك صفر، و`bank_id` ما زال بيتك — والباقي كلُّه من الوطنيّ
        $this->act($doc, ['do' => 'reverse', 'amount' => 60, 'reason' => 'خطأ'])->assertRedirect();
        $this->assertSame(0.0, $this->balance($a));
        $this->assertSame(0.0, $this->balance($b));
    }

    public function test_أكثرُ_من_بنكٍ_بلا_اختيارٍ_يُردّ_ويُسمّي_الخيارات_ولا_يحرّك_شيئاً(): void
    {
        $this->seedCore();
        [$a, $b] = [$this->bank('الوطني'), $this->bank('بيتك')];
        $doc = $this->invoice(['total' => 200]);
        $this->pay($doc, 50);
        $this->pay($doc, 60, $a);
        $this->pay($doc, 40, $b);

        $r = $this->act($doc, ['do' => 'reverse', 'amount' => 10, 'reason' => 'خطأ']);
        $r->assertStatus(422);
        $why = (string) $r->exception?->getMessage();
        foreach (['الوطني', 'بيتك', 'بلا حساب بنكي', '60.000', '40.000', '50.000'] as $needle) {
            $this->assertStringContainsString($needle, $why);
        }
        $this->assertSame([60.0, 40.0, 150.0], [$this->balance($a), $this->balance($b), (float) $doc->fresh()->paid]);

        // وفوق صافي البنك المختار: يُردّ وإن وسعه المدفوعُ كلُّه
        $this->act($doc, ['do' => 'reverse', 'amount' => 61, 'reason' => 'خطأ', 'bankId' => $a->id])->assertStatus(422);
        // وبنكٌ لا دفعةَ منه
        $this->act($doc, ['do' => 'reverse', 'amount' => 1, 'reason' => 'خطأ', 'bankId' => $this->bank('غريب')->id])->assertStatus(422);

        // و«بلا بنك» قيمةٌ صريحة: يُعكس المدفوعُ ولا يتحرّك رصيد
        $this->act($doc, ['do' => 'reverse', 'amount' => 50, 'reason' => 'خطأ', 'bankId' => FinPayment::NO_BANK])->assertRedirect();
        $this->assertSame([60.0, 40.0, 100.0], [$this->balance($a), $this->balance($b), (float) $doc->fresh()->paid]);
        $this->assertSame('', (string) $this->lastRecord($doc)['bank']);
    }

    public function test_دفعةٌ_بلا_بنكٍ_ثمّ_بنكٌ_على_المستند_لا_يُخصم_منه(): void
    {
        $this->seedCore();
        $doc = $this->invoice();
        $this->pay($doc, 30);
        $b = $this->bank('بيتك', ['balance' => 500]);
        $doc->fresh()->forceFill(['bank_id' => $b->id])->saveQuietly();

        $this->act($doc, ['do' => 'reverse', 'amount' => 30, 'reason' => 'خطأ'])->assertRedirect();
        $this->assertSame(500.0, $this->balance($b), 'خُصم من بنكٍ لم يدخله شيء');
    }

    public function test_المدفوعُ_قبل_السجلّ_يُعامَل_على_بنك_المستند_كما_كان(): void
    {
        $this->seedCore();
        $a = $this->bank('الوطني', ['balance' => 100]);
        $doc = $this->invoice(['paid' => 100, 'state' => 'مدفوعة', 'bank_id' => $a->id]);

        // على مرّتين: العكسُ الأوّلُ يكتب سجلاً فلا يُنسي ما بقي من القديم
        $this->act($doc, ['do' => 'reverse', 'amount' => 30, 'reason' => 'خطأ'])->assertRedirect();
        $this->act($doc, ['do' => 'reverse', 'amount' => 70, 'reason' => 'خطأ'])->assertRedirect();
        $this->assertSame(0.0, $this->balance($a));
        $this->assertEquals(0.0, (float) $doc->fresh()->paid);
    }

    public function test_الحرّاسُ_على_البنك_الذي_يتحرّك_والرسالةُ_لا_تكشف_بنكاً_خارج_النطاق(): void
    {
        $this->seedCore();
        [$mine, $theirs] = [Company::create(['name_ar' => 'شركتي']), Company::create(['name_ar' => 'شركتهم'])];
        $a = $this->bank('بنك الجيران السرّي', ['company_id' => $theirs->id]);
        $b = $this->bank('بنكي', ['company_id' => $mine->id]);
        $doc = $this->invoice(['company_id' => $mine->id]);
        $this->pay($doc, 60, $a);
        $this->pay($doc, 40, $b);

        $role = Role::create(['name' => 'محاسب', 'scope' => 'all', 'flags' => [], 'companies' => null,
            'matrix' => ['fin' => ['v' => 1, 'e' => 1], 'banks' => ['v' => 1, 'bankPost' => 1]]]);
        $u = User::create(['name' => 'محاسب', 'email' => 'rb@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$mine->id]]);

        $r = $this->act($doc, ['do' => 'reverse', 'amount' => 10, 'reason' => 'خطأ'], $u);
        $r->assertStatus(422);
        $this->assertStringContainsString('بنكي', (string) $r->exception?->getMessage());
        $this->assertStringNotContainsString('الجيران', (string) $r->exception?->getMessage());

        // المختارُ خارج النطاق يُردّ بعينِ ما يُردّ به ما لا وجودَ له
        $out = $this->act($doc, ['do' => 'reverse', 'amount' => 10, 'reason' => 'خطأ', 'bankId' => $a->id], $u)->assertStatus(422);
        $none = $this->act($doc, ['do' => 'reverse', 'amount' => 10, 'reason' => 'خطأ', 'bankId' => 'no-such-bank'], $u)->assertStatus(422);
        $this->assertSame($none->exception?->getMessage(), $out->exception?->getMessage());

        // وحين لا يبقى إلّا بنكُ الجيران (و`bank_id` بنكي): الحارسُ عليه لا على بنكِ المستند
        $this->act($doc, ['do' => 'reverse', 'amount' => 40, 'reason' => 'خطأ', 'bankId' => $b->id], $u)->assertRedirect();
        $this->act($doc, ['do' => 'reverse', 'amount' => 10, 'reason' => 'خطأ'], $u)->assertStatus(422);
        $this->assertSame([60.0, 0.0], [$this->balance($a), $this->balance($b)]);
    }

    public function test_النموذجُ_يسأل_عن_الحساب_حين_يتعدّد_فقط(): void
    {
        $this->seedCore();
        [$a, $b] = [$this->bank('الوطني'), $this->bank('بيتك')];
        $doc = $this->invoice();
        $this->pay($doc, 60, $a);
        $ask = 'من أيِّ حساب؟';
        $this->actingAs($this->owner)->get('/m/fin/' . $doc->id)->assertOk()->assertSee('عكس دفعة')->assertDontSee($ask);

        $this->pay($doc, 30, $b);
        $this->actingAs($this->owner)->get('/m/fin/' . $doc->id)->assertOk()->assertSee($ask)
            ->assertSee('الوطني (حتى 60.000)')->assertSee('بيتك (حتى 30.000)');
    }

    public function test_القيدُ_الآليُّ_للعكس_على_حساب_الدفعة_لا_المستند(): void
    {
        $this->seedCore();
        $this->ledger();
        $a = $this->bank('الوطني');
        $doc = $this->invoice();
        $this->pay($doc, 30);          // نقداً ⇒ الصندوق
        $this->pay($doc, 50, $a);      // ⇒ البنك، وصار `bank_id` الوطنيّ
        $this->act($doc, ['do' => 'reverse', 'amount' => 30, 'reason' => 'خطأ', 'bankId' => FinPayment::NO_BANK])->assertRedirect();

        $entry = JournalEntry::where('fin_id', $doc->id)->where('description', 'like', 'عكس%')->orderBy('id')->firstOrFail();
        $credited = DB::table('journal_lines')->where('entry_id', $entry->id)->where('credit', '>', 0)->orderBy('id')->pluck('acc_id')->all();
        $this->assertSame([(string) LedgerAccount::where('code', '1010')->orderBy('id')->value('id')], array_map('strval', $credited),
            'عكسُ دفعةٍ نقديّةٍ قُيّد على البنك لا على الصندوق');
    }
}
