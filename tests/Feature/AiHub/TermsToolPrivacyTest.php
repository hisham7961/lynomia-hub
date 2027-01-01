<?php

namespace Tests\Feature\AiHub;

use App\Models\ContractObligation;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\ContractTermsTool;
use App\Support\Documents\DocumentPolicy;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Terms\TermsCase;

class TermsToolPrivacyTest extends TermsCase
{
    private const LAST = 'يسلم الطرف الثاني التقرير الختامي في 5 مارس 2027.';

    public function test_saved_answer_drops_when_the_obligation_status_is_hidden(): void
    {
        $u = $this->person([], null, ['flags' => [AskPolicy::FLAG => 1]]);
        $this->sure($this->first(['kind' => 'deadline', 'label' => 'التقرير الختامي', 'amount' => null, 'currency' => null, 'tax' => null, 'due_on' => '2027-03-05', 'quote' => self::LAST]));
        ContractObligation::create(['contract_id' => $this->deal->id, 'title' => 'التقرير', 'source' => self::LAST, 'due' => '2027-03-05', 'status' => 'قيد التنفيذ', 'company_id' => $this->co->id]);
        $old = AskTools::run('hub_contract_terms', ['contract' => 'توريد'], $u);
        $this->assertStringContainsString('والتزامُه «قيد التنفيذ»', (string) $old['note'], 'المقدّمة: حالُ الالتزام في الجواب');
        $u->role->update(['field_rules' => ['obligations' => ['status' => 'hide']]]);
        $now = User::findOrFail($u->id);
        $this->assertStringNotContainsString('قيد التنفيذ', (string) AskTools::run('hub_contract_terms', ['contract' => 'توريد'], $now)['note']);
        $seen = json_decode((string) json_encode($old['seen']), true);
        $this->assertFalse(\App\Support\Ai\Ask\Tools\AskToolRegistry::current()->stillVisible($now, 'hub_contract_terms', [], $seen), 'الجوابُ المحفوظ ما زال يقول الحالَ المحجوبة');
    }

    public function test_a_payment_on_a_privileged_paper_does_not_become_a_false_mismatch(): void
    {
        $annex = $this->paper($this->deal, self::TEXT, 'ملحق.txt');
        $this->sure($this->first(['kind' => 'price', 'label' => 'سعر العقد', 'amount' => '9000', 'due_on' => null, 'quote' => self::PRICE]));
        $this->sure($this->first());
        $this->sure($this->first(['label' => 'الدفعة الثانية', 'amount' => '6000', 'due_on' => '2027-06-01', 'quote' => self::SECOND, 'file' => $annex->id]));
        $this->assertArrayNotHasKey('parts', $this->found(), 'المقدّمة: الدفعاتُ تساوي السعر');
        DB::table('attachments')->where('id', $annex->id)->update(['privileged_at' => now()]);
        DocumentPolicy::forget();
        $u = $this->person(['companies' => ['v' => 1, 'lawView' => 1, 'lawPrivileged' => 1]], null, ['flags' => [AskPolicy::FLAG => 1]]);
        $this->assertArrayNotHasKey('parts', $this->found($u), 'وصفحةُ العقد لا تقول له فرقاً');
        $r = AskTools::run('hub_contract_terms', ['contract' => 'توريد'], $u);
        $this->assertStringNotContainsString('غيرُ سعر العقد', (string) $r['note']);
    }
}
