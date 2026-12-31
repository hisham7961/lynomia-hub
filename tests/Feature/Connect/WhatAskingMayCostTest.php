<?php

namespace Tests\Feature\Connect;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectBudget;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectSpending;
use App\Models\User;
use App\Support\Connect\Life\Budgets;
use App\Support\Connect\Life\Spending;
use App\Support\Connect\Manifest\Manifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\TestCase;

/**
 * سؤالٌ له كلفةٌ لا يُسأل إلا في حدود مبلغِ شهرٍ قاله شخصٌ ووافق عليه آخر.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Life/WhatAskingMayCostTest.php. كانت الموافقةُ هناك في محرّك
 * الموافقات، وهي هنا زرٌّ لغير من اقترح.
 */
class WhatAskingMayCostTest extends TestCase
{
    use LivesWithAnAccount;
    use RefreshDatabase;

    private ConnectAccount $account;

    private ConnectSource $source;

    private Manifest $costly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
        $this->costly = $this->aNewerVersion(static function (array $told): array {
            $told['datasets']['orders']['costs'] = ['each' => ['amount' => '0.01', 'currency' => 'USD'], 'en' => 'Each question costs a cent.', 'ar' => 'كل سؤال يكلّف سنتاً.'];

            return $told;
        });
        [$this->account, $this->source] = $this->shopThatIsRead(manifest: $this->costly);
        $this->provider($this->costly, folder: base_path('tests/Fixtures/connect/_shape/shape_shop'));
    }

    #[Test]
    public function without_a_sum_nothing_that_costs_is_asked_and_with_one_each_question_is_counted_before_it_leaves(): void
    {
        self::assertSame('costs_without_a_budget', $this->read());
        self::assertSame([], $this->sent);

        $waits = $this->propose('0.03');
        self::assertSame(['0.03', 'USD', ConnectBudget::PROPOSED], [self::amount($waits->amount, 2), $waits->currency, $waits->state]);
        self::assertSame('costs_without_a_budget', $this->read(), 'ما ينتظر ليس مبلغاً');
        $this->assertNotSo('sum_waits_already', fn () => $this->propose('0.05'));
        $this->assertNotSo('not_your_own', fn () => $this->decide($this->insider));
        $this->decide($this->owner);
        $this->assertNotSo('already_decided', fn () => $this->decide($this->owner, budget: $waits->id));

        self::assertNull($this->read());
        $spent = ConnectSpending::query()->sole();
        self::assertSame([2, '0.020000', 'USD'], [$spent->questions, self::amount($spent->amount), $spent->currency]);
        self::assertSame('0.02', self::amount((string) app(Spending::class)->spent($this->account, 'USD'), 2));

        // واحدٌ آخرُ يسع، والذي بعده لا. والشهرُ الذي يليه يبدأ من جديد
        self::assertSame('costs_used_up', $this->read());
        self::assertSame(3, ConnectSpending::query()->sole()->questions);
        $this->travelTo('2027-01-02 09:00:00');
        self::assertNull($this->read());
        self::assertSame([3, 2], ConnectSpending::query()->orderBy('month')->pluck('questions')->all());
    }

    /** ما يقرّره السطرُ وهو مقفولٌ يصدق على اثنين معاً: الثاني ينتظر سطرَ الأوّل فيجد المبلغَ نفد */
    #[Test]
    public function two_questions_at_the_same_moment_do_not_both_take_what_is_left_for_one(): void
    {
        $this->propose('0.01');
        $this->decide($this->owner);
        $costs = $this->costly->costsOf('orders');
        $spending = app(Spending::class);
        self::assertSame([null, null], [$spending->whyNot($this->account, $costs), $spending->whyNot($this->account, $costs)], 'قيل للاثنين إنّ فيه ما يكفي');
        DB::table('connect_spendings')->insert(['company_id' => $this->account->company_id, 'connect_account_id' => $this->account->id, 'month' => '2026-12-01', 'currency' => 'USD', 'questions' => 1, 'amount' => '0.01', 'created_at' => now(), 'updated_at' => now()]);
        self::assertSame('costs_used_up', $spending->count($this->account, $costs));
        self::assertSame(1, ConnectSpending::query()->sole()->questions);
    }

    #[Test]
    public function a_sum_ends_with_its_account_and_one_that_was_turned_down_never_held(): void
    {
        $this->propose('5.00');
        $this->decide($this->owner, isApproved: false);
        self::assertSame(ConnectBudget::REFUSED, ConnectBudget::query()->sole()->state);
        self::assertSame('costs_without_a_budget', $this->read());
        $this->propose('6.00');
        $this->decide($this->owner);
        // والجديدُ يُنهي الذي قبله
        $this->propose('6.50');
        $this->decide($this->owner);
        self::assertSame([ConnectBudget::REFUSED, ConnectBudget::ENDED, ConnectBudget::APPROVED], ConnectBudget::query()->orderBy('id')->pluck('state')->all());
        $this->moves()->disconnect($this->account, 'أُغلق المتجر', $this->lock($this->account), $this->owner);
        self::assertSame([ConnectBudget::REFUSED, ConnectBudget::ENDED, ConnectBudget::ENDED], ConnectBudget::query()->orderBy('id')->pluck('state')->all());
        $this->assertNotSo('account_is_over', fn () => $this->propose('7.00'));
    }

    #[Test]
    public function an_account_that_costs_nothing_has_no_sum_and_a_sum_is_an_amount(): void
    {
        [$free] = $this->connected($this->shape('shape_ads'), $this->ours);
        $this->assertNotSo('asking_is_free', fn () => app(Budgets::class)->propose($free, '5.00', 'احتياطاً', $this->insider));
        foreach (['0', '-1', '1.001', 'x', '', '1e5000', '99999999999'] as $wrong) $this->assertNotSo('sum_unfit', fn () => $this->propose($wrong));
        self::assertSame(0, ConnectBudget::query()->count());
    }

    /** عشرةُ أحرفٍ تُكتب أصفاراً بالملايين: تُردّ من شكلها قبل أن تُحسب */
    #[Test]
    public function a_sum_that_is_short_to_type_and_endless_to_write_is_refused_by_its_shape(): void
    {
        memory_reset_peak_usage();
        $was = memory_get_usage();
        foreach (['1e20000000', '+1E+20000000', '0.01e20000000'] as $wrong) $this->assertNotSo('sum_unfit', fn () => $this->propose($wrong));
        self::assertLessThan(10 * 1024 * 1024, memory_get_peak_usage() - $was);
    }

    private function propose(string $amount): ConnectBudget
    {
        return app(Budgets::class)->propose($this->account, $amount, 'بطلبات هذا المتجر يُقرَّر ما يُشترى', $this->insider);
    }

    private function decide(User $by, bool $isApproved = true, ?int $budget = null): ConnectAccount
    {
        return app(Budgets::class)->decide($this->account, $budget ?? ConnectBudget::query()->where('state', ConnectBudget::PROPOSED)->sole()->id, $isApproved, $by);
    }

    /** لماذا لم تُقرأ الطلباتُ إلى آخرها، أو null */
    private function read(): ?string
    {
        $this->provider($this->costly, folder: base_path('tests/Fixtures/connect/_shape/shape_shop'));

        return $this->readOut($this->source, 'orders')['refused']?->detail;
    }
}
