<?php

namespace Tests\Feature\HiddenFields;

use App\Support\Connect\Said;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\Support\HiddenFields\Sweep;
use Tests\TestCase;

/**
 * D-073: الشاشاتُ المدموجةُ من Premier عربيّةٌ كلُّها. ما يُكتب بحروفٍ لاتينيّةٍ اسمٌ أو رمزٌ، وكلُّها في `NAMES`.
 * تُقرأ مرّتين: مفتوحةً على عالَم المسح (فتُرى الكلماتُ الآتيةُ من الأصناف)، وقوالبَ (فتُرى الفروعُ التي لا يفتحها العالَم).
 */
class MergedScreensSpeakArabicTest extends TestCase
{
    use Sweep;

    /** منتجاتٌ وصيغٌ وعملاتٌ ورموزٌ تُكتب كما هي. */
    private const NAMES = [
        'Hub', 'Instagram', 'SaaS', 'Uptime', 'Kuma', 'SLA', 'Asia', 'Kuwait', 'completed',
        'CSV', 'Excel', 'JSON', 'OFX', 'CAMT', 'PDF', 'TXT', 'UTF', 'ISO', 'https', 'BEGIN', 'PRIVATE', 'KEY',
        'KWD', 'USD', 'EUR', 'GBP', 'SAR', 'AED', 'QAR', 'BHD', 'OMR', 'EGP', 'JOD',
    ];

    private const VIEWS = ['ask', 'companybooks', 'companychanges', 'companycustomers', 'companyoutlook', 'companysales', 'companystock', 'compliance', 'connect', 'law', 'market', 'markets', 'presence', 'processes',
        'reportcenter', 'sourcereview', 'sourcerules', 'sources', 'storesales', 'strategy', 'value', 'workforce', 'partials/charts'];

    private const ALONE = ['closing', 'pricing', 'pricing_body', 'pricing_orders', 'modules/custom/decisions'];

    public function test_an_opened_screen_has_no_english_left(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('العالَمُ المزروعُ لـSQLite (`SweepGuardTest`)، والكلماتُ من الشيفرة لا من المحرّك');
        $this->begin();
        $providers = array_map(fn (string $f) => '/admin/connect/catalogue/' . basename($f, '.php'), array_diff(glob(resource_path('connect/*.php')) ?: [], [resource_path('connect/catalogue.php')]));
        $found = $opened = [];
        foreach (['providers' => $providers] + $this->opened as $door => $urls) {
            if (str_starts_with($door, 'mobile.')) continue;
            foreach ($urls as $u) {
                [$code, $body] = $this->open($u);
                if ($code !== 200 || ! str_contains($body, '<main')) continue;   // تنزيلُ ملفٍّ، أو ما لا يُفتح في هذا العالَم
                $opened[$door] = ($opened[$door] ?? 0) + 1;
                // تعليماتُ المزوّد تسمّي أزرارَ لوحته كما يراها فيها، داخل جملةٍ عربيّة: فالمرفوضُ هنا ما ليس في جملةٍ عربيّة
                $said = $door === 'providers' || str_starts_with($door, 'connect.') ? array_filter(self::said($body), fn ($s) => preg_match('/\p{Arabic}/u', $s) !== 1) : self::said($body);
                foreach (self::left($said) as $w => $in) $found["$door $w"] ??= $in;
            }
        }
        $this->assertGreaterThan(45, $opened['providers']);
        $this->assertGreaterThan(40, count($opened), 'أقسامٌ فُتحت');
        $this->assertSame([], $found);
    }

    public function test_a_template_has_no_english_left_even_where_it_did_not_open(): void
    {
        $found = [];
        $files = Finder::create()->files()->name('*.blade.php')->in(array_map(fn ($d) => resource_path("views/$d"), self::VIEWS))->append(array_map(fn ($f) => new \SplFileInfo(resource_path("views/$f.blade.php")), self::ALONE));
        $n = 0;
        foreach ($files as $f) {
            $n++;
            foreach (self::left(self::written((string) file_get_contents($f->getPathname()))) as $w => $in) $found[basename($f->getPathname()) . ' ' . $w] = $in;
        }
        $this->assertGreaterThan(80, $n);
        $this->assertSame([], $found);
    }

    public function test_the_reading_sees_english_where_it_is(): void
    {
        $page = '<main><p>المبيعات overdue</p><input placeholder="Search here"><code>raw_code</code><script>let x</script><a href="/x">https://a.example/refunds</a></main>';
        $this->assertSame(['overdue', 'Search', 'here'], array_keys(self::left(self::said($page))));
        $this->assertSame(['Loading', 'Close'], array_keys(self::left(self::written('@if (count($rows) > (1)) <b title="Close">{{ $total }} Loading</b> @endif @php $x = "hidden words"; @endphp {{-- note --}}'))));
        // وما لا اسمَ عربيّاً له من صفحات الوثائق يعود رمزُه، فتُسقطه القراءة
        $this->assertSame('الطلبات', Said::of('documents', 'orders'));
        $this->assertSame('السعودية (api-sa)', Said::of('choices', 'api-sa'));
        $this->assertSame('unheard_of', Said::of('documents', 'unheard_of'));
    }

    /** @return list<string> ما يُقرأ أو يُسمع من الصفحة */
    private static function said(string $html): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $x = new \DOMXPath($dom);
        $quiet = implode(' or ', array_map(fn ($t) => "ancestor::$t", ['script', 'style', 'code', 'kbd', 'pre', 'textarea', 'template']));
        $attrs = implode(' | ', array_map(fn ($a) => "//main//@$a", ['aria-label', 'title', 'alt', 'data-confirm', 'data-label', 'data-tip'])) . ' | //main//*[not(@dir="ltr")]/@placeholder';   // حقلٌ يُكتب لاتينيّاً مثالُه بصيغته
        $out = [];
        foreach ([...($x->query("//main//text()[not($quiet)]") ?: []), ...($x->query($attrs) ?: [])] as $node) $out[] = (string) $node->nodeValue;

        return $out;
    }

    /** @return list<string> نصُّ القالب وسماتُه المقروءة دون شيفرته */
    private static function written(string $blade): array
    {
        $s = (string) preg_replace(['/\{\{--.*?--\}\}/s', '/@php\b(?!\s*\().*?@endphp/s', '~<(script|style|code|pre|kbd)\b.*?</\1>~s', '/\{\{.*?\}\}|\{!!.*?!!\}/s', '/@[a-zA-Z]+\s*(\((?:[^()]++|(?1))*\))?/'], ' ', $blade);
        preg_match_all('/\b(?:aria-label|title|placeholder|alt|data-confirm)="([^"]*)"/', $s, $m);

        return [(string) preg_replace('/<[^>]*>/', ' ', $s), ...$m[1]];
    }

    /** @param list<string> $said @return array<string, string> الكلمةُ ⇒ حيث قيلت. والرابطُ والبريدُ والنطاقُ واسمُ العمود ليست كلمات */
    private static function left(array $said): array
    {
        $out = [];
        foreach ($said as $s) {
            $s = trim((string) preg_replace(['~https?://\S+|[\w.-]+@[\w.-]+|\b[A-Za-z][\w-]*(?:\.[\w-]+)+(?:/\S*)?~', '/\s+/u'], ' ', $s));
            preg_match_all("/(?<![\\w#])[A-Za-z][A-Za-z']{2,}(?!\\w)/", $s, $m);
            foreach (array_diff($m[0], self::NAMES) as $w) $out[$w] ??= mb_substr($s, 0, 120);
        }

        return $out;
    }
}
