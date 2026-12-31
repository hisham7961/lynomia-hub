<?php

namespace Tests\Feature\AskHub;

use App\Models\AiProvider;
use App\Models\Setting;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Metrics\MirrorFixture;

/** رمزُ صنفٍ أو حسابٍ من ثماني خاناتٍ أو أكثر ليس هاتفاً: السؤالُ عن المخزون والمبيعات والربح يمرّ تحت سقفٍ سري. والعميلُ وهاتفُه في اسمه لا يمرّ */
class AskProductCodesTest extends AskReadyCase
{
    use MirrorFixture;

    /** @var list<string> ما خرج في كلِّ نداء */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:25', config('app.timezone')));
        $this->co = $this->alpha;
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src);
        $this->supplied();
        $this->booksOn();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '10']);
        Cache::forget('settings:all');
        AiProvider::query()->orderBy('id')->firstOrFail()->forceFill(['max_classification' => C::CONFIDENTIAL])->save();

        // رمزان: ثماني خانات، وباركودٌ لا يصحّ رقمُ تحقّقه فلا يعرفه إلا موضعُه
        $this->item(11, 'عطر العود 24"');
        $this->item(12, 'كريم الشمس');
        foreach ([11 => '62812345', 12 => '6281234567890'] as $id => $code) DB::table('odoo_products')->where('odoo_id', $id)->update(['default_code' => $code]);
        $this->customer(7, 'خالد (99887766)');
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01', '2026-12-20'] as $d) $this->order($d, [[11, '5000', ['quantity' => '45']], [12, '300', ['quantity' => '9']]]);
        $this->stock(11, '6');
        $this->stock(12, '2');
        $this->account(10, '1010', 'البنك', 'asset_cash');
        $this->account(40, '40010001', 'مبيعات', 'income');
        $this->entry('2026-10-10', [[10, '700', '0'], [40, '0', '700']]);
        $this->entry('2026-11-10', [[10, '900', '0'], [40, '0', '900']]);
    }

    private function ask(string $tool, array $args): array
    {
        Http::fake(function ($req) use ($tool, $args) {
            $this->sent[] = (string) json_encode(((array) json_decode((string) $req->body(), true))['messages'], JSON_UNESCAPED_UNICODE);

            return Http::response(count($this->sent) === 1 ? LiteLlmFixtures::toolCall([['name' => $tool, 'args' => $args]])
                : LiteLlmFixtures::answer('هذه هي القائمة كما في الشاشة [#1].', LiteLlmFixtures::usage()));
        });

        return AskPipeline::ask('ماذا في القائمة؟', $this->asker, new LiteLlmAskGenerator());
    }

    /** @return array<string, array{0: string, 1: array<string, string>, 2: string}> */
    public static function tools(): array
    {
        return [
            'المخزون' => ['hub_stock_cover', ['state' => 'all'], '62812345'],
            'المبيعات بالمنتج' => ['hub_sales_change', ['by' => 'product'], '6281234567890'],
            'الربح' => ['hub_books_profit', ['from' => '2026-11-01', 'to' => '2026-11-30'], '40010001'],
        ];
    }

    /** @param array<string, string> $args */
    #[DataProvider('tools')]
    public function test_رمزُ_الصنف_والحساب_يمرّ_تحت_سقفٍ_سري(string $tool, array $args, string $code): void
    {
        $r = $this->ask($tool, $args);

        $this->assertTrue($r['ok'], $r['failure'] . ' ' . $r['message']);
        $this->assertStringContainsString($code, $this->sent[1], 'النتيجةُ فيها الرمزُ كما هو');
    }

    public function test_وعميلٌ_هاتفُه_في_اسمه_لا_يمرّ(): void
    {
        $r = $this->ask('hub_sales_change', ['by' => 'customer']);

        $this->assertSame([false, AskFailures::ABOVE_CEILING], [$r['ok'], $r['failure']]);
        $this->assertCount(1, $this->sent, 'خرج السؤالُ وحدَه');
    }
}
