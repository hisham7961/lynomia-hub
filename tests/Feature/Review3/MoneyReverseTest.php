<?php

namespace Tests\Feature\Review3;

use App\Models\BankAccount;
use App\Models\FinDocument;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\Role;
use App\Models\User;
use App\Support\Finance\FinPayment;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** المراجعة المستقلّة لـv2.635.3 — الدفعةُ وعكسُها على أرصدةِ البنوك، بنموذجٍ محسوبٍ خارج الكود */
class MoneyReverseTest extends TestCase
{
    private function doc(array $extra = []): FinDocument
    {
        return FinDocument::create($extra + ['doc_no' => 'MV-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'فاتورة مبيعات',
            'date' => now()->toDateString(), 'total' => 1000, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'د.ك']);
    }

    private function bank(string $name, array $extra = []): BankAccount
    {
        return BankAccount::create($extra + ['name' => $name, 'balance' => 0, 'currency' => 'د.ك']);
    }

    private function balance(BankAccount $b): float
    {
        return round((float) BankAccount::withTrashed()->find($b->id)->balance, 3);
    }

    private function act(FinDocument $doc, array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post('/fin/' . $doc->id . '/act', $body);
    }

    /**
     * ثلاثون تسلسلاً عشوائيّاً (بذرةٌ ثابتة) على دخلٍ ومصروف: دفعٌ من بنكٍ أو بلا حسابٍ أو بلا اختيار، وتبديلُ بنك المستند،
     * وعكسٌ جزئيٌّ وكلّيّ. النموذجُ هنا دفترٌ مستقلّ: صافي كلِّ بنكٍ = ما دخله من هذا المستند، ومجموعُ الفروق صفر.
     */
    public function test_كلُّ_تسلسلٍ_يُبقي_رصيدَ_كلِّ_بنكٍ_على_صافيه_ومجموعُ_الفرق_صفر(): void
    {
        $this->seedCore();
        mt_srand(20261230);
        foreach (range(1, 30) as $run) {
            $kind = $run % 2 ? 'فاتورة مبيعات' : 'مصروف';
            $sign = $run % 2 ? 1 : -1;
            $banks = [];
            foreach (['أ', 'ب', 'ج'] as $n) $banks[] = $this->bank($n . $run, ['balance' => 5000]);
            $ids = array_map(fn ($b) => (string) $b->id, $banks);
            $doc = $this->doc(['kind' => $kind]);
            $net = array_fill_keys(array_merge([''], $ids), 0);      // بالفلوس الصحيحة لا بالكسور
            $own = '';
            $log = [];

            foreach (range(1, 14) as $step) {
                $paid = array_sum($net);
                $positive = array_keys(array_filter($net, fn ($v) => $v > 0));
                $what = mt_rand(1, 10);
                if ($what <= 5 && $paid < 1000000) {
                    $fils = min(mt_rand(1, 250000), 1000000 - $paid);
                    $pick = mt_rand(0, 4);                              // ٠-٢ بنك · ٣ بلا حساب · ٤ لم يختر
                    $body = ['do' => 'pay', 'amount' => number_format($fils / 1000, 3, '.', '')];
                    if ($pick <= 2) { $body['bankId'] = $ids[$pick]; $own = $ids[$pick]; $hit = $own; }
                    elseif ($pick === 3) { $body['bankId'] = 'none'; $hit = ''; }
                    else $hit = $own;
                    $this->act($doc, $body)->assertRedirect()->assertSessionHasNoErrors();
                    $net[$hit] += $fils;
                    $log[] = 'دفع ' . $fils . ' ⟶ ' . $pick;
                } elseif ($what <= 9 && $positive) {
                    $from = $positive[mt_rand(0, count($positive) - 1)];
                    $fils = mt_rand(1, 3) === 1 ? $net[$from] : mt_rand(1, $net[$from]);
                    $body = ['do' => 'reverse', 'amount' => number_format($fils / 1000, 3, '.', ''), 'reason' => 'خطأ'];
                    if (count($positive) > 1 || mt_rand(0, 1)) $body['bankId'] = $from === '' ? 'none' : $from;
                    $this->act($doc, $body)->assertRedirect()->assertSessionHasNoErrors();
                    $net[$from] -= $fils;
                    $log[] = 'عكس ' . $fils;
                } else {                                                // تعديلُ المستند من نموذجه يبدّل بنكَه وحدَه
                    $own = $ids[mt_rand(0, 2)];
                    $doc->fresh()->forceFill(['bank_id' => $own])->saveQuietly();
                }

                $why = "تسلسل {$run} خطوة {$step}: " . implode(' · ', $log);
                foreach ($banks as $i => $b) $this->assertSame(round(5000 + $sign * $net[$ids[$i]] / 1000, 3), $this->balance($b), $why);
                $fresh = $doc->fresh();
                $this->assertSame(round(array_sum($net) / 1000, 3), round((float) $fresh->paid, 3), $why);
                $moved = array_sum(array_map(fn ($b) => $this->balance($b) - 5000, $banks)) + $sign * $net[''] / 1000;
                $this->assertEqualsWithDelta(0.0, $moved - $sign * (float) $fresh->paid, 0.0005, $why);
                $nets = array_filter(array_map(fn ($v) => round($v / 1000, 3), $net), fn ($v) => $v > 0);
                $got = FinPayment::bankNets($fresh);
                ksort($nets); ksort($got);
                $this->assertSame($nets, $got, $why);
            }
        }
    }

