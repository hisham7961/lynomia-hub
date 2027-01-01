<?php

namespace Tests\Feature\Research;

use App\Models\Strategy\Market;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Research\Limits\DayLimits;
use App\Support\Research\Rules\ReadingStop;
use App\Support\Research\Rules\Sites;
use App\Support\Research\Statistics\Countries;
use App\Support\Research\Statistics\OfficialNumbers;
use App\Support\Research\Statistics\WorldBank;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Feature\Strategy\MarketFixture;
use Tests\TestCase;

/** (C-053) الإحصاءُ الرسميّ: لا يُقرأ بلا إذنٍ بالموقع، ورقمُه كما نُشر بسنته ويوم قراءته، وما لا رقمَ له ليس صفراً */
class OfficialNumbersTest extends TestCase
{
    use MarketFixture;

    private Market $m;

    /** رمزُ المؤشّر ⇒ جوابٌ أو نصٌّ خام @var array<string, mixed> */
    private array $office = [];

    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMarket();
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2027-03-01 10:00:00');
        $this->feature(OfficialNumbers::FEATURE);
        $this->m = EntryDesk::add($this->rep, (string) $this->co->id, ['name' => 'متاجر العناية', 'country' => 'الكويت']);
        Http::fake(function (Request $r) {
            $this->asked[] = $r->url();
            $id = Str::between($r->url(), '/indicator/', '?');
            $a = $this->office[$id] ?? [];

            return is_array($a) ? Http::response(self::answer($id, $a), 200, ['Content-Type' => 'application/json']) : ($a === 503 ? Http::response('', 503) : Http::response($a, 200));
        });
        $this->office['SP.POP.TOTL'] = ['2023' => '4852781', '2022' => '4589643', '2024' => 'null'];
        $this->office['NY.GDP.PCAP.CD'] = ['2023' => '33729.1234567891234'];
    }

    /** @param array<string|int, string> $years */
    private static function answer(string $id, array $years, string $country = 'KW'): string
    {
        $rows = [];
        foreach ($years as $y => $v) $rows[] = '{"indicator":{"id":"' . $id . '","value":"x"},"country":{"id":"' . $country . '","value":"Kuwait"},"countryiso3code":"KWT","date":"' . $y . '","value":' . $v . ',"unit":"","obs_status":"","decimal":0}';

        return '[{"page":1,"pages":1,"per_page":100,"total":' . count($rows) . ',"sourceid":"2","lastupdated":"2027-01-28"},' . ($rows === [] ? 'null' : '[' . implode(',', $rows) . ']') . ']';
    }

    private function allow(): void
    {
        DB::table(Sites::TABLE)->updateOrInsert(['host' => WorldBank::HOST], ['id' => (string) Str::uuid(), 'standing' => 'allowed']);
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        return array_column(OfficialNumbers::of($this->m)['rows'], null, 'key');
    }

    public function test_nothing_leaves_until_the_owner_allows_the_site(): void
    {
        $this->actingAs($this->rep)->get(route('markets.show', $this->m->id))->assertOk()->assertSee('لم يأذن المالكُ بعدُ')->assertDontSee('value="official"', false);
        $this->post(route('markets.act'), ['do' => 'official', 'market' => $this->m->id])->assertStatus(422);
        DB::table(OfficialNumbers::SERIES)->insert(['id' => (string) Str::uuid(), 'country' => 'KW', 'series' => 'population']);
        $this->artisan('hub:official-numbers')->assertExitCode(0);
        $this->assertSame([], $this->asked);
    }

    public function test_each_number_has_its_year_its_source_and_its_day_and_none_is_not_zero(): void
    {
        $this->allow();
        $this->office['FP.CPI.TOTL.ZG'] = 503;
        $this->office['IT.CEL.SETS.P2'] = self::answer('IT.CEL.SETS.P2', ['2023' => '160'], 'SA');   // بلدٌ آخر
        $this->actingAs($this->rep)->get(route('markets.show', $this->m->id))->assertSee('value="official"', false);
        $this->post(route('markets.act'), ['do' => 'official', 'market' => $this->m->id])->assertRedirect();
        $this->assertSame([], $this->asked, 'لا ينتظر أحدٌ عشرةَ طلباتٍ أمام صفحة');
        $this->artisan('hub:official-numbers')->assertExitCode(0);
        $this->assertCount(10, array_unique($this->asked));

        $r = $this->rows();
        $this->assertSame(['4,852,781 نسمة', 2023, '2027-03-01', '2027-01-28', null], [$r['population']['said'], $r['population']['year'], $r['population']['read_on'], $r['population']['published_on'], $r['population']['note']]);
        $this->assertSame('33729.123457', rtrim((string) DB::table(OfficialNumbers::NUMBERS)->where('series', 'income_per_head')->value('number'), '0'), 'كما أُرسل، بلا كسرٍ ثنائيّ');
        $this->assertSame([null, null], [$r['logistics_index']['said'], $r['logistics_index']['year']]);
        $this->assertStringContainsString('لا ينشر', $r['logistics_index']['note']);
        $this->assertStringContainsString('لم نستطع', $r['inflation']['note']);
        $this->assertStringContainsString('لم نستطع', $r['mobile_lines']['note'], 'جوابٌ عن بلدٍ آخر ليس جواباً');
        $this->get(route('markets.show', $this->m->id))->assertOk()->assertSee('4,852,781 نسمة')->assertSee('البنك الدولي')->assertDontSee('value="official"', false);
        // ولا يُجيب عن سؤالٍ من أسئلة السوق وحدَه
        $this->assertSame(0, DB::table('market_facts')->count());
        $this->assertSame((string) $this->co->id, DB::table('outside_visits')->value('company_id'));
    }

    public function test_a_number_its_publisher_changed_says_what_it_was_and_one_withdrawn_is_not_shown(): void
    {
        $this->allow();
        OfficialNumbers::ask($this->rep, $this->m);
        OfficialNumbers::run();
        $n = count($this->asked);
        OfficialNumbers::run();
        $this->assertCount($n, $this->asked, 'ما قُرئ لا يُعاد قبل شهر');
        $this->travel(31)->days();
        $this->office['SP.POP.TOTL']['2023'] = '4900000';
        $this->office['NY.GDP.PCAP.CD'] = ['2022' => '41000'];
        OfficialNumbers::run();
        $r = $this->rows();
        $this->assertSame('4,900,000 نسمة', $r['population']['said']);
        $this->assertSame('عدّله ناشرُه. كان 4,852,781 نسمة.', $r['population']['note']);
        $this->assertSame(['41,000 دولار أمريكي', 2022], [$r['income_per_head']['said'], $r['income_per_head']['year']], 'سحب ناشرُه رقم 2023');
        $this->assertSame(2, DB::table(OfficialNumbers::NUMBERS)->where('series', 'population')->where('year', 2023)->count());
        // تعثّرٌ بعدها: يبقى ما قُرئ بيومه ويُقال
        $this->travel(31)->days();
        $this->office['SP.POP.TOTL'] = '<html>صيانة</html>';
        OfficialNumbers::run();
        $r = $this->rows()['population'];
        $this->assertSame(['4,900,000 نسمة', '2027-04-01'], [$r['said'], $r['read_on']]);
        $this->assertStringContainsString('تعذّرت', $r['note']);
    }

    public function test_what_we_held_back_is_not_a_failure_of_the_publisher(): void
    {
        $this->allow();
        OfficialNumbers::ask($this->rep, $this->m);
        DB::table(DayLimits::OF_COMPANIES)->insert(['company_id' => $this->co->id, 'a_day' => 3]);
        $this->assertSame(['held' => 'DAY_FULL', 'read' => 3, 'failed' => 0], OfficialNumbers::run());
        $this->assertSame(7, DB::table(OfficialNumbers::SERIES)->whereNull('tried_at')->count());
        ReadingStop::stop($this->owner, 'توقف');
        $this->travel(1)->days();
        $this->assertSame(0, OfficialNumbers::run()['read']);
        ReadingStop::go($this->owner);
        // تُرك السوق، أو أُطفئت القدرة: لا قراءةَ لأحد
        $n = count($this->asked);
        EntryDesk::state($this->rep, $this->m, 'aside', 'لا نريده');
        OfficialNumbers::run();
        EntryDesk::state($this->rep, $this->m->refresh(), 'open', null);
        $this->feature(OfficialNumbers::FEATURE, null, false);
        OfficialNumbers::run();
        $this->assertCount($n, $this->asked);
        $this->assertNull(OfficialNumbers::of($this->m));
    }

    public function test_who_may_ask_and_who_may_read(): void
    {
        $this->allow();
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $far = $this->reader([$other->id], self::marketMatrix());
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $none = $this->reader([$this->co->id], ['services' => ['v' => 1]]);
        foreach ([[$far, 404, 404], [$none, 403, 403], [$eyes, 200, 403]] as [$u, $read, $write]) {
            $this->actingAs($u)->get(route('markets.show', $this->m->id))->assertStatus($read);
            $this->post(route('markets.act'), ['do' => 'official', 'market' => $this->m->id])->assertStatus($write);
        }
        $this->feature(OfficialNumbers::FEATURE, null, false);
        $this->actingAs($this->rep)->get(route('markets.show', $this->m->id))->assertOk()->assertDontSee('أرقام رسمية');
        $this->post(route('markets.act'), ['do' => 'official', 'market' => $this->m->id])->assertNotFound();
        $this->assertSame(0, DB::table(OfficialNumbers::SERIES)->count());
    }

    public function test_a_country_is_known_or_said_not_to_be(): void
    {
        $this->assertSame(['KW', 'SA', 'AE', null, null, null], array_map(Countries::code(...), ['الكويت', 'المملكة العربية السعودية', 'الامارات', 'دول الخليج', '', null]));
        $this->allow();
        $m = EntryDesk::add($this->rep, (string) $this->co->id, ['name' => 'الخليج كله', 'country' => 'دول الخليج']);
        $this->assertStringContainsString('لا نعرف البلد', (string) OfficialNumbers::whyNot($m));
        $this->actingAs($this->rep)->get(route('markets.show', $m->id))->assertOk()->assertSee('لا نعرف البلد')->assertDontSee('value="official"', false);
        foreach (['', 'null', '[]', '[{"message":[{"id":"120"}]}]', '{"a":1}', '[{"page":1}]'] as $bad) $this->assertNull(WorldBank::read($bad, 'population', 'KW'), $bad);
        $this->assertSame(['published' => null, 'years' => []], WorldBank::read('[{"page":0,"lastupdated":"2027-02-30"},null]', 'population', 'KW'));
    }

    public function test_the_market_reads_as_before_until_the_tables_exist(): void
    {
        Schema::drop(OfficialNumbers::SERIES);
        \App\Support\Platform\SchemaCache::flush();
        $this->actingAs($this->rep)->get(route('markets.show', $this->m->id))->assertOk()->assertDontSee('أرقام رسمية');
        $this->artisan('hub:official-numbers')->assertExitCode(0);
    }

    /** رقمٌ عُدّل مرّتين: كلُّ قراءةٍ تبقى بيوم أوّلها وآخرها، ولا يُكتب فوق ما قرأه الناسُ قبلها. ولو عاد إلى ما كان */
    public function test_a_revised_number_keeps_every_earlier_reading(): void
    {
        $this->allow();
        OfficialNumbers::ask($this->rep, $this->m);
        OfficialNumbers::run();
        foreach (['4900000', '4900000', '4852781'] as $n) {
            $this->travel(31)->days();
            $this->office['SP.POP.TOTL']['2023'] = $n;
            OfficialNumbers::run();
        }
        $kept = DB::table(OfficialNumbers::NUMBERS)->where('series', 'population')->where('year', 2023)->orderBy('id')->get()->map(fn ($n) => [(int) $n->number, substr((string) $n->first_read_at, 0, 10), substr((string) $n->last_read_at, 0, 10)])->all();
        $this->assertSame([[4852781, '2027-03-01', '2027-03-01'], [4900000, '2027-04-01', '2027-05-02'], [4852781, '2027-06-02', '2027-06-02']], $kept);
        $r = $this->rows()['population'];
        $this->assertSame('4,852,781 نسمة', $r['said']);
        $this->assertStringContainsString('4,900,000', (string) $r['note']);
    }
}
