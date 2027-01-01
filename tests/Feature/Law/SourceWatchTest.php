<?php

namespace Tests\Feature\Law;

use App\Models\LawRuleVersion;
use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\RuleWords;
use App\Support\Law\Sources\LawText;
use App\Support\Law\Sources\SourceWatch;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** E-074: نصٌّ رسميٌّ تغيّر يُقال وتُذكر قواعدُه، ولا تتغيّر به قاعدةٌ. ولا تُلمس شبكةٌ حقيقية */
class SourceWatchTest extends TestCase
{
    use RuleFixture;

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

    /** أوقف المالكُ القراءةَ من الإنترنت (C-050): لا إخفاقَ على النصّ ولا تنبيهَ إنه لا يُقرأ، ويعود حين تعود */
    public function test_our_own_stop_is_not_a_failure_of_the_text(): void
    {
        $this->watched();
        \App\Support\Research\Rules\ReadingStop::stop($this->owner, 'مراجعة شكوى');
        $this->asked = [];
        for ($i = 0; $i < 5; $i++) {
            $this->artisan('hub:law-sources')->assertSuccessful();
            $this->travel(2)->days();
        }
        $w = LawSourceWatch::query()->sole();
        $this->assertSame([[], 0, 'read'], [$this->asked, (int) $w->misses, $w->last]);
        $this->assertSame(0, DB::table('alert_instances')->where('title', 'like', '%لا نقدر على قراءة%')->count());
        $this->assertStringContainsString('أوقف المالكُ', SourceWatch::answer(SourceWatch::look($this->text->id, true), $this->text));
        // والصفحةُ تقول أُوقفت، ومنذ متى، ومن أوقفها بصفته: اسمُه وسببُه في شاشة المالك وحدَها. ويُسأل عنه مرّةً لا لكلِّ مصدر
        $since = (string) DB::table('outside_stops')->value('placed_at');
        \App\Models\LawSource::query()->create($this->text->replicate()->getAttributes());
        $asked = 0;
        DB::listen(function ($q) use (&$asked) { $asked += (int) str_contains($q->sql, 'placed_by'); });
        $this->actingAs($this->writer)->get(route('law.rules.pack', $this->text->pack_id))->assertOk()
            ->assertSee('أوقف المالكُ القراءةَ من الإنترنت في ' . substr($since, 0, 10) . '. آخرُ قراءةٍ في ' . $w->read_at->toDateString())->assertDontSee('مراجعة شكوى');
        $this->assertSame(1, $asked);
        $this->assertStringContainsString('لا تُتابَع صفحتُه', SourceWatch::say(null));
        \App\Support\Research\Rules\ReadingStop::go($this->owner);
        $this->assertSame('قُرئت صفحتُه في ' . $w->read_at->toDateString() . '.', SourceWatch::say($w));
        $this->travel(2)->hours();
        $this->assertSame('same', SourceWatch::look($this->text->id));
    }

    public function test_nothing_is_read_until_a_person_asks_for_it(): void
    {
        $this->artisan('hub:law-sources')->assertSuccessful();
        $this->assertSame([], $this->asked);
        $this->assertStringContainsString('لا نعرف إن تغيّر', SourceWatch::say(null));
        // وإن أُطفئت القدرةُ عند كلِّ شركةٍ وقفت
        SourceWatch::set($this->writer, $this->text, true);
        CompanyFeatures::set($this->owner, RuleScope::FEATURE, (string) $this->co->id, false, 'إيقاف');
        $this->artisan('hub:law-sources')->assertSuccessful();
        $this->assertSame([], $this->asked);
    }

