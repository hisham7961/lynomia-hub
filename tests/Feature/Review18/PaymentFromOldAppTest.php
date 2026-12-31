<?php

namespace Tests\Feature\Review18;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\FinDocument;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** تطبيقُ 1.4.0 مع الخادم الجديد: من حُجب عنه حسابُ المستند يفتح «دفعة» ويضغط «سجّل» ولا يغيّر شيئاً */
class PaymentFromOldAppTest extends TestCase
{
    use InteractsWithMobileAuth;

    /** ما يرسله 1.4.0 كما هو في `lib/features/records/record_extras.dart` (‎373-385 و503) @param array<string, mixed> $o */
    private static function sentBy140(array $o, string $amount): array
    {
        $hidden = ($o['document_bank_unlisted'] ?? false) === true;
        $first = in_array($o['default_bank_id'] ?? null, array_column($o['banks'], 'id'), true) ? $o['default_bank_id'] : ($hidden ? '' : ($o['no_bank_id'] ?? null));

        return ['amount' => $amount] + (($o['banks'] !== [] || $hidden) && $first !== '' && $first !== null ? ['bankId' => $first] : []);
    }

    public function test_تطبيقُ_1_4_0_يسجّل_دفعةَ_من_حُجب_عنه_الحسابُ_بلا_حسابٍ_وعلى_المستند_حساب(): void
    {
        $this->seedCore();
        $co = Company::create(['name_ar' => 'ألف', 'status' => 'نشطة']);
        $bank = BankAccount::create(['name' => 'بنكُ ألف', 'currency' => 'KWD', 'balance' => 0, 'company_id' => $co->id]);
        $doc = FinDocument::create(['doc_no' => 'INV-R18', 'kind' => 'فاتورة مبيعات', 'total' => 100, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'KWD', 'company_id' => $co->id, 'bank_id' => $bank->id]);
        $role = Role::create(['name' => 'محاسبٌ حُجب عنه الحساب', 'scope' => 'all', 'flags' => [], 'matrix' => ['fin' => ['v' => 1, 'e' => 1], 'banks' => ['v' => 1, 'e' => 1]], 'field_rules' => ['fin' => ['bankId' => 'hide']]]);
        $u = User::create(['name' => 'محاسب', 'email' => Str::random(9) . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$co->id]]);
        $h = $this->bearer($this->mobileLogin($u)['access_token']);

        $options = $this->withHeaders($h)->getJson("/api/mobile/v1/fin/{$doc->id}/pay-options")->assertOk()->json('data');
        $this->withHeaders($h)->postJson('/api/mobile/v1/auth/step-up', ['purpose' => 'action:fin:pay', 'credential' => 'Secret!2026x'])->assertOk();
        $this->withHeaders($h)->postJson("/api/mobile/v1/fin/{$doc->id}/pay", self::sentBy140($options, '40'))->assertOk();

        $this->assertSame([(string) $bank->id, 40.0], [(string) ($doc->fresh()->meta['payments'][0]['bank'] ?? ''), (float) $bank->fresh()->balance],
            'كان 1.4.0 يترك الاختيارَ لحساب المستند (`document_bank_unlisted: true`)، وصار يرسل «بلا حساب» فلا يتحرّك رصيدٌ');
    }
}
