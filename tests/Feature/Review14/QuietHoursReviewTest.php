<?php

namespace Tests\Feature\Review14;

use App\Models\Approval;
use App\Models\HubNotification;
use App\Models\OutboxMessage;
use App\Models\PushToken;
use App\Models\Setting;
use App\Models\User;
use App\Support\Push\PushProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakePushProvider;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ١٤ — الهدوءُ والقنوات (D-046). كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح */
class QuietHoursReviewTest extends TestCase
{
    use MakesApprovals;

    private FakePushProvider $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->phone = new FakePushProvider();
        app()->instance(PushProvider::class, $this->phone);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        Setting::updateOrCreate(['key' => 'notify.quiet'], ['value' => ['on' => true, 'from' => 22, 'to' => 7]]);
        Cache::forget('settings:all');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function device(User $u): void
    {
        PushToken::create(['installation_id' => (string) Str::uuid(), 'user_id' => $u->id, 'platform' => 'ios', 'provider' => 'fcm',
            'token' => 'tok-' . $u->id, 'last_confirmed_at' => now()]);
    }

    /** طلبُ عملٍ كما يحفظه النموذجُ في الويب: صاحبُه في `created_by` وحدَه */
    private function fromTheForm(User $by): Approval
    {
        $this->actingAs($by)->post(route('m.store', 'approvals'), ['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'amount' => 1500,
            'reason' => 'الطابعةُ الحالية تعطّلت', 'approverId' => $this->owner->id])->assertSessionHasNoErrors();
        $a = Approval::query()->where('title', 'شراءُ طابعة')->orderBy('id')->firstOrFail();
        $this->assertSame([null, (string) $by->id], [$a->requested_by, (string) $a->created_by], 'المقدّمة: النموذجُ لا يكتب صاحبَ الطلب في requested_by');

        return $a;
    }

    public function test_خبر_انتهاء_مهلة_الطلب_لا_يبلغ_جوال_صاحبه_اذا_كتبه_من_النموذج_وصدر_في_الهدوء(): void
    {
        $this->hubSetting('approval.expire_days', '1');
        Carbon::setTestNow('2027-01-10 10:00:00');
        $by = $this->approver('writer@test.local', ['flags' => []]);
        $this->device($by);
        $a = $this->fromTheForm($by);

        // الجولةُ اليوميّة في السادسة، والهدوءُ إلى السابعة
        Carbon::setTestNow('2027-01-12 06:00:00');
        $this->artisan('hub:automation')->assertSuccessful();
        $this->assertSame('expired', $a->fresh()->closed_as);
        $n = HubNotification::where('user_id', $by->id)->where('kind', 'approval')->orderBy('id')->firstOrFail();
        $this->assertStringContainsString('انتهت مهلةُ طلبك', (string) $n->text);
        $this->assertCount(0, $this->phone->sent);

        Carbon::setTestNow('2027-01-12 07:02:00');
        $this->artisan('hub:outbox')->assertSuccessful();
        $m = OutboxMessage::where('notification_id', $n->id)->orderBy('id')->firstOrFail();
        $this->assertSame(['sent', null], [$m->state, $m->error], 'أُسقط خبرُ الانتهاء كأنّ الطلبَ كان ينتظر قرارَ صاحبه');
        $this->assertCount(1, $this->phone->sent);
    }

    public function test_دفع_مؤجل_يسقط_بحجة_حق_زال_عمن_لم_يكن_له_اصلا_والدفع_نفسه_يصله_والهدوء_مطفأ(): void
    {
        // موظفٌ يعدّل المهام ولا يفتح وحدةَ الموافقات، فيُبلَّغ بنتيجة طلبه المحميّ
        $by = $this->approver('worker@test.local', ['flags' => [], 'matrix' => ['tasks' => ['v' => 1, 'e' => 1], 'projects' => ['v' => 1]]]);
        $this->device($by);
        $tell = fn (string $id) => hub_notify($by->id, 'approval', 'اعتُمد ونُفّذ طلبك', 'approvals', $id);
        $done = $this->workRequest($by);
        $done->forceFill(['status' => 'معتمد', 'decided_at' => now(), 'decided_by' => $this->owner->id])->save();

        Carbon::setTestNow('2027-01-10 12:00:00');
        $tell((string) $done->id);
        $this->assertCount(1, $this->phone->sent, 'المقدّمة: نهاراً يصله الدفع');

        Carbon::setTestNow('2027-01-10 23:00:00');
        $tell((string) $done->id);
        Carbon::setTestNow('2027-01-11 07:02:00');
        $this->artisan('hub:outbox')->assertSuccessful();
        $m = OutboxMessage::where('channel', 'push')->orderBy('id')->firstOrFail();
        $this->assertSame(['sent', null], [$m->state, $m->error]);
        $this->assertCount(2, $this->phone->sent, 'ما يصله نهاراً يضيع ليلاً');
    }
}