    public function test_a_changed_text_is_said_once_with_its_difference_and_no_rule_changes(): void
    {
        $this->coverage();
        $rule = $this->passed($this->ready());
        $was = $rule->only(['state', 'expression', 'statement', 'digest', 'in_force_from', 'in_force_to']);
        $this->watched();
        $this->assertSame(['looked' => 1, 'changed' => 0, 'missed' => 0, 'broken' => 0], SourceWatch::run());
        $this->travel(25)->hours();

        $this->page([self::LINES[0], 'بند 2: سطرٌ تجريبيٌّ ثانٍ صار غيرَ ما كان', '2027/06/01']);
        $this->assertSame(1, SourceWatch::run()['changed']);
        $this->assertSame(1, LawSourceChange::count());
        $c = LawSourceChange::firstOrFail();
        // يومٌ وحدَه في سطرٍ قد يكون يومَ سريان: يُقال
        $this->assertSame([[2, 'بند 2: سطرٌ تجريبيٌّ ثانٍ صار غيرَ ما كان'], [3, '2027/06/01']], $c->added);
        $this->assertSame([[2, self::LINES[1]], [3, self::LINES[2]]], $c->removed);
        $this->assertSame([(string) $rule->id], $c->rules);

        $now = $rule->fresh();
        $this->assertEquals($was, $now->only(array_keys($was)));
        $this->assertNotNull($now->review_at);
        $this->assertStringContainsString('تغيّر', (string) $now->review_why);

        // ونظرةٌ ثانيةٌ على النصّ نفسِه لا تقوله مرّتين
        $this->travel(25)->hours();
        $this->assertSame(0, SourceWatch::run()['changed']);
        $this->assertSame(1, LawSourceChange::count());
        $this->assertSame(1, DB::table('alert_instances')->where('dedup_key', 'like', 'law:source:%')->count());
        $told = DB::table('notifications_hub')->where('text', 'like', '%نصٌّ تجريبيّ%')->get();
        $this->assertNotEmpty($told);
        foreach ($told as $n) $this->assertStringNotContainsString('صار غيرَ ما كان', (string) $n->text, 'ما كتبه غيرُنا لا يدخل الإشعار');
    }

    public function test_a_page_that_could_not_be_read_is_never_called_unchanged(): void
    {
        $this->watched();
        foreach ([[503, 'x'], false, [403, 'x']] as $bad) {
            $this->web[self::PAGE] = $bad;
            $this->assertSame('missed', SourceWatch::look($this->text->id));
            $w = LawSourceWatch::firstOrFail();
            $this->assertStringContainsString('ولا نعرف ما بعد 2027-03-10', SourceWatch::say($w));
            $this->travel(80)->hours();
        }
        $this->assertSame(0, LawSourceChange::count());
        $this->assertSame(1, DB::table('alert_instances')->where('dedup_key', 'law:unread:' . $this->text->id)->where('status', '!=', 'resolved')->count());
        // والنصُّ المحفوظُ باقٍ: ما تغيّر أثناء الانقطاع يُقال حين تعود
        $this->page([self::LINES[0], self::LINES[2]]);
        $this->assertSame('changed', SourceWatch::look($this->text->id));
        $this->assertSame([[2, self::LINES[1]]], LawSourceChange::firstOrFail()->removed);
        $this->assertSame(0, DB::table('alert_instances')->where('dedup_key', 'law:unread:' . $this->text->id)->where('status', '!=', 'resolved')->count());
    }

    public function test_a_page_gone_twice_is_said_once_and_its_return_too(): void
    {
        $this->watched();
        $this->web[self::PAGE] = [404, ''];
        $this->assertSame('missed', SourceWatch::look($this->text->id));
        $this->travel(25)->hours();
        $this->assertSame('changed', SourceWatch::look($this->text->id));
        $this->travel(80)->hours();
        $this->assertSame('missed', SourceWatch::look($this->text->id));
        $this->page(self::LINES);
        $this->travel(80)->hours();
        $this->assertSame('changed', SourceWatch::look($this->text->id));
        $this->assertSame(['gone', 'back'], LawSourceChange::orderBy('seen_at')->pluck('kind')->all());
    }

    public function test_a_private_address_is_not_read(): void
    {
        $this->app->instance('hub.dns', fn () => ['10.0.0.5']);
        SourceWatch::set($this->writer, $this->text, true);
        $this->assertSame('missed', SourceWatch::look($this->text->id));
        $this->assertSame([], $this->asked);
        $this->assertSame('private', LawSourceWatch::firstOrFail()->last);
    }

