<?php

namespace Tests\Feature\Reports;

use App\Models\Client;
use App\Models\Competitor;
use App\Models\Task;
use Tests\TestCase;

class CeoLinksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
    }

    /** @return array{0: string, 1: string} رابطُ الرقم تحت هذا الاسم وقيمتُه */
    private function figure(string $dt): array
    {
        $html = (string) $this->get(route('ceo'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<dt>' . $dt . '</dt><dd[^>]*><a href="([^"]+)">([^<]+)</a>~u', $html, $m));

        return [html_entity_decode($m[1]), $m[2]];
    }

    public function test_late_tasks_figure_opens_the_late_tasks(): void
    {
        Task::create(['title' => 'مهمّةٌ فات موعدُها', 'status' => 'جديدة', 'due' => now()->subDays(9)->toDateString()]);
        Task::create(['title' => 'مهمّةٌ منجزةٌ قديمة', 'status' => 'مكتملة', 'due' => now()->subDays(9)->toDateString()]);
        Task::create(['title' => 'مهمّةٌ في موعدها', 'status' => 'جديدة', 'due' => now()->addDays(9)->toDateString()]);
        [$url, $n] = $this->figure('مهام متأخرة');
        $this->assertSame('1', $n);
        $this->get($url)->assertOk()->assertSee('مهمّةٌ فات موعدُها')->assertDontSee('مهمّةٌ في موعدها');
    }

    public function test_open_tasks_figure_opens_only_open_tasks(): void
    {
        Task::create(['title' => 'مهمّةٌ جديدة', 'status' => 'جديدة']);
        Task::create(['title' => 'مهمّةٌ منجزةٌ قديمة', 'status' => 'مكتملة']);
        [$url, $n] = $this->figure('مهام مفتوحة');
        $this->assertSame('1', $n);
        $this->get($url)->assertOk()->assertDontSee('مهمّةٌ منجزةٌ قديمة');
    }

    public function test_lost_reason_outside_todays_options_opens_its_own_clients(): void
    {
        Client::create(['name' => 'خاسرٌ بسببٍ قديم', 'stage' => 'خسارة', 'value' => 90, 'lost_reason' => 'تأخر الرد']);
        Client::create(['name' => 'خاسرُ السعر', 'stage' => 'خسارة', 'value' => 10, 'lost_reason' => 'السعر']);
        $html = (string) $this->get(route('ceo'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<a href="([^"]+)">تأخر الرد</a><small>1</small>~u', $html, $m));
        // لا يُصفّى به، فلا يفتح كلَّ الخاسرين على أنهم هو
        $this->assertSame(route('sales.dashboard'), html_entity_decode($m[1]));
        $this->assertSame(1, preg_match('~<a href="([^"]+)">السعر</a><small>1</small>~u', $html, $m));
        $this->get(html_entity_decode($m[1]))->assertOk()->assertSee('خاسرُ السعر')->assertDontSee('خاسرٌ بسببٍ قديم');
    }

    public function test_competitor_since_deleted_does_not_open_404(): void
    {
        $c = Competitor::create(['name' => 'منافسٌ حُذف']);
        Client::create(['name' => 'خاسر', 'stage' => 'خسارة', 'value' => 90, 'lost_reason' => 'منافس', 'competitor_id' => $c->id]);
        $c->delete();
        $html = (string) $this->get(route('ceo'))->assertOk()->getContent();
        if (preg_match('~<a href="([^"]+)">منافسٌ حُذف</a>~u', $html, $m) === 1) $this->get(html_entity_decode($m[1]))->assertOk();
        else $this->assertTrue(true);
    }
}
