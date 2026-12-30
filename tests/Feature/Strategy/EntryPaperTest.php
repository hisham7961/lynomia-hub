<?php

namespace Tests\Feature\Strategy;

use App\Models\Decision;
use App\Models\Strategy\MarketPaper;
use App\Models\Task;
use App\Support\Insights\Strategy\Entry\EntryBook;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Entry\Questions;
use App\Support\Platform\TwoPeople;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** ورقةُ دخول السوق، وما يُقرَّر فيها، ومن يقرّره */
class EntryPaperTest extends TestCase
{
    use EntryFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootEntry();
    }

    /** @param callable(): mixed $do */
    private function refused(callable $do, string $field = 'verdict'): string
    {
        try {
            $do();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());

            return $e->errors()[$field][0];
        }
        $this->fail('قُبل ما يُردّ');
    }

    public function test_الورقةُ_نسخٌ_تحفظ_ما_قامت_عليه(): void
    {
        $f = $this->fact('buyers');
        $one = $this->paper();
        $this->assertSame([1, 'known'], [$one->version, array_column($one->refresh()->stood, 'state', 'q')['buyers']]);
        $this->assertSame([$f->id], array_column($one->stood, 'ids', 'q')['buyers']);
        // ضغطتان: نسخةٌ واحدة
        $same = ['offer' => 'باقة المتاجر', 'asks' => array_fill_keys(array_keys(Questions::ASKS), ['state' => 'none']), 'stops' => 'إن لم يشترك 30 متجراً في الشهر الرابع'];
        $this->assertSame($one->id, EntryDesk::write($this->rep, $this->market, $same, 0)->id);
        // وغيرُه كتب بعد أن فتحتَ الصفحة
        $other = $this->reader([$this->co->id], self::marketMatrix());
        $this->assertStringContainsString('كتب غيرُك', $this->refused(fn () => EntryDesk::write($other, $this->market, ['offer' => 'شيءٌ آخر'], 0), 'offer'));
        $two = $this->paper(['offer' => 'باقتان'], $other);
        $this->assertSame([2, 1], [$two->version, MarketPaper::where('version', 1)->count()]);
        $this->assertSame('باقة المتاجر', $one->fresh()->offer);
        foreach ([fn () => $one->fresh()->update(['offer' => 'غيرُه']), fn () => $one->fresh()->delete()] as $do) {
            try {
                $do();
                $this->fail('عُدّلت نسخةٌ مكتوبة');
            } catch (\LogicException) {
                $this->assertSame('باقة المتاجر', $one->fresh()->offer);
            }
        }
        // ما قيل إنه حُسم يُقال كيف
        $this->refused(fn () => $this->paper(['asks' => ['permits' => ['state' => 'done']]]), 'asks.permits.note');
    }

    public function test_القرارُ_في_سجل_القرارات_ومعه_ما_لا_نعرفه(): void
    {
        $this->fact('buyers');
        $this->fact('start_cost', ['kind' => 'assumed', 'source' => 'تقدير']);
        $p = $this->paper();
        $this->decides('go');
        $d = Decision::query()->findOrFail($p->refresh()->decision_id);
        $this->assertSame(['ندخل سوق «متاجر جدة»', $this->decider->id, (string) $this->co->id, 'لم يبدأ'], [$d->title, $d->owner_id, $d->company_id, $d->status]);
        $this->assertStringContainsString('لا نعرف 12، ونفترض 1، ونعرف 1 من 14 سؤالاً', (string) $d->reason);
        $this->assertStringContainsString('الأرقامُ تكفي', (string) $d->reason);
        $this->assertSame(['go', $this->decider->id], [$p->verdict, $p->decided_by]);
        // مرةٌ واحدة: الثاني يُقال له إنه قُرّر، ولا يُكتب قرارٌ آخر
        $this->refused(fn () => $this->decides('wait'));
        $this->assertSame(1, Decision::count());
        try {
            $p->update(['verdict' => 'no']);
            $this->fail('تغيّر قرارٌ كُتب');
        } catch (\LogicException) {
            $this->assertSame('go', $p->fresh()->verdict);
        }
        $this->actingAs($this->decider)->get(route('markets.show', $this->market->id))->assertSee('سجلُّ القرار')->assertDontSee('سجّل القرار');
    }

    public function test_لا_ندخل_وفي_الورقة_ما_لم_يُحسم(): void
    {
        $this->paper(['asks' => ['permits' => ['state' => 'open']] + array_fill_keys(array_keys(Questions::ASKS), ['state' => 'none']), 'stops' => ' ']);
        $why = $this->refused(fn () => $this->decides('go'));
        $this->assertStringContainsString('لم يُحسم بعد: التراخيص وما يطلبه القانون', $why);
        $this->assertStringContainsString('متى نتوقف', $why);
        $html = (string) $this->actingAs($this->decider)->get(route('markets.show', $this->market->id))->assertOk()->getContent();
        $this->assertStringContainsString('لا يُكتب «ندخل» بعد', $html);
        $this->assertMatchesRegularExpression('/<option value="go"[^>]*disabled/', $html);
        // والتأجيلُ مقبول: الورقةُ الناقصةُ سببُه
        $this->decides('wait', null, 'ننتظر الترخيص');
        $this->assertSame('نؤجّل دخول سوق «متاجر جدة»', Decision::query()->firstOrFail()->title);
        $this->assertSame('open', $this->market->fresh()->state);
    }

    public function test_لا_يُقرَّر_غيرُ_ما_رُئي(): void
    {
        $this->fact('buyers');
        $this->paper();
        $was = $this->seen();
        $f = $this->fact('lack');
        $this->assertStringContainsString('تغيّر ما نعرفه', $this->refused(fn () => EntryDesk::decide($this->decider, $this->market, 'go', 'نعم', null, $was)));
        $this->actingAs($this->decider)->get(route('markets.show', $this->market->id))->assertSee('ما الذي لا يجدونه اليوم؟')->assertSee('القرارُ يُبنى على نسخةٍ جديدة منها')->assertDontSee('سجّل القرار');
        $this->paper(['offer' => 'باقةٌ أخرى']);
        $this->assertStringContainsString('كُتبت نسخةٌ بعد أن فتحت الصفحة', $this->refused(fn () => EntryDesk::decide($this->decider, $this->market, 'go', 'نعم', null, $was)));
        // وتعريفُ السوق مما رُئي
        $was = $this->seen();
        EntryDesk::edit($this->rep, $this->market->refresh(), ['name' => 'متاجر جدة', 'country' => 'السعودية', 'about' => 'المطاعمُ أيضاً', 'buyers' => 'firms']);
        $this->refused(fn () => EntryDesk::decide($this->decider, $this->market->refresh(), 'go', 'نعم', null, $was));
        $this->assertSame(0, Decision::count());
        // وما قدُم بعد كتابتها كذلك
        $this->paper();
        $this->travelTo('2027-07-20 09:00');
        $this->refused(fn () => $this->decides('go'));
        $this->assertNotNull($f);
    }

    public function test_من_كتبها_لا_يقول_ندخل(): void
    {
        $both = $this->reader([$this->co->id], self::marketMatrix() + ['decisions' => ['v' => 1, 'a' => 1]], ['flags' => ['approve' => 1]]);
        $this->paper([], $both);
        $post = fn ($u, $v) => $this->actingAs($u)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->post(route('markets.act'), ['do' => 'decide', 'market' => $this->market->id, 'verdict' => $v, 'why' => 'نعم', 'seen' => $this->seen($u)]);
        $post($both, 'go')->assertForbidden();
        // ولا من لا يحمل رايةَ الاعتماد، ولا من لا يضيف في سجل القرارات
        $plain = $this->reader([$this->co->id], ['competitors' => ['v' => 1], 'decisions' => ['v' => 1, 'a' => 1]]);
        $post($plain, 'go')->assertForbidden();
        $post($this->rep, 'wait')->assertForbidden();
        $this->assertSame(0, Decision::count());
        // إضافةُ القرار تمرّ على موافقة، أو حسابٌ أُوقف
        $this->assertTrue(EntryDesk::decides($plain, null, 'wait'));
        $this->policy('approval.rules', 'decisions:a');
        $post($plain, 'wait')->assertForbidden();
        $this->policy('approval.rules', '');
        $this->assertTrue(EntryDesk::decides($this->decider, null, 'go'));
        $this->assertFalse(EntryDesk::decides($this->decider->forceFill(['status' => 'موقوف']), null, 'go'));
        $this->assertSame(0, Decision::count());
        $this->actingAs($this->rep)->get(route('markets.show', $this->market->id))->assertSee('يقرّره من يضيف في سجل القرارات')->assertDontSee('سجّل القرار');
        $this->actingAs($plain)->get(route('markets.show', $this->market->id))->assertSee('«ندخل» لمن يحمل رايةَ الاعتماد')->assertDontSee('<option value="go"', false);
        // والمالكُ مستثنى ويُسجَّل
        $this->paper(['offer' => 'كتبها المالك'], $this->owner);
        $post($this->owner, 'go')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('audits')->where('action', TwoPeople::AUDIT_OWNER_SELF)->where('module', 'decisions')->count());
    }

    public function test_ندخل_يطلب_تأكيدَ_الهوية_ولا_يُطلب_ممّن_لا_حقَّ_له(): void
    {
        $this->paper();
        $post = fn ($u, $v) => $this->actingAs($u)->withSession(['stepup.ok_until' => 0])->post(route('markets.act'), ['do' => 'decide', 'market' => $this->market->id, 'verdict' => $v, 'why' => 'نعم', 'seen' => $this->seen($u)]);
        $post($this->rep, 'go')->assertForbidden();
        $this->assertStringContainsString(route('stepup.show', absolute: false), (string) $post($this->decider, 'go')->assertRedirect()->headers->get('Location'));
        $this->assertSame([0, null], [Decision::count(), MarketPaper::query()->firstOrFail()->verdict]);
        $this->actingAs($this->decider)->withSession(['stepup.ok_until' => 0])->get(route('markets.show', $this->market->id))->assertSee('أكّدها أولاً');
        // التأجيلُ والرفضُ لا يسألان
        $post($this->decider, 'wait')->assertRedirect(route('markets.show', $this->market->id) . '#paper');
        $this->assertSame(1, Decision::count());
        $this->paper(['offer' => 'محاولةٌ ثانية']);
        $this->actingAs($this->decider)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->post(route('markets.act'), ['do' => 'decide', 'market' => $this->market->id, 'verdict' => 'go', 'why' => 'نعم', 'seen' => $this->seen()])->assertSessionHasNoErrors();
        $this->assertSame(['wait', 'go'], MarketPaper::query()->orderBy('version')->pluck('verdict')->all());
    }

    public function test_لا_ندخل_يترك_السوق(): void
    {
        $this->paper();
        $this->decides('no', null, 'الترخيصُ لا يُمنح لغير المقيم');
        $this->assertSame(['aside', 'الترخيصُ لا يُمنح لغير المقيم', 'منفَّذ'], [$this->market->fresh()->state, $this->market->fresh()->state_why, Decision::query()->firstOrFail()->status]);
        $this->refused(fn () => $this->paper(['offer' => 'مرةً أخرى']), 'offer');
        EntryDesk::state($this->rep, $this->market->refresh(), 'open', null);
        $this->assertSame(2, $this->paper(['offer' => 'مرةً أخرى'])->version);
    }

    public function test_سوقٌ_متروكٌ_لا_يُقرَّر_فيه(): void
    {
        $this->paper();
        $seen = $this->seen();
        EntryDesk::state($this->rep, $this->market, 'aside', 'أُجّل الملفّ');
        $this->refused(fn () => EntryDesk::decide($this->decider, $this->market->refresh(), 'go', 'نعم', null, $seen));
        // وصفحةٌ فُتحت قبل تركه لا تكتب جواباً ولا ورقة
        $stale = $this->market->replicate()->setRawAttributes(['state' => 'open'] + $this->market->getAttributes(), true);
        $this->refused(fn () => EntryDesk::write($this->rep, $stale, ['offer' => 'x'], 1), 'offer');
        $this->assertSame([0, 1], [Decision::count(), MarketPaper::count()]);
    }

    public function test_مهمةٌ_واحدة_للسؤال_ورابطُها_إليه(): void
    {
        $one = EntryDesk::task($this->rep, $this->market, 'size');
        $two = EntryDesk::task($this->rep, $this->market, 'size');
        $this->assertSame([true, false, $one['task']->id], [$one['created'], $two['created'], $two['task']->id]);
        $t = Task::query()->findOrFail($one['task']->id);
        $this->assertStringContainsString('كم يُنفَق هناك في السنة', $t->title);
        $this->assertSame((string) $this->co->id, (string) $t->company_id);
        $this->assertStringContainsString($this->market->id, (string) json_encode($t->getAttributes(), JSON_UNESCAPED_SLASHES));
        $this->expectException(HttpException::class);
        EntryDesk::task($this->far(), $this->market, 'size');
    }

    public function test_ما_كان_وقتَ_القرار_يبقى_كما_كان(): void
    {
        $this->fact('buyers');
        $this->paper();
        $this->decides('wait');
        $this->fact('lack');
        $page = EntryBook::page($this->decider, $this->market->refresh());
        $this->assertSame([1, 13], [$page['paper']['stood']['known'], $page['paper']['stood']['unknown']]);
        $this->assertSame(2, $page['tally']['known']);
        $this->paper(['offer' => 'بعد أن عرفنا أكثر']);
        $page = EntryBook::page($this->decider, $this->market->refresh());
        $this->assertSame([2, 'wait', 1], [$page['paper']['version'], $page['older'][0]['verdict'], $page['older'][0]['stood']['known']]);
        $this->actingAs($this->decider)->get(route('markets.show', $this->market->id))->assertSee('النسخة 1')->assertSee('نؤجّل');
    }
}
