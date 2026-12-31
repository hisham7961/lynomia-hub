<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\ProcessLimit;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Strategy\Flow\FlowBook;
use App\Support\Insights\Strategy\Flow\FlowDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Security\TwoPeople;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** صفحةُ «أين يقف العمل» ومهلُها وتنبيهُها ومهمتُها، ومن يقرؤها ومن يكتب فيها (E-051) */
class FlowScreensTest extends TestCase
{
    use FlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFlow();
    }

    /** سجلٌّ بحالٍ لا يعرفها أحد: لا يقف في مرحلةٍ ولا خرج من واحدة، والقسمُ يُعرض بلا مراحل */
    public function test_the_page_opens_when_no_stage_has_anything(): void
    {
        $t = $this->goes(['2026-07-01 09:00' => 'جديدة']);
        \Illuminate\Support\Facades\DB::table('tickets')->where('id', $t->id)->update(['status' => 'حالٌ قديمةٌ لا يعرفها أحد']);
        $this->actingAs($this->lead)->get(route('processes.index', ['company' => $this->co->id]))->assertOk();
    }

    /** @param array<string, ?string> $days المرحلةُ ⇒ ما كُتب @param array<string, ?int> $was */
    private function sets(array $days, array $was = [], ?User $u = null, string $module = 'tickets'): \Illuminate\Testing\TestResponse
    {
        $limits = [];
        foreach ($days as $s => $d) $limits[] = ['stage' => $s, 'days' => $d, 'was' => $was[$s] ?? null];

        return $this->actingAs($u ?? $this->lead)->from(route('processes.show', $module))->post(route('processes.act'), ['do' => 'limits', 'company' => $this->co->id, 'module' => $module, 'limits' => $limits]);
    }

    public function test_الصفحةُ_تقول_أين_يقف_العمل_وكم(): void
    {
        $this->solved();
        $this->goes(['2026-06-20 09:00' => 'قيد المعالجة'], x: ['subject' => 'شاشةُ الدفع بطيئة', 'assignee_id' => $this->lead->id]);
        $this->goes(['2026-06-28 09:00' => 'معلّق'], 'approvals');

        $body = fn (string $html) => substr($html, (int) strpos($html, 'lx-head'));
        $list = self::plainText($body((string) $this->actingAs($this->lead)->get(route('processes.index', ['company' => $this->co->id]))->assertOk()->getContent()));
        foreach (['أين يقف العمل', 'تذاكر العملاء', 'يقف الآن سجل واحد. أكثرُ الوقت يمرُّ في «قيد المعالجة»: 86٪ منه', 'الموافقات', 'ولا يقول هذا لماذا وقف العمل'] as $say) $this->assertStringContainsString($say, $list, $say);
        $this->assertStringNotContainsString('المشتريات', $list, 'عمليةٌ لا شيءَ فيها لا تُعرض');

        $html = (string) $this->get(route('processes.show', ['tickets', 'company' => $this->co->id]))->assertOk()->getContent();
        $page = self::plainText($html);
        foreach (['شاشةُ الدفع بطيئة', 'في «قيد المعالجة» منذ 12 يوماً', 'وسيطُ 5 سجلات انتهى في المدة', 'المتوسط', 'لا يُقال وسيطٌ لأقلَّ من 5 سجلات'] as $say) $this->assertStringContainsString($say, $page, $say);
        // لا اسمَ شخصٍ في شيءٍ منها
        $this->assertStringNotContainsString($this->lead->name, $body($html));
        $this->get(route('processes.show', ['tickets', 'company' => $this->co->id, 'days' => 30]))->assertOk()->assertSee('في آخر 30 يوماً', false);
        $this->get(route('processes.show', ['tickets', 'company' => $this->co->id, 'days' => 7]))->assertOk()->assertSee('في آخر 3 أشهر', false);
        $this->get('/processes/users')->assertNotFound();
    }

    public function test_المهلةُ_نسخٌ_ولا_يُكتب_إلا_ما_تغيّر(): void
    {
        $this->sets(['جديدة' => '٢', 'قيد المعالجة' => ' 5 ', 'بانتظار العميل' => null])->assertRedirect(route('processes.show', ['tickets', 'company' => $this->co->id]))->assertSessionHas('ok', 'حُفظت مهلتان');
        $this->assertSame(['جديدة' => 2, 'قيد المعالجة' => 5], array_map(fn (ProcessLimit $l) => $l->days, FlowBook::limits((string) $this->co->id, 'tickets')));
        $this->sets(['جديدة' => '2', 'قيد المعالجة' => '5'], ['جديدة' => 2, 'قيد المعالجة' => 5])->assertSessionHas('ok', 'لم تتغيّر مهلة');
        $this->sets(['جديدة' => '3', 'قيد المعالجة' => null], ['جديدة' => 2, 'قيد المعالجة' => 5])->assertSessionHas('ok', 'حُفظت مهلتان');

        $all = ProcessLimit::query()->orderBy('id')->get();
        $this->assertSame([['جديدة', 1, 2, true], ['قيد المعالجة', 1, 5, true], ['جديدة', 2, 3, false]], $all->map(fn (ProcessLimit $l) => [$l->stage, $l->version, $l->days, $l->ended_at !== null])->all());
        $this->assertSame([(string) $this->lead->id, (string) $this->lead->id], [$all[0]->set_by, $all[0]->ended_by]);
        $said = DB::table('audits')->where('action', FlowDesk::AUDIT_ACTION)->orderBy('id')->get();
        $this->assertSame(['تذاكر العملاء، «جديدة»: المهلةُ يومين', 'تذاكر العملاء، «قيد المعالجة»: المهلةُ 5 أيّام', 'تذاكر العملاء، «جديدة»: المهلةُ 3 أيّام', 'تذاكر العملاء، «قيد المعالجة»: أُلغيت المهلة'], $said->pluck('name')->all());
        $this->assertSame([(string) $this->co->id, 'tickets'], [$said[0]->company_id, $said[0]->module]);
        // بعد إلغائها تعود نسخةً ثانية
        $this->sets(['قيد المعالجة' => '7'])->assertSessionHasNoErrors();
        $this->assertSame([2, 7], [($l = FlowBook::limits((string) $this->co->id, 'tickets')['قيد المعالجة'])->version, $l->days]);
        foreach ([fn () => $l->update(['days' => 9]), fn () => $all[0]->update(['ended_at' => null]), fn () => $l->delete()] as $do) {
            try {
                $do();
                $this->fail('مهلةٌ تغيّرت');
            } catch (\LogicException) {
                $this->assertSame(7, $l->fresh()->days);
            }
        }
    }

    public function test_لا_يُعيد_ما_غيّره_غيرُه_بعد_أن_فتح_الصفحة(): void
    {
        $this->sets(['جديدة' => '2', 'قيد المعالجة' => '5']);
        $other = $this->reader([$this->co->id], self::flowMatrix());
        $this->sets(['قيد المعالجة' => '9'], ['قيد المعالجة' => 5], $other)->assertSessionHasNoErrors();
        // صفحتُه القديمة: غيّر الأولى وحدَها، فلا تُمسُّ الثانية
        $this->sets(['جديدة' => '4', 'قيد المعالجة' => '5'], ['جديدة' => 2, 'قيد المعالجة' => 5])->assertSessionHasNoErrors();
        $days = fn () => array_map(fn (ProcessLimit $l) => $l->days, FlowBook::limits((string) $this->co->id, 'tickets'));
        $this->assertEquals(['جديدة' => 4, 'قيد المعالجة' => 9], $days());
        // وغيّرها من صفحته القديمة: يُردّ ولا يُحفظ شيءٌ من الطلب
        $this->sets(['جديدة' => '6', 'قيد المعالجة' => '8'], ['جديدة' => 4, 'قيد المعالجة' => 5])->assertSessionHasErrors(['limits' => 'غيّر غيرُك مهلةَ «قيد المعالجة» بعد أن فتحتَ الصفحة. راجعها ثم احفظ.']);
        $this->assertEquals(['جديدة' => 4, 'قيد المعالجة' => 9], $days());
    }

    public function test_مدخلٌ_معطوب_يقول_ما_يُصلحه(): void
    {
        foreach (['0', '366', 'أسبوع', '2.5', '-1'] as $bad) $this->sets(['جديدة' => $bad])->assertSessionHasErrors(['limits.0.days' => 'اكتب المهلةَ بالأيام، من 1 إلى 365، أو اتركها فارغة.']);
        $this->sets(['تم الحل' => '3'])->assertSessionHasErrors(['limits' => 'اختر المرحلةَ من القائمة.']);
        $this->post(route('processes.act'), ['do' => 'limits', 'company' => $this->co->id, 'module' => 'users', 'limits' => [['stage' => 'x', 'days' => 1]]])->assertSessionHasErrors('module');
        $this->post(route('processes.act'), ['do' => 'limits', 'company' => $this->co->id, 'module' => 'tickets', 'limits' => 'x'])->assertSessionHasErrors('limits');
        $this->post(route('processes.act'), ['do' => 'limits', 'company' => $this->co->id, 'module' => 'tickets', 'limits' => ['x']])->assertSessionHasErrors('limits.0');
        $this->post(route('processes.act'), ['do' => 'x'])->assertStatus(422);
        $this->assertSame(0, ProcessLimit::query()->count());
    }

    public function test_ما_جاوز_المهلةَ_تنبيهٌ_واحدٌ_يُغلق_حين_يتحرّك(): void
    {
        $a = $this->goes(['2026-06-20 09:00' => 'جديدة'], x: ['subject' => 'سرُّ العميل']);
        $b = $this->goes(['2026-06-27 09:00' => 'جديدة']);
        $this->goes(['2026-07-01 09:00' => 'جديدة']);
        $this->artisan('hub:strategy-watch')->assertSuccessful();
        $this->assertSame([], $this->lateness(), 'بلا مهلةٍ لا يتأخر شيء');

        $this->sets(['جديدة' => '5']);
        $this->assertSame(['تذاكر العملاء: جاوز المهلةَ في «جديدة» سجل واحد'], $this->lateness(), 'يُفحص حين تُكتب المهلة');
        $told = fn () => DB::table('notifications_hub')->where('text', 'like', '%جاوز المهلةَ%')->count();
        $this->assertSame(1, $told());
        $this->travelTo('2026-07-03 09:00');
        $this->artisan('hub:strategy-watch')->assertSuccessful();
        $this->assertSame([['تذاكر العملاء: جاوز المهلةَ في «جديدة» سجلان'], 1], [$this->lateness(), $told()], 'زاد العددُ ولم يُعَد الإشعار');
        $this->assertStringNotContainsString('سرُّ العميل', (string) json_encode(DB::table('alert_instances')->get(), JSON_UNESCAPED_UNICODE));
        $s = self::at($this->flow(), 'جديدة');
        $this->assertSame([2, 'يقف فيها الآن 3 سجلات، أقدمُها منذ 13 يوماً. مهلتُها 5 أيّام، وجاوزها سجلان.'], [$s['late'], $s['said']]);
        $this->assertSame([true, true, false], array_column($this->flow()['oldest'], 'late'));

        foreach ([$a, $b] as $t) $t->refresh()->update(['status' => 'تم الحل']);
        $this->artisan('hub:strategy-watch')->assertSuccessful();
        $this->assertSame([], $this->lateness());
        $this->assertSame([2, 0], [self::at($this->flow(), 'جديدة')['count'], self::at($this->flow(), 'جديدة')['kept']]);
    }

    public function test_التنبيهُ_يُغلق_بإلغاء_المهلة_وبإطفاء_القدرة(): void
    {
        $this->goes(['2026-06-20 09:00' => 'جديدة']);
        $this->sets(['جديدة' => '5']);
        $this->assertCount(1, $this->lateness());
        $this->sets(['جديدة' => null], ['جديدة' => 5]);
        $this->assertSame([], $this->lateness());
        $this->sets(['جديدة' => '5']);
        $this->assertCount(1, $this->lateness());
        $this->feature(SectionAccess::VALUE, null, false);
        $this->artisan('hub:strategy-watch')->assertSuccessful();
        $this->assertSame([], $this->lateness());
    }

    /** عددُ المهامِّ الخاصّة خبرٌ عنها: لا يدخل تنبيهاً، ولا صفحةَ من ليس من أهلها */
    public function test_المهمةُ_الخاصّة_لا_تُعدّ_لغير_أهلها(): void
    {
        $mine = $this->reader([$this->co->id], self::flowMatrix());
        $this->goes(['2026-06-01 09:00' => 'جديدة'], 'tasks', ['private' => true, 'title' => 'تقييمُ أداء', 'assignee_id' => $mine->id, 'created_by' => $mine->id]);
        $this->assertSame([0, []], [$this->flow('tasks')['standing'], $this->flow('tasks')['oldest']]);
        $this->assertSame(1, $this->flow('tasks', 90, $mine)['standing']);
        $this->sets(['جديدة' => '5'], module: 'tasks')->assertSessionHasNoErrors();
        $this->assertSame([], $this->lateness());
        $this->goes(['2026-06-01 09:00' => 'جديدة'], 'tasks');
        $this->goes(['2026-06-01 09:00' => 'جديدة'], 'tasks', ['archived' => true]);
        $this->artisan('hub:strategy-watch')->assertSuccessful();
        $this->assertSame(['المهام: جاوز المهلةَ في «جديدة» سجل واحد'], $this->lateness());
    }

    public function test_مهمةٌ_واحدة_لما_جاوز_المهلة(): void
    {
        $this->goes(['2026-06-20 09:00' => 'جديدة']);
        $opens = fn (?User $u = null) => $this->actingAs($u ?? $this->lead)->post(route('processes.act'), ['do' => 'task', 'company' => $this->co->id, 'module' => 'tickets', 'stage' => 'جديدة']);
        $opens()->assertSessionHasErrors('stage');
        $this->sets(['جديدة' => '5']);
        $this->get(route('processes.show', ['tickets', 'company' => $this->co->id]))->assertSee('افتح مهمةً لما جاوز المهلةَ في «جديدة»');
        $opens()->assertSessionHas('ok', 'فُتحت مهمةٌ لما جاوز المهلة');
        $opens()->assertSessionHas('ok', 'لهذه المرحلة مهمةٌ مفتوحة من قبل');
        $t = DB::table('tasks')->where('title', 'like', '%جاوز المهلةَ%')->get();
        $this->assertSame([1, '🛠 معالجة: تذاكر العملاء: ما جاوز المهلةَ في «جديدة»', (string) $this->co->id], [$t->count(), $t[0]->title, $t[0]->company_id]);
        $opens($this->reader([$this->co->id], self::flowMatrix('tasks')))->assertForbidden();
        // ولا مهمةَ من عمليةٍ لا يقرأ سجلاتِها، ولو صحّ اسمُ المرحلة
        foreach ([$this->reader([$this->co->id], self::flowMatrix('tickets')), $this->reader([$this->co->id], self::flowMatrix(), ['field_rules' => ['tickets' => ['status' => 'hide']]])] as $u) $opens($u)->assertNotFound();
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $this->goes(['2026-06-20 09:00' => 'جديدة'], x: ['subject' => 'طلبُ مستشفى السلام']);
        $co = (string) $this->co->id;
        $page = route('processes.show', ['tickets', 'company' => $co]);

        // قارئُ شركةٍ أخرى
        $other = $this->company('شركة البحر');
        $this->feature(SectionAccess::VALUE, $other);
        $far = $this->reader([$other->id], self::flowMatrix());
        $this->actingAs($far)->get($page)->assertNotFound();
        $this->get(route('processes.index', ['company' => $co]))->assertNotFound();
        $this->get(route('processes.index'))->assertOk()->assertDontSee('مستشفى السلام');
        $this->get(route('processes.show', 'tickets'))->assertOk()->assertDontSee('مستشفى السلام')->assertSee('لا شيء');
        $this->sets(['جديدة' => '5'], u: $far)->assertNotFound();
        $this->post(route('processes.act'), ['do' => 'task', 'company' => $co, 'module' => 'tickets', 'stage' => 'جديدة'])->assertNotFound();
        $this->assertSame([], FlowBook::all($far, $co, 90));

        // بلا الأهداف، وبلا التذاكر، وبحالٍ محجوبة
        $this->actingAs($this->reader([$this->co->id], self::flowMatrix('okrs')))->get($page)->assertForbidden();
        foreach ([$this->reader([$this->co->id], self::flowMatrix('tickets')), $this->reader([$this->co->id], self::flowMatrix(), ['field_rules' => ['tickets' => ['status' => 'hide']]])] as $u) {
            $this->actingAs($u)->get($page)->assertNotFound();
            $this->get(route('processes.index'))->assertOk()->assertDontSee('تذاكر العملاء</a>', false);
            $this->sets(['جديدة' => '5'], u: $u)->assertNotFound();
        }
        $none = $this->reader([$this->co->id], ['okrs' => ['v' => 1]]);
        $this->actingAs($none)->get(route('processes.index'))->assertOk()->assertSee('حسابُك لا يقرأ أيّاً منها');

        // عنوانٌ محجوب: يُعدّ السجلُّ ولا يُسمّى
        $u = $this->reader([$this->co->id], self::flowMatrix(), ['field_rules' => ['tickets' => ['subject' => 'hide']]]);
        $this->actingAs($u)->get($page)->assertOk()->assertDontSee('مستشفى السلام')->assertSee('سجلٌّ بلا عنوانٍ ظاهر')->assertSee('منذ 12 يوماً');

        // يقرأ ولا يكتب
        $reads = $this->reader([$this->co->id], array_map(fn () => ['v' => 1], self::flowMatrix()));
        $this->actingAs($reads)->get($page)->assertOk()->assertSee('مستشفى السلام')->assertDontSee('احفظ المهل');
        $this->sets(['جديدة' => '5'], u: $reads)->assertForbidden();

        // محدودٌ بمشاريع، وعميل
        $this->actingAs($this->reader([$this->co->id], self::flowMatrix(), ['scope' => 'proj']))->get($page)->assertForbidden();

        $this->feature(SectionAccess::VALUE, null, false);
        $this->actingAs($this->lead)->get($page)->assertNotFound();
        $this->get(route('processes.index'))->assertOk()->assertSee('التفعيلُ للمالك');
        $this->sets(['جديدة' => '5'])->assertNotFound();
        $this->assertSame(0, ProcessLimit::query()->count());
        try {
            FlowDesk::limits($this->lead, $co, 'tickets', []);
            $this->fail('كُتب والقدرةُ مطفأة');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }

    public function test_الإشعارُ_يفتح_صفحتَه_ولا_يقرؤه_من_سُحب_حقُّه(): void
    {
        $this->goes(['2026-06-20 09:00' => 'جديدة']);
        $this->sets(['جديدة' => '5']);
        $n = \App\Models\HubNotification::query()->where('text', 'like', '%جاوز المهلةَ%')->firstOrFail();
        $this->assertSame((string) $this->lead->id, (string) $n->user_id);
        $this->assertSame(['name' => 'process', 'params' => ['module' => 'tickets', 'company' => (string) $this->co->id]], NotificationLink::screen($n));
        $this->assertFalse(NotificationLink::withheld($this->lead, $n));
        $this->actingAs($this->lead)->get((string) $n->link)->assertOk();
        $this->assertSame(['name' => 'processes', 'params' => ['company' => 'x']], NotificationLink::screenOf(route('processes.index', ['company' => 'x'], false)));
        foreach ([null, $this->reader([$this->co->id], self::flowMatrix('tickets')), $this->reader([$this->co->id], self::flowMatrix(), ['field_rules' => ['tickets' => ['status' => 'hide']]]), $this->reader([$this->company('شركة البحر')->id], self::flowMatrix())] as $u) $this->assertTrue(NotificationLink::withheld($u, $n));
        $this->feature(SectionAccess::VALUE, null, false);
        $this->assertTrue(NotificationLink::withheld($this->lead, $n));
    }

    public function test_لا_استعلامَ_لكل_سجل(): void
    {
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->flow();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $this->solved();
        $count();
        $few = $count();
        $this->solved('2026-05-10');
        for ($i = 0; $i < 6; $i++) $this->goes(['2026-06-20 09:00' => 'جديدة']);
        $this->assertSame($few, $count());
    }
}
