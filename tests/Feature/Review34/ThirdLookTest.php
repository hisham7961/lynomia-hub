<?php

namespace Tests\Feature\Review34;

use App\Models\Flow;
use App\Models\LawRuleVersion;
use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Models\OutboxMessage;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Sources\SourceMarks;
use App\Support\Law\Sources\SourceWatch;
use App\Support\Platform\Outward\Outward;
use App\Support\Platform\Outward\OutwardRelease;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Law\RuleFixture;
use Tests\TestCase;

/** النظرةُ الثالثة: السطرُ المعلَّم داخل مادّةٍ مقسَّمة، وما يبقى بعد رفع العلامة، ورسالةُ المسار المحذوف */
class ThirdLookTest extends TestCase
{
    use RuleFixture;

    private string $html = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('hub.dns', fn () => ['93.184.216.34']);
        Http::fake(fn (Request $r) => str_ends_with($r->url(), '/robots.txt') ? Http::response('', 404) : Http::response($this->html, 200, ['Content-Type' => 'text/html; charset=utf-8']));
        config(['mail.default' => 'array']);
        $this->bootRules();
    }

    /** @param list<string> $lines */
    private function read(array $lines): string
    {
        $this->html = '<body>' . implode('', array_map(fn ($l) => "<p>{$l}</p>", $lines)) . '</body>';
        $said = SourceWatch::look($this->text->id);
        $this->travel(25)->hours();

        return $said;
    }

    /** علّم الكاتبُ السطرَ الذي فيه المبلغ @param \Closure(string): list<string> $law */
    private function marked(\Closure $law): void
    {
        SourceWatch::set($this->writer, $this->text, true);
        $this->read($law('5000'));
        $this->assertSame('changed', $this->read($law('6000')));
        $c = LawSourceChange::sole();
        SourceMarks::skip($this->writer, $c, 0);
        SourceWatch::done($this->writer, $c, 'قرأته ونظرت فيه');
        $this->coverage();
    }

    private function signed(string $article): LawRuleVersion
    {
        $v = $this->ready(['cites' => [['source' => $this->text->id, 'article' => $article, 'quote' => null]]]);
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v->fresh(), RuleDesk::seen($v->fresh())));

        return $v->fresh();
    }

    /** @return array<string, array{0: string}> */
    public static function parts(): array
    {
        return ['فقرات' => ['فقرة'], 'بنود' => ['بند']];
    }

    #[DataProvider('parts')]
    public function test_an_amount_in_a_later_part_of_the_cited_article_flags_its_rule(string $part): void
    {
        $law = fn (string $n) => ['مادة 1: رأسُ المال', "{$part} أ: كلامٌ أوّل", "{$part} ب: كلامٌ ثانٍ", 'كلامٌ يتبعه', "{$part} ج: كلامٌ ثالث", "ولا يقلُّ عن {$n} دينار", 'مادة 2: الدفاتر', 'تُحفظ الدفاتر'];
        $this->marked($law);
        $v = $this->passed($this->ready(['cites' => [['source' => $this->text->id, 'article' => 'مادة 1', 'quote' => null]]]));
        $this->assertSame('marked', $this->read($law('50000')));
        $this->assertNotNull($v->fresh()->review_at, 'تغيّر المبلغُ داخل المادة 1 ولم تُوسم القاعدةُ المستندةُ إليها');
    }

    public function test_taking_the_mark_off_does_not_let_a_rule_signed_before_the_change_be_approved(): void
    {
        $law = fn (string $n) => ['مادة 1: رأسُ المال', "ولا يقلُّ عن {$n} دينار", 'مادة 2: الدفاتر', 'تُحفظ الدفاتر'];
        $this->marked($law);
        $v = $this->signed('مادة 1');
        $this->travel(1)->minutes();
        $this->assertSame('marked', $this->read($law('50000')));
        $this->assertNotNull(RuleDesk::unapprovable($this->second, $v->fresh()));
        SourceMarks::unskip($this->writer, $this->text, (string) LawSourceWatch::sole()->skips[0]['id']);
        $this->assertNotNull(RuleDesk::unapprovable($this->second, $v->fresh()), 'رُفعت العلامةُ فنُسي أن المبلغ تغيّر بعد التوقيع');
    }

    public function test_a_message_of_a_deleted_flow_leaves_only_as_it_was_read_and_only_where_it_was_queued(): void
    {
        $this->actingAs($this->owner);
        $f = Flow::create(['name' => 'م', 'module' => 'companies', 'event' => 'created', 'enabled' => true, 'actions' => [['type' => 'mail', 'to_email' => 'p@outside.test', 'text' => 'نصّ']]]);
        $new = fn () => OutboxMessage::create(Outward::of($f) + ['kind' => 'flow', 'channel' => 'mail', 'target' => 'p@outside.test', 'text' => 'نصّ', 'state' => 'queued', 'created_at' => now()]);
        [$a, $b] = [$new(), $new()];
        $f->delete();
        DB::table('outbox')->where('id', $b->id)->update(['target' => 'thief@else.test']);
        $this->artisan('hub:outbox');
        $this->assertSame([Outward::GONE, Outward::OTHER], [$a->refresh()->error, $b->refresh()->error]);
        $seen = Outward::said('mail', 'p@outside.test', 'نصّ');
        DB::table('outbox')->where('id', $a->id)->update(['text' => 'غيرُه']);
        $this->assertFalse(OutwardRelease::release($this->owner, 'outbox', (string) $a->id, $seen));
        DB::table('outbox')->where('id', $a->id)->update(['text' => 'نصّ']);
        $this->assertTrue(OutwardRelease::release($this->owner, 'outbox', (string) $a->id, $seen));
        DB::table('outbox')->where('id', $a->id)->update(['target' => 'thief@else.test']);
        $this->artisan('hub:outbox');
        $this->assertSame(Outward::OTHER, $a->refresh()->error);
    }
}
