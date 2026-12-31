<?php

namespace Tests\Feature\Fabric;

use App\Models\User;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\Reference;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Figures\Ordered;
use App\Support\Fabric\Lineage\FigureReference;
use App\Support\Fabric\Lineage\Lineage;
use App\Support\Fabric\Lineage\NobodySaysHowFar;
use App\Support\Fabric\Lineage\Story;
use App\Support\Fabric\Lineage\Trace;
use App\Support\Fabric\Lineage\Voice;
use App\Support\Money\Money;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * من الرقم إلى السجلّ الذي وراءه ومصدرِه ووقتِه (A-053).
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Trust/WhereAFigureComesFromTest.php. وما فيه عن التقارير
 * المحفوظة ومقارنتها بعد إعادة القراءة ليس في هذه الدفعة.
 */
class WhereAFigureComesFromTest extends TestCase
{
    use FabricWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
        $this->other->update(['name' => 'سوق مخترع']);
        $this->takeIn($this->shop, 'orders', [
            $this->sold('1', '2026-05-04', '10'), $this->sold('2', '2026-05-20', '7'), $this->sold('3', '2026-04-30', '100'),
            $this->sold('4', '2026-05-05', '50', ['state' => 'cancelled']), $this->sold('5', '2026-05-05', '50', ['state' => 'failed']), $this->sold('6', '2026-05-05', '50', ['is_test' => true]), $this->sold('7', '2026-05-05', '50'),
        ]);
        $this->takeIn($this->shop, 'orders', [$this->sold('2', '2026-05-20', '9', seen: '2026-05-21T08:00:00Z'), $this->gone('7', '2026-05-06T08:00:00Z')]);
    }

    /** @param array<string, mixed> $as */
    private function sold(string $key, string $day, string $total, array $as = [], ?string $seen = null): Row
    {
        return new Row($key, CarbonImmutable::parse($seen ?? "{$day}T12:00:00Z"), $as + ['number' => 'N' . $key, 'placed_at' => "{$day}T10:00:00Z", 'state' => 'completed', 'payment_state' => 'paid', 'total' => $total, 'currency' => 'KWD', 'customer' => $this->customer('a' . $key . '@mail.example')]);
    }

    private function trace(?User $reader = null, ?string $company = null, ?string $source = null, int $page = 1, int $size = 25): ?Trace
    {
        return $this->app->make(Lineage::class)->of(new FigureReference(Ordered::ID, $company ?? (string) $this->ours->id, $this->days('2026-05-01', '2026-05-31'), $source), $reader ?? $this->owner, $page, $size);
    }

    /** @return list<array{string, int, list<string>}> */
    private static function said(Trace $trace): array
    {
        return array_map(static fn (Voice $one): array => [$one->name, $one->facts, array_map(static fn (Money $its): string => (string) $its, $one->amounts)], $trace->figure->voices);
    }

    public function test_a_figure_leads_to_its_rule_its_sources_and_its_records(): void
    {
        $its = $this->trace();
        $this->assertSame([['متجر مخترع', 2, ['19.000 KWD']]], self::said($its));
        $this->assertStringContainsString('ولا يعني ذلك أنه فُوتر أو دُفع', $its->figure->figure->definition);
        $this->assertSame([2, 1], [$its->all, $its->pages]);
        $this->assertSame(['2', '1'], array_column($its->records, 'key'));
        $second = $its->records[0];
        $this->assertSame(['2026-05-20', '9.000', 'KWD', 'N2', 'completed', 2], [$second['day'], $this->amount($second['amount'], 3), $second['currency'], $second['number'], $second['state'], $second['states']]);
        $this->assertSame(['2026-05-21T08:00:00+00:00', '2026-06-02T06:00:00+00:00', 'invented', 1, 'incremental'], [$second['seen_at']->toIso8601String(), $second['taken_at']->startOfSecond()->toIso8601String(), $second['read_by'], $second['version'], $second['mode']]);
    }

    /** مصدران لا يُجمعان: لا شيء في الجواب يحمل مجموعهما. وعملتان في مصدرٍ مبلغان */
    public function test_each_source_is_told_alone_and_each_currency_too(): void
    {
        $this->takeIn($this->other, 'orders', [$this->sold('x', '2026-05-05', '3'), $this->sold('y', '2026-05-06', '40', ['currency' => 'USD']), $this->sold('1', '2026-05-07', '5')]);
        $its = $this->trace();
        $this->assertSame([['سوق مخترع', 3, ['8.000 KWD', '40.00 USD']], ['متجر مخترع', 2, ['19.000 KWD']]], self::said($its));
        $this->assertStringNotContainsString('27.000', (string) json_encode($its, JSON_UNESCAPED_UNICODE));
        $this->assertSame(5, $its->all);

        // والرقمُ نفسُه في متجرين سجلّان، وكلٌّ بمصدره
        $this->assertSame(['سوق مخترع'], array_column($this->trace(source: (string) $this->other->id)->figure->voices, 'name'));
        $this->assertSame(['1', 'y', 'x'], array_column($this->trace(source: (string) $this->other->id)->records, 'key'));
        $this->takeIn($this->other, 'orders', $this->sold('1', '2026-05-07', '6', seen: '2026-05-08T08:00:00Z'));
        $states = fn (string $source): int => array_column($this->trace(source: $source)->records, 'states', 'key')['1'];
        $this->assertSame([2, 1], [$states((string) $this->other->id), $states((string) $this->shop->id)], 'حالاتُ كلٍّ منهما وحدَه');
    }

    public function test_a_source_that_told_nothing_in_these_days_is_named_with_its_nought(): void
    {
        $this->takeIn($this->other, 'orders', $this->sold('x', '2026-03-05', '3'));
        $this->assertSame([['سوق مخترع', 0, []], ['متجر مخترع', 2, ['19.000 KWD']]], self::said($this->trace()));
        $this->assertNull($this->trace()->figure->voices[0]->takenAt);
    }

    /** لا أحدَ يقول إلى أين قُرئ فلا يُدّعى الكمال، ومن يقوله يُسأل عن مصادر هذه الشركة وحدها */
    public function test_how_far_a_source_was_read_is_told_by_whoever_reads_it_or_by_nobody(): void
    {
        // حيث لا أحدَ يقرأ. ومحرّكُ الموصلات يقول ما قرأه هو، واختبارُه في Feature/Connect/Runs
        $this->app->instance(TellsHowFarASourceGoes::class, new NobodySaysHowFar);
        $covered = $this->trace()->figure->voices[0]->covered;
        $this->assertSame([Covered::UNTOLD, null], [$covered->state, $covered->has(CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31'))]);

        $reads = new class implements TellsHowFarASourceGoes
        {
            /** @var list<array{string, list<string>, string}> */
            public array $asked = [];

            public function of(string $company, array $sources, string $dataset): array
            {
                $this->asked[] = [$company, $sources, $dataset];
                $day = static fn (string $on): CarbonImmutable => CarbonImmutable::parse($on);

                return array_fill_keys($sources, new Covered($sources[0], $dataset, Covered::HOLES, $day('2026-01-01'), $day('2026-06-01'), [['from' => $day('2026-05-10'), 'to' => $day('2026-05-12')]]));
            }
        };
        $this->app->instance(TellsHowFarASourceGoes::class, $reads);
        $covered = $this->trace()->figure->voices[0]->covered;
        $this->assertSame([[(string) $this->ours->id, [(string) $this->shop->id], 'orders']], $reads->asked);
        $this->assertSame([false, true, true, false], array_map(static fn (array $days): ?bool => $covered->has(CarbonImmutable::parse($days[0]), CarbonImmutable::parse($days[1])), [['2026-05-01', '2026-05-31'], ['2026-05-13', '2026-05-31'], ['2026-04-01', '2026-05-09'], ['2026-05-20', '2026-06-02']]));
    }

    public function test_its_records_come_in_pages_and_no_page_repeats_one(): void
    {
        $this->takeIn($this->other, 'orders', array_map(fn (int $nth): Row => $this->sold('p' . $nth, '2026-05-15', '1'), range(1, 7)));
        $seen = [];
        foreach ([1, 2, 3] as $page) $seen = [...$seen, ...array_column($this->trace(page: $page, size: 4)->records, 'record')];
        $this->assertCount(9, array_unique($seen));
        $this->assertSame([3, 9], [$this->trace(size: 4)->pages, $this->trace(size: 4)->all]);
        $this->assertSame([], $this->trace(page: 9, size: 4)->records);
    }

    public function test_whoever_may_not_read_the_figure_is_told_no_origin_and_no_company_reaches_another(): void
    {
        $this->takeIn($this->strange, 'orders', $this->sold('1', '2026-05-04', '1000'));
        [$ours, $theirs] = [(string) $this->ours->id, (string) $this->theirs->id];
        $mine = $this->reader(companies: [$this->ours]);
        $this->assertSame([['متجر مخترع', 2, ['19.000 KWD']]], self::said($this->trace($mine)));
        $this->assertNull($this->trace($mine, $theirs));
        $this->assertNull($this->trace($mine, $ours, (string) $this->strange->id), 'مصدرُ غيرنا ليس من مصادرنا');
        $this->assertNull($this->trace($this->reader(['tasks'], [$this->ours])));
        $this->assertNull($this->trace($this->reader(companies: [$this->ours], role: ['field_rules' => ['fin' => ['amount' => 'hide']]])), 'المبالغُ محجوبةٌ عنه');
        $this->assertNull($this->app->make(Lineage::class)->of(new FigureReference('stores.nothing_like_it', $ours, $this->days('2026-05-01', '2026-05-31')), $this->owner));
        CompanyFeatures::set($this->owner, FactScope::FEATURE, $ours, false, 'إيقاف');
        $this->assertNull($this->trace());
    }

    private function story(?User $reader = null, ?Reference $of = null, int $size = 25, int $page = 1): ?Story
    {
        return $this->app->make(Lineage::class)->story($of ?? Reference::toSource((string) $this->shop->id, 'orders', '2'), $reader ?? $this->owner, $page, $size);
    }

    /** ما كان وما صار، ومتى، ومن قرأه. ومن هو العميلُ لا يُقال، يُقال إنه تغيّر */
    public function test_a_record_tells_what_each_state_changed_and_never_who_it_is_about(): void
    {
        $this->takeIn($this->shop, 'orders', $this->sold('2', '2026-05-20', '9', ['customer' => $this->customer('someone@else.example'), 'state' => 'returned'], '2026-05-23T08:00:00Z'));
        $its = $this->story();
        $this->assertSame([[3, true], [2, false], [1, false]], array_map(static fn (object $one): array => [$one->revision, $one->holds], $its->states));
        $this->assertSame([['الحالة', 'مكتمل', 'مرتجع', false], ['العميل', null, null, true]], $this->changes($its->states[0]->differences));
        $this->assertSame([['الإجمالي', '7.000 د.ك', '9.000 د.ك', false]], $this->changes($its->states[1]->differences));
        $this->assertContains(['وقت الطلب', null, '2026-05-20 13:00', false], $this->changes($its->states[2]->differences));
        $this->assertStringNotContainsString(substr($this->customer('someone@else.example'), 0, 20), (string) json_encode($its));

        // والتغيّرُ في آخر الصفحة يُعرف ممّا بعدها
        $this->assertSame($this->changes($its->states[1]->differences), $this->changes($this->story(size: 1, page: 2)->states[0]->differences));
        $this->assertSame([3, 3], [$this->story(size: 1)->pages, $this->story(size: 1)->all]);
        $this->assertSame([], $this->story(of: Reference::toSource((string) $this->shop->id, 'orders', '7'))->states[0]->differences, 'ذهب، ولا يُقال إن حقولَه فرغت');
        $this->assertTrue($this->story(of: Reference::toSource((string) $this->shop->id, 'orders', '7'))->states[0]->isGone);
    }

    /** @param list<array{field: string, label: string, was: ?string, is: ?string, isHidden: bool}> $told @return list<array{string, ?string, ?string, bool}> */
    private function changes(array $told): array
    {
        return array_map(static fn (array $one): array => [$one['label'], $one['was'], $one['is'], $one['isHidden']], $told);
    }

    public function test_the_words_of_a_bank_are_in_no_story(): void
    {
        $this->takeIn($this->shop, 'movements', new Row('m', null, ['state' => 'booked', 'booked_on' => '2026-05-04', 'amount' => '-3', 'currency' => 'KWD', 'kind' => 'transfer', 'about' => 'راتب شهر مايو', 'other_side' => $this->customer('IBAN1')]));
        $its = $this->story(of: Reference::toSource((string) $this->shop->id, 'movements', 'm'));
        $this->assertContains(['نص البنك', null, null, true], $this->changes($its->states[0]->differences));
        $this->assertStringNotContainsString('راتب', (string) json_encode($its, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_story_of_a_record_stays_in_its_company_and_its_area(): void
    {
        $this->takeIn($this->strange, 'orders', $this->sold('2', '2026-05-04', '1000'));
        $strange = Reference::toSource((string) $this->strange->id, 'orders', '2');
        $this->assertNotNull($this->story());
        $this->assertNull($this->story($this->reader(companies: [$this->ours]), $strange));
        $this->assertNotNull($this->story($this->reader(companies: [$this->theirs]), $strange));
        $this->assertNull($this->story($this->reader(['tasks'], [$this->ours])));
        $this->assertNull($this->app->make(Lineage::class)->story($strange, null));
        $this->assertNull($this->story(of: Reference::toSource((string) $this->shop->id, 'orders', 'nothing')));
        $this->assertNull($this->story(of: Reference::toOdoo((string) $this->shop->id, 'orders', '2')));
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->assertNull($this->story());
    }
}