    public function test_no_one_signs_or_approves_on_a_text_that_changed_under_them(): void
    {
        $this->qualified();
        $v = $this->ready();
        $this->watched();
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v->fresh(), RuleDesk::seen($v->fresh())));
        $this->travel(1)->minutes();
        $this->page([self::LINES[0]]);
        $this->assertSame('changed', SourceWatch::look($this->text->id));
        $no = $this->refusal(fn () => $this->unasked(fn () => RuleDesk::approve($this->second, $v->fresh(), RuleDesk::seen($v->fresh()))));
        $this->assertStringContainsString('ولم يُنظر فيه', $no['version'][0]);

        // نُظر فيه، والتوقيعُ كان على النصّ قبل أن يتغيّر: يُعاد
        SourceWatch::done($this->writer, LawSourceChange::firstOrFail(), 'سقط بندان تجريبيّان');
        $this->assertStringContainsString('بعد توقيعها', (string) RuleDesk::unapprovable($this->second, $v->fresh()));
        RuleDesk::giveBack($this->second, $v->fresh(), 'تغيّر النصُّ بعد التوقيع');
        $this->travel(1)->minutes();
        $this->unasked(fn () => RuleDesk::sign($this->adviser, $v->fresh(), RuleDesk::seen($v->fresh())));
        $this->unasked(fn () => RuleDesk::approve($this->second, $v->fresh(), RuleDesk::seen($v->fresh())));
        $this->assertSame('active', $v->fresh()->state);
    }

    public function test_a_watch_stopped_while_its_page_is_being_read_writes_nothing(): void
    {
        $this->watched();
        $this->web[self::PAGE] = function () {
            SourceWatch::set($this->writer, $this->text, false);

            return '<html><body><p>' . str_repeat('نصٌّ آخرُ غيرُ ما كان ', 5) . '</p></body></html>';
        };
        $this->assertSame('off', SourceWatch::look($this->text->id));
        $this->assertSame(0, LawSourceChange::count());
        $this->assertStringContainsString('بند 1', (string) LawSourceWatch::firstOrFail()->text);
    }

    public function test_a_new_address_does_not_inherit_what_was_read_from_the_old_one(): void
    {
        $this->watched();
        RuleDesk::source($this->writer, $this->pack, ['kind' => 'other', 'title' => 'نصٌّ تجريبيّ', 'url' => 'https://law.example.test/other'], $this->text->id);
        $this->assertSame('off', LawSourceWatch::firstOrFail()->state);
        $this->web['https://law.example.test/other'] = '<html><body><p>' . str_repeat('نصُّ العنوان الجديد ', 5) . '</p></body></html>';
        SourceWatch::set($this->writer, $this->text->fresh(), true);
        $this->assertSame('first', SourceWatch::look($this->text->id));
        $this->assertSame(0, LawSourceChange::count());
    }

    public function test_the_difference_counts_repeats_and_drops_no_line_by_its_words(): void
    {
        $a = LawText::clean("مادة\nمادة\nآخر تحديث: اليوم\nعدد الزوار 100");
        $this->assertSame("مادة\nمادة\nآخر تحديث: اليوم\nعدد الزوار 100", $a);
        $this->assertSame(1, LawText::diff("مادة\nمادة", 'مادة')['removed_count']);
        $this->assertSame(0, LawText::diff("أولى\nثانية", "ثانية\nأولى")['added_count']);
        $this->assertSame(0, LawText::diff('بند ١', 'بند 1')['added_count']);
    }

    public function test_the_doors(): void
    {
        $this->watched();
        $this->page([self::LINES[0]]);
        SourceWatch::look($this->text->id);
        $c = LawSourceChange::firstOrFail();
        $page = route('law.rules.pack', $this->pack->id);
        $acts = [['do' => 'watch', 'on' => 0, 'source' => $this->text->id], ['do' => 'look', 'source' => $this->text->id], ['do' => 'changed', 'change' => $c->id, 'note' => 'نظرتُ فيه']];

        $reader = $this->person();
        $this->actingAs($reader)->get($page)->assertOk()->assertSee(self::LINES[1])->assertSee('لم يُنظر فيه بعد')->assertDontSee('أوقف المتابعة');
        $asked = count($this->asked);
        foreach ($acts as $a) $this->post(route('law.rules.act'), $a)->assertForbidden();
        // شركةٌ أخرى، وبلا إذن
        foreach ([$this->person(self::WRITE, [$this->off->id]), $this->person(['v' => 1])] as $u) {
            $this->actingAs($u)->get($page)->assertForbidden();
            foreach ($acts as $a) $this->post(route('law.rules.act'), $a)->assertForbidden();
        }
        $this->assertCount($asked, $this->asked);
        $this->assertNull($c->fresh()->done_at);

        $this->actingAs($this->writer)->post(route('law.rules.act'), $acts[2])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($this->writer->id, $c->fresh()->done_by);
        $this->get($page)->assertOk()->assertSee('نظرتُ فيه');
        $this->assertThrows(fn () => $c->fresh()->update(['added_count' => 9]), \LogicException::class);
        $this->post(route('law.rules.act'), $acts[0])->assertRedirect();
        $this->assertSame('off', LawSourceWatch::firstOrFail()->state);
        CompanyFeatures::set($this->owner, RuleScope::FEATURE, (string) $this->co->id, false, 'إيقاف');
        foreach ($acts as $a) $this->actingAs($this->owner)->post(route('law.rules.act'), $a)->assertNotFound();
    }

    public function test_the_phone_reads_a_verdict_and_a_change_that_waits_and_nothing_more_than_the_page(): void
    {
        $this->coverage();
        $rule = $this->passed($this->ready());
        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->watched();
        $this->page([self::LINES[0]]);
        SourceWatch::look($this->text->id);

        $r = $this->phone($this->person())->getJson("/api/mobile/v1/ops/law/entities/{$e->id}/rules")->assertOk();
        $this->assertSame(['unknown', (string) $rule->id, 1, true], [$r->json('data.verdicts.0.answer'), $r->json('data.verdicts.0.version_id'), $r->json('data.verdicts.0.version'), $r->json('data.verdicts.0.review') !== null]);
        $this->assertNotEmpty($r->json('data.disclaimer'));
        $this->assertStringContainsString('نصٌّ تجريبيّ', $this->words($r));
        $r = $this->getJson('/api/mobile/v1/ops/law/changes')->assertOk();
        $this->assertSame([$this->text->id, 2], [$r->json('data.items.0.source_id'), $r->json('data.items.0.removed_count')]);
        $this->assertSame([(string) $rule->id, 1, RuleWords::DISCLAIMER], [$r->json('data.items.0.rules.0.version_id'), $r->json('data.items.0.rules.0.version'), $r->json('data.disclaimer')]);

        $this->phone($this->person(self::READ, [$this->sister->id]))->getJson("/api/mobile/v1/ops/law/entities/{$e->id}/rules")->assertNotFound();
        $this->getJson('/api/mobile/v1/ops/law/changes')->assertForbidden();
        $this->phone($this->person(['v' => 1]))->getJson('/api/mobile/v1/ops/law/changes')->assertForbidden();
        // كيانُ شركةٍ لم تُفعَّل لها القواعدُ يُفتح ملفُّه ولا يُحكم عليه
        $this->linked($other = $this->entity(['name_ar' => 'شركةٌ أخرى']), $this->sister);
        $this->phone($this->person(self::READ, [$this->co->id, $this->sister->id]))->getJson("/api/mobile/v1/ops/law/entities/{$other->id}")->assertOk();
        $this->getJson("/api/mobile/v1/ops/law/entities/{$other->id}/rules")->assertForbidden();
        CompanyFeatures::set($this->owner, RuleScope::FEATURE, (string) $this->co->id, false, 'إيقاف');
        $this->phone($this->owner)->getJson("/api/mobile/v1/ops/law/entities/{$e->id}/rules")->assertNotFound();
        $this->getJson('/api/mobile/v1/ops/law/changes')->assertNotFound();
    }
}
