<?php

namespace Tests\Feature\Fabric;

use App\Models\User;
use App\Support\Fabric\Contracts\Reference;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\History\Changes;
use App\Support\Fabric\History\Course;
use App\Support\Fabric\History\Step;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * ما كان عليه السعرُ أو الميزانيةُ أو الحالةُ في يوم، ومن يرى ذلك.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Fabric/WhatStoodThenAndWhoseItIsTest.php. ورفضُ القاعدة
 * لصفٍّ يخلط شركتين (مشغّلاتٌ هناك) مكانَه هنا `FabricWritesTest`: لا كاتبَ غيرُ الإدخال، ولا سؤالَ بلا شركة.
 */
class WhatStoodThenAndWhoseItIsTest extends TestCase
{
    use FabricWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-20 09:00:00');
        $this->openTheFabric();
    }

    private function budget(string $day, string $amount, string $state = 'on', string $time = '08:00:00'): Row
    {
        return new Row('c1', CarbonImmutable::parse("{$day}T{$time}Z"), ['level' => 'campaign', 'state' => $state, 'budget_day' => $amount, 'currency' => 'KWD']);
    }

    private function course(string $from, string $to, ?User $reader = null): Course
    {
        return Changes::of(Reference::toSource((string) $this->shop->id, 'campaigns', 'c1'), 'budget_day', $this->days($from, $to), $reader ?? $this->owner);
    }

    public function test_how_a_budget_went_is_told_in_the_order_it_happened_whatever_came_first(): void
    {
        // تغييرُ السابع عُرف آخراً
        $this->takeIn($this->shop, 'campaigns', [$this->budget('2026-03-01', '10'), $this->budget('2026-03-12', '30'), $this->budget('2026-03-14', '30', 'paused')]);
        $this->takeIn($this->shop, 'campaigns', $this->budget('2026-03-07', '20'));
        $this->takeIn($this->shop, 'campaigns', $this->gone('c1', '2026-03-16T08:00:00Z'));

        $course = $this->course('2026-03-05', '2026-03-18');
        $this->assertSame('10', $course->atStart?->value);
        $this->assertSame([['2026-03-07', '20', false], ['2026-03-12', '30', false], ['2026-03-16', null, true]], array_map(static fn (Step $step): array => [$step->at->toDateString(), $step->value, $step->isGone], $course->steps));
        $this->assertSame(['10', '20', '30'], array_map(static fn (string $day): string => $course->on(CarbonImmutable::parse($day . 'T12:00:00Z'))->value, ['2026-03-06', '2026-03-07', '2026-03-15']));
        $this->assertTrue($course->hasChanged());

        // قبل أوّلِه لا يعرف أحد، وليس ذلك صفراً
        $early = $this->course('2026-02-01', '2026-02-20');
        $this->assertSame([null, [], null], [$early->atStart, $early->steps, $early->on(CarbonImmutable::parse('2026-02-10'))]);
        $this->assertFalse($this->course('2026-03-01', '2026-03-05')->hasChanged(), 'أن يُرى أوّلَ مرّةٍ ليس تغيّراً');
    }

    /** اليومُ يومُ الشركة: تغييرٌ في العاشرة ليلاً بتوقيت غرينتش وقع في الغد عندها */
    public function test_a_day_begins_where_the_company_is(): void
    {
        $this->takeIn($this->shop, 'campaigns', [$this->budget('2026-03-01', '10'), $this->budget('2026-03-07', '20', time: '22:00:00')]);
        $this->assertSame([], $this->course('2026-03-05', '2026-03-07')->steps);
        $this->assertSame(['20'], array_column($this->course('2026-03-08', '2026-03-08')->steps, 'value'));
    }

    public function test_of_two_states_of_one_moment_the_one_that_was_believed_counts(): void
    {
        $this->takeIn($this->shop, 'campaigns', [$this->budget('2026-03-01', '10'), $this->budget('2026-03-07', '20')]);
        $this->takeIn($this->shop, 'campaigns', $this->budget('2026-03-07', '25'));
        $this->assertSame(['25'], array_column($this->course('2026-03-05', '2026-03-10')->steps, 'value'));
    }

    public function test_how_a_person_or_the_text_of_a_bank_went_is_not_told(): void
    {
        foreach ([['orders', 'customer'], ['movements', 'about'], ['orders', 'nothing_like_it']] as [$dataset, $field]) {
            try {
                Changes::of(Reference::toSource((string) $this->shop->id, $dataset, '1'), $field, $this->days('2026-03-01', '2026-03-02'), $this->owner);
                $this->fail("قيل {$field}");
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertNull(Reference::toOdoo((string) $this->shop->id, 'order', '1')->source());
        $this->expectException(InvalidArgumentException::class);
        new Reference('order', 'elsewhere:' . $this->shop->id, '1');
    }

    /** في شركته وحدها، وبحقّ المجال، والقدرةُ مفعَّلة، أيّاً كان ما يُسأل عنه */
    public function test_facts_and_states_are_read_inside_the_companies_of_the_reader_whatever_is_asked_for(): void
    {
        foreach ([$this->shop, $this->strange] as $source) {
            $this->takeIn($source, 'orders', $this->order());
            $this->takeIn($source, 'campaigns', [$this->budget('2026-03-01', '10'), $this->budget('2026-03-07', '20')]);
        }
        $both = [(string) $this->ours->id, (string) $this->theirs->id];
        $asked = fn (?User $reader): array => [
            FactScope::query('orders', $reader, $both)->orderBy('company_id')->pluck('company_id')->all(),
            count(Changes::of(Reference::toSource((string) $this->strange->id, 'campaigns', 'c1'), 'budget_day', $this->days('2026-03-05', '2026-03-10'), $reader)->steps),
        ];
        $marketing = ['fin', 'social', 'posts'];
        $this->assertSame([[$both[0]], 0], $asked($this->reader($marketing, [$this->ours])));
        $this->assertSame([[$both[1]], 1], $asked($this->reader($marketing, [$this->theirs])));
        $this->assertSame([[$both[1]], 0], $asked($this->reader(['fin'], [$this->theirs])), 'الحملاتُ بحقّ التسويق');
        $this->assertSame([[], 0], $asked($this->reader(['tasks'], [$this->theirs])));
        $this->assertSame([[], 0], $asked(null), 'بلا أحدٍ لا شيء');

        $of = Reference::toSource((string) $this->strange->id, 'campaigns', 'c1');
        $this->assertCount(1, Changes::forCompany($of, 'budget_day', $this->days('2026-03-05', '2026-03-10'), $both[1])->steps);
        $this->assertCount(0, Changes::forCompany($of, 'budget_day', $this->days('2026-03-05', '2026-03-10'), $both[0])->steps);
        CompanyFeatures::set($this->owner, FactScope::FEATURE, $both[1], false, 'إيقاف');
        $this->assertSame([[$both[0]], 0], $asked($this->owner));
        $this->assertCount(0, Changes::forCompany($of, 'budget_day', $this->days('2026-03-05', '2026-03-10'), $both[1])->steps);
    }

    public function test_a_look_leaves_out_what_is_gone_and_what_was_only_tried(): void
    {
        $this->takeIn($this->shop, 'orders', [
            $this->order('1'), $this->order('2', values: ['is_test' => true]), $this->order('3', values: ['is_test' => false, 'placed_at' => '2026-04-01T09:00:00Z']), $this->order('4'), $this->gone('4', '2026-03-05T09:00:00Z'),
        ], Taking::FULL);
        $this->assertSame(['1', '3'], FactScope::query('orders', $this->owner)->orderBy('key')->pluck('key')->all());
        $this->assertSame(['1', '3'], FactScope::forCompany('orders', (string) $this->ours->id)->orderBy('key')->pluck('key')->all());
    }

    public function test_what_has_no_day_of_its_own_counts_for_the_one_it_was_last_told_on(): void
    {
        $offer = static fn (string $seen): Row => new Row('l', CarbonImmutable::parse($seen), ['product_key' => 'x', 'state' => 'live', 'price' => '5']);
        $this->takeIn($this->shop, 'listings', $offer('2026-03-01T10:00:00Z'));
        $this->assertTaken(['same' => 1], $this->takeIn($this->shop, 'listings', $offer('2026-03-09T10:00:00Z')));
        $this->assertSame('2026-03-09', $this->fact($this->shop, 'listings', 'l')->on_day);

        // ذهب فيُعدّ لآخر يومٍ كان فيه؛ وما وقع في يومٍ يبقى عليه
        $this->takeIn($this->shop, 'listings', $this->gone('l', '2026-03-10T08:00:00Z'));
        $this->takeIn($this->shop, 'orders', [$this->order('1', '2026-03-02T10:00:00Z'), $this->order('1', '2026-03-09T10:00:00Z')]);
        $this->assertSame(['2026-03-09', '2026-03-02'], [$this->fact($this->shop, 'listings', 'l')->on_day, $this->fact($this->shop, 'orders', '1')->on_day]);
    }

    public function test_what_follows_a_trial_is_no_money_either(): void
    {
        $charge = static fn (string $key, array $of): Row => new Row($key, null, ['state' => 'captured', 'amount' => '100', 'made_at' => '2026-03-02T09:00:00Z', ...$of]);
        $back = static fn (string $key, array $of): Row => new Row($key, null, ['state' => 'done', 'amount' => '100', 'made_at' => '2026-03-02T09:00:00Z', ...$of]);
        $this->takeIn($this->shop, 'orders', $this->order('o', values: ['is_test' => true]));
        // الدفعةُ التي سكت مصدرُها تتبع طلبَها، وما قال عن نفسه إنه ليس تجربةً فقولُه يكفي
        $this->takeIn($this->shop, 'charges', [$charge('c', ['is_test' => true]), $charge('of a trial', ['order_key' => 'o']), $charge('real', ['order_key' => 'o', 'is_test' => false])]);
        $this->takeIn($this->shop, 'refunds', [$back('a', ['charge_key' => 'c']), $back('b', ['order_key' => 'o']), $back('d', ['charge_key' => 'not known']), $back('e', [])]);
        // والرقمُ نفسُه في متجرٍ آخرَ دفعةٌ أخرى
        $this->takeIn($this->other, 'refunds', $back('f', ['charge_key' => 'c']));

        $this->assertSame(['real'], FactScope::query('charges', $this->owner)->pluck('key')->all());
        $this->assertSame(['d', 'e', 'f'], FactScope::query('refunds', $this->owner)->orderBy('key')->pluck('key')->all());
    }
}
