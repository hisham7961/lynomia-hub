<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\WatchedPage;
use App\Models\User;
use App\Support\Insights\Strategy\Market\PageBook;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Market\PageWatch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** موقعُ منافسٍ في الذاكرة: ما يجيب به كلُّ عنوان، وما طُلب منه. لا شبكةَ حقيقية */
trait PageFixture
{
    use MarketFixture;

    protected const PAGE = 'https://rival.example.test/plans';

    /** العنوانُ ⇒ [الحالُ، النصُّ، الرؤوس] أو نصٌّ وحدَه، أو false لاتصالٍ مقطوع، أو دالةٌ تُنادى حين يُطلب @var array<string, mixed> */
    protected array $web = [];

    /** @var list<string> */
    protected array $asked = [];

    protected function bootPages(): void
    {
        $this->bootMarket();
        Sleep::fake(syncWithCarbon: true);   // انتظارُ الدور بين طلبين إلى الموقع: تتقدّم الساعةُ ولا ننتظر
        $this->web = ['https://rival.example.test/robots.txt' => [404, '', []], self::PAGE => self::html(['باقة البداية 20 د.ك شهرياً', 'باقة النمو 45 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات'])];
        Http::fake(function (Request $r) {
            $this->asked[] = $r->url();
            $a = $this->web[$r->url()] ?? [404, 'لا صفحةَ هنا', []];
            if ($a instanceof \Closure) $a = $a();
            if ($a === false) throw new ConnectionException('انقطع الاتصال');
            [$status, $body, $head] = is_array($a) ? $a : [200, $a, []];

            return Http::response($body, $status, $head + ['Content-Type' => 'text/html; charset=utf-8']);
        });
    }

    /** @param list<string> $lines */
    protected static function html(array $lines, string $title = 'باقات متاجر الخليج'): string
    {
        return "<!doctype html><html lang=ar><head><title>{$title}</title><style>.a{}</style></head><body><script>var t = 1;</script><h1>{$title}</h1><p>" . implode('</p><p>', $lines) . '</p></body></html>';
    }

    /** صفحةُ صنفٍ تعلن سعرَه بياناً، ويقوله نصُّها */
    protected static function product(string $name, string $price, string $shown, string $currency = 'KWD', string $more = ''): string
    {
        $data = json_encode(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $name, 'offers' => ['@type' => 'Offer', 'price' => $price, 'priceCurrency' => $currency]], JSON_UNESCAPED_UNICODE);

        return self::html([$shown, 'يصلك خلال يومين إلى باب البيت في كل الكويت' . $more], $name) . '<script type="application/ld+json">' . $data . '</script>';
    }

    /** @param array<string, mixed> $x */
    protected function watch(array $x = [], ?User $u = null): WatchedPage
    {
        $p = PageDesk::add($u ?? $this->rep, (string) $this->co->id, $x + ['url' => self::PAGE, 'name' => 'أسعار باقاتهم', 'rival' => $this->rival->id]);
        PageWatch::look($p->id);

        return $p->refresh();
    }

    /** @param list<string> $lines */
    protected function next(string $day, array $lines): void
    {
        $this->travelTo($day . ' 10:00');
        $this->web[self::PAGE] = self::html($lines);
        $this->artisan('hub:page-watch')->assertExitCode(0);
    }

    /** @return array<string, mixed> */
    protected function shown(WatchedPage $p, ?User $u = null): array
    {
        foreach (PageBook::pages($u ?? $this->rep, (string) $this->co->id) as $r) if ($r['id'] === $p->id) return $r;
        $this->fail('الصفحةُ لا تظهر');
    }

    /** @return list<string> */
    protected function alerts(string $like = 'market:page:%'): array
    {
        return DB::table('alert_instances')->where('dedup_key', 'like', $like)->where('status', '!=', 'resolved')->orderBy('id')->pluck('title')->all();
    }
}
