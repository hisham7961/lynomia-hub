<?php

namespace Tests\Feature\Duties;

use App\Models\AiProposal;
use App\Models\HubNotification;
use App\Models\Task;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyFollowUp;
use App\Support\Insights\Duties\DutyWatch;
use App\Support\Insights\Duties\PlanWatch;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** تنبيهٌ واحدٌ لكلِّ حالة، وسطرٌ لما كثر، ومهمّةٌ واحدةٌ بقرار إنسان، ويُغلق بزوالها وبالإطفاء */
class DutyWatchTest extends TestCase
{
    use DutiesFixture;

    private const M = ['compliance' => ['v' => 1, 'e' => 1], 'issues' => ['v' => 1], 'policies' => ['v' => 1, 'e' => 1], 'tasks' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    private function open(): int
    {
        return DB::table('alert_instances')->where('domain', 'compliance')->where('status', '!=', 'resolved')->count();
    }

    public function test_حالةٌ_واحدةٌ_تنبيهٌ_واحد_ثم_مهمّةٌ_بقرار_إنسان_ثم_تُغلق_بدليلها(): void
    {
        $u = $this->person(self::M);
        $far = $this->person(self::M, [$this->other->id]);
        $d = $this->duty(['title' => 'رخصةُ البلدية', 'due' => '2027-03-01', 'owner_id' => $u->id]);
        $this->duty(['due' => '2027-03-01', 'company_id' => $this->other->id]);
        for ($i = 0; $i < 3; $i++) $this->artisan('hub:compliance-watch')->assertSuccessful();
        $this->assertSame(1, $this->open());
        $this->assertSame([(string) $u->id], HubNotification::where('text', 'like', '%رخصةُ البلدية%')->pluck('user_id')->map('strval')->all(), 'لصاحبه وحدَه مرّةً واحدة');
        $this->assertSame(0, HubNotification::where('user_id', $far->id)->count());
        $this->assertSame(1, AiProposal::where('kind', 'duty_followup')->where('status', 'open')->count());
        $this->assertSame(0, Task::count(), 'لا مهمّةَ بلا إنسان');

        $to = ['company' => $this->co->id, 'what' => 'duties'];
        $this->actingAs($far)->post(route('compliance.followup'), $to)->assertNotFound();
        $this->actingAs($this->person(['compliance' => ['v' => 1]]))->post(route('compliance.followup'), $to);
        $this->assertSame(0, Task::count());
        $this->actingAs($u)->get(route('compliance.board', ['company' => $this->co->id]))->assertOk()->assertSee('مهمّةٌ مقترحةٌ تنتظر قرارك');
        $this->post(route('compliance.followup'), $to)->assertRedirect();
        $this->post(route('compliance.followup'), $to)->assertRedirect();
        $this->assertSame(1, Task::count());
        $this->assertStringNotContainsString('رخصةُ البلدية', (string) Task::sole()->desc . Task::sole()->title, 'المهمّةُ أعدادٌ لا عناوين');

        $this->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $this->paper(), 'valid_until' => '2028-03-01', 'next_due' => '2028-03-01'])->assertSessionHasNoErrors();
        $this->artisan('hub:compliance-watch')->assertSuccessful();
        $this->assertSame(0, $this->open());
    }

    public function test_ما_كثر_سطرٌ_واحد_والإطفاءُ_يُغلق(): void
    {
        $this->person(self::M);
        for ($i = 0; $i < 25; $i++) $this->duty(['title' => "متأخّر $i", 'due' => '2027-03-01']);
        for ($i = 0; $i < 4; $i++) $this->duty(['title' => "ادعاء $i", 'status' => 'ملتزم']);
        (new DutyWatch())->check($this->co->id);
        $this->assertSame(10, $this->open());
        $this->assertSame(1, DB::table('alert_instances')->where('title', 'like', '%أخرى تحتاج عملاً%')->count());
        $n = HubNotification::count();
        (new DutyWatch())->check($this->co->id);
        $this->assertSame($n, HubNotification::count(), 'الفحصُ الثاني لا يعيد الجرس');
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'إطفاء');
        $this->artisan('hub:compliance-watch')->assertSuccessful();
        $this->assertSame(0, $this->open());
        $this->assertFalse((new DutyFollowUp())->mayDecide($this->person(self::M), $this->co->id));
    }

    public function test_خطّةٌ_فات_تمرينُها_تنبيهٌ_واحد(): void
    {
        $u = $this->person(self::M);
        $p = $this->plan(['title' => 'خطّةُ الخادم']);
        $this->approved($p, $u, ['every_days' => 30]);
        (new PlanWatch())->check($this->co->id);
        $this->assertSame(0, DB::table('alert_instances')->where('domain', 'continuity')->count());
        $this->travel(31)->days();
        (new PlanWatch())->check($this->co->id);
        (new PlanWatch())->check($this->co->id);
        $this->assertSame(1, DB::table('alert_instances')->where('domain', 'continuity')->where('status', '!=', 'resolved')->count());
    }
}
