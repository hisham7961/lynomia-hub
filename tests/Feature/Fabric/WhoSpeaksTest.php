<?php

namespace Tests\Feature\Fabric;

use App\Models\Company;
use App\Models\Connect\ConnectSource;
use App\Models\Fabric\FabricAuthority;
use App\Models\User;
use App\Support\Fabric\Authority\Authorities;
use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Authority\Speaks;
use App\Support\Fabric\Authority\WhatItWouldChange;
use App\Support\Fabric\Authority\WhichHolds;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Figures\Ordered;
use App\Support\Fabric\Lineage\FigureReference;
use App\Support\Fabric\Lineage\FigureTold;
use App\Support\Fabric\Lineage\Together;
use App\Support\Fabric\Lineage\Voice;
use App\Support\Money\Money;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * لكلِّ نوعٍ متكلمٌ يضعه المالك (A-051)، والبيعُ يُعدّ مرّةً واحدة (A-052، B-016).
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Trust/WhoIsBelievedTest.php و`Reconcile/OneSaleIsCountedOnceTest.php`.
 * وما فيه عن «المتكلم المعتاد» والشهر المغلق وموافقة ثانٍ ليس هنا: بلا قرارٍ لا يُجمع شيء، والمالكُ يقرّر وحدَه.
 */
class WhoSpeaksTest extends TestCase
{
    use FabricWorld;
    use ThingsOfTheWorld;

