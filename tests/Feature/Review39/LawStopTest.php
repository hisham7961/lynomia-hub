<?php

namespace Tests\Feature\Review39;

use App\Models\LawRuleVersion;
use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Sources\LawText;
use App\Support\Law\Sources\SourceWatch;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** E-074: نصٌّ رسميٌّ تغيّر يُقال وتُذكر قواعدُه، ولا تتغيّر به قاعدةٌ. ولا تُلمس شبكةٌ حقيقية */
class LawStopTest extends TestCase
{
    use \Tests\Feature\Law\RuleFixture;

    private const PAGE = 'https://law.example.test/text';

    private const LINES = ['بند 1: سطرٌ تجريبيٌّ أوّلُ لا يعني شيئاً', 'بند 2: سطرٌ تجريبيٌّ ثانٍ لا يعني شيئاً', '2027/01/01'];

    /** @var array<string, string|array{0: int, 1: string}|false|\Closure> */
    private array $web = [];

    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('hub.dns', fn () => ['93.184.216.34']);
        Http::fake(function (Request $r) {
            $this->asked[] = $r->url();
            if (str_ends_with($r->url(), '/robots.txt')) return Http::response('', 404);
            $a = $this->web[$r->url()] ?? [404, 'لا صفحة'];
            if ($a instanceof \Closure) $a = $a();
            if ($a === false) throw new ConnectionException('انقطع');
            [$code, $body] = is_array($a) ? $a : [200, $a];

            return Http::response($body, $code, ['Content-Type' => 'text/html; charset=utf-8']);
        });
        $this->bootRules();
        $this->page(self::LINES);
    }

    /** @param list<string> $lines */
    private function page(array $lines): void
    {
        $this->web[self::PAGE] = '<html><head><title>نصّ</title></head><body>' . implode('', array_map(fn ($l) => "<p>{$l}</p>", $lines)) . '</body></html>';
    }

    /** شُغّلت وقُرئت أوّلَ مرّة، ومرّ يوم */
    private function watched(): void
    {
        SourceWatch::set($this->writer, $this->text, true);
        $this->assertSame('first', SourceWatch::look($this->text->id));
        $this->travel(25)->hours();
    }

    /** إخفاقان ثم إيقافٌ طويلٌ ثم إخفاق: الإيقافُ لا يُحسب ولا يمحو ما قبله */
    public function test_a_stop_between_real_failures_neither_counts_nor_forgets(): void
    {
        $this->watched();
        $this->web[self::PAGE] = [503, ''];
        $alerts = fn () => DB::table('alert_instances')->where('title', 'like', '%لا نقدر على قراءة%')->count();
        for ($i = 0; $i < 2; $i++) { $this->artisan('hub:law-sources'); $this->travel(25)->hours(); }
        $this->assertSame([2, 0], [(int) LawSourceWatch::query()->sole()->misses, $alerts()]);
        \App\Support\Research\Rules\ReadingStop::stop($this->owner, 'مراجعة');
        for ($i = 0; $i < 5; $i++) { $this->artisan('hub:law-sources'); $this->travel(1)->days(); }
        $this->assertSame([2, 0, 'failed'], [(int) LawSourceWatch::query()->sole()->misses, $alerts(), LawSourceWatch::query()->sole()->last]);
        \App\Support\Research\Rules\ReadingStop::go($this->owner);
        $this->travel(2)->hours();
        $this->artisan('hub:law-sources');
        $this->assertSame([3, 1], [(int) LawSourceWatch::query()->sole()->misses, $alerts()]);
    }

    public function test_after_a_long_stop_the_page_says_it_was_not_read(): void
    {
        $this->watched();
        \App\Support\Research\Rules\ReadingStop::stop($this->owner, 'مراجعة');
        for ($i = 0; $i < 20; $i++) { $this->artisan('hub:law-sources'); $this->travel(1)->days(); }
        $this->assertStringContainsString('أوقف', SourceWatch::say(LawSourceWatch::query()->sole()));
    }
}
