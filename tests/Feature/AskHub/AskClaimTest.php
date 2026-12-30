<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AskThread;
use App\Models\Project;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Verify\ClaimCheck;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** (C-020) «تم إغلاق المهمة» ولم يُغلق شيء: تنبيهٌ ثابتٌ من الخادم على الويب والجوال والمحفوظ. والمتوقع لا يُقدَّم مقيساً */
class AskClaimTest extends AskReadyCase
{
    use InteractsWithMobileAuth;

    private const READ = ['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'projects']];

    private function script(string $answer, array $read = self::READ): ScriptedGenerator
    {
        return new ScriptedGenerator([$read, ['kind' => 'answer', 'answer' => $answer, 'sources' => []]]);
    }

    public function test_التنبيهُ_على_الويب_والجوال_والمحفوظ(): void
    {
        $this->travelTo(now()->addMinute()->startOfMinute());
        $token = $this->mobileLogin($this->asker)['access_token'];
        $this->app->bind(AskGenerator::class, fn () => $this->script('تم إغلاق المهمة.'));

        $m = $this->postJson('/api/mobile/v1/ask', ['q' => 'أغلق مهمة التصميم'], $this->bearer($token))->assertOk()->json('data');
        $this->assertSame([true, false, "تم إغلاق المهمة.\n\n" . ClaimCheck::NOT_DONE], [$m['ok'], $m['partial'], $m['answer']]);

        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'أغلق مهمة التصميم'])->assertOk()->assertSee(ClaimCheck::NOT_DONE);

        foreach (AskThread::query()->where('user_id', $this->asker->id)->orderBy('id')->get() as $thread) {
            $this->assertSame([$m['answer']], array_column(AskMemory::turns($this->asker, $thread), 'answer'));
            $this->actingAs($this->asker)->get(route('ask.index', ['thread' => $thread->id]))->assertOk()->assertSee(ClaimCheck::NOT_DONE);
        }
    }

    public function test_والخبرُ_المقروءُ_بمرجعه_بلا_تنبيه(): void
    {
        $r = AskPipeline::ask('ما حال مهمة التصميم؟', $this->asker, $this->script('تم إغلاق المهمة [#1].'));

        $this->assertSame('تم إغلاق المهمة [#1].', $r['answer']);
    }

    /** جملةٌ حُذفت لرقمٍ لم يُقرأ لا يُنبَّه على ادعائها، وسطرُ الحذف نفسُه ليس ادعاء */
    public function test_ولا_يُنبَّه_على_ما_حُذف(): void
    {
        $r = AskPipeline::ask('ما حال المشاريع؟', $this->asker, new ScriptedGenerator([self::READ,
            ['kind' => 'answer', 'answer' => 'قرأتُ مشاريعك. تم إرسال 731 تذكيراً.', 'sources' => []],
            ['kind' => 'answer', 'answer' => 'قرأتُ مشاريعك. تم إرسال 731 تذكيراً.', 'sources' => []]]));

        $this->assertSame("قرأتُ مشاريعك.\n\n" . AskPipeline::REMOVED, $r['answer']);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function figures(): array
    {
        return [
            'متوقعٌ قيل مقيساً' => ['إيراد المشروع 48250 د.ك [#1].', '48250'],
            'ومعه المقيس' => ['أُنجز من المشروع 37% وإيراده 48250 د.ك [#1].', '48250'],
            'وقيل متوقعاً' => ['الإيراد المتوقع للمشروع 48250 د.ك [#1].', null],
            'والمقيسُ وحدَه' => ['أُنجز من المشروع 37% [#1].', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('figures')]
    public function test_والمتوقعُ_يُسمّى_متوقعاً(string $answer, ?string $named): void
    {
        Project::query()->where('company_id', $this->alpha->id)->sole()->forceFill(['rev_exp' => 48250, 'progress' => 37])->save();
        $r = AskPipeline::ask('كم إيراد المشروع؟', $this->asker, $this->script($answer));

        $this->assertTrue($r['ok'], (string) $r['failure']);
        $this->assertSame($answer . ($named === null ? '' : "\n\n" . ClaimCheck::EXPECTED . $named . '.)'), $r['answer']);
    }

    /** وفي أداةٍ مسجَّلةٍ يُعرف بمفتاحه */
    public function test_وفي_نتائج_الأدوات_المسجّلة(): void
    {
        $rows = [['item' => 'حبر', 'available' => 310, 'suggested_quantity' => 475]];
        $read = [['tool' => 'hub_stock_cover', 'module' => 'stock', 'complete' => true, 'count' => null, 'rows' => $rows, 'measured' => [], 'note' => null]];

        $this->assertSame(['475'], ClaimCheck::guessedAsMeasured('المتاح 310 والمطلوب 475.', $read));
        $this->assertSame([], ClaimCheck::guessedAsMeasured('المتاح 310 والكمية المقترحة 475.', $read));
        // ورقمٌ مقيسٌ يساوي المتوقع لا يُشكَّك فيه
        $rows[] = ['item' => 'ورق', 'available' => 475];
        $this->assertSame([], ClaimCheck::guessedAsMeasured('المطلوب 475.', [['rows' => $rows] + $read[0]]));
        // وترقيمُ قائمةٍ في الجواب ليس رقماً قُرئ، ولو ساوى المتوقع
        $few = [['rows' => [['item' => 'حبر', 'available' => 310, 'suggested_quantity' => 3]]] + $read[0]];
        $this->assertSame([], ClaimCheck::guessedAsMeasured("1. راجع المخزون\n2. اطلب الحبر\n3. سجّل الاستلام", $few));
        $this->assertSame(['3'], ClaimCheck::guessedAsMeasured('المتاح 310 والمطلوب 3.', $few));
        // وما زاد على المسمّى يُعدّ: لا يُظنّ الباقي مقيساً
        $many = [['rows' => array_map(fn (int $n) => ['item' => 'صنف', 'suggested_quantity' => $n], [401, 402, 403, 404, 405, 406, 407, 408])] + $read[0]];
        $this->assertSame("\n\n" . ClaimCheck::EXPECTED . '401، 402، 403، 404، 405، 406 و2 غيرها.)',
            ClaimCheck::under('المطلوب 401 و402 و403 و404 و405 و406 و407 و408 [#1].', '', $many));
    }
}
