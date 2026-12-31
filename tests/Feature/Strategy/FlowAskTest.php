<?php

namespace Tests\Feature\Strategy;

use App\Support\Ai\Ask\AskTools;
use App\Support\Insights\Strategy\Flow\FlowDesk;
use App\Support\Insights\Strategy\SectionAccess;
use Tests\Feature\AskHub\AskReadyCase;

/** «أين يقف العمل؟»: مراحلُ بأوقاتها، بلا سببٍ ولا أسماءِ أشخاص */
class FlowAskTest extends AskReadyCase
{
    use AsksOfSections, FlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFlow();
        $this->solved();
        $this->goes(['2026-06-20 09:00' => 'جديدة'], x: ['subject' => 'طابعةُ الفرع', 'assignee_id' => $this->lead->id]);
        FlowDesk::limits($this->lead, (string) $this->co->id, 'tickets', [['stage' => 'جديدة', 'days' => 5, 'was' => null]]);
    }

    public function test_المراحلُ_كما_في_صفحتها(): void
    {
        $this->goes(['2026-06-28 09:00' => 'معلّق'], 'approvals');
        $u = $this->asks(array_keys(self::flowMatrix()));
        $r = $this->reads('hub_processes', $u);
        $this->assertSame(['تذاكر العملاء', 'الموافقات'], array_values(array_unique(array_column($r['rows'], 'process'))));
        $this->assertSame([['جديدة', 1, '12 يوماً', 5, 1, 5, '3 ساعات'], ['قيد المعالجة', 0, null, null, null, 5, '3 أيّام']], array_map(fn ($x) => [$x['stage'], $x['standing'], $x['oldest'], $x['limit_days'], $x['late'], $x['left'], $x['usual']], array_slice($r['rows'], 0, 2)));
        $this->assertSame(['تذاكر العملاء: يقف الآن' => '1', 'تذاكر العملاء: جاوز مهلتَه' => '1'], array_slice(self::figures($r), 0, 2));
        foreach ([$this->lead->name, 'طابعةُ الفرع'] as $no) $this->assertStringNotContainsString($no, self::raw($r), $no);

        $one = $this->reads('hub_processes', $u, ['process' => 'approvals']);
        $this->assertSame(['الموافقات'], array_values(array_unique(array_column($one['rows'], 'process'))));
        $say = fn (string $a) => (string) ($this->says('hub_processes', $u, $a)['answer'] ?? '');
        $this->assertStringContainsString('3 أيّام', $say('نصف التذاكر بقي قيد المعالجة 3 أيّام أو أكثر.'));
        $this->assertStringNotContainsString('19', $say('بقيت التذاكر 19 يوماً.'));
    }

    public function test_لمن_يقرأ_القسمَ_والعمليةَ_الآن(): void
    {
        $all = array_keys(self::flowMatrix());
        $u = $this->asks($all);
        $far = $this->company('شركة باء');
        $this->assertTrue($this->offers('hub_processes', $u));
        foreach ([$this->asks(['tickets']), $this->asks($all, [$far->id]), $this->asks($all, role: ['scope' => 'proj'])] as $no) $this->assertFalse($this->offers('hub_processes', $no));
        $this->assertFalse(AskTools::run('hub_processes', ['process' => 'tickets'], $this->asks(['okrs', 'tasks']))['ok'], 'لا يقرأ التذاكر');
        $this->assertFalse(AskTools::run('hub_processes', [], $this->asks(['okrs']))['ok'], 'لا يقرأ شيئاً منها: لا يُقال إن لا عملَ يقف');
        $this->assertFalse(AskTools::run('hub_processes', ['process' => 'clients'], $u)['ok']);

        $old = $this->saved($u, $this->says('hub_processes', $u, 'يقف الآن في «جديدة» 1.'));
        $this->assertTrue($this->kept($u, $old));
        $this->hides($u, 'tickets', 'status');
        $this->assertFalse($this->kept($u, $old));
        $u->role->update(['field_rules' => []]);
        $this->assertTrue($this->kept($u, $old));
        $u->role->update(['matrix' => array_fill_keys(['okrs', 'tasks'], ['v' => 1])]);
        $this->assertFalse($this->kept($u, $old));
        $this->feature(SectionAccess::VALUE, null, false);
        $this->assertFalse($this->offers('hub_processes', $u));
    }
}
