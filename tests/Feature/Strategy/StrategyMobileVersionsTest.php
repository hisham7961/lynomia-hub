<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\User;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanReviewing;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Mobile\MatchesMobileSpec;
use Tests\TestCase;

/** ما كان في صفحة الخطة وحدَها: نسخُها وفروقُها، وسببُ إنهائها، وجملةُ كلِّ مراجعة، وقرارٌ حُجب لا قرارٌ غاب */
class StrategyMobileVersionsTest extends TestCase
{
    use InteractsWithMobileAuth, MatchesMobileSpec, StrategyFixture;

    private const B = '/api/mobile/v1/ops/plans';

    private Plan $p;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
        $this->p = $this->approved();
    }

    private function as(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    private function url(string $rest = ''): string
    {
        return self::B . '/' . $this->p->id . $rest;
    }

    /** النسخةُ الثانية: هدفٌ ماليٌّ أُضيف، وموعدُ المبادرة أُجّل، وميزانيتُها زادت */
    private function changed(): void
    {
        PlanDesk::next($this->writer, $this->p);
        PlanDesk::draft($this->writer, $this->p, fn ($v) => $v->update(['because' => 'تأخر ترخيصُ الفرع', 'trade_off' => 'نؤجّل فرع الأحمدي']));
        PlanDesk::save($this->writer, $this->p, 'initiatives', $this->initiativeKey($this->p), ['name' => 'فتح فرع الجهراء', 'person_id' => $this->writer->id, 'starts_on' => '2026-02-01', 'due_on' => '2026-12-15', 'budget' => '754321.5', 'currency' => 'KWD', 'goals' => []]);
    }

    private function approve(): void
    {
        PlanDesk::submit($this->writer, $this->p);
        PlanDesk::decide($this->approver, $this->p, true, null);
        $this->p->refresh();
    }

    public function test_كلُّ_مراجعةٍ_بجملة_حالها_في_يومها(): void
    {
        $key = array_key_first(PlanReviewing::asks(\App\Support\Insights\Strategy\PlanPage::now($this->writer, $this->p)['lines']));
        PlanReviewing::take($this->writer, $this->p, [$key => 'تأخر الترخيص'], null, null);
        $this->travel(1)->days();
        $this->kr->update(['current_value' => 90]);
        PlanReviewing::take($this->writer, $this->p, [], null, null);

        $h = $this->as($this->writer);
        $list = $h->getJson($this->url())->assertOk()->json('data.reviews');
        $this->assertCount(2, $list);
        foreach ($list as $r) $this->assertSame($h->getJson($this->url('/reviews/' . $r['id']))->assertOk()->json('data.sentence'), $r['sentence'], $r['day']);
        $this->assertSame(['2026-07-03', '2026-07-02'], array_column($list, 'day'));
        $this->assertNotSame($list[0]['sentence'], $list[1]['sentence']);
    }

    public function test_قرارُ_المراجعة_المحجوبُ_غيرُ_مراجعةٍ_بلا_قرار(): void
    {
        $key = array_key_first(PlanReviewing::asks(\App\Support\Insights\Strategy\PlanPage::now($this->writer, $this->p)['lines']));
        $r = PlanReviewing::take($this->writer, $this->p, [$key => 'تأخر الترخيص'], null, null);
        $blind = $this->reader([$this->co->id], ['okrs' => ['v' => 1], 'krs' => ['v' => 1]]);
        $url = $this->url('/reviews/' . $r->id);
        $this->as($blind)->getJson($url)->assertOk()->assertJsonPath('data.decision', null)->assertJsonPath('data.decision_hidden', false);

        PlanReviewing::decide($this->writer, $this->p, (string) $r->id, 'قرارٌ سريّ', null, null, null);
        $said = $this->as($blind)->getJson($url)->assertOk()->assertJsonPath('data.decision', null)->assertJsonPath('data.decision_hidden', true);
        $this->assertStringNotContainsString('قرارٌ سريّ', (string) json_encode($said->json(), JSON_UNESCAPED_UNICODE));
        $this->as($this->writer)->getJson($url)->assertOk()->assertJsonPath('data.decision.title', 'قرارٌ سريّ')->assertJsonPath('data.decision_hidden', false);
        $this->assertSame(1, PlanReview::query()->whereNotNull('decision_id')->count());
    }

    /** القرارُ المحذوف ليس محجوباً: يُقال لمن كان يقرؤه إنه لم يعد موجوداً، ولا يعرف غيرُه من الردّ أحُذف أم لا */
    public function test_قرارُ_المراجعة_المحذوفُ_يُقال_لمن_كان_يقرؤه_ولا_يُعرف_من_غيره(): void
    {
        $key = array_key_first(PlanReviewing::asks(\App\Support\Insights\Strategy\PlanPage::now($this->writer, $this->p)['lines']));
        $r = PlanReviewing::take($this->writer, $this->p, [$key => 'تأخر الترخيص'], null, null);
        $blind = $this->reader([$this->co->id], ['okrs' => ['v' => 1], 'krs' => ['v' => 1]]);
        $url = $this->url('/reviews/' . $r->id);
        $web = route('strategy.review', [$this->p->id, $r->id]);
        $say = fn (\App\Models\User $u): array => array_values(array_intersect_key($this->assertMatchesSpec('mobile.ops.plans.review', $this->as($u)->getJson($url)->assertOk())->json('data'), ['decision' => 1, 'decision_hidden' => 1, 'decision_gone' => 1]));
        $this->assertSame([null, false, false], $say($this->writer));

        PlanReviewing::decide($this->writer, $this->p, (string) $r->id, 'قرارٌ سريّ', null, null, null);
        $this->assertSame([false, false], array_slice($say($this->writer), 1));
        $was = $say($blind);
        $this->assertSame([null, true, false], $was);

        $d = \App\Models\Decision::query()->findOrFail($r->fresh()->decision_id);
        $d->delete();
        $this->assertSame([null, false, true], $say($this->writer));
        $this->assertSame($was, $say($blind), 'من لا يقرأ القرارات لا يعرف أنه حُذف');
        $this->actingAs($this->writer)->get($web)->assertOk()->assertSee('حُذف القرارُ الذي سُجّل لهذه المراجعة')->assertDontSee('لا يظهر لحسابك');
        $this->actingAs($blind)->get($web)->assertOk()->assertSee('لهذه المراجعة قرارٌ لا يظهر لحسابك')->assertDontSee('حُذف القرار');

        // وما مُحي صفُّه لا يُعرف لمن كان: لا يقوله إلا المالك
        $d->forceDelete();
        $this->assertSame([[null, false, true], $was, $was], [$say($this->owner), $say($this->writer), $say($blind)]);
    }

    public function test_سببُ_إنهاء_الخطة_يُقرأ_من_الجوال(): void
    {
        $h = $this->as($this->writer);
        $h->getJson($this->url())->assertOk()->assertJsonPath('data.ended_why', null);
        PlanDesk::end($this->approver, $this->p, 'اندمجت الشركةُ مع غيرها');
        $h->getJson($this->url())->assertOk()->assertJsonPath('data.state', 'ended')->assertJsonPath('data.ended_why', 'اندمجت الشركةُ مع غيرها');
        $h->getJson(self::B)->assertOk()->assertJsonPath('data.items.0.ended_why', 'اندمجت الشركةُ مع غيرها');
    }

    public function test_النسخُ_تُسرد_وتُفتح_ويُقال_ما_تغيّر_بينها(): void
    {
        $this->changed();
        $h = $this->as($this->writer);
        // المسودةُ تُسرد ولا تُعرض للفتح، كما في الويب
        $h->getJson($this->url())->assertOk()->assertJsonPath('data.versions.0.version', 2)->assertJsonPath('data.versions.0.state', 'draft')->assertJsonPath('data.versions.0.can_open', false)->assertJsonPath('data.versions.1.state', 'in_force');
        $this->approve();
        $list = $h->getJson($this->url())->assertOk()->json('data.versions');
        $this->assertSame([[2, 'in_force', 'نافذة', 1, true, true, 'تأخر ترخيصُ الفرع'], [1, 'replaced', 'حلّت محلها نسخة أحدث', null, true, false, null]],
            array_map(fn (array $v) => [$v['version'], $v['state'], $v['state_label'], $v['base_version'], $v['can_open'], $v['has_difference'], $v['because']], $list));
        $this->assertSame('2026-07-02', $list[0]['decided_on']);

        $one = $h->getJson($this->url('/versions/1'))->assertOk()->json('data');
        $this->assertSame([1, 'replaced', 'أن نكون المورد الأول لصيدليات المنطقة', 'خطة النمو'], [$one['version'], $one['state'], $one['aim'], $one['name']]);
        $fields = array_column(collect($one['parts'])->firstWhere('title', 'المبادرات')['items'][0]['fields'], 'text', 'label');
        $this->assertSame('2026-10-31', $fields['الموعد']);
        $this->assertStringContainsString('654,321.5', $fields['الميزانية']);
        $this->assertSame('فريق توصيل خاص', $one['analysis'][0]['text']);

        $d = $h->getJson($this->url('/difference'))->assertOk()->json('data');
        $this->assertSame([1, 2, 'تأخر ترخيصُ الفرع', 'نؤجّل فرع الأحمدي'], [$d['from']['version'], $d['to']['version'], $d['because'], $d['trade_off']]);
        $this->assertSame(['أُجّل موعدُ «فتح فرع الجهراء».'], $d['eased']);
        $row = collect($d['rows'])->firstWhere('name', 'فتح فرع الجهراء');
        $this->assertSame(['changed', 'تغيّر', 'المبادرات'], [$row['how'], $row['how_label'], $row['part']]);
        $due = collect($row['fields'])->firstWhere('label', 'الموعد');
        $this->assertSame(['2026-10-31', '2026-12-15'], [$due['from'], $due['to']]);
        $h->getJson($this->url('/difference?from=1&to=2'))->assertOk()->assertJsonPath('data.to.version', 2);
        foreach (['/difference?from=2&to=1', '/difference?from=2&to=2', '/difference?to=9', '/difference?to=1', '/versions/9', '/versions/0', '/versions/x'] as $bad) $h->getJson($this->url($bad))->assertNotFound();
    }

    public function test_المسودةُ_الملغاة_بسببها_ولا_تُقارن(): void
    {
        $this->changed();
        PlanDesk::cancel($this->writer, $this->p, 'بُدئت خطأً');
        $h = $this->as($this->writer);
        $h->getJson($this->url())->assertOk()->assertJsonPath('data.versions.0.state', 'cancelled')->assertJsonPath('data.versions.0.cancelled_why', 'بُدئت خطأً')->assertJsonPath('data.versions.0.has_difference', false)->assertJsonPath('data.versions.0.can_open', true);
        $h->getJson($this->url('/versions/2'))->assertOk()->assertJsonPath('data.cancelled_why', 'بُدئت خطأً');
        $h->getJson($this->url('/difference?to=2'))->assertNotFound();
    }

    /** الحجبُ في الفرق والنسخة حجبُ الشاشة نفسُه: لا ميزانيةَ لمن لا يراها، ولا عنوانَ هدفٍ لمن حُجب عنه، ولا شيءَ لشركةٍ أخرى */
    public function test_الحجبُ_والعزلُ_في_النسخ_والفروق(): void
    {
        $this->changed();
        $this->approve();
        $blind = $this->reader([$this->co->id], ['okrs' => ['v' => 1]], ['field_rules' => ['okrs' => ['title' => 'hide']]]);
        $h = $this->as($blind);
        foreach (['', '/versions/1', '/versions/2', '/difference'] as $at) {
            $said = (string) json_encode($h->getJson($this->url($at))->assertOk()->json(), JSON_UNESCAPED_UNICODE);
            foreach (['654,321', '754,321', '654321', '754321', 'الوصول إلى مئة عميل', 'عدد العملاء'] as $secret) $this->assertStringNotContainsString($secret, $said, $at);
        }
        $this->assertStringContainsString('•••', (string) json_encode($h->getJson($this->url('/versions/1'))->json(), JSON_UNESCAPED_UNICODE));

        $other = $this->company('شركة باء');
        $this->on($other);
        $far = $this->as($this->reader([$other->id], ['okrs' => ['v' => 1, 'e' => 1]]));
        foreach (['', '/versions/1', '/difference'] as $at) $far->getJson($this->url($at))->assertNotFound();
        $none = $this->as($this->reader([$this->co->id], ['projects' => ['v' => 1]]));
        foreach (['/versions/1', '/difference'] as $at) $none->getJson($this->url($at))->assertForbidden();
    }

    /** ما تكتبه المواصفةُ هو ما يصل، بمراجعةٍ وقرارٍ ونسخةٍ أُلغيت وأخرى حلّت محلَّها، ولمن حُجب عنه ما وراءها */
    public function test_الردودُ_كما_تصفها_المواصفة(): void
    {
        $this->changed();
        $this->approve();
        PlanDesk::next($this->writer, $this->p);
        PlanDesk::cancel($this->writer, $this->p, 'بُدئت خطأً');
        $h = $this->as($this->writer);
        $key = $h->getJson($this->url())->json('data.review.asks.0.key');
        $rid = $this->assertMatchesSpec('mobile.ops.plans.take', $h->postJson($this->url('/reviews'), ['why' => $key ? [$key => 'تأخر الترخيص'] : [], 'note' => 'الربعُ الثالث', 'next_on' => '2026-09-01']))->json('data.review_id');
        PlanReviewing::decide($this->writer, $this->p, $rid, 'نغيّر الموقع', null, null, null);
        $blind = $this->reader([$this->co->id], ['okrs' => ['v' => 1]], ['field_rules' => ['okrs' => ['title' => 'hide']]]);
        foreach ([$this->writer, $blind] as $u) {
            $h = $this->as($u);
            $this->assertMatchesSpec('mobile.ops.plans.index', $h->getJson(self::B));
            $this->assertMatchesSpec('mobile.ops.plans.show', $h->getJson($this->url()));
            $this->assertMatchesSpec('mobile.ops.plans.review', $h->getJson($this->url('/reviews/' . $rid)));
            foreach ([1, 2, 3] as $n) $this->assertMatchesSpec('mobile.ops.plans.version', $h->getJson($this->url('/versions/' . $n)));
            $this->assertMatchesSpec('mobile.ops.plans.difference', $h->getJson($this->url('/difference')));
        }
    }

    /** «next on يجب أن يكون تاريخاً بعد today» */
    public function test_رسائلُ_المراجعة_عربيةٌ_كلُّها(): void
    {
        $h = $this->as($this->writer);
        $key = $h->getJson($this->url())->json('data.review.asks.0.key');
        $long = str_repeat('س', 4000);
        foreach ([['next_on' => '2026-07-02'], ['next_on' => 'غداً'], ['why' => 'نص'], ['why' => [$key => $long]], ['note' => $long], ['note' => ['x']], []] as $body) {
            $r = $h->postJson($this->url('/reviews'), $body)->assertStatus(422);
            foreach (array_merge([(string) $r->json('message')], ...array_values($r->json('details'))) as $says) {
                $this->assertDoesNotMatchRegularExpression('/[A-Za-z]{2,}/', $says, (string) json_encode(array_keys($body)));
            }
        }
        $this->assertStringContainsString('يوماً قادماً', (string) $h->postJson($this->url('/reviews'), ['next_on' => '2026-07-02'])->json('details.next_on.0'));
    }
}
