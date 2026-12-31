<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Fabric\Authority\Authorities;
use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Authority\WhatItWouldChange;
use App\Support\Fabric\FactScope;
use App\Support\Mobile\MobileOpenApi;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** ما قالته المصادرُ من الهاتف: رقمُ الشاشة وبابُها، ويقرأ ولا يقرّر، وما وُصف في العقد هو ما يصل */
class TheSourcesOnAPhoneTest extends TestCase
{
    use FabricWorld, InteractsWithMobileAuth, MoneyOnItsWay, RefreshDatabase, ThingsOfTheWorld;

    private const AT = '/api/mobile/v1/ops/';

    private const DAYS = ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-24'];

    private ConnectSource $gate;

    private ConnectSource $bank;

    private OdooCompany $books;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->shop->update(['name' => 'متجر الواحة', 'given_at' => '2026-01-01 08:00:00']);
        $this->other->update(['name' => 'سوق الخليج', 'kind' => 'marketplace', 'given_at' => '2026-01-01 08:00:00']);
        $this->gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
        $this->books = $this->booksOf($this->ours);
        $this->allWasRead();
        $this->ordered($this->shop, '1', '1200.500', '2026-05-04', ['number' => '#1', 'refs' => ['marketplace' => 'm1']]);
        $this->ordered($this->shop, '2', '7', '2026-05-20', ['number' => '#2']);
        $this->ordered($this->other, 'm1', '1200.500', '2026-05-04');
        // أمرٌ يذكر الطلبَ بمبلغٍ آخر: سؤالٌ. وتحويلٌ نقص منه البنك: حالة
        $this->booked($this->books, '2', '5', ['order_day' => '2026-05-20']);
        $this->look($this->ours, 'order');
        $this->paidOut($this->gate, 'po-1', '294', '2026-05-14', [], ['reference' => 'PAY2026', 'expected_on' => '2026-05-14']);
        $this->moves($this->bank, 'm-1', '2026-05-14', '290.500', ['reference' => 'PAY2026', 'about' => 'تحويل من نور المخترعة']);
        $this->reconciled('2026-05-14', '2026-05-14');
    }

    private function as(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    /** @param array<string, mixed> $x */
    private function at(string $path, array $x = []): string
    {
        return self::AT . $path . '?' . http_build_query($x + ['company' => (string) $this->ours->id]);
    }

    private function approved(): void
    {
        $ids = [(string) $this->shop->id, (string) $this->other->id];
        $its = $this->app->make(WhatItWouldChange::class)->of($this->owner, (string) $this->ours->id, Facts::ORDERED, '2026-05-01', null, $ids);
        $this->app->make(Authorities::class)->decide($this->owner, (string) $this->ours->id, Facts::ORDERED, '2026-05-01', null, $ids, 'المتجر أصل الطلب', $its['seen'], $its['compared']);
    }

    public function test_the_screens_figure_and_from_it_to_a_record(): void
    {
        $h = $this->as($this->owner);
        $h->getJson(self::AT . 'overview')->assertOk()->assertJsonPath('data.access.store_sales', true)->assertJsonPath('data.access.source_review', true);
        $d = $h->getJson($this->at('store-sales', self::DAYS))->assertOk()->json('data');
        $this->assertSame(['nobody', [], 2], [$d['figure']['total']['state'], $d['figure']['total']['amounts'], count($d['figure']['voices'])], 'لا متكلم: كلٌّ وحدَه');

        $this->approved();
        $d = $h->getJson($this->at('store-sales', self::DAYS))->assertOk()->json('data');
        $this->assertSame(['told', '1207.500', 'د.ك', 2, 1], [$d['figure']['total']['state'], $d['figure']['total']['amounts'][0]['amount'], $d['figure']['total']['amounts'][0]['label'], $d['figure']['total']['orders'], $d['figure']['total']['again']]);
        $this->assertSame(['2', '1'], array_column($d['items'], 'key'));
        $this->assertSame('2026-05-25T09:00:00+03:00', now()->parse($d['items'][0]['taken_at'])->setTimezone('Asia/Kuwait')->toIso8601String());

        $its = $h->getJson(self::AT . 'source-review/record?' . http_build_query(array_intersect_key($d['items'][1], array_flip(['dataset', 'source', 'key']))))->assertOk()->json('data');
        $this->assertSame(['#1', 'متجر الواحة', 'سوق الخليج', 1], [$its['number'], $its['source_name'], $its['sale']['others'][0]['name'], $its['count']]);
        $alone = $h->getJson($this->at('store-sales', self::DAYS + ['source' => (string) $this->other->id]))->assertOk()->json('data.figure');
        $this->assertSame([null, '1200.500'], [$alone['total'], $alone['voices'][0]['amounts'][0]['amount']]);
        $h->getJson($this->at('store-sales', ['period' => 'custom', 'from' => '2026-05-20', 'to' => '2026-05-01']))->assertOk()->assertJson(static fn ($j) => $j->where('data.filter_error', static fn ($why) => is_string($why) && $why !== '')->etc());
    }

    public function test_what_waits_is_read_and_nothing_that_decides_is_sent(): void
    {
        $h = $this->as($this->owner);
        $asked = $h->getJson($this->at('source-review/questions'))->assertOk()->json('data');
        $this->assertSame([['questions' => 1, 'cases' => 1], true, 1], [$asked['waiting'], $asked['may_decide'], $asked['count']]);
        $this->assertSame(['متجر الواحة', 'طلب #2'], [$asked['items'][0]['ours'][0]['where'], $asked['items'][0]['ours'][0]['name']]);
        $cases = $h->getJson($this->at('source-review/cases', ['kind' => 'payout_bank']))->assertOk()->json('data');
        $this->assertSame(['3.500000', 'ما قيّده البنك أقل بـ3.500 د.ك', 'payout_bank'], [$cases['items'][0]['difference'], $cases['items'][0]['gap_text'], $cases['filters']['kind']]);
        $case = $h->getJson(self::AT . 'source-review/cases/' . $cases['items'][0]['id'])->assertOk()->json('data');
        $this->assertSame([true, 'opened'], [$case['may_decide'], $case['case']['steps'][0]['what']]);
        foreach ([$asked, $cases, $case] as $sent) {
            $text = (string) json_encode($sent, JSON_UNESCAPED_UNICODE);
            foreach (['"seen"', '"lock"', '"may_accept"', '"may_reopen"', '"ref"', 'odoo:', 'source:'] as $never) $this->assertStringNotContainsString($never, $text);
        }
        // وبلا شركةٍ مختارةٍ تُفتح التي فيها ما ينتظر، ولو سبقتها غيرُها اسماً
        $this->ordered($this->strange, 's1', '88', '2026-05-04');
        foreach (['questions', 'cases'] as $one) $h->getJson(self::AT . "source-review/{$one}")->assertOk()->assertJsonPath('data.company', (string) $this->ours->id)->assertJsonCount(2, 'data.companies');
        // لا بابَ للقرار من هنا
        foreach (['source-review/cases/' . $cases['items'][0]['id'], 'source-review/questions', 'store-sales'] as $path) foreach (['post', 'put', 'patch', 'delete'] as $verb) $this->assertContains($h->json($verb, self::AT . $path)->status(), [404, 405]);
    }

    /** ومن لا يرى البنكَ لا يعرف أنّ فيه حالة، ومن لا يرى بيانَه لا يصله نصُّه */
    public function test_a_reader_gets_what_the_screen_shows_that_reader(): void
    {
        $case = (int) $this->caseOf('payout_bank', 'po-1')->id;
        $h = $this->as($this->reader(['fin'], [$this->ours]));
        $cases = $h->getJson($this->at('source-review/cases'))->assertOk()->json('data');
        $this->assertSame([0, 0, false], [$cases['count'], $cases['waiting']['cases'], $cases['may_decide']]);
        $this->assertNotContains('payout_bank', array_column($cases['kinds'], 'key'));
        $h->getJson(self::AT . "source-review/cases/{$case}")->assertNotFound();
        $h->getJson(self::AT . 'source-review/record?' . http_build_query(['dataset' => 'movements', 'source' => $this->bank->id, 'key' => 'm-1']))->assertNotFound();

        // يرى الرصيدَ ولا يرى رقمَ الحساب: الحالةُ كلُّها إلا ما كتبه البنك
        foreach ([[[], true], [['field_rules' => ['banks' => ['iban' => 'hide']]], false]] as [$role, $seesWords]) {
            $h = $this->as($this->reader(['fin', 'banks'], [$this->ours], $role));
            $text = (string) json_encode([$h->getJson(self::AT . "source-review/cases/{$case}")->assertOk()->json(), $h->getJson(self::AT . 'source-review/record?' . http_build_query(['dataset' => 'movements', 'source' => $this->bank->id, 'key' => 'm-1']))->assertOk()->json()], JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('PAY2026', $text);
            $this->assertSame($seesWords, str_contains($text, 'نور المخترعة'));
        }
    }

    public function test_the_door_is_the_screens(): void
    {
        $this->ordered($this->strange, 's1', '88', '2026-05-04');
        $paths = ['store-sales', 'source-review/questions', 'source-review/cases'];
        $case = 'source-review/cases/' . $this->caseOf('payout_bank', 'po-1')->id;
        $record = 'source-review/record?' . http_build_query(['dataset' => 'orders', 'source' => $this->shop->id, 'key' => '1']);
        foreach ([...$paths, $case, $record] as $path) $this->getJson(self::AT . $path)->assertUnauthorized();

        $h = $this->as($this->reader(['fin', 'banks'], [$this->theirs]));
        foreach ($paths as $path) {
            $h->getJson($this->at($path))->assertNotFound();
            $text = (string) json_encode($h->getJson(self::AT . $path)->assertOk()->json(), JSON_UNESCAPED_UNICODE);
            foreach (['متجر الواحة', 'شركتنا المخترعة', 'PAY2026'] as $never) $this->assertStringNotContainsString($never, $text);
        }
        foreach ([$case, $record, 'source-review/cases/x', 'source-review/cases/999999'] as $path) $h->getJson(self::AT . $path)->assertNotFound();

        foreach ([$this->reader(['tasks'], [$this->ours]), $this->reader(['fin'], [$this->ours], ['field_rules' => ['fin' => ['total' => 'hide']]])] as $u) {
            $h = $this->as($u);
            foreach ([...$paths, $case, $record] as $path) $h->getJson(self::AT . $path)->assertForbidden();
            $h->getJson(self::AT . 'overview')->assertOk()->assertJsonPath('data.access.store_sales', false)->assertJsonPath('data.access.source_review', false);
        }

        // وحسابُ العميل لا يعرف أنها هنا، مهما كان دورُه
        $client = $this->reader(['fin', 'banks'], [$this->ours]);
        $client->forceFill(['account_type' => 'client'])->save();
        $h = $this->as($client);
        foreach ([...$paths, $case, $record] as $path) $h->getJson(self::AT . $path)->assertNotFound();
    }

    /** نقصٌ في المصدر لا في الحقّ: قائمةٌ فارغةٌ لا «ممنوع» */
    public function test_a_company_turned_off_is_an_empty_list(): void
    {
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $h = $this->as($this->reader(['fin', 'banks'], [$this->ours]));
        $h->getJson(self::AT . 'overview')->assertOk()->assertJsonPath('data.access.store_sales', false)->assertJsonPath('data.access.source_review', false);
        $h->getJson(self::AT . 'store-sales')->assertOk()->assertJsonPath('data.companies', [])->assertJsonPath('data.figure', null)->assertJsonPath('data.items', []);
        foreach (['questions', 'cases'] as $one) $h->getJson(self::AT . "source-review/{$one}")->assertOk()->assertJsonPath('data.company', null)->assertJsonPath('data.items', [])->assertJsonPath('data.may_decide', false);
        $h->getJson($this->at('store-sales'))->assertNotFound();
        $h->getJson(self::AT . 'source-review/cases/' . $this->caseOf('payout_bank', 'po-1')->id)->assertNotFound();
    }

    public function test_what_is_described_is_what_arrives(): void
    {
        $this->approved();
        $spec = MobileOpenApi::spec();
        $h = $this->as($this->owner);
        $record = fn (string $set, ConnectSource $of, string $key): string => 'source-review/record?' . http_build_query(['dataset' => $set, 'source' => $of->id, 'key' => $key]);
        $of = ['store-sales' => [$this->at('store-sales', self::DAYS), $this->at('store-sales', self::DAYS + ['source' => (string) $this->shop->id])],
            'source-review/questions' => [$this->at('source-review/questions')], 'source-review/cases' => [$this->at('source-review/cases'), $this->at('source-review/cases', ['show' => 'closed'])],
            'source-review/cases/{id}' => [self::AT . 'source-review/cases/' . $this->caseOf('payout_bank', 'po-1')->id], 'source-review/record' => [self::AT . $record('orders', $this->shop, '1'), self::AT . $record('payouts', $this->gate, 'po-1'), self::AT . $record('movements', $this->bank, 'm-1')]];
        foreach ($of as $path => $urls) {
            $ok = collect($spec['paths'])->first(static fn ($v, $k) => str_ends_with($k, '/ops/' . $path))['get']['responses']['200']['content']['application/json']['schema'];
            foreach ($urls as $url) $this->assertAsDescribed($h->getJson($url)->assertOk()->json(), $ok, $spec['components']['schemas'], $path);
        }
    }

    /** لا مفتاحَ يصل ولم يُوصف، ولا موصوفَ لا يصل، والأنواعُ كما قيل @param array<string, mixed> $as @param array<string, mixed> $all */
    private function assertAsDescribed(mixed $its, array $as, array $all, string $at): void
    {
        $isNullable = $as['nullable'] ?? false;
        if (isset($as['$ref'])) $as = $all[basename($as['$ref'])];
        if (isset($as['allOf'])) $as = ['type' => 'object', 'properties' => array_merge(...array_map(static fn (array $one): array => (isset($one['$ref']) ? $all[basename($one['$ref'])] : $one)['properties'], $as['allOf']))];
        if ($its === null) {
            $this->assertTrue($isNullable, "{$at}: فارغٌ ولم يُقل إنه قد يفرغ");

            return;
        }
        $type = $as['type'];
        $this->assertTrue(match ($type) {
            'string' => is_string($its), 'integer' => is_int($its), 'boolean' => is_bool($its), default => is_array($its),
        }, "{$at}: ليس {$type}");
        if (isset($as['enum'])) $this->assertContains($its, $as['enum'], $at);
        if ($type === 'array') foreach ($its as $n => $one) $this->assertAsDescribed($one, $as['items'], $all, "{$at}[{$n}]");
        if (! isset($as['properties'])) return;
        // `note` لما له ملاحظةٌ وحدَه
        $this->assertSame([], array_diff(array_keys($its), array_keys($as['properties'])), "{$at}: يصل ولم يُوصف");
        $this->assertSame([], array_values(array_diff(array_keys($as['properties']), array_keys($its), ['note'])), "{$at}: وُصف ولا يصل");
        foreach ($its as $key => $one) $this->assertAsDescribed($one, $as['properties'][$key], $all, "{$at}.{$key}");
    }
}