    private ConnectSource $market;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
        $this->market = $this->other;
        $this->shop->update(['given_at' => '2026-01-01 08:00:00', 'name' => 'المتجر']);
        $this->market->update(['given_at' => '2026-01-01 08:00:00', 'name' => 'السوق', 'kind' => 'marketplace']);
        $this->sold($this->shop, '1', '2026-05-04', '10');
        $this->sold($this->shop, '2', '2026-05-20', '7');
        $this->sold($this->market, 'm9', '2026-05-20', '30');
        // الطلبُ نفسُه عند الاثنين: المتجرُ يذكر رقمَه في السوق
        $this->sold($this->market, 'm1', '2026-05-04', '10');
    }

    /** @param array<string, mixed> $as */
    private function sold(ConnectSource $source, string $key, string $day, string $total, array $as = []): void
    {
        $this->sells($source, $key, ['placed_at' => "{$day}T09:00:00Z", 'total' => $total, ...$as], seen: "{$day}T10:00:00Z");
    }

    /** @param list<ConnectSource> $sources */
    private function decided(string $from, ?string $to, array $sources, ?Company $company = null, string $fact = Facts::ORDERED): FabricAuthority
    {
        $company = (string) ($company ?? $this->ours)->id;
        $ids = array_map(static fn (ConnectSource $one): string => (string) $one->id, $sources);
        $its = $this->app->make(WhatItWouldChange::class)->of($this->owner, $company, $fact, $from, $to, $ids);

        return $this->app->make(Authorities::class)->decide($this->owner, $company, $fact, $from, $to, $ids, 'المتجرُ أصلُ الطلب', $its['seen'], $its['compared']);
    }

    private function told(string $from = '2026-05-01', string $to = '2026-05-31', ?User $reader = null, ?Company $company = null): ?FigureTold
    {
        return $this->app->make(Ordered::class)->told(new FigureReference(Ordered::ID, (string) ($company ?? $this->ours)->id, $this->days($from, $to)), $reader ?? $this->owner);
    }

    /** @return array{string, int, int, list<string>} */
    private static function summed(?FigureTold $told): array
    {
        $its = $told->together;

        return [$its->state, $its->facts, $its->again, array_map(static fn (Money $one): string => (string) $one, $its->amounts)];
    }

    /** @return array<string, string> */
    private static function standings(FigureTold $told): array
    {
        return array_column(array_map(static fn (Voice $one): array => [$one->name, $one->standing], $told->voices), 1, 0);
    }

    /** @return list<string> */
    private static function records(FigureTold $told): array
    {
        $its = ($told->facts)(1, 50);
        self::assertCount($its['all'], $its['rows']);

        return array_column($its['rows'], 'key');
    }

    /** الأيّامُ لمن أخذها أخيراً، وما لم يذكره القرارُ يبقى كما كان */
    public function test_a_later_decision_takes_its_days_and_leaves_the_others(): void
    {
        $divided = static fn (array ...$decided): array => array_map(static fn (array $one): string => ($one['from'] ?? '…') . ' ' . ($one['to'] ?? '…') . ' ' . ($one['what'] ?? '-'),
            WhichHolds::divided(array_map(static fn (array $one): array => ['from' => $one[0], 'to' => $one[1], 'what' => $one[2]], $decided)));

        $this->assertSame(['… … -'], $divided());
        $this->assertSame(['… 2026-04-30 -', '2026-05-01 … a'], $divided(['2026-05-01', null, 'a']));
        $this->assertSame(['… 2026-04-30 -', '2026-05-01 2026-05-09 a', '2026-05-10 2026-05-20 b', '2026-05-21 … a'], $divided(['2026-05-01', null, 'a'], ['2026-05-10', '2026-05-20', 'b']));
        $this->assertSame(['… 2026-04-30 -', '2026-05-01 … b'], $divided(['2026-05-03', '2026-05-09', 'a'], ['2026-05-01', null, 'b']));
        // متلاصقان يقولان الشيءَ نفسَه واحد
        $this->assertSame(['… 2026-04-30 -', '2026-05-01 2026-05-31 a', '2026-06-01 … -'], $divided(['2026-05-01', '2026-05-15', 'a'], ['2026-05-16', '2026-05-31', 'a']));
        $this->assertSame(['… 2026-02-27 -', '2026-02-28 2026-03-01 a', '2026-03-02 … -'], $divided(['2026-02-28', '2026-03-01', 'a']));
    }

    /** بلا قرارٍ لا مجموع، ويبقى كلُّ مصدرٍ برقمه */
    public function test_until_the_owner_decides_nothing_is_summed_and_each_is_told_alone(): void
    {
        $told = $this->told();
        $this->assertSame([Together::NOBODY, 0, 0, []], self::summed($told));
        $this->assertStringContainsString('لم يُعتمد متكلم', (string) $told->together->why());
        $this->assertSame(['السوق' => Voice::ALONE, 'المتجر' => Voice::ALONE], self::standings($told));
        $this->assertSame([['40.000 KWD'], ['17.000 KWD']], array_map(static fn (Voice $one): array => array_map(strval(...), $one->amounts), $told->voices));
        $this->assertCount(4, self::records($told));
        // ومصدرٌ يُسأل عنه وحدَه لا مجموعَ له
        $alone = $this->app->make(Ordered::class)->told(new FigureReference(Ordered::ID, (string) $this->ours->id, $this->days('2026-05-01', '2026-05-31'), (string) $this->shop->id), $this->owner);
        $this->assertNull($alone->together);
        $this->assertSame(['2', '1'], self::records($alone));
    }

    public function test_the_approved_one_is_summed_and_the_others_stand_beside_by_name(): void
    {
        $this->decided('2026-05-01', null, [$this->shop]);
        $told = $this->told();
        $this->assertSame([Together::TOLD, 2, 0, ['17.000 KWD']], self::summed($told));
        $this->assertNull($told->together->why());
        $this->assertSame(['السوق' => Voice::BESIDE, 'المتجر' => Voice::SPEAKS], self::standings($told));
        $this->assertSame(['2', '1'], self::records($told));

        // يومٌ قبل القرار بلا متكلم: لا مجموعَ للأيّام كلِّها، ويُقال أيُّها
        $wider = $this->told('2026-04-20');
        $this->assertSame([Together::SOME_DAYS, 0, 0, []], self::summed($wider));
        $this->assertStringContainsString('من 2026-04-20 إلى 2026-04-30', (string) $wider->together->why());
        $this->assertSame(['السوق' => Voice::BESIDE, 'المتجر' => Voice::PARTLY], self::standings($wider));
        $this->assertCount(4, self::records($wider));
    }

    /** كلٌّ يُحسب بأيّامه: طلبُ السوق في أيّام المتجر لا يدخل، ولو كان السوقُ معتمداً بعدها */
    public function test_each_speaks_for_the_days_that_are_its_own(): void
    {
        $this->decided('2026-05-01', null, [$this->shop]);
        $this->decided('2026-05-15', '2026-05-31', [$this->market]);
        $told = $this->told();
        $this->assertSame([Together::TOLD, 2, 0, ['40.000 KWD']], self::summed($told));
        $this->assertSame(['m9', '1'], self::records($told));
        $this->assertSame(['السوق' => Voice::PARTLY, 'المتجر' => Voice::PARTLY], self::standings($told));
    }

    /** الأكيدُ مرّة، والمحتملُ اثنان حتى يؤكّده شخص */
    public function test_a_sale_that_two_approved_sources_tell_is_counted_once(): void
    {
        $this->decided('2026-05-01', null, [$this->shop, $this->market]);
        $this->assertSame([Together::TOLD, 4, 0, ['57.000 KWD']], self::summed($this->told()));

        // المتجرُ قال رقمَه في السوق: قاعدةٌ متيقّنة
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10', 'refs' => ['marketplace' => 'm1']], seen: '2026-05-05T10:00:00Z');
        $this->assertSame(2, $this->look($this->ours, 'order')->linked);
        $told = $this->told();
        $this->assertSame([Together::TOLD, 3, 1, ['47.000 KWD']], self::summed($told));
        $this->assertSame(['m9', '2', '1'], self::records($told));
        // وكلٌّ وحدَه يقول كلَّ ما عنده
        $this->assertSame([['40.000 KWD'], ['17.000 KWD']], array_map(static fn (Voice $one): array => array_map(strval(...), $one->amounts), $told->voices));

        // والأسبقُ في القرار هو من يُحسب قولُه
        $this->decided('2026-05-01', null, [$this->market, $this->shop]);
        $this->assertSame(['m9', '2', 'm1'], self::records($this->told()));
    }

    /** مبلغان مختلفان: سؤالٌ، ويُعدّان اثنين حتى يقول شخصٌ إنهما واحد */
    public function test_what_is_only_likely_is_two_until_somebody_says_it_is_one(): void
    {
        $this->decided('2026-05-01', null, [$this->shop, $this->market]);
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '11', 'refs' => ['marketplace' => 'm1']], seen: '2026-05-05T10:00:00Z');
        $this->look($this->ours, 'order');
        $question = $this->questions($this->ours)->sole();
        $this->assertSame([Together::TOLD, 4, 0, ['58.000 KWD']], self::summed($this->told()));
        $this->things()->link($question, $this->decides($question->fabric_entity_id));
        $this->assertSame([Together::TOLD, 3, 1, ['48.000 KWD']], self::summed($this->told()));
    }

    /** لا يُسقط طلباً قائماً نظيرٌ له أُلغي، أو كان تجربةً، أو ذهب، أو لا يتكلم مصدرُه في يومه */
    public function test_a_twin_that_does_not_count_takes_nothing_away(): void
    {
        $this->decided('2026-05-01', null, [$this->shop, $this->market]);
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10', 'refs' => ['marketplace' => 'm1']], seen: '2026-05-05T10:00:00Z');
        $this->look($this->ours, 'order');
        $this->assertSame(3, $this->told()->together->facts);

        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10', 'state' => 'cancelled', 'refs' => ['marketplace' => 'm1']], seen: '2026-05-06T10:00:00Z');
        $this->assertSame(['m9', '2', 'm1'], self::records($this->told()));
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10', 'is_test' => true, 'refs' => ['marketplace' => 'm1']], seen: '2026-05-07T10:00:00Z');
        $this->assertSame(['m9', '2', 'm1'], self::records($this->told()));
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10', 'is_test' => false, 'refs' => ['marketplace' => 'm1']], seen: '2026-05-08T10:00:00Z');
        $this->assertSame(['m9', '2', '1'], self::records($this->told()));
        $this->takeIn($this->shop, 'orders', $this->gone('1', '2026-05-09T10:00:00Z'));
        $this->assertSame(['m9', '2', 'm1'], self::records($this->told()));

        // والمتجرُ لا يتكلم في ذلك اليوم: طلبُ السوق وحدَه
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10', 'refs' => ['marketplace' => 'm1']], seen: '2026-05-10T10:00:00Z');
        $this->decided('2026-05-01', '2026-05-10', [$this->market]);
        $this->assertSame(['m9', '2', 'm1'], self::records($this->told()));
    }

    /** يومان مختلفان عند الاثنين: يُعدّ في يومِ من يُحسب قولُه، ولو كان خارج السؤال */
    public function test_a_sale_is_counted_on_the_day_of_the_one_that_is_heard(): void
    {
        $this->sold($this->shop, '8', '2026-05-31', '5', ['refs' => ['marketplace' => 'm8']]);
        $this->sold($this->market, 'm8', '2026-06-01', '5');
        $this->look($this->ours, 'order');
        $this->decided('2026-05-01', null, [$this->shop, $this->market]);
        $this->assertSame(['8'], self::records($this->told('2026-05-31', '2026-05-31')));
        $this->assertSame([], self::records($this->told('2026-06-01', '2026-06-01')));
        $this->assertSame([Together::TOLD, 0, 1, []], self::summed($this->told('2026-06-01', '2026-06-01')));
    }

    /** أُسند بعد القرار: يُذكر باسمه وأنه لم يُسأل عنه. وانتهى المعتمد: لا متكلمَ بعده حتى يُقرَّر */
    public function test_who_came_later_is_named_and_who_ended_leaves_nobody(): void
    {
        $this->decided('2026-05-01', null, [$this->shop]);
        $this->market->update(['given_at' => '2026-06-05 08:00:00']);
        $this->assertSame(['السوق' => true, 'المتجر' => false], array_column(array_map(static fn (Voice $one): array => [$one->name, $one->isLater], $this->told()->voices), 1, 0));

        $this->shop->update(['state' => ConnectSource::ENDED, 'ended_at' => '2026-05-10 12:00:00', 'live_key' => null]);
        $told = $this->told();
        $this->assertSame(Together::SOME_DAYS, $told->together->state);
        $this->assertSame([['2026-05-01', '2026-05-10', 1, false], ['2026-05-11', '2026-05-31', 0, true]], array_map(static fn (Speaks $one): array => [$one->from, $one->to, count($one->sources), $one->isOver], $told->together->parts));
        $this->assertSame(['1'], self::records($this->told('2026-05-01', '2026-05-10')));
        $this->assertSame('2026-05-10', $told->voices[1]->until);
        // ومن انتهى لا يُعتمد لما بعده
        $this->assertRefused('nothing_changes', fn () => $this->decided('2026-05-20', null, [$this->shop]));
        $this->decided('2026-05-11', null, [$this->market]);
        $this->assertSame(['m9', '1'], self::records($this->told()));
    }

    /** ما في أودو منها يُقال بجانبها ولا يُجمع معها */
    public function test_how_many_are_in_odoo_too_is_told_beside(): void
    {
        $books = $this->booksOf($this->ours);
        $this->booked($books, '1', '10', ['order_day' => '2026-05-04']);
        $this->look($this->ours, 'order');
        $this->decided('2026-05-01', null, [$this->shop]);
        $told = $this->told();
        $this->assertSame([0, 1], array_map(static fn (Voice $one): ?int => $one->booked, $told->voices));
        $this->assertSame([Together::TOLD, 2, 0, ['17.000 KWD']], self::summed($told));
        CompanyFeatures::set($this->owner, 'sources.odoo_mirror', (string) $this->ours->id, false, 'تجربة');
        $this->assertSame([null, null], array_map(static fn (Voice $one): ?int => $one->booked, $this->told()->voices));
    }

    // ── القرار ──

    public function test_the_owner_alone_decides_on_what_they_were_shown(): void
    {
        $ids = [(string) $this->shop->id];
        $company = (string) $this->ours->id;
        $authorities = $this->app->make(Authorities::class);
        $finance = $this->reader(['fin'], role: ['matrix' => ['fin' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]]]);
        $this->assertRefused('not_the_owner', fn () => $authorities->asked($finance, $company, Facts::ORDERED, '2026-05-01', null, $ids));
        foreach ([['is_unknown', 'margin', '2026-05-01', null, $ids], ['days_turned_round', Facts::ORDERED, '2026-05-10', '2026-05-01', $ids], ['days_turned_round', Facts::ORDERED, '2026-02-30', null, $ids], ['days_turned_round', Facts::ORDERED, 'أمس', null, $ids],
            ['no_such_source', Facts::ORDERED, '2026-05-01', null, [(string) $this->strange->id]], ['no_such_source', Facts::PAID, '2026-05-01', null, $ids], ['nothing_changes', Facts::ORDERED, '2026-05-01', null, []]] as [$why, $fact, $from, $to, $sources]) {
            $this->assertRefused($why, fn () => $authorities->asked($this->owner, $company, $fact, $from, $to, $sources));
        }

        $this->actingAs($this->owner);
        $its = $this->app->make(WhatItWouldChange::class)->of($this->owner, $company, Facts::ORDERED, '2026-05-01', null, $ids);
        $this->assertSame([Together::NOBODY, Together::TOLD, 2], [$its['before']->state, $its['after']->state, $its['after']->facts]);
        $this->assertSame(0, DB::table('fabric_authorities')->count());
        $this->assertRefused('without_a_reason', fn () => $authorities->decide($this->owner, $company, Facts::ORDERED, '2026-05-01', null, $ids, '  ', $its['seen']));
        $this->assertRefused('changed_meanwhile', fn () => $authorities->decide($this->owner, $company, Facts::ORDERED, '2026-05-02', null, $ids, 'سبب', $its['seen']));
        $made = $authorities->decide($this->owner, $company, Facts::ORDERED, '2026-05-01', null, $ids, 'سبب', $its['seen'], $its['compared']);
        $this->assertSame([1, 2, 'nobody'], [$made->version, $made->compared['after']['orders'], $made->compared['before']['state']]);
        // ما رآه أوّلاً لا يُقرَّر به ثانية
        $this->assertRefused('nothing_changes', fn () => $authorities->decide($this->owner, $company, Facts::ORDERED, '2026-05-01', null, $ids, 'سبب', $its['seen']));

        $audit = DB::table('audits')->where('action', Authorities::AUDIT_ACTION)->first();
        $this->assertSame([$company, (string) $this->owner->id], [(string) $audit->record_id, (string) $audit->user_id]);
        $after = json_decode($audit->after, true);
        $this->assertSame(['order_amount', 1, $ids], [$after['fact'], $after['version'], $after['sources']]);
        $this->assertSame([1], array_map(static fn (FabricAuthority $one): int => $one->version, $authorities->history($company, Facts::ORDERED)));
    }

    /** قرّر غيرُه بين ما رآه وما أرسله: يُردّ، ولا نسختان بالرقم نفسِه */
    public function test_a_decision_made_in_between_is_not_overwritten(): void
    {
        $company = (string) $this->ours->id;
        $would = $this->app->make(WhatItWouldChange::class);
        $its = $would->of($this->owner, $company, Facts::ORDERED, '2026-05-01', null, [(string) $this->shop->id]);
        $this->decided('2026-05-01', '2026-05-05', [$this->market]);
        $this->assertRefused('changed_meanwhile', fn () => $this->app->make(Authorities::class)->decide($this->owner, $company, Facts::ORDERED, '2026-05-01', null, [(string) $this->shop->id], 'سبب', $its['seen']));
        $this->assertSame(1, DB::table('fabric_authorities')->count());
        // وكذلك مصدرٌ أُسند بعد أن عُرض عليه
        $its = $would->of($this->owner, $company, Facts::ORDERED, '2026-05-01', null, [(string) $this->shop->id]);
        $this->sells($this->sourceOf($this->ours, 'third'), 't1');
        $this->assertRefused('changed_meanwhile', fn () => $this->app->make(Authorities::class)->decide($this->owner, $company, Facts::ORDERED, '2026-05-01', null, [(string) $this->shop->id], 'سبب', $its['seen']));

        // وقرارٌ سبق بعد أن قُورن ما عُرض (ثاني سؤالٍ عمّن يتكلم)، وقبل أن يأخذ هذا دورَه
        $its = $would->of($this->owner, $company, Facts::ORDERED, '2026-05-01', null, [(string) $this->shop->id]);
        $asked = 0;
        DB::listen(function (QueryExecuted $q) use (&$asked): void {
            if (str_contains($q->sql, 'connect_accounts') && ++$asked === 2) $this->decided('2026-05-06', '2026-05-07', [$this->market]);
        });
        $this->assertRefused('changed_meanwhile', fn () => $this->app->make(Authorities::class)->decide($this->owner, $company, Facts::ORDERED, '2026-05-01', null, [(string) $this->shop->id], 'سبب', $its['seen']));
        $this->assertGreaterThan(2, $asked);
        $this->assertSame([1, 2], DB::table('fabric_authorities')->where('company_id', $company)->orderBy('version')->pluck('version')->map('intval')->all());
    }

    /** شركةٌ لا تتكلم لأخرى، ومن لا يقرأ مبيعاتِها لا يُقال له من يتكلم فيها */
    public function test_one_company_never_speaks_for_another(): void
    {
        $this->sold($this->strange, '1', '2026-05-04', '99');
        $this->decided('2026-05-01', null, [$this->shop]);
        $this->assertSame(Together::NOBODY, $this->told(company: $this->theirs)->together->state);
        $this->decided('2026-05-01', null, [$this->strange], $this->theirs);
        $this->assertSame([Together::TOLD, 1, 0, ['99.000 KWD']], self::summed($this->told(company: $this->theirs)));
        $this->assertSame([Together::TOLD, 2, 0, ['17.000 KWD']], self::summed($this->told()));

        $stranger = $this->reader(['fin'], [$this->theirs]);
        $this->assertNull($this->told(reader: $stranger));
        $this->assertSame([(string) $this->theirs->id], Ordered::companies($stranger));
        $this->assertNull($this->told(reader: $this->reader(['tasks'])));
        $this->assertSame([], Ordered::companies($this->reader(['tasks'])));
        $this->assertNull($this->told(reader: $this->reader(['fin'], role: ['field_rules' => ['fin' => ['total' => 'hide']]])));
        $this->assertSame(2, $this->told(reader: $this->reader(['fin'], [$this->ours]))->together->facts);
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'تجربة');
        $this->assertNull($this->told());
        $this->assertRefused('not_the_owner', fn () => $this->decided('2026-05-01', null, [$this->market]));
    }
}
