<?php

namespace Tests\Feature\Workforce;

use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\Contract;
use App\Support\Ai\Ask\AskContext;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Verify\Checks\CheckList;
use App\Support\Ai\Verify\Checks\Made;
use App\Support\Ai\Workforce\FollowUp;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** (C-062) مسودةٌ فيها مبلغٌ بلا عملةٍ أو فعلٌ لم يقع أو «البيانات كاملة» وهي ناقصة تُعاد مرّة، ثم يُكتب عيبُها بجنبها */
class QualityTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    private function draft(string $text, ?array $follow = null): array
    {
        return ['act' => 'draft', 'text' => $text, 'followup' => $follow];
    }

    /** متابعُ ذممٍ قرأ 900 د.ك على صيدلية الواحة، ثم كتب هذه المسودات بالترتيب */
    private function debts(array $replies, int $level = 1): AiRun
    {
        $this->booksOn();
        $ar = $this->account(1200, '1200', 'ذمم العملاء', 'asset_receivable');
        $rev = $this->account(4000, '4000', 'المبيعات', 'income');
        $this->entry('2026-10-01', [[$ar, '900', '0', ['due_day' => '2026-10-31', 'partner_odoo_id' => 7]], [$rev, '0', '900']]);
        $this->replies = $replies;

        return $this->reviewed($this->hired(['name' => 'عمر', 'role' => 'receivables_follower', 'skills' => ['hub_books_debts'], 'level' => $level]));
    }

    public function test_تُعاد_مرّةً_بما_نقصها_فتصلح(): void
    {
        $r = $this->debts([$this->draft('تم إرسال تذكير إلى صيدلية الواحة، وعليها 900 [#1].'), $this->draft('على صيدلية الواحة 900 د.ك متأخرة [#1].')]);

        $this->assertSame(['على صيدلية الواحة 900 د.ك متأخرة [#1].', null, 2], [$r->result, $r->caveat, count($this->sent)]);
        $asked = (string) $this->sent[1]['messages'][1]['content'];
        foreach (['لا تقل إن شيئاً أُرسل', '900 (د.ك)', 'اكتب العملة مع كل مبلغ'] as $said) $this->assertStringContainsString($said, $asked);
    }

    /** وإن بقي العيبُ لا يُدفع ثالثاً: تصل المسودةُ وعيبُها معها، على الويب والجوال */
    public function test_وما_بقي_يُكتب_بجنبها(): void
    {
        $bad = $this->draft('تم إرسال تذكير إلى صيدلية الواحة، وعليها 900 [#1].');
        $r = $this->debts([$bad, $bad]);
        $note = 'لا سند فيما قُرئ للقول إن شيئاً أُرسل. مبالغ كُتبت بلا عملتها: 900 (د.ك).';
        $this->assertSame([$note, 2], [$r->caveat, count($this->sent)]);

        $this->actingAs($this->lead->fresh())->get(route('m.show', ['tasks', $r->task_id]))->assertOk()->assertSee($note);
        $token = $this->mobileLogin($this->lead->fresh())['access_token'];
        $said = (string) json_encode($this->getJson('/api/mobile/v1/ops/workforce/tasks/' . $r->task_id, $this->bearer($token))->assertOk()->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($note, $said);
    }

    public function test_ناقصةٌ_تقول_إنها_كاملة(): void
    {
        for ($i = 0; $i < AskPolicy::MAX_ROWS_PER_TOOL + 3; $i++) {
            $this->item(100 + $i, 'صنف ' . chr(65 + intdiv($i, 26)) . chr(65 + $i % 26));
            $this->order('2026-10-22', [[100 + $i, '5000', ['quantity' => '45']]]);
            $this->stock(100 + $i, '1');
        }
        $said = $this->draft('هذه القائمة كاملة: صنف AA يوشك على النفاد [#1].');
        $this->replies = [$said, $said, $this->draft('صنف AA يوشك على النفاد [#1].')];
        $d = $this->hired();
        $r = $this->reviewed($d);
        $gap = '«ما سينفد من المخزون ومتى» قُرئ بعضها.';
        $this->assertSame(['القول إن ما قُرئ كامل غير صحيح: ' . $gap, 2], [$r->caveat, count($this->sent)]);
        $this->assertStringContainsString('اذكر ما ينقص', (string) $this->sent[1]['messages'][1]['content']);

        // ومن سكت عن النقص لا يُدفع له نداءٌ ثانٍ: يكتبه الخادم
        $two = $this->reviewed($this->hired(['name' => 'ثانٍ']));
        $this->assertSame(['فيما قُرئ نقص لم يُذكر: ' . $gap, 3], [$two->caveat, count($this->sent)]);
    }

    /** السطرُ محدود: كثرةُ التنبيهات تُقصَّر، ولا يسقط بها اقتراحٌ لم يُعرض ولا سببُه */
    public function test_وكثرةُ_العيوب_لا_تُسقط_اقتراحاً_لم_يُعرض(): void
    {
        $follow = ['title' => 'مراجعة ذمم صيدلية الواحة مع المحاسب قبل نهاية الشهر وترتيب موعد السداد معها', 'why' => 'متأخرة'];
        $bad = $this->draft('تم إرسال تذكير، وتم توقيع العقد، وتم إلغاء الطلب، وتم اعتماد الخصم، وعليها 900 [#1]. راجعها [#7]. ومعها قول بلا مصدر.', $follow);
        $this->debts([$bad, $bad, $bad, $bad], 2);
        $r = $this->reviewed(AiRun::query()->sole()->deployment);

        $this->assertStringStartsWith('لا سند فيما قُرئ للقول إن شيئاً أُرسل', (string) $r->caveat);
        $this->assertStringEndsWith('… اقترح متابعة «' . $follow['title'] . '» ولم تُعرض: لهذه الحال اقتراح سابق ينتظر الاعتماد.', (string) $r->caveat);
        $this->assertLessThanOrEqual(300, mb_strlen((string) $r->caveat));
    }

    /** صفوفُ الوحدات تعيد أداةُ القراءة كلَّ رقمٍ فيها نصّاً بجنب عملة: الهاتفُ ومهلةُ الإشعار ليسا مبلغاً، وقيمةُ العقد مبلغ */
    public function test_وما_ليس_مالاً_في_صفوف_الوحدات_لا_يُسأل_عن_عملته(): void
    {
        $this->alpha->forceFill(['phone' => '22458810', 'currency' => 'KWD'])->save();
        Contract::create(['title' => 'عقد صيانة', 'type' => 'عقد خدمات', 'status' => 'ساري', 'company_id' => $this->alpha->id, 'party' => 'صيدلية الواحة', 'value' => '4200.000', 'currency' => 'KWD', 'notice' => 45]);
        $ctx = AskContext::open();
        foreach (['companies', 'contracts'] as $module) $ctx->addResult(AskTools::run('hub_list', ['module' => $module], $this->owner));
        $rows = collect($ctx->readings())->pluck('rows')->flatten(1);
        $this->assertSame(['KWD', 'KWD'], [$rows->firstWhere('phone', '22458810')['currency'] ?? null, $rows->firstWhere('notice', '45.000')['currency'] ?? null], 'وبجنب الرقمين عملة');

        $noted = fn (string $text) => array_column(CheckList::of(new Made($text, $ctx->readings())), 'note');
        $this->assertSame([], $noted('هاتف الشركة 22458810، ومهلة إشعار العقد 45 يوماً [#1].'));
        $this->assertSame(['مبالغ كُتبت بلا عملتها: 4,200 (د.ك).'], $noted('عقد صيدلية الواحة بقيمة 4,200 ومهلة إشعاره 45 يوماً [#2].'));
        $this->assertSame([], $noted('عقد صيدلية الواحة بقيمة 4,200 د.ك [#2].'));
    }

    /** واقتراحُ المتابعة يُعتمد عليه: فعلٌ لم يُقرأ يُسقطه */
    public function test_اقتراحٌ_يقول_فعلاً_لم_يقع_يسقط(): void
    {
        $ok = 'على صيدلية الواحة 900 د.ك متأخرة [#1].';
        $r = $this->debts([$this->draft($ok, ['title' => 'متابعة صيدلية الواحة', 'why' => 'تم إرسال تذكير ولم ترد'])], 2);
        $this->assertSame('أُسقط اقتراح متابعة لأن فيه رقماً أو فعلاً لا سند له.', $r->caveat);
        $this->assertSame(0, AiProposal::query()->where('kind', FollowUp::KIND)->count());
    }
}
