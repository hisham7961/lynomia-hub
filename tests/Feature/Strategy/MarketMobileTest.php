<?php

namespace Tests\Feature\Strategy;

use App\Models\Client;
use App\Models\Strategy\CompetitorPrice;
use App\Models\User;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use Tests\TestCase;

/** أسعارُ المنافسين وصفحاتُهم من الهاتف: قارئُ الشاشة نفسُه وبابُها، والسعرُ يُسجَّل مرةً ولو أُعيد الطلب */
class MarketMobileTest extends TestCase
{
    use DeclaredShape, PageFixture;

    private const B = '/api/mobile/v1/ops/strategy/market';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
    }

    /** @return array<string, string> */
    private function seen(array $x = []): array
    {
        return $x + ['amount' => '٤٠٫٥', 'currency' => 'KWD', 'seen_on' => '2026-07-02', 'price_url' => 'https://rival.example.test/plans'];
    }

    public function test_الأسعارُ_بأيامها_وروابطها_كما_في_الشاشة(): void
    {
        $this->rival->update(['pricing' => 'من 45 ديناراً', 'market' => 'الكويت']);
        $a = $this->link($this->item());
        foreach (['باقة ب' => '55', 'باقة ج' => '60'] as $name => $amount) $this->link($this->item(['name' => $name, 'amount' => $amount]));
        $this->item(['name' => 'تركيبٌ مرةً واحدة', 'period' => 'once', 'amount' => '', 'currency' => null, 'seen_on' => null, 'price_url' => null]);
        $h = $this->phone($this->rep);
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.market', true)->assertJsonPath('data.access.presence', false);
        $x = $this->declared($h->getJson(self::B), 'mobile.ops.strategy.market');
        $this->assertSame([[['key' => (string) $this->co->id, 'label' => $x['companies'][0]['label']]], (string) $this->co->id, '1 من 3 أرخصُ من سعرنا.', 45, true, false], [$x['companies'], $x['company'], $x['sentence'], $x['price_days'], $x['may_price'], $x['prices_hidden']]);
        $offer = $x['offers'][0];
        $this->assertSame(['50.000', 'KWD', 3, '55.000', $a->id], [$offer['ours']['price']['amount'], $offer['ours']['price']['currency'], $offer['among']['count'], $offer['among']['middle']['amount'], $offer['items'][0]['id']]);
        $this->assertSame(['45.000', '2026-07-01', 1, 'https://rival.example.test/plans', $this->rep->name, null], [$offer['items'][0]['price']['money']['amount'], $offer['items'][0]['price']['seen_on'], $offer['items'][0]['price']['age'], $offer['items'][0]['price']['url'], $offer['items'][0]['price']['by'], $offer['items'][0]['price']['not_now']]);
        $this->assertSame([true, 'أرخص منا بـ10٪', '-10'], [$offer['items'][0]['beside']['compared'], $offer['items'][0]['beside']['said'], $offer['items'][0]['beside']['percent']]);
        $this->assertSame(['تركيبٌ مرةً واحدة', null, null, 1, 1], [$x['loose'][0]['name'], $x['loose'][0]['price'], $x['loose'][0]['ours'], $x['gaps']['none'], $x['gaps']['loose']]);
        $this->assertSame([4, '2026-07-01', 'من 45 ديناراً', 'الكويت'], [$x['rivals'][0]['items'], $x['rivals'][0]['last_seen_on'], $x['rivals'][0]['undated'], $x['rivals'][0]['market']]);
        // قديمٌ لا يُقارن، ويُقال لماذا
        $this->travelTo('2026-09-01 09:00');
        $x = $this->declared($this->phone($this->rep)->getJson(self::B), 'mobile.ops.strategy.market');
        $this->assertSame(['لا سعرَ يُقارن اليوم.', 'لا يُقارن', null, 3], [$x['sentence'], $x['offers'][0]['items'][0]['beside']['said'], $x['offers'][0]['among'], $x['gaps']['old']]);
        $this->assertStringContainsString('سعرٌ قديم', $x['offers'][0]['items'][0]['price']['not_now']);
    }

    public function test_المنافسُ_بتاريخ_أسعاره_وسعرٌ_يُسجَّل_مرةً_واحدة(): void
    {
        $i = $this->link($this->item());
        RivalDesk::withdraw($this->rep, $i, CompetitorPrice::sole()->id, 'قرأتُه خطأً');
        $this->watch();
        $h = $this->phone($this->rep);
        $url = self::B . "/items/{$i->id}/prices";
        $h->postJson($url, $this->seen(['amount' => 'أربعون']), ['Idempotency-Key' => 'k-0'])->assertStatus(422)->assertJsonValidationErrors('amount');
        $h->postJson($url, $this->seen(['seen_on' => '2026-07-03']))->assertStatus(422)->assertJsonValidationErrors('seen_on');
        $x = $this->declared($h->postJson($url, $this->seen(), ['Idempotency-Key' => 'k-1']), 'mobile.ops.strategy.price', 'post', 201);
        $this->assertSame(['40.500', '2026-07-02', $this->rep->name, 2], [$x['item']['price']['money']['amount'], $x['item']['price']['seen_on'], $x['item']['price']['by'], count($x['item']['history'])]);
        $h->postJson($url, $this->seen(), ['Idempotency-Key' => 'k-1'])->assertCreated()->assertJsonPath('data.price_id', $x['price_id']);
        $h->postJson($url, $this->seen(['amount' => '41']), ['Idempotency-Key' => 'k-1'])->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(2, CompetitorPrice::count());
        // إعادةُ الطلب بعد سحب الحق لا تعيد ما حُفظ من جوابه
        foreach ([['matrix' => ['competitors' => ['v' => 1], 'services' => ['v' => 1]]], ['matrix' => self::marketMatrix(), 'field_rules' => ['competitors' => ['priceFrom' => 'hide']]]] as $less) {
            $this->without($this->rep, $less)->postJson($url, $this->seen(), ['Idempotency-Key' => 'k-1'])->assertForbidden();
        }
        $h = $this->without($this->rep, ['field_rules' => []]);
        $x = $this->declared($h->getJson(self::B . '/rivals/' . $this->rival->id), 'mobile.ops.strategy.rival');
        $this->assertSame(['متاجر الخليج', 'باقة النمو', 'قرأتُه خطأً', 'أسعار باقاتهم', 'read'], [$x['name'], $x['items'][0]['name'], $x['items'][0]['history'][1]['withdrawn'], $x['pages'][0]['name'], $x['pages'][0]['state']]);
        // لا رابطَ داخلياً في ردّ
        $this->assertStringNotContainsString((string) parse_url(route('market.index'), PHP_URL_PATH) . '/', (string) json_encode($x, JSON_UNESCAPED_SLASHES));
    }

    public function test_ما_تغيّر_في_صفحةٍ_يُقرأ_حتى_ما_رآه(): void
    {
        $this->travelTo('2026-07-02 10:00');
        $p = $this->watch();
        $this->next('2026-07-03', ['باقة البداية 20 د.ك شهرياً', 'باقة النمو 39 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
        $h = $this->phone($this->rep);
        $x = $this->declared($h->getJson(self::B . '/pages'), 'mobile.ops.strategy.pages');
        $one = $x['items'][0];
        $this->assertSame([$p->id, 1, ['باقة النمو 39 د.ك شهرياً'], [], true, false], [$one['id'], $one['waiting'], $one['news'][0]['added'], $one['news'][0]['was'], $x['may_read'], $x['text_hidden']]);
        // خبرٌ بعد أن فتح الصفحة: يبقى منتظراً
        $this->next('2026-07-04', ['باقة البداية 20 د.ك شهرياً', 'باقة النمو 37 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
        $h = $this->phone($this->rep);
        $h->postJson(self::B . "/pages/{$p->id}/read", [])->assertStatus(422);
        $send = fn ($h) => $h->postJson(self::B . "/pages/{$p->id}/read", ['change' => $one['news'][0]['id']], ['Idempotency-Key' => 'r-1']);
        $x = $this->declared($send($h), 'mobile.ops.strategy.page_read', 'post');
        $this->assertSame([1, null], [$x['waiting'], $x['news'][0]['done']]);
        $this->assertStringContainsString($this->rep->name, $x['news'][1]['done']);
        $send($this->without($this->rep, ['matrix' => ['competitors' => ['v' => 1]]]))->assertForbidden();
        // وما تعذّر ليس تغيُّراً
        $this->web[self::PAGE] = false;
        $this->travelTo('2026-07-05 10:00');
        $this->artisan('hub:page-watch')->assertExitCode(0);
        $x = $this->declared($this->phone($this->rep)->getJson(self::B . '/pages'), 'mobile.ops.strategy.pages')['items'][0];
        $this->assertSame([true, 'failed', 1], [$x['miss'], $x['state'], $x['waiting']]);
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $i = $this->link($this->item());
        $p = $this->watch();
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $tries = function (User $u, int $status) use ($i, $p) {
            $h = $this->phone($u);
            $h->postJson(self::B . "/items/{$i->id}/prices", $this->seen())->assertStatus($status);
            $h->postJson(self::B . "/pages/{$p->id}/read", ['change' => 1])->assertStatus($status);
        };
        $far = $this->reader([$other->id], self::marketMatrix());
        $h = $this->phone($far);
        $x = $this->declared($h->getJson(self::B), 'mobile.ops.strategy.market');
        $this->assertSame([(string) $other->id, [], []], [$x['company'], $x['offers'], $x['loose']]);
        foreach (['', '/pages', "/rivals/{$this->rival->id}"] as $at) $h->getJson(self::B . "{$at}?company={$this->co->id}")->assertNotFound()->assertJsonPath('message', 'هذه الشركة خارج ما يظهر لحسابك');
        $this->assertSame([], $h->getJson(self::B . "/rivals/{$this->rival->id}")->assertOk()->json('data.items'), 'المنافسُ بلا شركة، وأصنافُه لمن كتبها');
        $tries($far, 404);
        // بلا الوحدة، ومحدودٌ بمشاريع أو بعملاء
        $client = $this->reader([$this->co->id], self::marketMatrix());
        $client->update(['clients' => [(string) Client::create(['name' => 'عميل', 'company_id' => $this->co->id])->id]]);
        foreach ([$this->reader([$this->co->id], ['services' => ['v' => 1]]), $this->reader([$this->co->id], self::marketMatrix(), ['scope' => 'proj']), $client->refresh()] as $u) {
            $h = $this->phone($u);
            foreach (['', '/pages', "/rivals/{$this->rival->id}"] as $at) $h->getJson(self::B . $at)->assertForbidden();
            $h->getJson('/api/mobile/v1/ops/overview')->assertJsonPath('data.access.market', false);
            $tries($u, 403);
        }
        // يقرأ ولا يكتب
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1], 'services' => ['v' => 1]]);
        $this->phone($eyes)->getJson(self::B)->assertOk()->assertJsonPath('data.may_price', false);
        $tries($eyes, 403);
        // وحسابُ العميل لا يعرف أن القسمَ موجود
        $h = $this->phone($this->clientAccount());
        foreach (['market', 'market/pages', 'markets', 'presence', 'value', 'processes'] as $at) $h->getJson("/api/mobile/v1/ops/strategy/{$at}")->assertNotFound();
        $this->feature(SectionAccess::MARKET, null, false);
        $this->phone($this->rep)->getJson(self::B)->assertForbidden();
        $tries($this->rep, 403);
        $this->assertSame(1, CompetitorPrice::count());
    }

    public function test_من_حُجبت_عنه_الأسعارُ_لا_يصله_ما_يدلُّ_عليها(): void
    {
        $this->rival->update(['pricing' => 'من 733 في الشهر']);
        $i = $this->link($this->item(['amount' => '44.733']));
        $this->watch();
        $this->next('2026-07-03', ['باقة النمو 44.733 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
        $u = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'hide']]]);
        $h = $this->phone($u);
        foreach (['mobile.ops.strategy.market' => self::B, 'mobile.ops.strategy.rival' => self::B . '/rivals/' . $this->rival->id, 'mobile.ops.strategy.pages' => self::B . '/pages'] as $name => $url) {
            $res = $h->getJson($url);
            $this->declared($res, $name);
            $this->assertStringNotContainsString('733', static::withoutOpaqueIds((string) $res->getContent()), $name);
        }
        $x = $h->getJson(self::B)->json('data');
        $this->assertSame([true, false, true, null, null, 'أسعارُ المنافسين محجوبةٌ عن دورك'], [$x['prices_hidden'], $x['may_price'], $x['offers'][0]['items'][0]['price_hidden'], $x['offers'][0]['items'][0]['price'], $x['offers'][0]['items'][0]['beside']['percent'], $x['offers'][0]['items'][0]['beside']['why'][0]]);
        $h->postJson(self::B . "/items/{$i->id}/prices", $this->seen())->assertForbidden();
        // وصنفُنا الذي لا يقرؤه لا يُسمّى
        $res = $this->phone($this->reader([$this->co->id], ['competitors' => ['v' => 1]]))->getJson(self::B);
        $x = $this->declared($res, 'mobile.ops.strategy.market');
        $this->assertSame(['hidden', null], [$x['loose'][0]['ours']['state'], $x['loose'][0]['ours']['name']]);
        $this->assertStringNotContainsString('باقة المتاجر', (string) json_encode($x, JSON_UNESCAPED_UNICODE));
    }
}
