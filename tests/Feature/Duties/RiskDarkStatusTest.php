<?php

namespace Tests\Feature\Duties;

use App\Models\User;
use App\Support\Ai\Ask\Tools\TopRisksTool;
use App\Support\Insights\Duties\DutyFollowUp;
use App\Support\Insights\Duties\RiskBook;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Mobile\MatchesMobileSpec;
use Tests\TestCase;

/** حالةُ الخطر المحجوبة لا تُعرف من سكوت ما بُني عليها ولا من غيابه عن القائمة، والقائمةُ لا تقول «لا شيء متأخر» لمن لا يعرف */
class RiskDarkStatusTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth, MatchesMobileSpec;

    private const B = '/api/mobile/v1/ops/compliance';

    /** @return array<string, string> اسمُ الحال ⇒ معرّفُه: مفتوحٌ فات موعدُه، ومفتوحٌ بلا ضابطٍ ولا موعد، ومفتوحٌ لا ينقصه شيء، ومغلق */
    private function four(): array
    {
        $full = ['controls' => 'مورّدٌ بديل', 'assignee_id' => $this->owner->id, 'exposure' => 100, 'exposure_cur' => 'د.ك'];
        $of = ['late' => $this->risk($full + ['title' => 'أ', 'review_on' => '2027-01-01']), 'bare' => $this->risk(['title' => 'ب', 'severity' => 'حرجة', 'likelihood' => 'شبه مؤكد']),
            'fine' => $this->risk($full + ['title' => 'ج', 'review_on' => '2027-09-01']), 'shut' => $this->risk($full + ['title' => 'د', 'review_on' => '2027-01-01'])];
        DB::table('issues')->where('id', $of['shut']->id)->update(['status' => 'مغلقة']);

        return array_map(fn ($r) => (string) $r->id, $of);
    }

    /** @param array<string, string> $hidden */
    private function reader(array $hidden): User
    {
        return $this->person(['issues' => ['v' => 1], 'compliance' => ['v' => 1]], [], $hidden === [] ? [] : ['field_rules' => ['issues' => $hidden]]);
    }

    public function test_من_حُجبت_عنه_الحالة_يقرأ_الأربعة_سواءً_في_السجلّ_والقائمة(): void
    {
        $this->bootDuties();
        $id = $this->four();
        $u = $this->reader(['status' => 'hide']);
        $h = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
        $said = fn (array $x) => [$x['closed'], $x['needs'], $x['late'], $x['hidden_note']];
        $dark = [null, null, null, 'حالتُه محجوبةٌ عنك: قد يكون مغلقاً، وقد يكون تأخّر'];

        foreach ($id as $one) {
            $r = $h->getJson(self::B . "/issues/{$one}")->assertOk();
            $this->assertMatchesSpec('mobile.ops.compliance.record', $r);
            $this->assertSame($dark, $said($r->json('data.risk')));
        }

        // القائمةُ فيها الأربعة: غيابُ واحدٍ منها كان يقول إنه أُغلق
        $board = $h->getJson(self::B . '?company=' . $this->co->id)->assertOk();
        $this->assertMatchesSpec('mobile.ops.compliance', $board);
        $this->assertEqualsCanonicalizing(array_values($id), array_column($board->json('data.risks'), 'id'));
        $this->assertSame([4, [$dark, $dark, $dark, $dark]], [$board->json('data.risks_count'), array_map($said, $board->json('data.risks'))]);
        $this->assertSame('فيه ما قد يكون أُغلق: حالةُ المخاطر محجوبةٌ عنك', $board->json('data.exposure.note'));
        $all = $h->getJson(self::B . '/risks?company=' . $this->co->id)->assertOk();
        $this->assertMatchesSpec('mobile.ops.compliance.risks', $all);
        $this->assertSame([4, [$dark, $dark, $dark, $dark]], [$all->json('total'), array_map($said, $all->json('data'))]);
        $this->assertSame([], $board->json('data.closed_unproven'));

        // و«هذا الأسبوع» لا يسمّي خطراً بعينه (تسميتُه تقول إنه مفتوح)، ولا يسكت عنها
        $week = collect($board->json('data.week'))->where('tab', 'risks')->values();
        $this->assertSame([['many', 'حالتُها محجوبةٌ عنك: 4 مخاطر', 'قد يكون فيها ما تأخّر', false, true]], $week->map(fn (array $w) => [$w['kind'], $w['title'], $w['why'], $w['do'], $w['unsure']])->all());
        $this->assertSame([], array_values(array_filter(array_keys((new class extends DutyFollowUp
        {
            /** @return array<string, int> */
            public function his(User $u, string $c): array
            {
                return array_flip($this->seen($u, $c));
            }
        })->his($u, (string) $this->co->id)), fn ($k) => str_ends_with((string) $k, ':risk'))));

        // والويبُ يقولها في مكانها
        $web = (string) $this->actingAs($u)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'risks']))->assertOk()->getContent();
        $this->assertSame(4, substr_count($web, $dark[3]));
        foreach (['فات موعدُ مراجعته', 'ولا ضابطَ مكتوباً', 'لا موعدَ لمراجعته', 'مغلقٌ بلا دليلٍ قائم'] as $leak) $this->assertStringNotContainsString($leak, $web);
        $this->assertStringContainsString('فيه ما قد يكون أُغلق', $web);

        // و«اسأل Hub» لا يعدّها مفتوحة
        $ask = app(TopRisksTool::class)->run($u, []);
        $this->assertSame(['المخاطرُ المسجَّلة (حالتُها محجوبةٌ عنك)', '4'], [$ask->measured[0]->label, $ask->measured[0]->value]);
        $this->assertSame([$dark[3]], array_values(array_unique(array_column($ask->rows, 'needs'))));
    }

    /** وموعدُ المراجعة المحجوب: لا يُقال إنه لم يتأخّر */
    public function test_ومن_حُجب_عنه_موعدُ_المراجعة_يُقال_له_قد_يكون_فات(): void
    {
        $this->bootDuties();
        $id = $this->four();
        $u = $this->reader(['reviewOn' => 'hide']);
        $h = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
        $said = fn (string $k) => array_values(array_intersect_key($h->getJson(self::B . "/issues/{$id[$k]}")->assertOk()->json('data.risk'), ['closed' => 1, 'late' => 1, 'hidden_note' => 1, 'review_on' => 1]));
        $note = 'موعدُ مراجعته محجوبٌ عنك، وقد يكون فات';
        foreach (['late', 'bare', 'fine'] as $k) $this->assertEqualsCanonicalizing([null, null, false, $note], $said($k), $k);
        // والمغلقُ لا يتأخّر، فلا يُقال عنه «قد يكون فات»
        $this->assertEqualsCanonicalizing([null, false, true, null], $said('shut'));
        $week = collect($h->getJson(self::B . '?company=' . $this->co->id)->assertOk()->json('data.week'))->where('tab', 'risks')->pluck('title', 'kind')->all();
        $this->assertSame('موعدُ مراجعتها محجوبٌ عنك: 3 مخاطر', $week['many']);
    }

    /** والدرجةُ المحجوبة ليست «لم يُقيَّم» */
    public function test_ومن_حُجب_عنه_الاحتمالُ_لا_يُقال_له_لم_يُقيَّم(): void
    {
        $this->bootDuties();
        $this->four();
        $u = $this->reader(['likelihood' => 'hide']);
        $web = (string) $this->actingAs($u)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'risks']))->assertOk()->getContent();
        $this->assertSame([0, 3], [substr_count($web, 'لم يُقيَّم'), substr_count($web, 'محجوبةٌ عنك')]);
        $this->app['auth']->forgetGuards();
        $rows = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson(self::B . '/risks?company=' . $this->co->id)->assertOk()->json('data');
        $this->assertSame([[null, true], [null, true], [null, true]], array_map(fn (array $x) => [$x['score'], $x['score_hidden']], $rows));
    }

    public function test_ومن_يراها_كلَّها_يقرؤها_كما_كانت(): void
    {
        $this->bootDuties();
        $id = $this->four();
        $u = $this->reader([]);
        $h = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
        $d = $h->getJson(self::B . '?company=' . $this->co->id)->assertOk()->json('data');
        $this->assertSame([3, null], [$d['risks_count'], $d['exposure']['note']]);
        $this->assertNotSame([], $d['week']);
        $this->assertSame([], array_filter($d['week'], fn (array $w) => $w['unsure']));
        $by = collect($d['risks'])->keyBy('id');
        $this->assertSame([[false, 'فات موعدُ مراجعته في 2027-01-01', true, null], [false, null, false, null]],
            array_map(fn (string $k) => [$by[$id[$k]]['closed'], $by[$id[$k]]['needs'], $by[$id[$k]]['late'], $by[$id[$k]]['hidden_note']], ['late', 'fine']));
        $this->assertCount(3, RiskBook::forReader($u, (string) $this->co->id));
        // ومن شركةٍ أخرى لا يراها
        $far = $this->person(['issues' => ['v' => 1]], [$this->other->id]);
        $this->app['auth']->forgetGuards();
        $f = $this->withHeaders($this->bearer($this->mobileLogin($far)['access_token']));
        $f->getJson(self::B . '/risks?company=' . $this->co->id)->assertForbidden();
        $f->getJson(self::B . "/issues/{$id['late']}")->assertNotFound();
    }
}
