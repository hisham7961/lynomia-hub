<?php

namespace Tests\Feature\Fabric;

use App\Support\Fabric\Authority\Authorities;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Keep\Forget;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** قواعدُ المصادر للمالك وحده: يعتمد من رأى أثرَ اعتماده، ويضع مدّةَ الحفظ، وينسى شخصاً */
class TheRulesScreenTest extends TestCase
{
    use FabricWorld, MoneyOnItsWay, ReadsAPage, RefreshDatabase, ThingsOfTheWorld;

    private const WHO = 'noor.invented@customer.example';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->shop->update(['name' => 'متجر الواحة', 'given_at' => '2026-01-01 08:00:00']);
        $this->other->update(['name' => 'سوق الخليج', 'given_at' => '2026-01-01 08:00:00']);
        $this->ordered($this->shop, '1', '10', '2026-05-04', ['customer' => $this->customer(self::WHO)]);
        $this->ordered($this->other, 'm9', '30', '2026-05-20');
        $this->actingAs($this->owner);
    }

    /** @param array<string, mixed> $x */
    private function page(array $x = []): string
    {
        return route('sourcerules.index', $x + ['company' => (string) $this->ours->id]);
    }

    private function sure(): void
    {
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    public function test_the_owner_sees_what_a_choice_would_change_and_only_then_decides_it(): void
    {
        $html = $this->get($this->page())->assertOk()->getContent();
        $this->assertStringContainsString('لا متكلم معتمد', self::words($html));
        $this->assertStringContainsString('name="from" value="2026-05-04"', $html, 'من أوّل يومٍ قاله مصدر');
        $this->assertSame([], self::forms($html, route('sourcerules.speak')), 'لا اعتمادَ قبل المعاينة');

        $draft = $this->page(['fact' => 'order_amount', 'from' => '2026-05-01', 'to' => '', 'place' => [(string) $this->shop->id => '2', (string) $this->other->id => '1']]);
        $html = $this->get($draft)->assertOk()->getContent();
        $words = self::words($html);
        foreach (['لو اعتُمد سوق الخليج، ثم متجر الواحة', 'لا يُجمع شيء', '40.000 د.ك'] as $said) $this->assertStringContainsString($said, $words, $said);
        $this->assertSame(0, DB::table('fabric_authorities')->count(), 'المعاينةُ لا تكتب');
        $form = self::forms($html, route('sourcerules.speak'))[0];
        $this->assertSame([(string) $this->other->id, (string) $this->shop->id], $form['sources']);

        $this->from($draft)->post(route('sourcerules.speak'), $form)->assertSessionHasErrors('why');
        $this->post(route('sourcerules.speak'), $form + ['why' => 'السوق أدق'])->assertRedirect($this->page())->assertSessionHas('ok');
        $this->assertSame(1, DB::table('audits')->where('action', Authorities::AUDIT_ACTION)->where('user_id', $this->owner->id)->count());
        $words = self::words($this->get($this->page())->assertOk()->getContent());
        $this->assertStringContainsString('سوق الخليج، ثم متجر الواحة من 2026-05-01 وما بعده', $words);
        $this->assertStringContainsString("{$this->owner->name} في 2026-05-25 09:00: السوق أدق", $words);
    }

    /** المقترحُ يُعرض أثرُه ولا يعمل به أحدٌ حتى يُعتمد: من وقع عنده الطلبُ قبل من نقل عنه */
    public function test_an_order_is_suggested_and_nothing_is_added_up_by_it(): void
    {
        $this->other->update(['kind' => 'marketplace']);
        $html = $this->get($this->page())->assertOk()->getContent();
        $this->assertStringContainsString('المقترح: سوق الخليج، ثم متجر الواحة', self::words($html));
        $this->assertSame(0, DB::table('fabric_authorities')->count());
        $at = ['fact' => 'order_amount', 'from' => '2026-05-04', 'place' => [(string) $this->other->id => 1, (string) $this->shop->id => 2]];
        preg_match('/<a href="([^"#]+)[^"]*">اعرض أثر المقترح/u', $html, $link);
        parse_str((string) parse_url(html_entity_decode($link[1]), PHP_URL_QUERY), $in);
        $this->assertEquals($at + ['company' => (string) $this->ours->id], $in);
        $html = $this->get($this->page($at))->assertOk()->getContent();
        $form = self::forms($html, route('sourcerules.speak'))[0];
        $this->post(route('sourcerules.speak'), $form + ['why' => 'كما اقتُرح'])->assertSessionHas('ok');
        $this->assertStringNotContainsString('المقترح: سوق الخليج', self::words($this->get($this->page())->getContent()));
    }

    /** كلُّ نوعٍ بمرجعه، والقيمتان معاً حيث يكتب المبيعاتِ أودو وHub. ولا يُغيَّر مستندٌ ولا رقم */
    public function test_each_kind_has_one_reference_and_both_values_are_shown(): void
    {
        $this->assertStringContainsString('المبيعات المفوترة والمؤكدة لا مصدر غيره في هذه الشركة Hub', self::words($this->get($this->page())->getContent()));
        $books = $this->booksOf($this->ours);
        \App\Models\FinDocument::create(['kind' => 'فاتورة مبيعات', 'number' => 'INV-X1', 'date' => '2026-04-10', 'total' => 417.25, 'currency' => 'KWD', 'state' => 'مدفوعة', 'company_id' => $this->ours->id]);
        $was = DB::table('fin_documents')->orderBy('id')->get()->all();
        $words = self::words($this->get($this->page())->assertOk()->getContent());
        foreach (['المبيعات المفوترة والمؤكدة لا يُجمع معه ما كُتب في مستندات Hub، ويُعرض كل منهما باسمه أودو', 'المفوتر من 2026-04-01 إلى 2026-04-30', '417.25', 'أودو، وهو المرجع'] as $said) $this->assertStringContainsString($said, $words, $said);
        $this->assertEquals($was, DB::table('fin_documents')->orderBy('id')->get()->all());
        unset($books);
    }

    /** ما عُرض أثرُه هو ما يُعتمد: يومٌ أو مصدرٌ غيرُه، أو قرارٌ سبقه، يردّه */
    public function test_a_choice_that_is_not_the_one_shown_is_refused(): void
    {
        $form = self::forms($this->get($this->page(['fact' => 'order_amount', 'from' => '2026-05-01', 'place' => [(string) $this->shop->id => '1']]))->getContent(), route('sourcerules.speak'))[0] + ['why' => 'سبب'];
        foreach ([['from' => '2026-04-01'], ['sources' => [(string) $this->other->id]], ['sources' => []], ['to' => '2026-05-09']] as $other) $this->post(route('sourcerules.speak'), $other + $form)->assertSessionHas('err');
        $this->post(route('sourcerules.speak'), ['sources' => [(string) $this->strange->id]] + $form)->assertSessionHas('err');
        $this->assertSame(0, DB::table('fabric_authorities')->count());
        // اثنان في مكانٍ واحد، ويومٌ بعد آخره: يُقال ولا يُعرض ما يُعتمد
        foreach ([['place' => [(string) $this->shop->id => '1', (string) $this->other->id => '1']], ['to' => '2026-04-01', 'place' => [(string) $this->shop->id => '1']], ['place' => []]] as $x) {
            $html = $this->get($this->page($x + ['fact' => 'order_amount', 'from' => '2026-05-01']))->assertOk()->getContent();
            $this->assertStringContainsString('role="alert"', $html);
            $this->assertSame([], self::forms($html, route('sourcerules.speak')));
        }
    }

    public function test_a_limit_is_kept_with_its_reason_after_the_identity_is_confirmed(): void
    {
        $its = ['company' => (string) $this->ours->id, 'dataset' => 'orders', 'days' => '365', 'why' => 'سنةٌ تكفي'];
        $this->post(route('sourcerules.keep'), $its)->assertRedirectContains(parse_url(route('stepup.show'), PHP_URL_PATH));
        $this->assertSame(0, DB::table('fabric_keep_rules')->count());
        $this->sure();
        foreach ([['days' => '5'], ['days' => 'x'], ['why' => '']] as $bad) $this->post(route('sourcerules.keep'), $bad + $its)->assertSessionHasErrors();
        foreach ([['dataset' => 'users'], ['dataset' => 'listings'], ['company' => 'x']] as $bad) $this->post(route('sourcerules.keep'), $bad + $its)->assertNotFound();
        $this->post(route('sourcerules.keep'), $its)->assertSessionHas('ok');
        $this->assertSame([365, 'سنةٌ تكفي'], [(int) DB::table('fabric_keep_rules')->value('days'), DB::table('fabric_keep_rules')->value('why')]);
        $this->assertStringContainsString('طلبات المتجر 365 يوماً', self::words($this->get($this->page())->getContent()));
        $this->post(route('sourcerules.keep'), ['days' => ''] + $its)->assertSessionHas('ok');
        $this->assertStringContainsString('بلا نهاية', self::words($this->get($this->page())->getContent()));
    }

    /** ما كُتب ليُنسى لا يبقى في الصفحة ولا في الجلسة ولا في الأثر، وتبقى المبالغ */
    public function test_a_person_is_forgotten_and_what_was_typed_is_kept_nowhere(): void
    {
        $its = ['company' => (string) $this->ours->id, 'kind' => 'email', 'value' => self::WHO];
        $this->post(route('sourcerules.forget'), $its)->assertRedirectContains(parse_url(route('stepup.show'), PHP_URL_PATH));
        $this->assertStringNotContainsString(self::WHO, (string) json_encode(session()->all()));
        $this->assertSame($this->customer(self::WHO), $this->fact($this->shop, 'orders', '1')->customer);
        $this->sure();
        $this->post(route('sourcerules.forget'), ['value' => 'لا بريد هنا'] + $its)->assertSessionHasErrors('value');
        $this->assertStringNotContainsString('لا بريد هنا', (string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE));
        $this->post(route('sourcerules.forget'), ['value' => 'someone.else@customer.example'] + $its)->assertSessionHas('err');
        $this->post(route('sourcerules.forget'), $its)->assertSessionHas('ok');
        $after = $this->fact($this->shop, 'orders', '1');
        $this->assertSame(['x', '10.000000'], [substr((string) $after->customer, 0, 1), $after->total], 'مكانَه رمزٌ لا يُعرف به أحد');
        $this->assertStringNotContainsString(self::WHO, (string) json_encode(session()->all()) . $this->get($this->page())->getContent());
        foreach (DB::table('audits')->get() as $audit) $this->assertStringNotContainsString('noor.invented', (string) json_encode($audit, JSON_UNESCAPED_UNICODE));
        $rows = DB::table('audits')->where('action', Forget::AUDIT_ACTION)->orderBy('id')->pluck('after')->map(static fn ($its): int => (int) json_decode((string) $its, true)['rows'])->all();
        $this->assertSame([0, true], [$rows[0], $rows[1] > 0], 'والمحاولةُ التي لم تجد أحداً في الأثر كذلك');
    }

    /** كلُّ ما سوى المالك يُمنع من الصفحة ومن كلِّ فعلٍ فيها، ولو كان يعدّل المالية */
    public function test_nobody_but_the_owner_opens_it_or_sends_to_it(): void
    {
        $form = self::forms($this->get($this->page(['fact' => 'order_amount', 'from' => '2026-05-01', 'place' => [(string) $this->shop->id => '1']]))->getContent(), route('sourcerules.speak'))[0] + ['why' => 'سبب'];
        $company = (string) $this->ours->id;
        foreach ([$this->reader(role: ['matrix' => ['fin' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'fieldsec' => 1], 'banks' => ['v' => 1, 'e' => 1, 'fieldsec' => 1]]]), $this->employee, $this->viewer] as $u) {
            $this->actingAs($u)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
            $this->get($this->page())->assertForbidden();
            $this->post(route('sourcerules.speak'), $form)->assertForbidden();
            $this->post(route('sourcerules.keep'), ['company' => $company, 'dataset' => 'orders', 'days' => '30', 'why' => 'سبب'])->assertForbidden();
            $this->post(route('sourcerules.forget'), ['company' => $company, 'kind' => 'email', 'value' => self::WHO])->assertForbidden();
        }
        $this->assertSame([0, 0, $this->customer(self::WHO)], [DB::table('fabric_authorities')->count(), DB::table('fabric_keep_rules')->count(), $this->fact($this->shop, 'orders', '1')->customer]);
    }

    /** القدرةُ مطفأة: لا يُعتمد أحد، والحفظُ والنسيانُ يبقيان لما دخل قبلها */
    public function test_a_company_turned_off_can_still_forget(): void
    {
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $words = self::words($this->get($this->page())->assertOk()->getContent());
        $this->assertStringContainsString('مطفأة لهذه الشركة', $words);
        $this->assertStringNotContainsString('من يُعتمد قوله:', $words);
        $this->sure();
        $this->post(route('sourcerules.forget'), ['company' => (string) $this->ours->id, 'kind' => 'email', 'value' => self::WHO])->assertSessionHas('ok');
        $this->assertNotSame($this->customer(self::WHO), $this->fact($this->shop, 'orders', '1')->customer);
        $this->get(route('sourcerules.index', ['company' => 'x']))->assertNotFound();
    }

    /** نسيانُ شخصٍ في شركةٍ لا يمسّ من يحمل البريدَ نفسَه في أخرى */
    public function test_forgetting_in_one_company_touches_no_other(): void
    {
        $this->ordered($this->strange, 's1', '88', '2026-05-04', ['customer' => $this->customer(self::WHO, $this->theirs)]);
        $this->sure();
        $this->post(route('sourcerules.forget'), ['company' => (string) $this->ours->id, 'kind' => 'email', 'value' => self::WHO])->assertSessionHas('ok');
        $this->assertSame($this->customer(self::WHO, $this->theirs), $this->fact($this->strange, 'orders', 's1')->customer);
    }
}