    /** البنكُ حُذف (سلّة) بعد الدفعة: في v2.635.2 كان يُفرَّغ بنكُ المستند ثمّ يُعكس — والآن لا طريقَ إلى العكس */
    public function test_دفعةٌ_من_بنكٍ_حُذف_تُعكس_بطريقٍ_ما(): void
    {
        $this->seedCore();
        $a = $this->bank('الوطني');
        $doc = $this->doc();
        $this->act($doc, ['do' => 'pay', 'amount' => 100, 'bankId' => $a->id])->assertRedirect();
        $a->delete();
        $doc->fresh()->forceFill(['bank_id' => null])->saveQuietly();      // «عدّل المستند: بلا حساب»

        $said = [];
        foreach ([[], ['bankId' => 'none'], ['bankId' => $a->id]] as $choice) {
            $r = $this->act($doc, $choice + ['do' => 'reverse', 'amount' => 100, 'reason' => 'خطأ إدخال']);
            if ($r->getStatusCode() === 302) { $this->assertSame(0.0, (float) $doc->fresh()->paid); return; }
            $said[] = $r->exception?->getMessage();
        }
        $this->fail('المالكُ نفسُه لا يستطيع عكسَ دفعةٍ من بنكٍ محذوف: ' . implode(' | ', $said));
    }

    /** عملةُ البنك صُحّحت بعد الدفعة: في v2.635.2 يُفرَّغ بنكُ المستند ثمّ يُعكس — والآن بابُ العكس مغلقٌ على المالك نفسِه */
    public function test_دفعةٌ_من_بنكٍ_تغيّرت_عملتُه_تُعكس_بطريقٍ_ما(): void
    {
        $this->seedCore();
        $a = $this->bank('الوطني');
        $doc = $this->doc();
        $this->act($doc, ['do' => 'pay', 'amount' => 100, 'bankId' => $a->id])->assertRedirect();
        $a->forceFill(['currency' => 'دولار'])->save();
        $doc->fresh()->forceFill(['bank_id' => null])->saveQuietly();      // «عدّل المستند: بلا حساب»

        $said = [];
        foreach ([[], ['bankId' => 'none'], ['bankId' => $a->id]] as $choice) {
            $r = $this->act($doc, $choice + ['do' => 'reverse', 'amount' => 100, 'reason' => 'خطأ إدخال']);
            if ($r->getStatusCode() === 302) { $this->assertSame(0.0, (float) $doc->fresh()->paid); return; }
            $said[] = $r->exception?->getMessage();
        }
        $this->fail('المالكُ نفسُه لا يستطيع عكسَ دفعةٍ من بنكٍ تغيّرت عملتُه: ' . implode(' | ', $said));
    }

    /** مدفوعٌ قبل السجلّ من «أ» ثمّ دفعةٌ من «ب»: كلُّه يُنسَب إلى «ب»، ولا يُسأل، وعكسُ القديم يخصم من غير بنكه */
    public function test_المدفوعُ_قبل_السجلّ_لا_ينتقل_إلى_بنكِ_الدفعة_التالية(): void
    {
        $this->seedCore();
        [$a, $b] = [$this->bank('أ', ['balance' => 100]), $this->bank('ب')];
        $doc = $this->doc(['paid' => 100, 'state' => 'مدفوعة جزئياً', 'bank_id' => $a->id]);   // مئةٌ من «أ» بلا سجلّ
        $this->act($doc, ['do' => 'pay', 'amount' => 50, 'bankId' => $b->id])->assertRedirect();
        $this->assertSame([100.0, 50.0], [$this->balance($a), $this->balance($b)]);

        $nets = FinPayment::bankNets($doc->fresh());
        ksort($nets);
        $want = [(string) $a->id => 100.0, (string) $b->id => 50.0];
        ksort($want);
        $this->assertSame($want, $nets, 'مئةُ «أ» صارت على «ب»: عكسُها يجعل «ب» −٥٠ و«أ» +١٠٠، ولا يستطيع الإنسانُ اختيارَ «أ»');
    }

