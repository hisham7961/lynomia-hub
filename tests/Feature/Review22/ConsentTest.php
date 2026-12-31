<?php

namespace Tests\Feature\Review22;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Manifest\Manifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\TestCase;

/**
 * سؤالُ سلّة عن الطلبات لا يذكر متجراً: هو متجرُ من وافق آخرَ مرّة. فإن وافق متجرٌ آخرُ أُمسك المصدرُ حتى يُرى، إلا حيث جاء
 * الجوابُ بحقٍّ قصيرٍ وحده.
 */
class ConsentTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;

    private Manifest $salla;

    private ConnectAccount $account;

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 12:00:00');
        $this->openTheWorld();
        $this->openTheWire(clockGoesOn: true);
        $this->salla = Manifest::of(require resource_path('connect/salla.php'));
        [$this->account, $this->source] = $this->connected($this->salla, $this->ours, key: '555001', currency: 'SAR');
    }

    /** وافق صاحبُ متجرٍ آخر، وهذا ما ردّته سلّة @param array<string, string> $more */
    private function anotherShopAgreed(array $more): void
    {
        $this->provider($this->salla, ['auth' => [Http::response(['access_token' => 'invented-short-of-another-shop', 'expires' => 1_209_600, 'scope' => implode(' ', $this->salla->auth['reads'])] + $more)]]);
        $desk = app(AccountDesk::class);
        parse_str((string) parse_url($desk->consentPage($this->account->refresh(), $this->owner), PHP_URL_QUERY), $asked);
        $desk->consented($this->account->refresh(), $asked['state'], 'the-code', $this->owner);
    }

    public function test_وافق_متجر_اخر_وجوابه_بلا_رمز_تحديث_فتقرا_طلباته_باسم_المتجر_الاول(): void
    {
        // شاهد: برمز تحديثٍ آخر لا يُقرأ حتى يُرى المتجرُ من جديد
        $this->anotherShopAgreed(['refresh_token' => 'invented-lasting-of-another-shop']);
        $this->assertSame(ConnectSource::NOT_SEEN_AGAIN, $this->source->refresh()->held_back_why);
        $this->source->update(['held_back_at' => null, 'held_back_why' => null]);

        $this->anotherShopAgreed([]);
        $read = $this->readOut($this->source->refresh(), 'orders');
        $with = array_values(array_unique(array_merge(...array_map(static fn ($one): array => $one->header('Authorization'), $this->sent))));
        $this->assertSame([], $read['pages'], 'قُرئت طلباتٌ باسم المتجر الأوّل بحقِّ متجرٍ آخر: '.implode('، ', $with));
    }
}
