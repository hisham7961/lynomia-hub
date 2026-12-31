<?php

namespace Tests\Feature\Strategy;

use App\Http\Controllers\Api\MobileMarketController;
use App\Models\Decision;
use App\Models\Strategy\MarketPaper;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use Tests\TestCase;

/** ورقةُ دخول السوق من الهاتف: ما لا نعرفه أولاً، والقرارُ على ما رُئي */
class EntryMobileTest extends TestCase
{
    use DeclaredShape, EntryFixture;

    private const B = '/api/mobile/v1/ops/strategy/markets';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootEntry();
    }

    /** @param array<string, mixed> $x */
    private function rules(User $u, array $x = [], array $head = [])
    {
        return $this->phone($u)->postJson(self::B . "/{$this->market->id}/decision", $x + ['verdict' => 'go', 'why' => 'الأرقامُ تكفي', 'seen' => $this->seen($u)], $head);
    }

    public function test_ما_لا_نعرفه_يصل_قبل_ما_نعرفه(): void
    {
        $this->fact('buyers');
        $this->fact('sales', ['number' => '40']);
        $this->item(['name' => 'باقة جدة', 'country' => 'السعودية']);
        $x = $this->declared($this->phone($this->rep)->getJson(self::B . '/' . $this->market->id), 'mobile.ops.strategy.entry');
        $this->assertSame([['unknown', 'assumed', 'known'], ['ما لا نعرفه', 'ما نفترضه', 'ما نعرفه']], [array_column($x['parts'], 'key'), array_column($x['parts'], 'label')]);
        $this->assertSame([12, 1, 1, ['known' => 1, 'assumed' => 1, 'unknown' => 12]], [count($x['parts'][0]['questions']), count($x['parts'][1]['questions']), count($x['parts'][2]['questions']), $x['counts']]);
        $this->assertSame(['assumed', 'مفترض', 'known', 'تقرير الغرفة', '2026-07-01'], [$x['parts'][1]['questions'][0]['state'], $x['parts'][1]['questions'][0]['lines'][0]['facts'][0]['kind_label'], $x['parts'][2]['questions'][0]['state'], $x['parts'][2]['questions'][0]['lines'][0]['facts'][0]['source'], $x['parts'][2]['questions'][0]['lines'][0]['facts'][0]['seen_on']]);
        $this->assertSame([null, [], 'لم تُكتب ورقةُ الدخول بعد', 'باقة جدة'], [$x['paper'], $x['decide']['may'], $x['decide']['why_not'], $x['rivals'][0]['items'][0]['name']]);
        $this->paper(['asks' => ['licence' => ['state' => 'open']], 'stops' => '']);
        $x = $this->declared($this->phone($this->decider)->getJson(self::B), 'mobile.ops.strategy.markets');
        $this->assertSame([1, null, 'تنتظر قراراً', 12], [$x['items'][0]['paper']['version'], $x['items'][0]['paper']['verdict'], $x['items'][0]['paper']['verdict_label'], $x['items'][0]['counts']['unknown']]);
        // ورقةٌ فيها ما لم يُحسم: يؤجّل أو يرفض، ويُقال لماذا لا يدخل
        $x = $this->declared($this->phone($this->decider)->getJson(self::B . '/' . $this->market->id), 'mobile.ops.strategy.entry')['decide'];
        $this->assertSame([['wait', 'no'], null], [$x['may'], $x['why_not']]);
        $this->assertStringContainsString('لم يُحسم بعد', $x['go_why_not'][0]);
        $this->rules($this->decider)->assertStatus(428);
        // وما تغيّر بعد كتابتها لا يُقرَّر فيه
        $this->fact('lack');
        $x = $this->phone($this->decider)->getJson(self::B . '/' . $this->market->id)->json('data');
        $this->assertSame([[], ['ما الذي لا يجدونه اليوم؟']], [$x['decide']['may'], $x['paper']['moved']]);
        $this->assertStringContainsString('نسخةٍ جديدة', $x['decide']['why_not']);
    }

    public function test_ندخل_بتأكيد_الهوية_ولمن_له_الحقُّ_وحدَه(): void
    {
        $this->paper();
        $plain = $this->reader([$this->co->id], ['competitors' => ['v' => 1], 'decisions' => ['v' => 1, 'a' => 1]]);
        foreach ([$this->rep, $plain] as $u) $this->rules($u)->assertForbidden();
        $this->rules($this->rep, ['verdict' => 'wait'])->assertForbidden();
        $this->assertSame(['wait', 'no'], $this->phone($plain)->getJson(self::B . '/' . $this->market->id)->json('data.decide.may'));
        $this->rules($this->decider)->assertStatus(428)->assertJsonPath('details.purpose', MobileMarketController::STEPUP_ENTER);
        $this->assertSame([0, null], [Decision::count(), MarketPaper::query()->firstOrFail()->verdict]);
        // تأكيدٌ لغرضٍ آخر لا يكفي
        $h = $this->phone($this->decider);
        $confirm = fn (string $purpose) => $h->postJson('/api/mobile/v1/auth/step-up', ['purpose' => $purpose, 'credential' => 'Secret!2026x'])->assertOk();
        $send = fn (array $x = [], array $head = []) => $h->postJson(self::B . "/{$this->market->id}/decision", $x + ['verdict' => 'go', 'why' => 'الأرقامُ تكفي', 'seen' => $this->seen()], $head);
        $confirm('action:fin:pay');
        $send()->assertStatus(428);
        $confirm(MobileMarketController::STEPUP_ENTER);
        $send(['seen' => str_repeat('0', 64)])->assertStatus(422);
        $send(['why' => ''])->assertStatus(422)->assertJsonValidationErrors('why');
        $x = $this->declared($send([], ['Idempotency-Key' => 'd-1']), 'mobile.ops.strategy.decide', 'post', 201);
        $this->assertSame(['go', 'ندخل', $this->decider->name, [], 'قُرّر في النسخة 1'], [$x['paper']['verdict'], $x['paper']['verdict_label'], $x['paper']['decided_by'], $x['decide']['may'], $x['decide']['why_not']]);
        $this->assertSame([(string) Decision::sole()->id, Decision::sole()->title], [$x['paper']['decision']['id'], $x['paper']['decision']['name']]);
        $send(['why' => 'سببٌ آخر'], ['Idempotency-Key' => 'd-1'])->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(1, Decision::count());
        $h = $this->without($this->decider, ['flags' => []]);
        $send([], ['Idempotency-Key' => 'd-1'])->assertForbidden();
        // عنوانُ القرار لمن يقرأ القرارات
        $x = $this->declared($this->phone($this->rep)->getJson(self::B . '/' . $this->market->id), 'mobile.ops.strategy.entry');
        $this->assertSame([null, 'go'], [$x['paper']['decision'], $x['paper']['verdict']]);
    }

    public function test_التأجيلُ_لا_يسأل(): void
    {
        $this->paper();
        $x = $this->declared($this->rules($this->decider, ['verdict' => 'wait', 'why' => 'ننتظر الترخيص', 'due' => '2026-09-01']), 'mobile.ops.strategy.decide', 'post', 201);
        $this->assertSame(['wait', 'open'], [$x['paper']['verdict'], $x['state']]);
        $this->rules($this->decider, ['verdict' => 'بلى'])->assertStatus(422);
        $this->paper(['offer' => 'محاولةٌ ثانية']);
        $x = $this->declared($this->rules($this->decider, ['verdict' => 'no', 'why' => 'لا يكفي']), 'mobile.ops.strategy.decide', 'post', 201);
        $this->assertSame(['aside', 'تركنا هذا السوق', 1], [$x['state'], $x['decide']['why_not'], $x['older'][0]['version']]);
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $this->paper();
        $seen = $this->seen();
        $far = $this->far();
        $h = $this->phone($far);
        $this->assertSame([], $h->getJson(self::B)->assertOk()->json('data.items'));
        $h->getJson(self::B . '?company=' . $this->co->id)->assertNotFound();
        $h->getJson(self::B . '/' . $this->market->id)->assertNotFound()->assertJsonPath('message', 'غير موجود أو خارج ما يظهر لحسابك');
        $h->postJson(self::B . "/{$this->market->id}/decision", ['verdict' => 'go', 'why' => 'x', 'seen' => $seen])->assertNotFound();
        $blind = $this->reader([$this->co->id], ['decisions' => ['v' => 1, 'a' => 1]], ['flags' => ['approve' => 1]]);
        $h = $this->phone($blind);
        foreach (['', '/' . $this->market->id] as $at) $h->getJson(self::B . $at)->assertForbidden();
        $h->postJson(self::B . "/{$this->market->id}/decision", ['verdict' => 'go', 'why' => 'x', 'seen' => $seen])->assertForbidden();
        $this->feature(SectionAccess::MARKET, null, false);
        $h = $this->phone($this->decider);
        $h->getJson(self::B)->assertForbidden();
        $h->postJson(self::B . "/{$this->market->id}/decision", ['verdict' => 'go', 'why' => 'x', 'seen' => $seen])->assertForbidden();
        $this->assertSame(0, Decision::count());
    }
}
