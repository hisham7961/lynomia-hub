<?php

namespace Tests\Feature\HiddenFields;

use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyScreen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Duties\DutiesFixture;
use Tests\TestCase;

/** «متأخّر» قولٌ عن موعد: من حُجب عنه الموعدُ لا يُقال له الحكم، ولا تعدّه له القائمة */
class MaskedDutiesTest extends TestCase
{
    use DutiesFixture, RefreshDatabase;

    private const M = ['compliance' => ['v' => 1, 'e' => 1], 'issues' => ['v' => 1], 'policies' => ['v' => 1]];

    public function test_a_hidden_date_or_status_hides_the_verdict_made_of_it(): void
    {
        $this->bootDuties();
        $late = $this->duty(['due' => '2027-03-01']);
        $this->duty(['title' => 'رخصةٌ أخرى', 'due' => '2027-12-31']);
        $sees = $this->person(self::M);
        $this->assertSame(1, DutyScreen::read($sees, $this->co->id)['counts']['late'], 'المقدّمة: متأخّرٌ لمن يراه');

        foreach (['due', 'everyMonths', 'status'] as $f) {
            $u = $this->person(self::M, [], ['field_rules' => ['compliance' => [$f => 'hide']]]);
            $s = DutyScreen::read($u, $this->co->id);
            $this->assertSame([2, 0], [$s['counts']['withheld'], $s['counts']['late']], $f);
            // لا يُقال «أكمل موعدَه» وموعدُه مكتوبٌ محجوب، ولا «لا شيءَ متأخّر»: سطرٌ واحدٌ يقول إنه لا يظهر له
            $this->assertSame([['many', 'withheld', true, null]], array_map(fn (array $w) => [$w['kind'], $w['state'], $w['unsure'], $w['do']], $s['week']), $f);
            $why = $f === 'status' ? DutyBook::WITHHELD : 'موعدُه محجوبٌ عنك';
            $this->assertSame($why, DutyBook::one($u, 'compliance', $late)['why']);
            $page = $this->actingAs($u)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'duties']))->assertOk()->assertSee($why);
            if ($f !== 'status') $page->assertDontSee('2027-03-01');
        }
    }

    public function test_a_section_built_from_a_hidden_kind_or_status_is_not_opened(): void
    {
        $this->bootDuties();
        $this->risk();
        $this->plan();
        $tabs = fn ($u) => array_keys(DutyScreen::tabs($u, $this->co->id));
        $this->assertSame([], array_diff(['risks', 'plans', 'procedures'], $tabs($this->person(self::M))));
        // وحالةُ الخطر المحجوبةُ لا تُغلق قسمَه: يُقرأ المفتوحُ والمغلقُ معاً ويُقال إنها محجوبة (`Review18/ClosedRiskTest`)
        foreach (['issues' => ['kind'], 'policies' => ['cat', 'status']] as $m => $fields) foreach ($fields as $f) {
            $u = $this->person(self::M, [], ['field_rules' => [$m => [$f => 'hide']]]);
            $this->assertSame([], array_intersect($m === 'issues' ? ['risks'] : ['plans', 'procedures'], $tabs($u)), "$m.$f");
        }
    }

    public function test_the_calendar_does_not_name_a_hidden_country(): void
    {
        $this->bootDuties();
        $url = route('compliance.board', ['company' => $this->co->id, 'tab' => 'calendar']);
        $this->actingAs($this->person(self::M))->get($url)->assertOk()->assertSee('شركات الكويت');
        $this->actingAs($this->person(self::M, [], ['field_rules' => ['companies' => ['country' => 'hide']]]))->get($url)->assertOk()->assertDontSee('شركات الكويت');
    }
}
