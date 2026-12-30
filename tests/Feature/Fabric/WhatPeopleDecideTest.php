<?php

namespace Tests\Feature\Fabric;

use App\Models\Fabric\FabricEntityChange;
use App\Models\Fabric\FabricEntityLink;
use App\Support\Fabric\Identity\Pair;
use App\Support\Fabric\Identity\Said;
use App\Support\Fabric\Identity\Sentences;
use App\Support\Fabric\Identity\Things;
use App\Support\Fabric\Keep\Forget;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * نعم ولا وفصلٌ وربطٌ باليد ورجوع: ما قرّره شخصٌ يقوم على كلِّ قاعدة، ولا يضيع منه شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Identity/WhatPeopleDecideTest.php. وما لم يُنقل منه:
 * «بل هو ذاك» (`linkInstead`): هنا يُرفض السؤالُ ثم يُربط الاثنان باليد.
 */
final class WhatPeopleDecideTest extends TestCase
{
    use FabricWorld, RefreshDatabase, ThingsOfTheWorld;

    private \App\Models\Connect\ConnectSource $third;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
        $this->openTheFabric();
        $this->third = $this->sourceOf($this->ours, 'third');
        $this->actingAs($this->owner);
    }

    public function test_what_a_person_refused_is_not_asked_again_until_one_of_the_two_says_something_else(): void
    {
        $question = $this->twoAlike();
        $this->things()->reject($question, $this->decides($question->fabric_entity_id));
        $this->assertSame(0, $this->look($this->ours, 'product')->asked);
        // سعرٌ آخرُ ليس صنفاً آخر
        $this->offers($this->other, 'q1', ['name' => 'Rose night creme', 'price' => '4'], '2026-03-03T10:00:00Z');
        $this->assertSame(0, $this->look($this->ours, 'product')->asked);

        $this->offers($this->other, 'q1', ['name' => 'Rose night cream', 'price' => '4'], '2026-03-04T10:00:00Z');
        $this->assertSame(1, $this->look($this->ours, 'product')->asked);
        $this->assertContains('refused_before', self::codes($this->questions($this->ours)->sole()->against));

        // ورمزٌ تساوى الآن يقينٌ عند القاعدة، ويبقى سؤالاً حيث قال أحدٌ «لا»
        $this->offers($this->shop, 'p1', ['name' => 'Rose night cream', 'sku' => 'RNC'], '2026-03-05T10:00:00Z');
        $this->offers($this->other, 'q1', ['name' => 'Rose night cream', 'sku' => 'RNC'], '2026-03-05T10:00:00Z');
        $this->look($this->ours, 'product');
        $this->assertSame('same_sku', $this->questions($this->ours)->sole()->rule);
        $this->assertNotSame($this->thingOf($this->ours, 'product', $this->shop, 'p:p1'), $this->thingOf($this->ours, 'product', $this->other, 'p:q1'));
    }

    public function test_in_a_chain_the_one_that_was_refused_stays_out_whatever_comes_later(): void
    {
        $fourth = $this->sourceOf($this->ours, 'fourth');
        $this->offers($this->shop, 'a', ['name' => 'Rose cream', 'sku' => 'RC-1']);
        $this->offers($this->other, 'b', ['name' => 'Rose cream', 'sku' => 'RC-1', 'barcode' => self::BAR_CODE]);
        $this->offers($this->third, 'c', ['name' => 'Rose creme', 'sku' => 'X-77']);
        $this->look($this->ours, 'product');
        $question = $this->questions($this->ours)->sole();
        $this->things()->reject($question, $this->decides($question->fabric_entity_id));

        // رابعٌ هو الثالثُ يقيناً وهو الثاني يقيناً لا يجمعهما
        $this->offers($fourth, 'd', ['name' => 'Something', 'sku' => 'X-77', 'barcode' => self::BAR_CODE]);
        $this->look($this->ours, 'product');
        [$a, $b, $c, $d] = [$this->thingOf($this->ours, 'product', $this->shop, 'p:a'), $this->thingOf($this->ours, 'product', $this->other, 'p:b'), $this->thingOf($this->ours, 'product', $this->third, 'p:c'), $this->thingOf($this->ours, 'product', $fourth, 'p:d')];
        $this->assertNotNull($a);
        $this->assertSame([$a, $a], [$b, $d]);
        $this->assertNotSame($a, $c);
        $this->assertSame(['refused_before'], self::codes($this->questions($this->ours)->sole()->against));
    }

    public function test_yes_brings_everything_of_the_other_along_and_taking_it_back_brings_back_what_was(): void
    {
        $this->offers($this->shop, 'p1', ['name' => 'Rose night cream', 'sku' => 'A-1']);
        $this->offers($this->other, 'q1', ['name' => 'Rose night creme', 'sku' => 'B-1']);
        $this->offers($this->third, 'r1', ['name' => 'Parcel 7', 'sku' => 'B-1']);
        $this->look($this->ours, 'product');
        $before = $this->hanging($this->ours, 'product');
        $question = $this->questions($this->ours)->sole();
        $asked = $question->only(['origin', 'key', 'rule', 'fabric_entity_id']);

        $change = $this->things()->link($question, $this->decides($question->fabric_entity_id, 'وُضعت العلبتان جنباً إلى جنب'));
        $this->assertCount(3, $this->hanging($this->ours, 'product'));
        $this->assertCount(1, array_unique($this->hanging($this->ours, 'product')));
        $this->assertCount(0, $this->questions($this->ours));
        $entry = DB::table('audits')->where('action', Things::AUDIT['link'])->sole();
        $this->assertSame((string) $this->ours->id, (string) $entry->record_id);
        $this->assertStringNotContainsString('جنب', (string) json_encode($entry, JSON_UNESCAPED_UNICODE), 'ما كُتب سبباً يبقى مع القرار');

        $this->things()->undo($change, $this->decides($change->fabric_entity_id, 'هما حجمان'));
        $now = $this->hanging($this->ours, 'product');
        foreach ($before as $ref => $thing) $this->assertSame($thing, $now[$ref], $ref);
        $this->assertSame($asked, $this->questions($this->ours)->sole()->only(array_keys($asked)), 'ويُسأل ثانية');
        $this->assertSame(0, $this->look($this->ours, 'product')->asked);
        $this->assertRefused('undone_already', fn () => $this->things()->undo($change->refresh(), $this->decides($change->fabric_entity_id)));
        $this->assertGreaterThan(count($now) + 1, DB::table('fabric_entity_links')->count(), 'ولا شيءَ مُحي');
    }

    /** مفتاحٌ لا يقوم على شيءٍ رُبط بقرار، ثم جاءت من طريقه قاعدة: يُرجَع عن القرار فيخرج هو وما جاء به */
    public function test_what_came_by_a_link_that_is_taken_back_leaves_with_it(): void
    {
        $question = $this->twoAlike();
        $change = $this->things()->link($question, $this->decides($question->fabric_entity_id));
        $came = $question->ref() === "source:{$this->other->id}|p:q1" ? [$this->other, 'q1', 'Rose night creme'] : [$this->shop, 'p1', 'Rose night cream'];
        $this->offers($came[0], $came[1], ['name' => $came[2], 'sku' => 'NEW-1'], '2026-03-04T10:00:00Z');
        $this->offers($this->third, 'z', ['name' => 'Something else', 'sku' => 'NEW-1']);
        $this->look($this->ours, 'product');
        $this->assertSame($change->fabric_entity_id, $this->thingOf($this->ours, 'product', $this->third, 'p:z'));

        $this->things()->undo($change, $this->decides($change->fabric_entity_id, 'ليسا واحداً'));
        foreach (['في الحال', 'وبعد الليل'] as $when) {
            $with = $this->thingOf($this->ours, 'product', $came[0], "p:{$came[1]}");
            $this->assertNotNull($with, $when);
            $this->assertNotSame($change->fabric_entity_id, $with, $when);
            $this->assertSame($with, $this->thingOf($this->ours, 'product', $this->third, 'p:z'), $when);
            $this->look($this->ours, 'product');
        }
    }

    public function test_what_was_split_stays_apart_against_the_rule_that_joined_it_and_comes_back_when_that_is_undone(): void
    {
        foreach ([$this->shop, $this->other] as $at => $store) $this->offers($store, "p{$at}", ['sku' => 'ABC', 'name' => 'Rose cream']);
        $this->look($this->ours, 'product');
        $before = $this->hanging($this->ours, 'product');
        $thing = array_values($before)[0];
        $link = $this->questions($this->ours, FabricEntityLink::LINKED)->last();
        $this->assertRefused('not_these_links', fn () => $this->things()->split($this->thing($thing), [], $this->decides($thing)));
        $this->assertRefused('not_these_links', fn () => $this->things()->split($this->thing($thing), [(int) $link->id, 999999], $this->decides($thing)));
        $change = $this->things()->split($this->thing($thing), [(int) $link->id], $this->decides($thing));

        $this->assertCount(2, array_unique($this->hanging($this->ours, 'product')));
        $this->look($this->ours, 'product');
        $this->assertCount(2, array_unique($this->hanging($this->ours, 'product')));
        $this->assertCount(0, $this->questions($this->ours));

        $this->things()->undo($change, $this->decides($thing));
        $this->assertSame($before, $this->hanging($this->ours, 'product'));
        $this->assertCount(0, $this->questions($this->ours, FabricEntityLink::REJECTED));
    }

    public function test_what_a_rule_joined_is_taken_back_for_good_and_a_later_decision_goes_first(): void
    {
        // شيئان قائمان: كلٌّ منهما رُبط بثالثٍ من أصلٍ آخر
        $books = $this->booksOf($this->ours);
        $this->article($books, 'Rose cream', 'A-1');
        $this->offers($this->shop, 'p1', ['name' => 'Rose cream', 'sku' => 'A-1']);
        $this->offers($this->other, 'q1', ['name' => 'Oak table', 'sku' => 'B-1']);
        $this->offers($this->third, 'r1', ['name' => 'Green tea', 'sku' => 'B-1']);
        $this->look($this->ours, 'product');
        $this->assertCount(2, array_unique($this->hanging($this->ours, 'product')));
        $this->offers($this->other, 'q1', ['name' => 'Oak table', 'sku' => 'B-1', 'barcode' => self::BAR_CODE], '2026-03-04T10:00:00Z');
        $this->offers($this->shop, 'p1', ['name' => 'Rose cream', 'sku' => 'A-1', 'barcode' => self::BAR_CODE], '2026-03-04T10:00:00Z');
        $this->assertSame(1, $this->look($this->ours, 'product')->joined);
        $byRule = FabricEntityChange::query()->sole();
        $this->assertNull($byRule->made_by);

        $keep = $byRule->fabric_entity_id;
        $q1 = fn (): int => (int) $this->questions($this->ours, FabricEntityLink::LINKED)->firstWhere('key', 'p:q1')->id;
        $split = $this->things()->split($this->thing($keep), [$q1()], $this->decides($keep));
        $this->assertRefused('decided_on_since', fn () => $this->things()->undo($byRule, $this->decides($keep)));
        $this->things()->undo($split, $this->decides($keep));
        // ما أمسكه الفصلُ عاد بأرقامٍ أخرى
        $this->assertRefused('decided_on_since', fn () => $this->things()->undo($byRule, $this->decides($keep)));
        $again = $this->things()->split($this->thing($keep), [$q1()], $this->decides($keep));
        $this->look($this->ours, 'product');
        $this->assertNotSame($this->thingOf($this->ours, 'product', $this->shop, 'p:p1'), $this->thingOf($this->ours, 'product', $this->other, 'p:q1'));
        $this->assertNotNull($again->other_entity_id);
    }

    public function test_a_joined_thing_brings_along_what_had_joined_it_and_leaves_with_it(): void
    {
        [$a, $b, $c] = [$this->said($this->shop, 'a'), $this->said($this->other, 'b'), $this->said($this->third, 'c')];
        $first = $this->things()->join((string) $this->ours->id, 'product', $b, $c, $this->owner, 'هما واحد');
        [$bThing, $cThing] = [$first->fabric_entity_id, $first->other_entity_id];
        $change = $this->things()->join((string) $this->ours->id, 'product', $a, $b, $this->owner, 'وهذا معهما');
        $this->assertCount(3, $this->hanging($this->ours, 'product'));
        $this->assertCount(1, array_unique($this->hanging($this->ours, 'product')));
        // الأقدمُ يبقى، ولو سُمّي ثانياً
        $this->assertSame($bThing, $change->fabric_entity_id);
        $this->things()->undo($change, $this->decides($change->fabric_entity_id));
        $this->assertSame([null, $bThing], [$this->thing($bThing)->joined_into_id, $this->thing($cThing)->joined_into_id]);
        $this->assertSame([$bThing, $bThing], [$this->thingOf($this->ours, 'product', $this->other, 'p:b'), $this->thingOf($this->ours, 'product', $this->third, 'p:c')]);
        $this->assertNotSame($bThing, $this->thingOf($this->ours, 'product', $this->shop, 'p:a'));
        $this->assertRefused('is_the_same', fn () => $this->things()->join((string) $this->ours->id, 'product', $b, $c, $this->owner, 'ثانية'));
        $this->assertRefused('without_a_reason', fn () => $this->things()->join((string) $this->ours->id, 'product', $a, $c, $this->owner, ' '));
    }

    public function test_what_a_person_linked_stays_when_a_code_changes_and_no_rule_undoes_it(): void
    {
        $this->offers($this->shop, 'a', ['sku' => 'AAA-1', 'name' => 'Rose cream']);
        $this->offers($this->other, 'b', ['sku' => 'BBB-2', 'name' => 'Oak table']);
        $this->things()->join((string) $this->ours->id, 'product', $this->said($this->shop, 'a'), $this->said($this->other, 'b'), $this->owner, 'رأيتهما');
        $this->offers($this->other, 'b', ['sku' => 'CCC-3', 'name' => 'Oak table'], '2026-03-04T10:00:00Z');
        $this->assertSame(0, $this->look($this->ours, 'product')->let);
        $this->assertCount(2, $this->hanging($this->ours, 'product'));
        $this->assertCount(1, array_unique($this->hanging($this->ours, 'product')));
    }

    public function test_several_are_answered_at_once_only_where_the_same_rule_found_the_same_and_nothing_speaks_against(): void
    {
        foreach ([['Rose night cream', 'Rose night creams'], ['Lemon hand soap', 'Lemon hand soaps'], ['Green tea body milk', 'Green tea body milks']] as $at => [$one, $two]) {
            $this->offers($this->shop, "p{$at}", ['name' => $one] + ($at === 2 ? ['sku' => 'GT-1'] : []));
            $this->offers($this->other, "q{$at}", ['name' => $two] + ($at === 2 ? ['sku' => 'GT-2'] : []));
        }
        $this->look($this->ours, 'product');
        $all = $this->questions($this->ours);
        $this->assertCount(3, $all);
        $read = fn ($some): array => $some->map(fn (FabricEntityLink $one): array => ['question' => $one, 'lock' => $this->thing($one->fabric_entity_id)->lock_version])->values()->all();
        $this->assertRefused('not_alike', fn () => $this->things()->several($read($all), true, 'كلُّها', $this->owner));
        $alike = $all->filter(static fn (FabricEntityLink $one): bool => $one->against === [] && $one->sureness === Pair::LIKELY);
        $this->assertCount(2, $alike);
        // واحدٌ منها تغيّر منذ قُرئ: لا يُجاب عن أيٍّ منها
        $stale = $read($alike);
        $stale[1]['lock']++;
        $this->assertRefused('changed_meanwhile', fn () => $this->things()->several($stale, true, 'أسماءٌ واحدة', $this->owner));
        $this->assertCount(3, $this->questions($this->ours));
        $this->assertCount(2, $this->things()->several($read($alike), true, 'أسماءٌ واحدة', $this->owner));
        $this->assertCount(1, $this->questions($this->ours));
    }

    public function test_who_read_an_older_state_and_who_gives_no_reason_decides_nothing(): void
    {
        $question = $this->twoAlike();
        $this->assertRefused('changed_meanwhile', fn () => $this->things()->link($question, $this->decides($question->fabric_entity_id, lock: 99)));
        $this->assertRefused('without_a_reason', fn () => $this->things()->link($question, $this->decides($question->fabric_entity_id, '  ')));
        $this->things()->link($question, $this->decides($question->fabric_entity_id));
        $this->assertRefused('answered_already', fn () => $this->things()->reject($question, $this->decides($question->fabric_entity_id)));
        $this->assertSame(1, FabricEntityChange::query()->count());
    }

    public function test_a_person_who_is_forgotten_is_found_by_no_link_and_not_in_odoo_either(): void
    {
        $books = $this->booksOf($this->ours);
        [$noor, $sami] = [$this->partner($books, 'نور المخترعة'), $this->partner($books, 'سامي المخترع')];
        foreach ([['1', 'noor@customer.example', $noor], ['2', 'noor@customer.example', $noor], ['3', 'sami@customer.example', $sami], ['4', 'sami@customer.example', $sami]] as [$key, $who, $partner]) {
            $this->sells($this->shop, "10{$key}", ['customer' => $this->customer($who)]);
            $this->booked($books, "10{$key}", '12.5', ['partner_odoo_id' => $partner]);
        }
        $this->look($this->ours, 'order');
        $this->look($this->ours, 'customer');
        $this->assertCount(4, $this->hanging($this->ours, 'customer'));
        $digest = $this->customer('noor@customer.example');
        $this->app->make(Forget::class)->person((string) $this->ours->id, 'email', 'noor@customer.example', $this->owner);

        $left = $this->hanging($this->ours, 'customer');
        $this->assertEqualsCanonicalizing(["source:{$this->shop->id}|" . $this->customer('sami@customer.example'), self::odoo($books) . "|{$sami}"], array_keys($left));
        $all = (string) json_encode(DB::table('fabric_entity_links')->where('kind', 'customer')->get());
        $this->assertStringNotContainsString($digest, $all);
        $this->assertStringNotContainsString("|{$noor}", $all);
        $this->assertSame(0, DB::table('fabric_entity_links')->where('kind', 'customer')->where('key', (string) $noor)->count());
        $this->look($this->ours, 'customer');
        $this->assertSame($left, $this->hanging($this->ours, 'customer'), 'ولا تعيده القواعد');
        // والطلبُ يبقى بمبلغه ومربوطاً بأمره
        $this->assertCount(8, $this->hanging($this->ours, 'order'));
    }

    public function test_every_code_a_rule_says_has_its_sentence(): void
    {
        preg_match_all("/'code' => '([a-z_]+)'|doubt\\([^)]*'([a-z_]+)'|otherwise\\('([a-z_]+)'/", file_get_contents(app_path('Support/Fabric/Identity/Rules.php')) . file_get_contents(app_path('Support/Fabric/Identity/Matcher.php')), $found);
        $said = array_unique(array_filter(array_merge($found[1], $found[2], $found[3])));
        $this->assertGreaterThan(8, count($said));
        $this->assertSame([], array_values(array_diff($said, Sentences::codes())));
        $this->assertSame([], array_values(array_diff(array_keys(\App\Support\Fabric\Identity\Rules::VERSIONS), array_keys(Sentences::RULES))));
    }

    private function said(\App\Models\Connect\ConnectSource $source, string $key): Said
    {
        return new Said("source:{$source->id}", "p:{$key}", $key);
    }

    /** صنفان في متجرين يتشابه اسماهما، والسؤالُ عنهما */
    private function twoAlike(): FabricEntityLink
    {
        $this->offers($this->shop, 'p1', ['name' => 'Rose night cream']);
        $this->offers($this->other, 'q1', ['name' => 'Rose night creme']);
        $this->look($this->ours, 'product');

        return $this->questions($this->ours)->sole();
    }
}
