<?php

namespace Tests\Feature\Strategy;

use App\Models\User;
use App\Support\Insights\Strategy\Flow\FlowDesk;
use App\Support\Insights\Strategy\SectionAccess;
use Tests\TestCase;

/** أين يقف العملُ من الهاتف: مراحلُ وأوقاتٌ بلا أسماءِ أشخاص */
class FlowMobileTest extends TestCase
{
    use DeclaredShape, FlowFixture;

    private const B = '/api/mobile/v1/ops/strategy/processes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFlow();
    }

    public function test_المراحلُ_بأوقاتها(): void
    {
        $this->solved();
        $old = $this->goes(['2026-06-20 09:00' => 'جديدة'], x: ['subject' => 'طابعةُ الفرع', 'assignee_id' => $this->lead->id]);
        FlowDesk::limits($this->lead, (string) $this->co->id, 'tickets', [['stage' => 'جديدة', 'days' => 5, 'was' => null]]);
        $h = $this->phone($this->lead);
        $x = $this->declared($h->getJson(self::B), 'mobile.ops.strategy.processes');
        $this->assertSame([90, ['30', '90', '180'], true, ['tickets']], [$x['days'], array_column($x['periods'], 'key'), $x['reads'], array_column($x['items'], 'module')]);
        $res = $h->getJson(self::B . '/tickets?days=90');
        $x = $this->declared($res, 'mobile.ops.strategy.process');
        [$new, $work] = $x['stages'];
        $this->assertSame(['جديدة', 1, 1, 5, 5, ['seconds' => 3 * 3600, 'said' => '3 ساعات'], 'قيد المعالجة', ['seconds' => 3 * 86400, 'said' => '3 أيّام']], [$new['name'], $new['standing'], $new['late'], $new['limit'], $new['count'], $new['median'], $work['name'], $work['median']]);
        $this->assertSame([(string) $old->id, 'طابعةُ الفرع', true, 12 * 86400], [$x['oldest'][0]['id'], $x['oldest'][0]['title'], $x['oldest'][0]['late'], $x['oldest'][0]['age']['seconds']]);
        $this->assertStringContainsString('أكثرُ الوقت يمرُّ في «قيد المعالجة»', $x['where']);
        $this->assertStringNotContainsString($this->lead->name, (string) json_encode($x, JSON_UNESCAPED_UNICODE), 'لا أسماءَ أشخاص');
        // مدةٌ أقصر: ما خرج قليلٌ فلا يُقال وسيطُه
        $x = $this->declared($h->getJson(self::B . '/tickets?days=30'), 'mobile.ops.strategy.process');
        $this->assertSame([30, null], [$x['days'], $x['stages'][0]['median']]);
        $h->getJson(self::B . '/tickets?days=7')->assertOk()->assertJsonPath('data.days', 90);
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $this->goes(['2026-06-20 09:00' => 'جديدة'], x: ['subject' => 'طلبُ مستشفى السلام']);
        $other = $this->company('شركة البحر');
        $this->feature(SectionAccess::VALUE, $other);
        $h = $this->phone($this->reader([$other->id], self::flowMatrix()));
        $this->assertSame([[], 0], [$h->getJson(self::B)->assertOk()->json('data.items'), $h->getJson(self::B . '/tickets')->assertOk()->json('data.standing')]);
        foreach (['', '/tickets'] as $at) $h->getJson(self::B . $at . '?company=' . $this->co->id)->assertNotFound();
        $hidden = fn (string $f): User => $this->reader([$this->co->id], self::flowMatrix(), ['field_rules' => ['tickets' => [$f => 'hide']]]);
        foreach ([$this->reader([$this->co->id], self::flowMatrix('tickets')), $hidden('status')] as $u) {
            $h = $this->phone($u);
            $this->assertSame([], $h->getJson(self::B)->assertOk()->json('data.items'));
            $h->getJson(self::B . '/tickets')->assertNotFound()->assertJsonPath('message', 'غير موجود أو خارج ما يظهر لحسابك');
        }
        $this->phone($this->lead)->getJson(self::B . '/clients')->assertNotFound();
        // عنوانٌ محجوب: يُعدّ ولا يُسمّى
        $res = $this->phone($hidden('subject'))->getJson(self::B . '/tickets');
        $this->assertNull($this->declared($res, 'mobile.ops.strategy.process')['oldest'][0]['title']);
        // لا يقرأ شيئاً من سجلاتها: يُقال، ولا يبدو كأن لا عملَ يقف
        $this->phone($this->reader([$this->co->id], ['okrs' => ['v' => 1]]))->getJson(self::B)->assertOk()->assertJsonPath('data.reads', false);
        foreach ([$this->reader([$this->co->id], self::flowMatrix('okrs')), $this->reader([$this->co->id], self::flowMatrix(), ['scope' => 'proj'])] as $u) foreach (['', '/tickets'] as $at) $this->phone($u)->getJson(self::B . $at)->assertForbidden();
        $this->feature(SectionAccess::VALUE, null, false);
        foreach (['', '/tickets'] as $at) $this->phone($this->lead)->getJson(self::B . $at)->assertForbidden();
    }
}
