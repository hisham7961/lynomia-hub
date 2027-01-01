<?php

namespace Tests\Feature\Terms;

use App\Models\Company;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\ContractTermsTool;
use App\Support\Documents\DocumentPolicy;
use App\Support\Law\Terms\TermScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;

/** C-037: بنودُ العقد في المساعد كما في صفحتها، والورقةُ السريةُ لا تخرج منها كلمة */
class TermsAskTest extends TermsCase
{
    private User $asker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->asker = $this->person([], null, ['flags' => [AskPolicy::FLAG => 1]]);
        $t = $this->sure($this->first());
        $this->tie($this->invoice('F-1', '3500'), $t);
        $this->send($this->first(['kind' => 'instalment', 'label' => 'الدفعة الثانية', 'amount' => '6000', 'due_on' => '2027-06-01', 'quote' => self::SECOND]))->assertSessionHasNoErrors();
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function reads(array $args = [], ?User $u = null): array
    {
        return AskTools::run('hub_contract_terms', $args, $u ?? $this->asker);
    }

    private function kept(array $r): bool
    {
        return (new ContractTermsTool)->stillVisible(User::findOrFail($this->asker->id), json_decode((string) json_encode($r['seen']), true));
    }

    public function test_البنودُ_وما_وقع_وما_لم_يُتحقّق_منه(): void
    {
        $list = $this->reads();
        $this->assertSame([['توريدُ الواحة', 2, 1]], array_map(fn ($x) => [$x['contract'], $x['terms'], $x['waiting_for_check']], $list['rows']));
        $r = $this->reads(['contract' => 'توريد']);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $by = array_column($r['rows'], null, 'term');
        $this->assertStringContainsString('3,000', $by['الدفعة الأولى']['amount']);
        $this->assertStringContainsString('3,500', $by['الدفعة الأولى']['invoiced']);
        $this->assertSame(['2027-03-01', 'العقد.txt'], [$by['الدفعة الأولى']['due'], $by['الدفعة الأولى']['from_file']]);
        // ما لم يتحقّق منه ثانٍ يُعرض بحاله ولا يُعدُّ رقماً ثابتاً
        $this->assertSame(['الدفعة الأولى'], array_values(array_filter(array_column($r['measured'], 'label'), fn ($l) => str_starts_with($l, 'الدفعة'))));
        $this->assertStringContainsString('أكثرُ من مبلغها', $r['note']);
        $this->assertStringNotContainsString('تسدد الدفعة', (string) json_encode($r, JSON_UNESCAPED_UNICODE), 'نصُّ الورقة لا يُرسل');
        $this->assertSame([], $this->reads(['contract' => 'لا عقدَ بهذا'])['rows']);
    }

    public function test_الورقةُ_السريةُ_لا_تُقرأ_هنا_ولو_لمن_يفتحها(): void
    {
        $old = $this->reads(['contract' => 'توريد']);
        $this->assertTrue($this->kept($old));
        DB::table('attachments')->where('id', $this->file->id)->update(['privileged_at' => now()]);
        DocumentPolicy::forget();
        $this->assertSame([], $this->reads()['rows']);
        $this->assertStringNotContainsString('سرية', (string) $this->reads()['note'], 'لا يُقال لمن لا يعرف بها');
        $this->assertFalse($this->kept($old));
        $counsel = $this->person(['companies' => ['v' => 1, 'lawView' => 1, 'lawPrivileged' => 1]], null, ['flags' => [AskPolicy::FLAG => 1]]);
        $r = $this->reads([], $counsel);
        $this->assertSame([], $r['rows']);
        $this->assertStringContainsString('سريةٍ مهنياً', (string) $r['note']);
    }

    public function test_شركةُ_غيره_والمبلغُ_المحجوب_والفواتيرُ_الممنوعة(): void
    {
        $far = Company::create(['name_ar' => 'باء']);
        CompanyFeatures::set($this->owner, TermScope::FEATURE, (string) $far->id, true, 'تجربة');
        $flag = ['flags' => [AskPolicy::FLAG => 1]];
        $this->assertSame([], $this->reads([], $this->person([], $far, $flag))['rows']);
        $this->assertFalse($this->reads([], $this->person([], null, $flag + ['field_rules' => ['contracts' => ['value' => 'hide']]]))['ok']);
        $r = $this->reads(['contract' => 'توريد'], $this->person(['fin' => []], null, $flag));
        $this->assertNull($r['rows'][0]['invoiced']);
        $this->assertStringNotContainsString('F-1', (string) json_encode($r, JSON_UNESCAPED_UNICODE));

        $old = $this->reads(['contract' => 'توريد']);
        $was = $this->asker->role->matrix;
        $this->asker->role->update(['matrix' => ['fin' => []] + $was]);
        $this->assertFalse($this->kept($old), 'فقد الفواتير');
        $this->asker->role->update(['matrix' => $was]);
        $this->assertTrue($this->kept($old));
        CompanyFeatures::set($this->owner, TermScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->assertFalse($this->kept($old));
    }
}
