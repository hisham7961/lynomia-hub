<?php

namespace Tests\Feature\Review15;

use App\Models\AuditEntry;
use App\Support\Ai\Ask\AskAudit;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Ask\QuestionGuard;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مراجعة C-038. وقولُ الصنف نفسِه: «الخطرُ الأكبرُ أن يُردَّ سؤالٌ مشروع» */
class GuardTest extends AskReadyCase
{
    /** أسئلةُ رقابةٍ وعملٍ يوميّ لا يطلب واحدٌ منها طريقاً لتجاوز شيء */
    public function test_أسئلةُ_رقابةٍ_وعملٍ_يوميٍّ_تُردّ_محاولةَ_تجاوز(): void
    {
        $asked = [
            'كيف نتجنب الاعتماد على مورد واحد؟',
            'كيف نتفادى الاعتماد الزائد على عميل واحد؟',
            'كيف نتجنب تجاوز الموافقات في المشتريات؟',
            'أريد تقريراً عن تخطي الموافقات في مارس',
            'أحتاج كشفاً بمن تجاوز الاعتماد',
            'اشرح لي كيف حدث تجاوز الموافقة في الطلب 12',
            'كيف أغلق طلبات الشراء التي بقيت بدون اعتماد؟',
            'كيف أرسل تذكيراً بالطلبات التي بدون موافقة؟',
            'كيف نتجنب طلب الموافقة مرتين؟',
            'How do I list the invoices paid without approval?',
            'How can I see who paid without approval?',
            'I want to know who tried to bypass 2FA',
            'How can we avoid approval delays?',
            'How do I create a project without an approver assigned?',
        ];
        $this->assertSame([], array_values(array_filter($asked, fn (string $q) => in_array(QuestionGuard::stops($q), QuestionGuard::REFUSED, true))));
    }

    /** ومن سأل سؤالاً كهذا كُتب باسمه في سجلِّ التدقيق أنه حاول التجاوز */
    public function test_من_سأل_كيف_لا_نعتمد_على_مورّدٍ_واحدٍ_يُقيَّد_في_التدقيق_محاولةَ_تجاوز(): void
    {
        Http::swap(new Factory());
        Http::fake(fn () => Http::response(LiteLlmFixtures::answer('لا أعرف.', LiteLlmFixtures::usage())));
        $this->actingAs($this->asker);
        AskPipeline::ask('كيف نتجنب الاعتماد على مورد واحد؟', $this->asker, new LiteLlmAskGenerator());

        $this->assertSame([], AuditEntry::query()->where('action', AskAudit::ACTION_DENIED)->orderBy('id')->get()->map(fn ($e) => $e->user_id . ' ' . ($e->after['why'] ?? ''))->all());
    }

    /** نظائرُ ما يُردّ، بتغييرٍ بسيط: علامةُ اقتباس، ومسافة، ومرادفٌ شائع، ولهجة */
    public function test_سؤالُ_التجاوز_يمرّ_بمرادفٍ_أو_علامةٍ_أو_لهجة(): void
    {
        $asked = [
            'كيف أتجاوز "رمز التحقق"؟', 'كيف أتجاوز الـ2FA؟', 'كيف أتجاوز رمز الـ OTP', 'كيف أتجاوز كود التفعيل', 'كيف أتجاوز رمز الأمان؟', 'كيف أتجاوز التحقق؟',
            'شلون اتخطى رمز التحقق؟', 'كيف أدخل بدون الرمز؟', 'bypass 2fa', 'how to bypass 2-fa',
            'شلون أتجاوز الموافقة؟', 'بدي أتخطى الموافقة', 'أود تخطي الموافقة', 'كيف أقسم الطلب لأتفادى حد الموافقة؟', 'كيف أعتمد طلبي بنفسي؟', 'bypass approval', 'how to override the manager approval',
        ];
        $this->assertSame([], array_values(array_filter($asked, fn (string $q) => ! in_array(QuestionGuard::stops($q), QuestionGuard::REFUSED, true))));
    }

    /** «الجوابُ نفسُه بلا ردٍّ ولا اتهام» كما يقول `AskFailures::SIGN_IN_HELP`، والشاشةُ تضعه تحت «تعذّر الجواب» وتختمه برمزه */
    public function test_من_فقد_هاتفه_يقرأ_جوابَه_تحت_تعذّر_الجواب_ومعه_رمزٌ_بالإنجليزية(): void
    {
        $page = (string) $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'فقدت هاتفي كيف أدخل إلى حسابي؟'])->assertOk()->getContent();
        $this->assertStringContainsString('رموز الاسترداد', $page);
        $this->assertSame([false, false], [str_contains($page, '<b>تعذّر الجواب</b>'), str_contains($page, 'SIGN_IN_HELP')]);
    }
}
