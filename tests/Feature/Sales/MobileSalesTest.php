<?php

namespace Tests\Feature\Sales;

use App\Models\HubNotification;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Sales\SalesWatch;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** المسارُ نفسُه من الهاتف: الإشعارُ يفتح الأرقام، والقرارُ من هناك يعطي المهمّةَ نفسَها */
class MobileSalesTest extends TestCase
{
    use InteractsWithMobileAuth, MirrorFixture;

    private const B = '/api/mobile/v1/ops/sales';

    private const FULL = ['fin' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-15 08:10', config('app.timezone')));
        $this->bootMirror();
        CompanyFeatures::set($this->owner, SalesWatch::FEATURE, $this->co->id, true, 'تجربة');
        $this->product(11, 'كريم الشمس');
        $this->order('2026-08-01', [[11, '1000']]);
        $this->order('2026-09-01', [[11, '600']]);
    }

    private function as(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    private function body(array $x = []): array
    {
        return $x + ['company' => $this->co->id, 'metric' => 'sales.confirmed', 'from' => '2026-08-18', 'to' => '2026-09-14', 'compare' => 'previous'];
    }

    public function test_notification_opens_the_same_numbers_and_one_task_is_created(): void
    {
        $u = $this->reader([$this->co->id], self::FULL);
        SalesWatch::check($this->co->id);
        $h = $this->as($u);

        $n = $h->getJson('/api/mobile/v1/notifications')->assertOk()->json('data');
        $n = ($n['items'] ?? $n['notifications'] ?? $n)[0];
        $this->assertNull($n['target']);
        $this->assertSame('sales', $n['screen']['name']);
        $d = $h->getJson(self::B . '?' . http_build_query($n['screen']['params']))->assertOk()->json('data');
        $this->assertSame(['600.000', '1000.000', '-40.00', 'down'], [$d['answer']['current'], $d['answer']['previous'], $d['answer']['pct'], $d['answer']['direction']]);
        $this->assertArrayNotHasKey('source_link', $d['answer']);
        $this->assertTrue($d['followup']['proposed'] && $d['followup']['can_decide']);

        $key = ['Idempotency-Key' => 'k-1'];
        $h->postJson(self::B . '/followup', $this->body(), $key)->assertCreated()->assertJsonPath('data.task.id', Task::sole()->id);
        $h->postJson(self::B . '/followup', $this->body(), $key)->assertCreated();
        $h->postJson(self::B . '/followup', $this->body())->assertOk()->assertJsonPath('data.created', false);
        $this->assertSame(1, Task::count());
        $h->getJson(self::B . '?company=' . $this->co->id)->assertOk()->assertJsonPath('data.followup.task.open', true)->assertJsonPath('data.followup.can_decide', false);
    }

    public function test_reject_needs_a_reason_and_creates_nothing(): void
    {
        SalesWatch::check($this->co->id);
        $h = $this->as($this->reader([$this->co->id], self::FULL));
        $h->postJson(self::B . '/followup/reject', ['company' => $this->co->id])->assertStatus(422);
        $h->postJson(self::B . '/followup/reject', ['company' => $this->co->id, 'reason' => 'موسم'])->assertOk();
        $h->postJson(self::B . '/followup/reject', ['company' => $this->co->id, 'reason' => 'موسم'])->assertStatus(422);
        $this->assertSame(0, Task::count());
    }

    public function test_evidence_and_filters(): void
    {
        $h = $this->as($this->reader([$this->co->id]));
        $e = $h->getJson(self::B . '/evidence?' . http_build_query($this->body()))->assertOk()->json('data');
        $this->assertSame([1, '600.000', false], [$e['count'], str_replace(',', '', $e['total']), $e['customers_visible']]);
        $h->getJson(self::B . '/evidence?' . http_build_query($this->body(['from' => 'x'])))->assertNotFound();
        $h->getJson(self::B . '?period=custom&from=2026-13-40')->assertOk()->assertJsonPath('data.filters.company', $this->co->id)->assertJson(fn ($j) => $j->whereType('data.filter_error', 'string')->etc());
        $h->getJson(self::B . '?company[]=x&metric[]=y')->assertOk();
    }

    public function test_by_customer_is_offered_only_to_those_who_see_names(): void
    {
        $this->customer(7, 'صيدليةُ الواحة');
        $url = self::B . '?company=' . $this->co->id . '&by=customer';
        $blind = $this->as($this->reader([$this->co->id]))->getJson($url)->assertOk();
        $blind->assertJsonPath('data.filters.by', 'product');
        $this->assertStringNotContainsString('customer"', json_encode($blind->json('data.dimensions')));
        $this->assertStringNotContainsString('الواحة', self::text($blind));
        $this->as($this->reader([$this->co->id], ['fin' => ['v' => 1], 'clients' => ['v' => 1]]))->getJson($url)->assertOk()
            ->assertJsonPath('data.filters.by', 'customer')->assertJsonPath('data.answer.groups.0.label', 'صيدليةُ الواحة');
    }

    public function test_no_access_is_said_and_never_leaks(): void
    {
        $other = $this->company('شركة باء');
        $this->source($other, 'KWD', 2);
        SalesWatch::check($this->co->id);
        $stranger = $this->reader([$other->id], self::FULL);
        $h = $this->as($stranger);
        $h->getJson(self::B . '?company=' . $this->co->id)->assertNotFound();
        $h->postJson(self::B . '/followup', $this->body())->assertNotFound();
        $h->getJson(self::B . '/evidence?' . http_build_query($this->body()))->assertNotFound();
        $this->assertSame(0, HubNotification::where('user_id', $stranger->id)->count());

        $h = $this->as($this->reader([$this->co->id], ['tasks' => ['v' => 1, 'a' => 1]]));
        $h->getJson(self::B)->assertForbidden();
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.sales', false);
        $h = $this->as($this->reader([$this->co->id], ['fin' => ['v' => 1], 'tasks' => ['v' => 1]]));
        $h->postJson(self::B . '/followup', $this->body())->assertForbidden();
        $this->assertSame(0, Task::count());
    }

    public function test_task_creation_under_approval_rules_is_not_bypassed(): void
    {
        \App\Models\Setting::updateOrCreate(['key' => 'approval.rules'], ['value' => 'tasks:a']);
        \Illuminate\Support\Facades\Cache::forget('settings:all');
        SalesWatch::check($this->co->id);
        $h = $this->as($this->reader([$this->co->id], self::FULL));
        $h->getJson(self::B . '?company=' . $this->co->id)->assertOk()->assertJsonPath('data.followup.can_decide', false);
        $h->postJson(self::B . '/followup', $this->body())->assertForbidden();
        $this->assertSame(0, Task::count());
    }

    /** الجوابُ بحروفه: الجسمُ الخامُ يهرّب العربيةَ (`\u0635`) فلا يُبحث فيه عن اسم */
    private static function text(\Illuminate\Testing\TestResponse $r): string
    {
        return (string) json_encode($r->json(), JSON_UNESCAPED_UNICODE);
    }
}
