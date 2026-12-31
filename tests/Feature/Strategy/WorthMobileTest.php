<?php

namespace Tests\Feature\Strategy;

use App\Http\Controllers\Api\MobileWorthController;
use App\Models\Change;
use App\Models\Strategy\ImprovementValue;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\WorthBook;
use Tests\TestCase;

/** قيمةُ التحسينات من الهاتف: ما قيس وما صُدِّق، والتصديقُ لمن لم يعمل فيها بعد تأكيد هويته */
class WorthMobileTest extends TestCase
{
    use DeclaredShape, WorthFixture;

    private const B = '/api/mobile/v1/ops/strategy/value';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWorth();
    }

    public function test_التحسيناتُ_بحالها_والتصديقُ_كما_في_الشاشة(): void
    {
        $i = $this->measured();
        $waits = $this->improve(['name' => 'ينتظر', 'record' => Task::create(['title' => 'لم تبدأ', 'company_id' => $this->co->id, 'status' => 'جديدة'])->id, 'expected' => null, 'note' => null]);
        Change::create(['title' => 'نقلُ الخادم', 'company_id' => $this->co->id, 'status' => 'منفّذ', 'done_at' => '2026-07-15 10:00']);
        foreach (range(1, 11) as $n) Change::create(['title' => "تغيير {$n}", 'company_id' => $this->co->id, 'status' => 'منفّذ', 'done_at' => '2026-07-16 10:00']);
        $h = $this->phone($this->judge);
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.value', true);
        $x = $this->declared($h->getJson(self::B), 'mobile.ops.strategy.value');
        $this->assertSame([['measured', 1], ['waiting', 1]], array_map(fn ($g) => [$g['stage'], $g['count']], $x['groups']));
        $this->assertSame([$i->id, 'أفضل بـ90.000 د.ك', 'أفضل بـ60.000 د.ك', null, true, 'إعادة كتابة صفحة الدفع'], array_map(fn ($k) => $x['groups'][0]['items'][0][$k], ['id', 'expected', 'measured', 'attested', 'yours', 'record']));
        $this->assertSame([$waits->id, null, null, null], array_map(fn ($k) => $x['groups'][1]['items'][0][$k], ['id', 'expected', 'measured', 'attested']), 'ما لم يُقَس غيرُ معلوم لا صفر');

        $x = $this->declared($h->getJson(self::B . '/' . $i->id), 'mobile.ops.strategy.improvement');
        $this->assertSame(['300.000 د.ك', '360.000 د.ك', '2026-07-11', 'نقلُ الخادم', true, '60', 'KWD', null], [$x['base']['said'], $x['values']['measured'][0]['after'], $x['from'], $x['meanwhile'][0]['name'], $x['attest']['may'], $x['attest']['most'], $x['attest']['unit'], $x['attest']['why_not']]);
        $this->assertSame([10, 2], [count($x['meanwhile']), $x['meanwhile_more']]);
        $this->assertStringContainsString('ونُفِّذ في هذه الأيام غيرُها: سجلان.', self::plainText((string) $this->actingAs($this->judge)->get(route('value.show', $i->id))->assertOk()->getContent()));
        $send = fn (array $in = [], array $head = []) => $h->postJson(self::B . "/{$i->id}/attest", $in + ['amount' => '٤٥', 'beside' => 'عرضٌ في الأسبوع نفسِه', 'note' => 'ربعُه من العرض', 'cost' => '20', 'cost_currency' => 'KWD', 'seen' => $x['attest']['seen']], $head);
        $send()->assertStatus(428)->assertJsonPath('details.purpose', MobileWorthController::STEPUP_ATTEST);
        $h->postJson('/api/mobile/v1/auth/step-up', ['purpose' => MobileWorthController::STEPUP_ATTEST, 'credential' => 'Secret!2026x'])->assertOk();
        $send(['amount' => '75'])->assertStatus(422)->assertJsonValidationErrors('amount');
        $send(['beside' => ''])->assertStatus(422)->assertJsonValidationErrors('beside');
        $send(['seen' => str_repeat('0', 64)])->assertStatus(422);
        $this->assertSame(0, ImprovementValue::where('kind', 'attested')->count());
        $y = $this->declared($send([], ['Idempotency-Key' => 'a-1']), 'mobile.ops.strategy.attest', 'post', 201);
        $this->assertSame(['attested', 'أفضل بـ45.000 د.ك', 'won', 'أفضل بـ25.000 د.ك', $this->judge->name, false, null], [$y['stage'], $y['attested'], $y['values']['attested'][0]['outcome'], $y['values']['attested'][0]['net'], $y['values']['attested'][0]['by'], $y['attest']['may'], $y['attest']['seen']]);
        $send([], ['Idempotency-Key' => 'a-1'])->assertCreated();
        $this->assertSame(1, ImprovementValue::where('kind', 'attested')->count());
        $h = $this->without($this->judge, ['flags' => []]);
        $send([], ['Idempotency-Key' => 'a-1'])->assertForbidden();
    }

    public function test_من_عمل_فيها_يُردّ_ولا_يُطلب_منه_رمز(): void
    {
        $hand = $this->reader([$this->co->id], self::worthMatrix(), ['flags' => ['approve' => 1]]);
        $i = $this->improve([], $hand);
        $this->does('2026-07-10');
        $this->sells('2026-07-11', '2026-08-09', '12');
        $this->travelTo('2026-08-10 09:00');
        \App\Support\Insights\Strategy\Worth\WorthWatch::check($i->id);
        $body = ['amount' => '60', 'beside' => 'x', 'seen' => WorthBook::sum($i, Stage::of($i))];
        foreach ([$hand, $this->keeper] as $u) {
            $h = $this->phone($u);
            $h->postJson(self::B . "/{$i->id}/attest", $body)->assertForbidden();
            $x = $this->declared($h->getJson(self::B . '/' . $i->id), 'mobile.ops.strategy.improvement');
            $this->assertSame([false, null, null], [$x['attest']['may'], $x['attest']['most'], $x['attest']['seen']]);
            $this->assertNotNull($x['attest']['why_not']);
        }
        $this->assertSame(0, ImprovementValue::where('kind', 'attested')->count());
    }

    public function test_من_لا_يقرأ_المقياسَ_لا_يصله_رقم(): void
    {
        $i = $this->measured();
        $this->attests($i, null, ['amount' => '45', 'note' => 'ربعُه من عرضٍ بخمسةَ عشر', 'cost' => '20', 'cost_currency' => 'KWD', 'beside' => 'عرضٌ زاد خمسةَ عشر ديناراً']);
        $h = $this->phone($this->reader([$this->co->id], ['fin' => []] + self::worthMatrix(), ['field_rules' => ['tasks' => ['title' => 'hide']]]));
        foreach ([['', 'value'], ['/' . $i->id, 'improvement']] as [$at, $name]) {
            $res = $h->getJson(self::B . $at);
            $this->declared($res, "mobile.ops.strategy.{$name}");
            foreach (['300', '360', '90.000', '60.000', '45.000', '25.000', 'المبيعات المؤكدة', 'خمسةَ عشر', 'تجربةُ مايو', 'إعادة كتابة صفحة الدفع'] as $no) $this->assertStringNotContainsString($no, static::withoutOpaqueIds((string) json_encode($res->json('data'), JSON_UNESCAPED_UNICODE)), $no);
        }
        $x = $h->getJson(self::B . '/' . $i->id)->json('data');
        $this->assertSame([false, null, null, null, null, ['expected' => [], 'measured' => [], 'attested' => []]], [$x['numbers'], $x['gauge'], $x['base'], $x['attested'], $x['record'], $x['values']]);
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $i = $this->measured();
        $body = ['amount' => '60', 'beside' => 'x', 'seen' => WorthBook::sum($i, Stage::of($i))];
        $tries = function (User $u, int $list, int $one) use ($i, $body) {
            $h = $this->phone($u);
            $h->getJson(self::B)->assertStatus($list);
            $h->getJson(self::B . '/' . $i->id)->assertStatus($one);
            $h->postJson(self::B . "/{$i->id}/attest", $body)->assertStatus($one);
        };
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::VALUE, $other);
        $far = $this->reader([$other->id], self::worthMatrix(), ['flags' => ['approve' => 1]]);
        $tries($far, 200, 404);
        $this->assertSame([], $this->phone($far)->getJson(self::B)->json('data.groups'));
        $this->phone($far)->getJson(self::B . '?company=' . $this->co->id)->assertNotFound();
        // لا يقرأ المهامَّ: التحسينُ لا يظهر له
        $tries($this->reader([$this->co->id], ['tasks' => []] + self::worthMatrix(), ['flags' => ['approve' => 1]]), 200, 404);
        foreach ([['okrs' => []] + self::worthMatrix(), self::worthMatrix()] as $n => $m) $tries($this->reader([$this->co->id], $m, ['flags' => ['approve' => 1]] + ($n ? ['scope' => 'proj'] : [])), 403, 403);
        $this->feature(SectionAccess::VALUE, null, false);
        $tries($this->judge, 403, 403);
        $this->assertSame(0, ImprovementValue::where('kind', 'attested')->count());
    }
}
