<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Models\HubNotification;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Reconcile\ByHand;
use App\Support\Fabric\Reconcile\Reconciling;
use App\Support\Fabric\Reconcile\ReviewWatch;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** ما ينتظر قراراً يُقال لمن يقرّر: مرّةً واحدة، ولمن يرى شيئاً منه وحده، ويُغلق حين لا يبقى ما ينتظر */
class TheReviewIsToldTest extends TestCase
{
    use FabricWorld, MoneyOnItsWay, RefreshDatabase, ThingsOfTheWorld;

    private const DECIDES = ['fin' => ['v' => 1, 'e' => 1, 'fieldsec' => 1], 'banks' => ['v' => 1, 'fieldsec' => 1]];

    private ConnectSource $gate;

    private ConnectSource $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
        $this->allWasRead();
    }

    /** تحويلٌ لم يصل كلُّه: لا يراه إلا من يرى البنك */
    private function aPayoutThatIsShort(string $key = 'po-1', string $day = '2026-05-14'): void
    {
        $this->paidOut($this->gate, $key, '294.750', $day, [], ['reference' => "PAY{$key}", 'expected_on' => $day]);
        $this->moves($this->bank, "m-{$key}", $day, '291.250', ['reference' => "PAY{$key}", 'about' => 'تحويل من نور المخترعة']);
        $this->reconciled($day, $day);
    }

    private function alert(): ?object
    {
        return DB::table('alert_instances')->where('dedup_key', ReviewWatch::key((string) $this->ours->id))->first();
    }

    private function told(User $u): int
    {
        return HubNotification::query()->where('user_id', $u->id)->where('kind', 'alert')->count();
    }

    public function test_who_decides_and_sees_something_is_told_once_and_the_words_say_no_amount(): void
    {
        $this->aPayoutThatIsShort();
        $decides = $this->reader(companies: [$this->ours], role: ['matrix' => self::DECIDES]);
        $nobody = [
            'يقرأ ولا يقرّر' => $this->reader(['fin', 'banks'], [$this->ours]),
            'يقرّر ولا يرى البنك' => $this->reader(companies: [$this->ours], role: ['matrix' => ['fin' => ['v' => 1, 'e' => 1, 'fieldsec' => 1]]]),
            'شركةٌ أخرى' => $this->reader(companies: [$this->theirs], role: ['matrix' => self::DECIDES]),
            'بلا الماليّة' => $this->reader(['tasks'], [$this->ours]),
            'موقوف' => tap($this->reader(companies: [$this->ours], role: ['matrix' => self::DECIDES]))->update(['status' => 'موقوف']),
        ];
        $this->assertSame(1, ReviewWatch::tell());
        ReviewWatch::tell();
        $this->artisan('hub:fabric-reconcile', ['--new' => true])->assertExitCode(0);
        $this->assertSame([1, 1], [$this->told($this->owner), $this->told($decides)]);
        foreach ($nobody as $who => $u) $this->assertSame(0, $this->told($u), $who);

        $a = $this->alert();
        $this->assertSame([ReviewWatch::DOMAIN, 'fin', (string) $this->ours->id, 'triggered'], [$a->domain, $a->module, $a->company_id, $a->status]);
        foreach (['294', '291', '3.5', 'نور', 'PAY'] as $never) $this->assertStringNotContainsString($never, $a->title . $a->body . HubNotification::query()->where('kind', 'alert')->pluck('text')->implode(' '));
        $this->assertSame(1, DB::table('alert_instances')->where('domain', ReviewWatch::DOMAIN)->count(), 'لا شيء عند الشركة الأخرى');
    }

    /** الإشعارُ يفتح الشاشةَ على شركته، ومن سُحب حقُّه لا يقرؤه بعدها */
    public function test_the_notice_opens_the_screen_and_is_hidden_when_the_right_is_gone(): void
    {
        $this->aPayoutThatIsShort();
        $decides = $this->reader(companies: [$this->ours], role: ['matrix' => self::DECIDES]);
        ReviewWatch::tell();
        $note = HubNotification::query()->where('user_id', $decides->id)->where('kind', 'alert')->sole();
        $this->assertSame(['name' => 'source_review', 'params' => ['company' => (string) $this->ours->id]], NotificationLink::screen($note));
        $this->actingAs($decides)->get(NotificationLink::webUrl($note))->assertOk()->assertSee('ما لا يتفق');
        $this->assertFalse(NotificationLink::withheld($decides, $note));
        $this->assertSame(1, AlertFindings::visible(DB::table('alert_instances'), $decides)->where('domain', ReviewWatch::DOMAIN)->count());

        $decides->role->update(['matrix' => ['tasks' => ['v' => 1]]]);
        $after = User::query()->findOrFail($decides->id);
        $this->assertTrue(NotificationLink::withheld($after, $note));
        $this->assertSame(0, AlertFindings::visible(DB::table('alert_instances'), $after)->where('domain', ReviewWatch::DOMAIN)->count());
        // ومن لا يرى الشركة، ومن أُطفئت القدرةُ لشركته
        $this->assertTrue(NotificationLink::withheld($this->reader(companies: [$this->theirs], role: ['matrix' => self::DECIDES]), $note));
        $again = $this->reader(companies: [$this->ours], role: ['matrix' => self::DECIDES]);
        $this->assertFalse(NotificationLink::withheld($again, $note));
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->assertTrue(NotificationLink::withheld($again, $note));
    }

    public function test_the_alert_is_closed_by_the_decision_itself_and_opens_again_quietly_the_same_day(): void
    {
        $this->aPayoutThatIsShort();
        ReviewWatch::tell();
        $case = $this->caseOf('payout_bank', 'po-1');
        $this->actingAs($this->owner)->post(route('sourcereview.accept', $case->id), ['seen' => ByHand::seen($case), 'why' => 'رسم البنك'])->assertSessionHas('ok');
        $this->assertSame('resolved', $this->alert()->status);

        // جدّ غيرُه في اليوم نفسه: يُفتح ولا يُقال ثانية
        $this->travelTo('2026-05-25 15:00:00');
        $this->aPayoutThatIsShort('po-2', '2026-05-15');
        ReviewWatch::tell();
        $this->assertSame(['triggered', 1], [$this->alert()->status, $this->told($this->owner)]);
    }

    /** ما بقي أسبوعاً لا يُعاد قولُه وحدَه، وما جدّ فوقه يُعاد به */
    public function test_after_a_week_it_is_told_again_only_when_something_new_waits(): void
    {
        $this->aPayoutThatIsShort();
        ReviewWatch::tell();
        $this->travelTo('2026-06-03 09:00:00');
        ReviewWatch::tell();
        $this->assertSame(1, $this->told($this->owner));
        $this->allWasRead();
        $this->aPayoutThatIsShort('po-2', '2026-06-01');
        ReviewWatch::tell();
        $this->assertSame([2, 'triggered', 2], [$this->told($this->owner), $this->alert()->status, (int) $this->alert()->episode]);
        ReviewWatch::tell();
        $this->assertSame(2, $this->told($this->owner));
    }

    /** ما لا يُحكم عليه بعدُ لا ينتظر أحداً، وسؤالُ ربطٍ وحدَه ينتظر */
    public function test_what_cannot_be_judged_yet_tells_nobody_and_an_open_question_does(): void
    {
        // حُجز المبلغُ ولم يُقبض، ولا يُعرف بعدُ كم يأخذ هذا المتجرُ عادةً
        $this->ordered($this->shop, '1001', '40', '2026-05-20', ['payment_state' => 'authorised']);
        $this->charged($this->gate, 'p-1', '2026-05-20', '40', ['order_number' => '1001', 'state' => 'authorised', 'captured' => '0']);
        $this->reconciled('2026-05-20', '2026-05-20');
        $this->assertSame(['order_payment 1001 | 40 - none | open: not_enough_evidence'], $this->cases());
        $this->assertSame([0, null], [ReviewWatch::tell(), $this->alert()]);

        $this->offers($this->shop, 'p-1', ['name' => 'عسل سدر طبيعي ٢٥٠ جم', 'sku' => 'W-1']);
        $this->offers($this->other, 'q-1', ['name' => 'عسل سدر طبيعي ٢٥٠ جم', 'sku' => 'Q-9']);
        $this->look($this->ours, 'product');
        $this->assertCount(1, $this->questions($this->ours));
        $this->assertSame([1, 1], [ReviewWatch::tell(), $this->told($this->owner)]);
    }

    public function test_the_hour_runs_until_what_was_told_is_closed_even_when_the_company_is_turned_off(): void
    {
        $job = collect($this->app->make(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'hub:fabric-reconcile --new'));
        $runs = fn (): bool => $job->filtersPass($this->app);
        $this->assertFalse($runs());
        $this->aPayoutThatIsShort();
        ReviewWatch::tell();
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->assertSame([[], true], [Reconciling::due(), $runs()]);
        $this->artisan('hub:fabric-reconcile', ['--new' => true])->assertExitCode(0);
        $this->assertSame(['resolved', false], [$this->alert()->status, $runs()]);
    }

    /** عطلُ التنبيه لا يُسقط المطابقة، ويُقال في نبضها */
    public function test_a_failing_alert_does_not_lose_what_was_reconciled(): void
    {
        $this->paidOut($this->gate, 'po-1', '294', '2026-05-24', [], ['expected_on' => '2026-05-24']);
        $this->moves($this->bank, 'm-1', '2026-05-24', '1');
        DB::listen(static function ($query): void {
            if (str_contains($query->sql, 'alert_instances')) throw new \RuntimeException('عطلٌ مصنوع');
        });
        $this->artisan('hub:fabric-reconcile', ['--new' => true])->assertExitCode(1);
        $this->assertNotSame([], $this->cases('payout_bank'));
    }
}
