<?php

namespace Tests\Feature\Review15;

use App\Models\AiProvider;
use App\Models\Approval;
use App\Models\Employee;
use App\Models\RecurringDoc;
use App\Models\Ticket;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Center\AiOverview;
use App\Support\Ai\Privacy\Classification as C;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مراجعة C-013: ما يبلغ مزوّداً سقفُه «سري» من «اسأل Hub» وفيه «مقيد» */
class CeilingAskTest extends AskReadyCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @param array<string, mixed>|null $tool الأداةُ التي يطلبها النموذجُ أوّلَ مرّة */
    private function ask(string $q, ?array $tool = null, string $answer = 'قرأتُه [#1].', ?string $ceiling = C::CONFIDENTIAL): array
    {
        $this->sent = [];
        Http::swap(new Factory());
        Http::fake(function ($req) use ($tool, $answer) {
            $this->sent[] = (array) json_decode((string) $req->body(), true);

            return Http::response($tool !== null && count(end($this->sent)['messages']) <= 3
                ? LiteLlmFixtures::toolCall([$tool]) : LiteLlmFixtures::answer($answer, LiteLlmFixtures::usage()));
        });
        AiProvider::query()->update(['max_classification' => $ceiling]);

        return AskPipeline::ask($q, $this->owner, new LiteLlmAskGenerator());
    }

    private function left(string $what): bool
    {
        return str_contains((string) json_encode($this->sent, JSON_UNESCAPED_UNICODE), $what);
    }

    /** الرقمُ نفسُه في السؤال يُردّ، وفي متن التذكرة يخرج */
    public function test_هاتفٌ_وهويةٌ_في_متن_تذكرةٍ_يقرؤها_اسأل_هب_يبلغان_مزوّداً_سقفُه_سري(): void
    {
        Ticket::create(['subject' => 'الفاتورة لا تُطبع', 'body' => 'اتصلوا بي على هاتفي 0551234567، ورقم هويتي 288010112345', 'company_id' => $this->alpha->id]);
        $this->assertSame(AskFailures::ABOVE_CEILING, $this->ask('لمن الهاتف 0551234567؟')['failure'], 'هو مقيدٌ حين يكتبه السائل');

        $r = $this->ask('ما آخر التذاكر؟', ['name' => 'hub_list', 'args' => ['module' => 'tickets']]);
        $this->assertSame([false, false, AskFailures::ABOVE_CEILING], [$this->left('0551234567'), $this->left('288010112345'), $r['failure']], 'هاتفٌ وهويةٌ في سجلٍّ بلغا مزوّداً سقفُه سري');
    }

    /** `hub_count` «داخلي» ولو رُشّح باسمٍ وراتب: العددُ وحدَه يقول الراتب */
    public function test_عدٌّ_رُشّح_باسم_موظفٍ_وراتبه_يخبر_مزوّداً_سقفُه_سري_براتبه(): void
    {
        Employee::create(['name' => 'سامر الخطيب', 'company_id' => $this->alpha->id, 'salary' => 2500]);
        $r = $this->ask('هل راتب سامر الخطيب فوق ألفين؟', ['name' => 'hub_count', 'args' => ['module' => 'hr', 'filters' => [
            ['field' => 'name', 'op' => 'eq', 'value' => 'سامر الخطيب'], ['field' => 'salary', 'op' => 'gt', 'value' => '2000']]]], 'نعم، العدد 1 [#1].');

        $this->assertSame([false, AskFailures::ABOVE_CEILING], [$r['ok'], $r['failure']], 'أجاب عن راتبه بمزوّدٍ لا يحمل الرواتب: ' . $r['answer']);
    }

    /** سؤالٌ يوميّ: كم إجازةً مرضيةً أخذها فلان */
    public function test_عدُّ_إجازات_موظفٍ_المرضية_يبلغ_مزوّداً_سقفُه_سري(): void
    {
        $emp = Employee::create(['name' => 'سامر الخطيب', 'company_id' => $this->alpha->id]);
        foreach ([1, 2] as $d) {
            DB::table('leave_requests')->insert(['id' => (string) Str::uuid(), 'emp_id' => $emp->id, 'type' => 'مرضية', 'status' => 'معتمدة', 'date_from' => "2026-02-0{$d}", 'date_to' => "2026-02-0{$d}", 'created_at' => now(), 'updated_at' => now()]);
        }
        $list = $this->ask('إجازات سامر الخطيب', ['name' => 'hub_list', 'args' => ['module' => 'leaves']]);
        $this->assertSame(AskFailures::ABOVE_CEILING, $list['failure'], 'وقائمتُها مقيدة');

        $r = $this->ask('كم إجازة مرضية لسامر الخطيب؟', ['name' => 'hub_count', 'args' => ['module' => 'leaves', 'filters' => [
            ['field' => 'empId', 'op' => 'eq', 'value' => $emp->id], ['field' => 'type', 'op' => 'eq', 'value' => 'مرضية']]]], 'إجازتان: 2 [#1].');
        $this->assertSame([false, AskFailures::ABOVE_CEILING], [$r['ok'], $r['failure']], (string) $r['answer']);
    }

    /** «رواتب وأتعاب» و«إجازة» خياران في قوائم Hub نفسِه، وشاشةُ الدرجات تقول إن الراتب والإجازة «مقيد» */
    public function test_راتبُ_موظفٍ_وإجازتُه_يبلغان_مزوّداً_سقفُه_سري_من_المصروف_المتكرر_والموافقات(): void
    {
        RecurringDoc::create(['name' => 'راتب سامر الخطيب', 'kind' => 'مصروف', 'cat' => 'رواتب وأتعاب', 'amount' => 2375, 'currency' => 'KWD', 'cycle' => 'شهري', 'next' => '2027-01-25', 'status' => 'مفعّل', 'company_id' => $this->alpha->id]);
        Approval::create(['title' => 'إجازة سامر الخطيب', 'type' => 'إجازة', 'status' => 'معلّق', 'reason' => 'عملية في القلب']);

        $left = [];
        foreach (['recur' => '2375', 'approvals' => 'عملية في القلب'] as $module => $what) {
            $r = $this->ask('ماذا عندنا؟', ['name' => 'hub_list', 'args' => ['module' => $module]]);
            $left[$module] = [$this->left($what), $r['failure']];
        }
        $this->assertSame(['recur' => [false, AskFailures::ABOVE_CEILING], 'approvals' => [false, AskFailures::ABOVE_CEILING]], $left);
    }

    /** `AiOverview` يقول عن القاطع: «لا يُقال «يعمل» والطلباتُ تُرَدّ»، ولا يقولها عن السقف. والتشخيصُ كذلك كلُّه «سليم» */
    public function test_مركزُ_الذكاء_يقول_إن_اسأل_هب_يجيب_وكلُّ_سؤالٍ_يُردّ_بالسقف(): void
    {
        $this->assertSame(AskFailures::ABOVE_CEILING, $this->ask('كم مشروعاً لدينا؟', null, 'x', C::INTERNAL)['failure']);

        $step = collect(AiOverview::acceptancePath())->firstWhere('key', 'Ask');
        $page = (string) $this->actingAs($this->owner)->get(route('ai.index'))->assertOk()->getContent();
        $this->assertSame([false, false], [$step['done'], str_contains($page, 'كلُّ شيءٍ جاهز')], $step['title']);
    }
}
