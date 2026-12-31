<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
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
 * **«بلا حساب» تعني بلا حساب — ولو كان للمستند بنك.**
 *
 * الخيارُ في نموذج «سجّل دفعة» كان يُرسل فراغاً، والفراغُ عند المحرّك «لم يختر» فيحرّك رصيدَ بنكِ
 * المستند: مئةٌ قُبضت نقداً تُضاف إلى الوطنيّ وصاحبُها اختار ألّا بنك. فصار للاختيارِ الصريحِ
 * قيمتُه (`none`)، والغيابُ باقٍ على معناه (بنكُ المستند) لمن يُرسل من التطبيق أو الواجهة البرمجية.
 */
class FinPayNoBankTest extends TestCase
{
    private function invoice(array $extra = []): FinDocument
    {
        return FinDocument::create(array_merge([
            'doc_no' => 'NB-' . strtoupper(substr(uniqid(), -6)), 'kind' => 'فاتورة مبيعات',
            'date' => now()->toDateString(), 'total' => 100, 'paid' => 0, 'state' => 'مرسلة',
        ], $extra));
    }

    private function bank(string $name, array $extra = []): BankAccount
    {
        return BankAccount::create($extra + ['name' => $name, 'balance' => 500]);
    }

    private function act(FinDocument $doc, array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post('/fin/' . $doc->id . '/act', $body);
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

    private function accountant(array $banks, array $rules = [], ?Company $company = null): User
    {
        $role = Role::create(['name' => 'محاسب', 'scope' => 'all', 'flags' => [], 'field_rules' => $rules,
            'matrix' => ['fin' => ['v' => 1, 'e' => 1], 'banks' => $banks]]);

        return User::create(['name' => 'محاسب', 'email' => 'nb' . uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(),
            'companies' => $company ? [$company->id] : []]);
    }

    /** نصُّ قائمةِ الحسابات في نموذج الدفعة: القيمةُ ⇒ [النصّ، مختار؟] */
    private function bankOptions(FinDocument $doc, User $as): array
    {
        $html = (string) $this->actingAs($as)->get('/m/fin/' . $doc->id)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<select class="inp" name="bankId">(.*?)<\/select>/su', $html, $m), 'لا قائمةَ حساباتٍ في النموذج');
        preg_match_all('/<option value="([^"]*)"([^>]*)>(.*?)<\/option>/su', $m[1], $o, PREG_SET_ORDER);

        return collect($o)->mapWithKeys(fn ($x) => [$x[1] => [trim($x[3]), str_contains($x[2], 'selected')]])->all();
    }

    public function test_بلا_حساب_لا_يحرّك_بنكَ_المستند_ويُسجَّل_كذلك(): void
    {
        $this->seedCore();
        $bank = $this->bank('الوطني');
        $doc = $this->invoice(['bank_id' => $bank->id]);

        $this->act($doc, ['do' => 'pay', 'amount' => 40, 'bankId' => 'none'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(500.0, $this->balance($bank), 'اختير «بلا حساب» فتحرّك رصيدُ بنك المستند');
        $this->assertEquals(40.0, (float) $doc->fresh()->paid);
        $this->assertSame('', (string) $this->lastRecord($doc)['bank']);
        $this->assertSame((string) $bank->id, (string) $doc->fresh()->bank_id, 'حسابُ المستند ليس حسابَ هذه الدفعة فلا يُمحى بها');

        // والعكسُ يقرأ السجلَّ: دفعةٌ لم تمرّ ببنكٍ لا يُخصم عكسُها من بنك
        $this->act($doc, ['do' => 'reverse', 'amount' => 40, 'reason' => 'خطأ'])->assertRedirect();
        $this->assertSame(500.0, $this->balance($bank));
        $this->assertEquals(0.0, (float) $doc->fresh()->paid);
    }

    public function test_والغيابُ_والفراغُ_يبقيان_بنكَ_المستند_كما_كان(): void
    {
        $this->seedCore();
        $bank = $this->bank('الوطني');
        $doc = $this->invoice(['bank_id' => $bank->id]);

        $this->act($doc, ['do' => 'pay', 'amount' => 10])->assertRedirect();
        $this->act($doc, ['do' => 'pay', 'amount' => 5, 'bankId' => ''])->assertRedirect();
        $this->assertSame(515.0, $this->balance($bank));

        // وما ليس بنكاً ولا «بلا حساب» يُردّ
        $this->act($doc, ['do' => 'pay', 'amount' => 5, 'bankId' => 'no-such-bank'])->assertSessionHasErrors('bankId');
        $this->assertSame(515.0, $this->balance($bank));
    }

    public function test_من_لا_ترحيلَ_له_يسجّلها_بلا_حسابٍ_ولا_يحرّك_بنكاً(): void
    {
        $this->seedCore();
        $bank = $this->bank('الوطني');
        $doc = $this->invoice(['bank_id' => $bank->id]);
        $u = $this->accountant(['v' => 1]);

        $this->act($doc, ['do' => 'pay', 'amount' => 10], $u)->assertStatus(422);
        $this->act($doc, ['do' => 'pay', 'amount' => 10, 'bankId' => $bank->id], $u)->assertStatus(422);
        $this->act($doc, ['do' => 'pay', 'amount' => 10, 'bankId' => 'none'], $u)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(500.0, $this->balance($bank));
        $this->assertEquals(10.0, (float) $doc->fresh()->paid);
    }

    public function test_القيدُ_الآليُّ_على_الصندوق_لا_على_البنك(): void
    {
        $this->seedCore();
        foreach (['1010' => 'الصندوق', '1020' => 'البنك', '4100' => 'المبيعات', '5200' => 'مصروفات'] as $c => $n) {
            LedgerAccount::create(['code' => $c, 'name' => $n, 'type' => 'أصول']);
        }
        $this->artisan('hub:set', ['key' => 'finance.accounts', 'value' => json_encode(
            ['cash' => '1010', 'bank' => '1020', 'sales' => '4100', 'exp' => '5200'])]);
        $this->artisan('hub:set', ['key' => 'finance.auto_journal', 'value' => '1']);

        $doc = $this->invoice(['bank_id' => $this->bank('الوطني')->id]);
        $this->act($doc, ['do' => 'pay', 'amount' => 40, 'bankId' => 'none'])->assertRedirect();

        $entry = JournalEntry::where('fin_id', $doc->id)->orderBy('id')->firstOrFail();
        $debited = DB::table('journal_lines')->where('entry_id', $entry->id)->where('debit', '>', 0)->orderBy('id')->pluck('acc_id')->all();
        $this->assertSame([(string) LedgerAccount::where('code', '1010')->orderBy('id')->value('id')], array_map('strval', $debited),
            'قبضٌ بلا بنكٍ قُيّد على البنك لا على الصندوق');
    }

    public function test_النموذجُ_يقول_ما_يفعل(): void
    {
        $this->seedCore();
        [$a, $b] = [$this->bank('الوطني'), $this->bank('بيتك')];

        // بنكُ المستند مختارٌ سلفاً، و«بلا حساب» قيمتُه صريحة — ولا فراغَ يُفسَّر بغير نصِّه
        $o = $this->bankOptions($this->invoice(['bank_id' => $a->id]), $this->owner);
        $this->assertSame(['— بلا حساب —', false], $o['none']);
        $this->assertSame(['الوطني', true], $o[(string) $a->id]);
        $this->assertArrayNotHasKey('', $o);

        // ولا بنكَ على المستند: «بلا حساب» هو المختار
        $o = $this->bankOptions($this->invoice(), $this->owner);
        $this->assertTrue($o['none'][1]);
        $this->assertArrayNotHasKey('', $o);
        $this->assertFalse($o[(string) $b->id][1]);
    }

    public function test_وبنكُ_المستند_الذي_لا_يراه_القارئُ_يُسمّى_ولا_يُخفى_أثرُه(): void
    {
        $this->seedCore();
        [$mine, $theirs] = [Company::create(['name_ar' => 'شركتي']), Company::create(['name_ar' => 'شركتهم'])];
        $far = $this->bank('بنك الجيران السرّي', ['company_id' => $theirs->id]);
        $near = $this->bank('بنكي', ['company_id' => $mine->id]);
        $doc = $this->invoice(['company_id' => $mine->id, 'bank_id' => $far->id]);

        $o = $this->bankOptions($doc, $this->accountant(['v' => 1, 'bankPost' => 1], [], $mine));
        $this->assertSame(['— الحساب المسجل على المستند —', true], $o[''], 'أوّلُ القائمة لا يقول إنّ على المستند حساباً');
        $this->assertFalse($o['none'][1]);
        $this->assertArrayNotHasKey((string) $far->id, $o);
        $this->assertFalse($o[(string) $near->id][1]);

        // ومن لا يرى البنوكَ أصلاً يُقال له الأمران، فيسجّل نقداً ما كان يُردّ عليه بلا سبيل
        $this->assertSame(['' => ['— الحساب المسجل على المستند —', true], 'none' => ['— بلا حساب —', false]],
            $this->bankOptions($doc, $this->accountant([], [], $mine)));

        // وحقلُ البنك محجوبٌ عن الدور: لا يُختار سلفاً فيُعرف، ولا يُقال أعليه حسابٌ أم لا
        $masked = $this->accountant(['v' => 1, 'bankPost' => 1], ['fin' => ['bankId' => 'hide']]);
        foreach ([$near->id, null] as $on) {
            $o = $this->bankOptions($this->invoice(['company_id' => $mine->id, 'bank_id' => $on]), $masked);
            $this->assertSame(['— الحساب المسجل على المستند —', true], $o['']);
            $this->assertFalse($o[(string) $near->id][1], 'اختيارُ البنك سلفاً يكشف حقلاً محجوباً');
        }
    }

    /** من حُجب عنه حسابُ المستند لا يعرف أعليه حسابٌ أم لا: فلا تُسجَّل دفعتُه «بلا حساب» على أيِّ مستند، والردُّ واحد */
    public function test_من_حُجب_عنه_حسابُ_المستند_لا_يسجّلها_بلا_حساب(): void
    {
        $this->seedCore();
        $bank = $this->bank('الوطني');
        $docs = [$this->invoice(['bank_id' => $bank->id]), $this->invoice()];
        $masked = $this->accountant(['v' => 1, 'bankPost' => 1], ['fin' => ['bankId' => 'hide']]);

        $says = array_map(fn (FinDocument $x) => $this->act($x, ['do' => 'pay', 'amount' => 40, 'bankId' => 'none'], $masked)->assertStatus(422)->exception?->getMessage(), $docs);
        $this->assertSame([$says[0]], array_values(array_unique($says)));
        $this->assertStringContainsString('محجوبٌ عنك', (string) $says[0]);
        $this->assertSame([0.0, 0.0, 500.0], [(float) $docs[0]->fresh()->paid, (float) $docs[1]->fresh()->paid, $this->balance($bank)]);
        foreach ($docs as $x) $this->assertArrayNotHasKey('none', $this->bankOptions($x, $masked), 'يُعرض عليه ما يُردّ');

        // وتركُها كما هي حسابُ المستند إن كان له، وبلا حسابٍ إن لم يكن
        foreach ($docs as $x) $this->act($x, ['do' => 'pay', 'amount' => 40], $masked)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([540.0, (string) $bank->id, ''], [$this->balance($bank), (string) $this->lastRecord($docs[0])['bank'], (string) $this->lastRecord($docs[1])['bank']]);
    }

    /** وما يُردّ لأجل حساب المستند (الترحيلُ والنطاقُ والعملة) يُردّ لمن حُجب عنه بجملةٍ واحدةٍ لا تقول إنّ عليه حساباً ولا بأيِّ عملة */
    public function test_وردُّ_الدفعة_لا_يقول_لمن_حُجب_عنه_إنّ_على_المستند_حساباً(): void
    {
        $this->seedCore();
        [$mine, $theirs] = [Company::create(['name_ar' => 'شركتي']), Company::create(['name_ar' => 'شركتهم'])];
        $veil = ['fin' => ['bankId' => 'hide']];
        $says = [];
        foreach ([
            [$this->bank('الوطني', ['company_id' => $mine->id]), ['v' => 1]],
            [$this->bank('بنك الجيران', ['company_id' => $theirs->id]), ['v' => 1, 'bankPost' => 1]],
            [$this->bank('دولاري', ['company_id' => $mine->id, 'currency' => 'USD']), ['v' => 1, 'bankPost' => 1]],
        ] as [$b, $rights]) {
            $doc = $this->invoice(['company_id' => $mine->id, 'currency' => 'د.ك', 'bank_id' => $b->id]);
            $says[] = (string) $this->act($doc, ['do' => 'pay', 'amount' => 10], $this->accountant($rights, $veil, $mine))->assertStatus(422)->exception?->getMessage();
            $this->assertSame([0.0, 500.0], [(float) $doc->fresh()->paid, $this->balance($b)]);
            // ومن يرى الحقلَ يُقال له السبب
            $why = (string) $this->act($doc, ['do' => 'pay', 'amount' => 10], $this->accountant($rights, [], $mine))->assertStatus(422)->exception?->getMessage();
            $this->assertStringNotContainsString('محجوب', $why);
        }
        $this->assertCount(1, array_unique($says), implode("\n", $says));
        foreach (['رصيد', 'نطاق', 'عملة', 'USD', 'بنكي'] as $tell) $this->assertStringNotContainsString($tell, $says[0]);
        // وما اختاره بنفسه يُقال له سببُه كاملاً: هو من سمّاه
        $doc = $this->invoice(['company_id' => $mine->id, 'currency' => 'د.ك']);
        $usd = $this->bank('دولاري ثانٍ', ['company_id' => $mine->id, 'currency' => 'USD']);
        $this->assertStringContainsString('عملة الحساب', (string) $this->act($doc, ['do' => 'pay', 'amount' => 10, 'bankId' => $usd->id], $this->accountant(['v' => 1, 'bankPost' => 1], $veil, $mine))->assertStatus(422)->exception?->getMessage());
    }

    /** ومن يعرف أنّ عليه حساباً لا يراه ويختار «بلا حساب» يُسجَّل له، ويقولها قيدُ التدقيق: لا يقع ذلك بصمت */
    public function test_وبلا_حسابٍ_تُقال_في_قيد_التدقيق(): void
    {
        $this->seedCore();
        $doc = $this->invoice(['bank_id' => $this->bank('الوطني')->id]);
        $this->act($doc, ['do' => 'pay', 'amount' => 10, 'bankId' => 'none'], $this->accountant([]))->assertRedirect()->assertSessionHasNoErrors();
        $this->act($doc, ['do' => 'pay', 'amount' => 10])->assertRedirect()->assertSessionHasNoErrors();
        $said = AuditEntry::query()->where('module', 'fin')->where('record_id', $doc->id)->where('action', 'دفعة')->orderBy('id')->pluck('name')->all();
        $this->assertCount(2, $said);
        $this->assertStringContainsString('بلا حساب', (string) $said[0]);
        $this->assertStringNotContainsString('بلا حساب', (string) $said[1]);
    }

    public function test_عملةُ_الحساب_وعملةُ_المستند_باسمين_عملةٌ_واحدة(): void
    {
        $this->seedCore();
        $bank = $this->bank('الوطني', ['currency' => 'KWD']);
        $doc = $this->invoice(['currency' => 'د.ك']);
        $this->act($doc, ['do' => 'pay', 'amount' => 40, 'bankId' => $bank->id])->assertRedirect();
        $this->assertSame(540.0, $this->balance($bank), 'رُدّت دفعةٌ بالدينار على حسابٍ بالدينار');

        $usd = $this->bank('دولاري', ['currency' => 'USD']);
        $this->act($doc, ['do' => 'pay', 'amount' => 10, 'bankId' => $usd->id])->assertStatus(422);
        $this->assertSame(500.0, $this->balance($usd));
    }
}
