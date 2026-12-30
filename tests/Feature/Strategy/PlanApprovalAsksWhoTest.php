<?php

namespace Tests\Feature\Strategy;

use App\Models\Project;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanPrint;
use Tests\Support\AsksWhoIsThere;
use Tests\TestCase;

/** اعتمادُ الخطة واعتمادُ مشروعها يسألان صاحبَهما من هو. بقيّةُ الاعتمادات في `Platform\FormalApprovalsAskWhoTest` */
class PlanApprovalAsksWhoTest extends TestCase
{
    use AsksWhoIsThere, StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
        $this->forgetIdentity();
    }

    public function test_a_plan_and_the_project_it_asks_for(): void
    {
        $p = $this->drafted();
        PlanDesk::submit($this->writer, $p);
        $to = route('strategy.act', $p->id);
        // الإعادةُ للتعديل ليست اعتماداً، فلا تسأل
        $this->actingAs($this->approver)->post($to, ['do' => 'return', 'note' => 'أضف هدفاً'])->assertSessionHasNoErrors()->assertRedirect(route('strategy.show', $p->id));
        PlanDesk::submit($this->writer, $p);
        $this->asksWho($this->approver, $this->writer, $to, ['do' => 'approve', 'seen' => PlanPrint::of(PlanDesk::latest($p))], fn () => $p->refresh()->state, 'draft', 'in_force');

        PlanDesk::ask($this->writer, $p, $key = $this->initiativeKey($p));
        $this->asksWho($this->approver, $this->writer, $to, ['do' => 'project_yes', 'key' => $key], fn () => Project::where('name', 'فتح فرع الجهراء')->count(), 0, 1);
    }

    /** بعد الرمز يعود إلى الصفحة التي كان فيها، فيقرأ ثم يعتمد */
    public function test_after_the_code_the_reader_is_back_on_the_page(): void
    {
        $p = $this->drafted();
        PlanDesk::submit($this->writer, $p);
        $page = route('strategy.show', $p->id);
        $to = (string) $this->actingAs($this->approver)->from($page)->post(route('strategy.act', $p->id), ['do' => 'approve', 'seen' => 'x'])->headers->get('Location');
        $this->assertSame(parse_url($page, PHP_URL_PATH), request()->create($to)->query('next'));
        $this->get($to)->assertOk();
    }
}
