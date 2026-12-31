<?php

namespace Tests\Feature\Law;

use App\Models\ComplianceItem;
use App\Models\Document;
use App\Models\FinDocument;
use App\Models\GovernanceAct;
use App\Models\LawSourceChange;
use App\Models\LegalCase;
use App\Models\LegalCaseCost;
use App\Models\LegalDividendPayment;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityFact;
use App\Models\LegalEntityGrant;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Law\ActDesk;
use App\Support\Law\EntityScope;
use App\Support\Mobile\MobileLawSpec;
use App\Support\Mobile\MobileOpenApi;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** الملفُّ القانوني من الهاتف: ما يُجاب به هو ما وُصف، ولا يقول أكثرَ ممّا في الشاشة */
class LawMobileTest extends TestCase
{
    use RuleFixture;

    private const B = '/api/mobile/v1/ops/law';

    private LegalEntity $e;

    private LegalEntity $parent;

    private LegalCase $case;

    private GovernanceAct $act;

    private LegalLetter $letter;

    private Document $doc;

    /** @var array<string, LegalEntityFact> */
    private array $facts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
        $this->fill();
        $this->coverage();
        $this->passed($this->ready());
        LawSourceChange::create(['source_id' => $this->text->id, 'pack_id' => $this->pack->id, 'kind' => 'text', 'since' => now()->subDay(), 'seen_at' => now(), 'added' => [[1, 'سطرٌ تجريبيّ']], 'added_count' => 1, 'rules' => []]);
    }

    /** ملفٌّ فيه من كلِّ شيءٍ شيء */
    private function fill(): void
    {
        $this->parent = $this->entity(['name_ar' => 'الواحة القابضة', 'registration_no' => '901']);
        $this->e = $this->entity(['tax_no' => 'T-77', 'notes' => 'يُراجَع مع المكتب']);
        $this->linked($this->e, $this->co);
        LegalEntityCompany::query()->create(['legal_entity_id' => $this->e->id, 'company_id' => $this->sister->id, 'state' => 'proposed', 'basis' => 'الرقمُ نفسُه', 'created_by' => $this->person(self::WRITE)->id]);
        LegalEntityGrant::query()->create(['legal_entity_id' => $this->e->id, 'user_id' => $this->person(['v' => 1])->id, 'kind' => 'colleague', 'purpose' => 'مراجعةُ العقد', 'starts_on' => '2027-03-01', 'ends_on' => '2027-04-01', 'areas' => ['private'], 'granted_by' => $this->owner->id]);
        LegalEntityGrant::query()->create(['legal_entity_id' => $this->e->id, 'user_id' => $this->person(['v' => 1])->id, 'kind' => 'colleague', 'purpose' => 'تدقيقٌ سابق', 'starts_on' => '2027-01-01', 'areas' => [], 'granted_by' => $this->owner->id, 'revoked_at' => now()->subDay(), 'revoked_by' => $this->owner->id, 'revoked_reason' => 'انتهى التدقيق']);
        $this->doc = $this->signed(['name' => 'عقدُ التأسيس']);
        $src = ['source_module' => 'files', 'source_id' => (string) $this->doc->id];
        $this->facts = [
            'owner' => $this->fact($this->e, 'shareholder', ['name' => 'سالم المطيري', 'percentage' => '60'], '2020-01-01'),
            'holding' => $this->fact($this->e, 'shareholder', ['name' => 'الواحة القابضة', 'percentage' => '40', 'holder_entity_id' => (string) $this->parent->id], '2020-01-01'),
            'director' => $this->fact($this->e, 'director', ['name' => 'هند العجمي', 'role' => 'مدير عام', 'term_ends_on' => '2027-04-01'], '2024-04-01'),
            'address' => $this->fact($this->e, 'registered_address', ['address' => 'شارع الخليج، برج 3', 'country' => 'KW'], '2021-01-01'),
            'moves' => $this->fact($this->e, 'registered_address', ['address' => 'شارع فهد السالم'], '2027-06-01'),
            'none' => $this->fact($this->e, 'has_none', ['what' => 'branch'], '2026-01-01', null, 'verified'),
            'market' => $this->fact($this->co, 'market', ['country' => 'KW', 'stage' => 'present', 'text' => 'التوصيل داخل العاصمة'], '2024-01-01'),
            'limit' => $this->fact($this->co, 'limit', ['kind' => 'budget', 'text' => 'ميزانيةُ الإعلان السنوية', 'amount' => '91234.500', 'currency' => 'KWD'], '2024-01-01'),
        ];
        $this->facts['address']->update($src + ['source_note' => 'المادة الثانية']);
        ComplianceItem::create(['company_id' => $this->co->id, 'title' => 'رخصةُ البلدية', 'kind' => 'ترخيص تجاري', 'authority' => 'بلدية الكويت', 'due' => '2027-03-01', 'status' => 'ملتزم']);

        $this->case = $this->lawsuit(['authority' => 'المحكمة الكلية', 'next_hearing' => '2027-03-14', 'currency' => 'د.ك', 'claimed' => '5000.000']);
        $this->lawsuit(['title' => 'استئنافُ الحكم', 'kind' => 'استئناف', 'about_id' => $this->case->id]);
        $bill = $this->bill('أتعابُ المكتب', '1200.000', ['paid' => '200.000']);
        foreach ([['fin_document_id' => $bill->id, 'live_key' => $bill->id], ['amount' => '75.000', 'currency' => 'د.ك', 'spent_on' => '2027-02-01']] as $c) LegalCaseCost::query()->create($c + ['legal_case_id' => $this->case->id, 'kind' => 'أتعاب مستشار', 'created_by' => $this->owner->id]);

        $this->act = $this->approved($this->minutes(['title' => 'محضرُ توزيع أرباح 2026', 'kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك', 'minute_no' => '21', 'document_id' => $this->doc->id]));
        LegalDividendPayment::query()->create(['legal_act_id' => $this->act->id, 'holding_id' => $this->facts['owner']->id, 'amount' => '250.000', 'paid_on' => '2027-03-05', 'reference' => 'TR-1', 'created_by' => $this->owner->id]);

        $say = ['company_id' => $this->co->id, 'authority' => 'بلدية الكويت', 'kind' => 'إشعار غرامة'];
        $this->letter = LegalLetter::query()->create($say + ['title' => 'إشعارُ غرامة الرخصة', 'direction' => 'واردة', 'ref_no' => 'ب/1', 'letter_on' => '2027-03-01', 'handed_on' => '2027-03-02', 'reply_by' => '2027-03-12', 'case_id' => $this->case->id, 'status' => LegalLetter::RECEIVED]);
        LegalLetter::query()->create($say + ['title' => 'طلبُ مستندات', 'direction' => 'واردة', 'ref_no' => 'ب/2', 'handed_on' => '2027-02-02', 'reply_by' => '2027-02-10', 'status' => LegalLetter::RECEIVED]);
    }

    /** @param array<string, mixed> $a */
    private function bill(string $partner, string $total, array $a = []): FinDocument
    {
        return FinDocument::create($a + ['doc_no' => 'P-' . (FinDocument::withTrashed()->count() + 1), 'kind' => 'فاتورة مشتريات', 'company_id' => $this->co->id, 'partner' => $partner, 'date' => '2027-03-01', 'total' => $total, 'paid' => null, 'currency' => 'د.ك', 'state' => 'مرحّل']);
    }

    /** كلُّ ما يُقرأ: اسمُ المسار ⇒ عنوانُه @return array<string, list<string>> */
    private function doors(): array
    {
        $e = self::B . '/entities/' . $this->e->id;

        return [
            'mobile.ops.law' => [self::B],
            'mobile.ops.law.new' => [self::B . '/entities/new', self::B . '/entities/new?company=' . $this->co->id],
            'mobile.ops.law.entity' => [$e, $e . '?on=2025-01-01', self::B . '/entities/' . $this->parent->id],
            'mobile.ops.law.rules' => [$e . '/rules', $e . '/rules?on=2020-01-01'],
            'mobile.ops.law.changes' => [self::B . '/changes'],
            'mobile.ops.law.edit' => [$e . '/edit'],
            'mobile.ops.law.access' => [$e . '/access'],
            'mobile.ops.law.company' => [self::B . '/companies/' . $this->co->id, self::B . '/companies/' . $this->co->id . '?on=2025-01-01', self::B . '/companies/' . $this->sister->id],
            'mobile.ops.law.log' => [$e . '/log', self::B . '/companies/' . $this->co->id . '/log'],
            'mobile.ops.law.fact' => [$e . '/fact?key=shareholder', $e . '/fact?key=has_none&what=branch', $e . '/fact?key=fiscal_year&source=files:' . $this->doc->id, $e . '/fact?fact=' . $this->facts['holding']->id . '&do=correct',
                $e . '/fact?fact=' . $this->facts['address']->id . '&do=verify', $e . '/fact?fact=' . $this->facts['none']->id . '&do=end', self::B . '/companies/' . $this->co->id . '/fact?fact=' . $this->facts['limit']->id],
            'mobile.ops.law.case' => [self::B . '/cases/' . $this->case->id],
            'mobile.ops.law.minute' => [self::B . '/acts/' . $this->act->id],
            'mobile.ops.law.letter' => [self::B . '/letters/' . $this->letter->id],
            'mobile.ops.law.paper' => [self::B . '/papers/document/' . $this->doc->id],
        ];
    }

    // ── الوصفُ والجوابُ سواء ──

    public function test_every_door_is_declared_and_answers_as_declared(): void
    {
        $named = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn (string $n) => $n === 'mobile.ops.law' || str_starts_with($n, 'mobile.ops.law.'))->sort()->values()->all();
        $this->assertSame($named, collect(MobileLawSpec::opMeta())->keys()->sort()->values()->all());
        $gets = array_filter($named, fn (string $n) => in_array('GET', Route::getRoutes()->getByName($n)->methods(), true));
        $this->assertSame(array_values($gets), collect($this->doors())->keys()->sort()->values()->all(), 'كلُّ قراءةٍ تُقارَن بوصفها هنا');

        $private = $this->person(self::WRITE + ['lawGrant' => 1, 'fieldsec' => 1, DocumentPolicy::PRIVILEGED => 1], [$this->co->id, $this->sister->id], ['matrix' => array_fill_keys(['cases', 'acts', 'letters', 'files', 'fin', 'compliance'], ['v' => 1, 'a' => 1, 'e' => 1, 'fieldsec' => 1])]);
        $plain = $this->person(self::READ, null, ['matrix' => array_fill_keys(['cases', 'acts', 'letters'], ['v' => 1]), 'field_rules' => ['cases' => ['title' => 'hide', 'nextHearing' => 'hide'], 'acts' => ['resolution' => 'hide'], 'letters' => ['direction' => 'hide'], 'companies' => ['regNo' => 'hide', 'country' => 'hide']]]);
        $met = [];
        foreach (['owner' => $this->owner, 'private' => $private, 'plain' => $plain] as $who => $u) {
            $h = $this->phone($u);
            foreach ($this->doors() as $name => $urls) foreach ($urls as $url) {
                $r = $h->getJson($url);
                if ($who !== 'plain' && ! str_contains($url, (string) $this->parent->id)) $this->assertSame(200, $r->status(), "{$who} {$url}");
                if (! $r->isOk()) continue;
                $met[$who][$name] = true;
                $this->fits($r->json('data'), MobileLawSpec::opMeta()[$name]['ok']['properties']['data'], "{$who} {$name}");
                $this->assertStringNotContainsString('http', $this->words($r), 'الهاتفُ يفتح شاشتَه بالوحدة والمعرّف، لا برابط');
            }
        }
        $this->assertCount(count($gets), $met['owner']);
        $this->assertCount(count($gets), $met['private']);
        $this->assertEqualsCanonicalizing(['mobile.ops.law', 'mobile.ops.law.entity', 'mobile.ops.law.company', 'mobile.ops.law.log', 'mobile.ops.law.rules', 'mobile.ops.law.case', 'mobile.ops.law.changes', 'mobile.ops.law.letter'], array_keys($met['plain']), 'والمحاضرُ من الخاصّ');
    }

    /** كلُّ مفتاحٍ وُصف موجود، ولا مفتاحَ لم يوصف، والنوعُ والغيابُ كما وُصفا @param array<string, mixed> $of */
    private function fits(mixed $x, array $of, string $at): void
    {
        static $known = null;
        $known ??= MobileOpenApi::spec()['components']['schemas'];
        $maybe = $of['nullable'] ?? false;
        while (isset($of['$ref']) || isset($of['allOf'])) {
            if (isset($of['$ref'])) $of = $known[basename($of['$ref'])];
            foreach ($all = $of['allOf'] ?? [] as $part) $of['properties'] = ($of['properties'] ?? []) + ((isset($part['$ref']) ? $known[basename($part['$ref'])] : $part)['properties'] ?? []);
            if ($all !== []) $of['type'] = 'object';
            unset($of['allOf']);
        }
        if ($x === null) {
            $this->assertTrue($maybe, "{$at}: غاب، وليس في الوصف أنه قد يغيب");

            return;
        }
        match ($of['type']) {
            'string' => $this->assertIsString($x, $at), 'boolean' => $this->assertIsBool($x, $at), 'integer' => $this->assertIsInt($x, $at), default => $this->assertIsArray($x, $at),
        };
        if (isset($of['enum'])) $this->assertContains($x, $of['enum'], $at);
        if ($of['type'] === 'array') {
            $this->assertTrue(array_is_list($x), $at);
            foreach ($x as $i => $one) $this->fits($one, $of['items'], "{$at}[{$i}]");
        }
        if (isset($of['properties'])) {
            $this->assertEqualsCanonicalizing(array_keys($of['properties']), array_keys($x), "{$at}: ما وُصف وما أُجيب به");
            foreach ($of['properties'] as $k => $p) $this->fits($x[$k], $p, "{$at}.{$k}");
        } elseif (isset($of['additionalProperties'])) {
            foreach ($x as $k => $one) $this->fits($one, $of['additionalProperties'], "{$at}.{$k}");
        }
    }

    // ── ما يُقال ──

    public function test_the_file_says_who_it_is_who_owns_it_what_nears_and_what_is_unknown(): void
    {
        $h = $this->phone($this->owner);
        $r = $h->getJson(self::B . '/entities/' . $this->e->id)->assertOk();
        $d = $r->json('data');
        $this->assertSame(['شركة الواحة للتجارة ذ.م.م', 'active', false, true], [$d['name'], $d['status'], $d['past'], $d['private']]);
        $this->assertSame(['سالم المطيري', 'الواحة القابضة'], array_column($d['ownership']['classes'][0]['holders'], 'name'));
        $this->assertSame([null, ['id' => (string) $this->parent->id, 'name' => 'الواحة القابضة']], array_column($d['ownership']['classes'][0]['holders'], 'entity'));
        $this->assertSame('complete', $d['ownership']['state']);
        // ما فات أولاً، ثم الأقرب
        $this->assertSame([['طلبُ مستندات', true], ['رخصةُ البلدية', true], ['إشعارُ غرامة الرخصة', false], ['نزاعُ توريدٍ مع المورّد', false], ['ولاية هند العجمي', false]], array_map(fn (array $x) => [$x['title'], $x['late']], $d['near']));
        $this->assertSame([['letters', true], ['compliance', true], ['letters', true], ['cases', true], [null, false]], array_map(fn (array $x) => [$x['module'], $x['id'] !== null], $d['near']));
        $this->assertSame((string) $this->e->id, $d['near'][4]['entity_id']);
        $address = collect($d['facts'])->firstWhere('key', 'registered_address')['items'];
        $this->assertSame(['شارع الخليج، برج 3، الكويت', 'asserted', '2021-01-01', null, ['module' => 'files', 'id' => (string) $this->doc->id, 'title' => 'عقدُ التأسيس'], 'المادة الثانية'], array_map(fn (string $k) => $address[0][$k], ['text', 'grade', 'from', 'to', 'source', 'note']));
        $this->assertSame(['2027-06-01'], array_column($d['later'], 'from'));
        $this->assertNull(collect($d['facts'])->firstWhere('key', 'shareholder'), 'الملاكُ في الملكية وحدَها');
        $gaps = collect($d['gaps'])->keyBy('key');
        $this->assertSame(['unknown', 'has_none'], [$gaps['employee_count']['state'], $gaps['employee_count']['none']]);
        $this->assertSame('ok', $gaps['branch']['state'], '«ليس له فرع» قولٌ بتاريخ، لا مجهول');
        // العنوانُ حالٌ واحدةٌ وقد كُتب، فيُغيَّر من صفِّه. والمالكُ يُضاف إليه غيرُه
        $this->assertNotContains('registered_address', array_column($d['adds'], 'key'));
        $this->assertContains('shareholder', array_column($d['adds'], 'key'));
        $this->assertSame([['توصيلُ الواحة', 'الرقمُ نفسُه', null]], array_map(fn (array $w) => [$w['company'], $w['basis'], $w['why_not']], $d['waiting']));
        $this->assertNotNull($d['waiting'][0]['seen']);

        $past = $h->getJson(self::B . '/entities/' . $this->e->id . '?on=2020-06-01')->assertOk()->json('data');
        $this->assertSame([true, null, null, null, [], [], []], [$past['past'], $past['companies'], $past['cases'], $past['registrations'], $past['near'], $past['waiting'], $past['adds']], 'الربطُ والمواعيدُ حالُ اليوم، ولا يُكتب في يومٍ مضى');
        $this->assertFalse($past['may']['write']);
        $this->assertSame(['سالم المطيري', 'الواحة القابضة'], array_column($past['ownership']['classes'][0]['holders'], 'name'));
        $this->assertNull(collect($past['facts'])->firstWhere('key', 'registered_address'));
        $h->getJson(self::B . '/entities/' . $this->e->id . '?on=2030-01-01')->assertOk()->assertJsonPath('data.day', '2027-03-10');
    }

    public function test_the_overview_lists_what_nears_for_who_reads_it_even_without_the_file(): void
    {
        $r = $this->phone($this->owner)->getJson(self::B)->assertOk();
        $this->assertSame([true, true, 1], [$r->json('data.reads'), $r->json('data.may_create'), $r->json('data.waiting')]);
        $this->assertEqualsCanonicalizing([$this->e->id, $this->parent->id], $r->json('data.entities.*.id'));
        $this->assertCount(4, $r->json('data.near'), 'وما في سجل الامتثال تقوله شاشتُه');

        // محامٍ يقرأ القضايا وحدَها: مواعيدُها له، والكياناتُ ليست له
        $cases = $this->person(['v' => 1], null, ['matrix' => ['cases' => ['v' => 1]]]);
        $h = $this->phone($cases);
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.law', true);
        $r = $h->getJson(self::B)->assertOk();
        $this->assertSame([false, [], [], ['نزاعُ توريدٍ مع المورّد'], [null]], [$r->json('data.reads'), $r->json('data.entities'), $r->json('data.without'), $r->json('data.near.*.title'), $r->json('data.near.*.act')], 'ومن لا يعدّل القضيةَ لا يُقال له «جهّز»');
        $none = $this->phone($this->person(['v' => 1]));
        $none->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.law', false);
        $none->getJson(self::B)->assertForbidden();
    }

    public function test_the_case_the_minutes_and_the_letter_say_what_their_pages_say(): void
    {
        $h = $this->phone($this->owner);
        $c = $h->getJson(self::B . '/cases/' . $this->case->id)->assertOk()->json('data');
        $this->assertSame([['currency' => 'د.ك', 'paid' => '275.000', 'owed' => '1000.000']], $c['costs']['totals'], 'ما دُفع لا يُجمع مع ما لم يُدفع');
        $this->assertSame(['استئنافُ الحكم'], array_column($c['contested'], 'title'));
        $this->assertSame([['word', null], ['part', 'P-1']], array_map(fn (array $l) => [$l['state'], $l['document']['number'] ?? null], $c['costs']['lines']));

        $m = $h->getJson(self::B . '/acts/' . $this->act->id)->assertOk()->json('data');
        $this->assertSame([['سالم المطيري', '600.000', '250.000', '350.000'], ['الواحة القابضة', '400.000', '0', '400.000']], array_map(fn (array $o) => [$o['name'], $o['due'], $o['paid'], $o['left']], $m['dividend']['owners']));
        $this->assertSame([(string) $this->facts['owner']->id], array_column($m['dividend']['payments'], 'owner_id'));
        $this->assertSame([false, true, true], [$m['may']['cancel'], $m['may']['pay'], $m['may']['unpay']], 'على المحضر دفعةٌ فلا يُلغى');
        $this->assertNotSame([], $m['rests']);

        $l = $h->getJson(self::B . '/letters/' . $this->letter->id)->assertOk()->json('data');
        $this->assertSame([true, true, 'صادرة', (string) $this->letter->id, (string) $this->case->id], [$l['incoming'], $l['waits'], $l['reply']['direction'], $l['reply']['answersId'], $l['reply']['caseId']]);
        // وما يبدأ به نموذجُ الردِّ حقولٌ يقبلها نموذجُ الوحدة
        $this->assertSame([], array_diff(array_keys($l['reply']), array_column(hub_mod('letters')['fields'], 'key')));
    }

    // ── ما لا يُقال ──

    public function test_the_private_part_stays_with_who_reads_it(): void
    {
        $h = $this->phone($this->person(self::READ + ['lawEdit' => 1], null, ['matrix' => ['files' => ['v' => 1]]]));
        $url = self::B . '/entities/' . $this->e->id;
        $r = $h->getJson($url)->assertOk();
        $this->assertSame([false, null], [$r->json('data.private'), $r->json('data.ownership')]);
        foreach (['المطيري', 'العجمي', 'shareholder', 'director'] as $x) {
            foreach ([$r, $h->getJson(self::B), $h->getJson($url . '/log')->assertOk()] as $i => $one) $this->assertDoesNotMatchRegularExpression('/.{0,60}' . $x . '.{0,60}/u', $this->words($one), "{$i}: {$x}");
        }
        $this->assertStringNotContainsString('ميزانيةُ الإعلان', $this->words($h->getJson(self::B . '/companies/' . $this->co->id)->assertOk()));
        $this->assertStringNotContainsString('ميزانيةُ الإعلان', $this->words($h->getJson(self::B . '/companies/' . $this->co->id . '/log')->assertOk()));
        // ولا بمعرّفها
        $h->getJson($url . '/fact?fact=' . $this->facts['owner']->id)->assertNotFound();
        $h->getJson($url . '/fact?key=shareholder')->assertNotFound();
        $h->getJson($url . '/fact?key=branch')->assertOk();
        $h->getJson($url . '/access')->assertForbidden();
        // ومن يقرأ الخاصَّ يراه، فالغيابُ أعلاه حجبٌ لا فراغ
        $this->assertStringContainsString('سالم المطيري', $this->words($this->phone($this->person(self::WRITE))->getJson($url)->assertOk()));
    }

    public function test_a_masked_field_is_masked_here_too(): void
    {
        $rules = ['companies' => ['regNo' => 'hide', 'nameAr' => 'hide', 'nameEn' => 'hide'], 'cases' => ['title' => 'hide', 'authority' => 'hide'], 'letters' => ['title' => 'hide']];
        $u = $this->person(self::WRITE, null, ['matrix' => array_fill_keys(['cases', 'letters'], ['v' => 1]) + ['acts' => ['v' => 1]], 'field_rules' => $rules]);
        $h = $this->phone($u);
        $said = '';
        foreach (['', '/entities/' . $this->e->id, '/entities/' . $this->e->id . '/edit', '/entities/' . $this->e->id . '/log', '/companies/' . $this->co->id, '/cases/' . $this->case->id, '/acts/' . $this->act->id, '/letters/' . $this->letter->id] as $at) $said .= $this->words($h->getJson(self::B . $at)->assertOk());
        foreach (['448812', 'شركة الواحة للتجارة', 'متجرُ الواحة', 'نزاعُ توريد', 'المحكمة الكلية', 'إشعارُ غرامة', '1000.000', '1200.000', '600.000', '250.000', 'P-1'] as $x) $this->assertStringNotContainsString($x, $said, $x);
        $this->assertNull($h->getJson(self::B . '/cases/' . $this->case->id)->json('data.costs'), 'المبالغُ لحامل fieldsec');
        $this->assertTrue($h->getJson(self::B . '/acts/' . $this->act->id)->json('data.dividend_hidden'));
        // ومصدرٌ لا يقرؤه يُقال إنه حُجب، بلا اسم
        $fact = collect($h->getJson(self::B . '/entities/' . $this->e->id)->json('data.facts'))->firstWhere('key', 'registered_address')['items'][0];
        $this->assertSame([null, true, false], [$fact['source'], $fact['source_hidden'], $fact['unsourced']]);
        $this->assertStringNotContainsString('عقدُ التأسيس', $said);
    }

    // ── من لا يصل ──

    public function test_who_does_not_reach_it_is_answered_as_if_it_never_was(): void
    {
        $all = array_fill_keys(['cases', 'acts', 'letters', 'files'], ['v' => 1, 'e' => 1, 'fieldsec' => 1]);
        $full = self::WRITE + ['lawGrant' => 1, 'fieldsec' => 1, DocumentPolicy::PRIVILEGED => 1];
        $kept = array_diff_key($this->doors(), ['mobile.ops.law' => 1, 'mobile.ops.law.new' => 1]);
        $each = function (User $u, array $want, string $who) use ($kept) {
            $h = $this->phone($u);
            foreach ($kept as $name => $urls) foreach ($urls as $url) {
                $r = $h->getJson($url);
                $this->assertContains($r->status(), $want, "{$who}: {$name}");
                foreach (['سالم', 'شركة الواحة', 'متجرُ الواحة', 'نزاعُ', 'محضرُ', 'عقدُ التأسيس'] as $x) $this->assertStringNotContainsString($x, $this->words($r), "{$who}: {$name}");
            }
        };
        $each($this->person($full, [$this->off->id], ['matrix' => $all]), [403, 404], 'شركةٌ أخرى');
        $each($this->person(['v' => 1]), [403, 404], 'بلا الأذونات');
        $client = $this->person($full, null, ['matrix' => $all]);
        $client->update(['clients' => [\App\Models\Client::create(['name' => 'عميل', 'company_id' => $this->co->id])->id], 'account_type' => 'client']);
        $this->assertTrue(hub_is_client($client->fresh()));
        $each($client->fresh(), [404], 'حسابُ عميل');
        // والغائبُ والممنوعُ قولٌ واحد
        $far = $this->phone($this->person($full, [$this->sister->id], ['matrix' => $all]));
        $no = fn (string $url) => $far->getJson(self::B . $url)->assertNotFound()->json('message');
        foreach (['/entities/%s', '/entities/%s/log', '/entities/%s/access', '/companies/%s/log'] as $at) $this->assertSame($no(sprintf($at, 'aaaaaaaa-0000-4000-8000-000000000001')), $no(sprintf($at, str_contains($at, 'companies') ? $this->co->id : $this->e->id)), $at);
    }

    public function test_a_withdrawn_right_and_a_feature_turned_off_close_it_at_once(): void
    {
        $url = self::B . '/entities/' . $this->e->id;
        $u = LegalEntityGrant::standing()->where('legal_entity_id', $this->e->id)->sole()->user;
        $h = $this->phone($u);
        $h->getJson($url)->assertOk()->assertJsonPath('data.private', false);
        $this->assertSame([(string) $this->e->id], $h->getJson(self::B)->assertOk()->json('data.entities.*.id'));
        LegalEntityGrant::standing()->where('user_id', $u->id)->sole()->update(['revoked_at' => now(), 'revoked_by' => $this->owner->id, 'revoked_reason' => 'انتهت المراجعة']);
        $h->getJson($url)->assertForbidden();
        $h->getJson(self::B)->assertForbidden();

        // المنحةُ تفتح الكيانَ لا صفحةَ شركته
        $o = $this->phone($this->owner);
        $o->getJson(self::B . '/companies/' . $this->off->id)->assertNotFound();
        foreach ([$this->co, $this->sister] as $c) CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $c->id, false, 'إطفاء');
        foreach (array_diff_key($this->doors(), ['mobile.ops.law.paper' => 1]) as $name => $urls) foreach ($urls as $at) $this->assertContains($o->getJson($at)->status(), [403, 404], $name);
        $o->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.law', false);
    }

    public function test_a_grant_does_not_open_the_companys_page(): void
    {
        $outside = $this->person(['v' => 1], [$this->sister->id]);
        LegalEntityGrant::query()->create(['legal_entity_id' => $this->e->id, 'user_id' => $outside->id, 'kind' => 'colleague', 'purpose' => 'مراجعةُ العقد', 'starts_on' => '2027-03-01', 'areas' => [], 'granted_by' => $this->owner->id]);
        $h = $this->phone($outside);
        $r = $h->getJson(self::B . '/entities/' . $this->e->id)->assertOk();
        $this->assertSame([[], 1], [$r->json('data.companies'), $r->json('data.companies_hidden')]);
        $this->assertStringNotContainsString((string) $this->co->id, $this->words($r), 'معرّفُ شركةٍ لا يراها لا يُقال');
        $this->assertStringNotContainsString((string) $this->co->id, $this->words($h->getJson(self::B)));
        $h->getJson(self::B . '/companies/' . $this->co->id)->assertNotFound();
    }
}