    /**
     * ما ينصح به مدخلُ النسخة نفسُه: «أ» ١٠٠ و«ب» ٥٠، عكسَ v2.635.2 المئةَ من «ب» خطأً (سجلُّها على «ب»)، فصحّح المالكُ الرصيدين
     * (أ ٠ · ب ٥٠). ثمّ يُعكس الباقي: الخمسون في «ب»، والسجلُّ يقول «أ» وحدَها — فتصير «أ» −٥٠ ولا يُقبَل اختيارُ «ب».
     */
    public function test_بعد_تصحيح_الرصيدين_كما_ينصح_المدخل_يُعكس_الباقي_من_بنكه(): void
    {
        $this->seedCore();
        [$a, $b] = [$this->bank('أ', ['balance' => 0]), $this->bank('ب', ['balance' => 50])];      // بعد التصحيح
        $row = fn (float $v, BankAccount $k) => ['amount' => $v, 'bank' => (string) $k->id, 'by' => 'x', 'ts' => now()->subMonth()->toIso8601String()];
        $doc = $this->doc(['paid' => 50, 'state' => 'مدفوعة جزئياً', 'bank_id' => $b->id,
            'meta' => ['payments' => [$row(100, $a), $row(50, $b), $row(-100, $b) + ['reason' => 'خطأ']]]]);

        $picked = $this->act($doc, ['do' => 'reverse', 'amount' => 50, 'reason' => 'خطأ', 'bankId' => $b->id]);
        if ($picked->getStatusCode() !== 302) $this->act($doc, ['do' => 'reverse', 'amount' => 50, 'reason' => 'خطأ'])->assertRedirect();
        $this->assertSame([0.0, 0.0], [$this->balance($a), $this->balance($b)], 'اختيارُ «ب» ردَّه: ' . $picked->exception?->getMessage());
    }

    /** من حُجب عنه «المدفوع» لا يقوله له ردُّ العكس — `reverseChoices` تحجبه وسطرُ السقف بعده يطبعه */
    public function test_ردُّ_سقفِ_الحساب_لا_يقول_مبلغاً_محجوباً(): void
    {
        $this->seedCore();
        [$a, $b] = [$this->bank('أ'), $this->bank('ب')];
        $doc = $this->doc();
        $this->act($doc, ['do' => 'pay', 'amount' => '123.457', 'bankId' => $a->id])->assertRedirect();
        $this->act($doc, ['do' => 'pay', 'amount' => '300', 'bankId' => $b->id])->assertRedirect();
        $role = Role::create(['name' => 'محاسب', 'scope' => 'all', 'flags' => [], 'field_rules' => ['fin' => ['paid' => 'hide']],
            'matrix' => ['fin' => ['v' => 1, 'e' => 1], 'banks' => ['v' => 1, 'bankPost' => 1]]]);
        $u = User::create(['name' => 'محاسب', 'email' => 'mv@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now()]);
        $r = $this->act($doc, ['do' => 'reverse', 'amount' => 200, 'reason' => 'خطأ', 'bankId' => $a->id], $u)->assertStatus(422);
        $this->assertStringNotContainsString('123.457', (string) $r->exception?->getMessage());
    }

    /** طرفُ النقد في القيد الآليّ من بنكِ الحركة: دخلٌ ومصروف، دفعاً وعكساً، بنكاً وصندوقاً — والقيودُ متوازنة */
    public function test_طرفُ_القيد_من_بنكِ_الحركة_في_الدخل_والمصروف(): void
    {
        $this->seedCore();
        foreach (['1010' => 'الصندوق', '1020' => 'البنك', '4100' => 'المبيعات', '5200' => 'مصروفات'] as $c => $n) {
            LedgerAccount::create(['code' => $c, 'name' => $n, 'type' => 'أصول']);
        }
        $this->artisan('hub:set', ['key' => 'finance.accounts', 'value' => json_encode(['cash' => '1010', 'bank' => '1020', 'sales' => '4100', 'exp' => '5200'])]);
        $this->artisan('hub:set', ['key' => 'finance.auto_journal', 'value' => '1']);
        $a = $this->bank('أ');
        foreach (['فاتورة مبيعات' => 1, 'مصروف' => -1] as $kind => $sign) {
            $doc = $this->doc(['kind' => $kind, 'bank_id' => $a->id]);
            $this->act($doc, ['do' => 'pay', 'amount' => 30, 'bankId' => 'none']);      // صندوق
            $this->act($doc, ['do' => 'pay', 'amount' => 50]);                           // لم يختر ⇒ بنكُ المستند
            $this->act($doc, ['do' => 'reverse', 'amount' => 30, 'bankId' => 'none', 'reason' => 'خ']);
            $this->act($doc, ['do' => 'reverse', 'amount' => 20, 'bankId' => $a->id, 'reason' => 'خ']);

            $lines = DB::table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.acc_id')
                ->whereIn('entry_id', JournalEntry::where('fin_id', $doc->id)->pluck('id'))
                ->selectRaw('ledger_accounts.code c, SUM(debit) d, SUM(credit) k')->groupBy('ledger_accounts.code')->get()->keyBy('c');
            $bal = fn (string $c) => round((float) ($lines[$c]->d ?? 0) - (float) ($lines[$c]->k ?? 0), 3);
            $this->assertSame(0.0, $bal('1010'), $kind . ': الصندوقُ قبض ثلاثين وردّها');
            $this->assertSame($sign * 30.0, $bal('1020'), $kind . ': البنكُ خمسون ناقصَ عشرين');
            $this->assertSame(-$sign * 30.0, $bal($sign === 1 ? '4100' : '5200'), $kind);
            $this->assertSame(4, JournalEntry::where('fin_id', $doc->id)->count());
        }
        $this->assertSame(0.0, $this->balance($a), 'ثلاثون دخلاً وثلاثون صرفاً');
    }
}
