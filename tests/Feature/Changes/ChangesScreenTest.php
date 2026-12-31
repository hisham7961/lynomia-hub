<?php

namespace Tests\Feature\Changes;

use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Insights\Changes\ChangeScreen;
use App\Support\Insights\Changes\PaymentLimit;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** كلُّ ملاحظةٍ برقمها وفترتها ومصدرها وتفتح سجلَّها، والمحجوبُ يُقال إنه محجوبٌ ولا يُقال ما فيه */
class ChangesScreenTest extends ChangesCase
{
    use InteractsWithMobileAuth;

    private const MOBILE = '/api/mobile/v1/ops/changes';

    /** @return list<array<string, mixed>> */
    private function changes(User $u): array
    {
        return array_merge([], ...array_map(fn (array $g) => array_merge([], ...array_column($g['items'], 'changes')), array_values(ChangeScreen::read($u, $this->co->id)['groups'])));
    }

    public function test_every_note_carries_its_number_period_and_source_and_opens_its_record(): void
    {
        $this->everyChange();
        $this->artisan('hub:changes-watch')->assertSuccessful();
        $u = $this->reader([$this->co->id], self::everything());
        $page = $this->actingAs($u)->get(route('companychanges.index'))->assertOk()->assertSee('نُبّه عليها يوم <bdi dir="ltr">2026-06-15</bdi>', false);
        $all = $this->changes($u);
        $this->assertCount(8, $all);
        $behind = ['margin' => '500.000', 'expense' => '400.000', 'large_payment' => 'PAY-B', 'customer_share' => '600.000', 'product_share' => '700.000', 'supplier_price' => '12.000', 'supplier_share' => '240.000'];
        foreach ($all as $c) {
            $page->assertSee($c['title'])->assertSee(e($c['link']), false);
            $one = $this->get($c['link'])->assertOk()->assertSee($c['title'])->assertSee($c['source'])->assertSee($c['period']['from']);
            foreach ($c['facts'] as $f) $one->assertSee($f['label']);
            $this->assertNotNull($c['facts'][0]['value'], $c['title']);
            $this->assertNotNull($c['alert'], $c['title']);
            // خلفها إمّا بنودُها في الصفحة نفسِها وإمّا سجلُّها
            if ($c['open'] === null) $one->assertSee('بنودُ الشراء وراءها')->assertSee($behind[$c['what']]);
            else $this->get($c['open'])->assertOk()->assertSee(...($c['of'] === '' ? [''] : [$c['what'] === 'customer_share' && str_ends_with($c['of'], ':9') ? '400.000' : $behind[$c['what']]]));
        }
        $this->assertSame(['margin', 'expense', 'large_payment', 'customer_share', 'product_share', 'supplier_price', 'supplier_share'], array_values(array_unique(array_column($all, 'what'))));
    }

    public function test_the_lines_behind_a_price_are_that_products_and_that_suppliers(): void
    {
        $this->buying();
        $this->product(3, 'كابل');
        $this->bought('2026-04-20', 501, [[3, '5', '55']], ['name' => 'P-OTHER']);
        $u = $this->reader([$this->co->id], self::everything());
        $c = collect($this->changes($u))->keyBy('what');
        $page = $this->actingAs($u)->get($c['supplier_price']['link'])->assertOk()->assertSee('مولّد')->assertDontSee('P-OTHER')->assertDontSee('مؤسسة الغرب');
        $this->assertSame(2, substr_count($page->getContent(), '<th scope="row"><bdi>'), 'سطرُ يناير وسطرُ مارس');
        $this->get($c['supplier_share']['link'])->assertOk()->assertSee('P-OTHER')->assertDontSee('مؤسسة الغرب');
    }

    public function test_what_is_hidden_is_said_hidden_and_not_found_or_quiet(): void
    {
        $this->everyChange();
        $sales = $this->reader([$this->co->id]);
        $page = $this->actingAs($sales)->get(route('companychanges.index'))->assertOk()->assertSee('محجوبٌ عن حسابك')->assertSee('هامش الربح الإجماليّ');
        foreach (['شركة الواحة', 'مصنع الشرق', 'تسويق', 'PAY-B', 'حدُّ الدفعة الكبيرة</h3>'] as $no) $page->assertDontSee($no, false);
        foreach (['600.000', '12.000', '240.000'] as $n) $this->assertMaskedValueAbsent($n, $page->getContent());
        $this->assertSame(['product_share'], array_values(array_unique(array_column($this->changes($sales), 'what'))));
        $full = $this->reader([$this->co->id], self::everything());
        foreach ($this->changes($full) as $c) $this->actingAs($sales)->get($c['link'])->assertStatus($c['what'] === 'product_share' ? 200 : 404);

        // والمبلغُ المحجوبُ في وحدة المالية يقفل الشاشةَ كلَّها، وفي المشتريات يقفل قسمَها
        $blind = $this->reader([$this->co->id], self::everything(), ['field_rules' => ['fin' => ['total' => 'hide']]]);
        $this->actingAs($blind)->get(route('companychanges.index'))->assertForbidden();
        $half = $this->reader([$this->co->id], self::everything(), ['field_rules' => ['purchases' => ['amount' => 'hide']]]);
        $page = $this->actingAs($half)->get(route('companychanges.index'))->assertOk()->assertDontSee('مصنع الشرق')->assertSee('سعر شراء ارتفع');
        $this->assertMaskedValueAbsent('12.000', $page->getContent());
    }

    public function test_another_company_a_role_without_finance_and_a_switched_off_feature_are_shut_out(): void
    {
        $this->everyChange();
        $full = $this->reader([$this->co->id], self::everything());
        $link = $this->changes($full)[0]['link'];
        $b = $this->company('شركة باء');
        CompanyFeatures::set($this->owner, ChangeCatalogue::FEATURE, $b->id, true, 'تجربة');
        $them = $this->reader([$b->id], self::everything());
        $this->actingAs($them)->get($link)->assertNotFound();
        $this->get(route('companychanges.index', ['company' => $this->co->id]))->assertNotFound();
        $this->post(route('companychanges.followup'), ['company' => $this->co->id, 'what' => 'books'])->assertNotFound();
        $this->actingAs($this->reader([$this->co->id], ['purchases' => ['v' => 1]]))->get($link)->assertForbidden();
        $this->actingAs($this->reader([$this->co->id], self::everything(), ['scope' => 'proj']))->get($link)->assertForbidden();
        CompanyFeatures::set($this->owner, ChangeCatalogue::FEATURE, $this->co->id, false, 'إطفاء');
        $this->actingAs($full)->get($link)->assertNotFound();
        $this->get(route('companychanges.index'))->assertOk()->assertDontSee('مصنع الشرق');
        $this->assertSame([], ChangeScreen::companies($full));
    }

    public function test_a_note_that_went_says_so_and_what_is_unknown_says_why(): void
    {
        $this->everyChange();
        $u = $this->reader([$this->co->id], self::everything());
        $link = collect($this->changes($u))->firstWhere('what', 'expense')['link'];
        DB::table('odoo_ledger_lines')->where('account_odoo_id', 61)->where('entry_day', '2026-05-20')->update(['debit' => '100']);
        $this->actingAs($u)->get($link)->assertOk()->assertSee('لم تعد هذه الملاحظةُ قائمة')->assertDontSee('400.000');
        $this->booksOn(throughUtc: '2026-05-20 20:59:59');
        $this->get($link)->assertOk()->assertSee('لا يُعرف الآن');
        $this->get(route('companychanges.index'))->assertOk()->assertSee('لا يُعرف:');
        $this->get(route('companychanges.show', ['company' => $this->co->id, 'what' => 'كاشفٌ مختلق', 'of' => 'x']))->assertNotFound();
    }

    public function test_the_limit_is_written_by_the_owner_alone(): void
    {
        $this->everyChange();
        $u = $this->reader([$this->co->id], self::everything());
        $post = fn (User $as, array $in) => $this->actingAs($as)->post(route('companychanges.limit'), $in + ['company' => $this->co->id]);
        $post($u, ['limit' => '1'])->assertForbidden();
        $this->actingAs($u)->get(route('companychanges.index'))->assertSee('يكتبه المالك')->assertDontSee('name="limit"', false);
        $post($this->owner, ['limit' => 'ألف'])->assertSessionHasErrors('limit');
        $post($this->owner, ['limit' => '6000'])->assertRedirect()->assertSessionHas('ok');
        $this->assertSame('6000.000', PaymentLimit::told($this->co->id)['amount'] ?? null);
        $this->assertNotContains('large_payment', array_column($this->changes($u), 'what'));
        $post($this->owner, ['limit' => ''])->assertRedirect();
        $this->actingAs($this->owner)->get(route('companychanges.index', ['company' => $this->co->id]))->assertOk()->assertSee('name="limit"', false)->assertSee('لم يُكتب بعد');
    }

    public function test_a_decision_from_the_page_opens_one_task(): void
    {
        $this->everyChange();
        $this->artisan('hub:changes-watch')->assertSuccessful();
        $u = $this->reader([$this->co->id], self::everything());
        // القرارُ حيث الدليل: القائمةُ تدلّ عليه، والملاحظةُ نفسُها فيها ما يُقرَّر
        $this->actingAs($u)->get(route('companychanges.index'))->assertOk()->assertSee('مهمّةُ مراجعةٍ لهذه المجموعة تنتظر قرارك')->assertDontSee('name="assignee_id"', false);
        $this->get($this->changes($u)[0]['link'])->assertOk()->assertSee('اقترحها الرصدُ لما لوحظ في الدفاتر والمقبوضات')->assertSee('name="what" value="books"', false);
        $go = fn (string $what, array $x = []) => $this->post(route('companychanges.followup'), $x + ['company' => $this->co->id, 'what' => $what]);
        $go('books')->assertRedirect();
        $go('books')->assertRedirect();
        $this->assertSame(1, Task::count());
        $go('مختلقة')->assertSessionHasErrors('what');
        $this->post(route('companychanges.followup.reject'), ['company' => $this->co->id, 'what' => 'sales'])->assertSessionHasErrors('reason');
        $this->post(route('companychanges.followup.reject'), ['company' => $this->co->id, 'what' => 'sales', 'reason' => 'صنفُنا الأساس'])->assertSessionHas('ok');
        $this->assertSame(1, Task::count());

        // من لا يقرأ المشترياتِ لا يفتح مهمّتَها ولا يعرف أنها تُقترح
        $this->actingAs($this->reader([$this->co->id], ['fin' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]]));
        $go('purchases')->assertNotFound();
    }

    // ── الجوال ──

    private function phone(User $u): array
    {
        $u->forceFill(['password_changed_at' => now()])->save();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->bearer($this->mobileLogin($u)['access_token']);
    }

    public function test_the_phone_reads_and_decides_with_the_same_rights(): void
    {
        $this->everyChange();
        $this->artisan('hub:changes-watch')->assertSuccessful();
        $u = $this->reader([$this->co->id], self::everything());
        $web = $this->changes($u);
        $h = $this->phone($u);
        $d = $this->getJson(self::MOBILE, $h)->assertOk()->json('data');
        $this->assertSame([8, ['books', 'customers', 'sales', 'purchases'], []], [$d['count'], array_column($d['groups'], 'key'), $d['hidden']]);
        $this->assertSame(['3000.000', 'KWD'], [$d['payment_limit']['amount'], $d['payment_limit']['currency']]);
        $got = array_merge([], ...array_map(fn (array $g) => array_merge([], ...array_column($g['items'], 'changes')), $d['groups']));
        $this->assertSame(array_map(fn ($c) => [$c['what'], $c['of'], array_column($c['facts'], 'value')], $web), array_map(fn ($c) => [$c['what'], $c['of'], array_column($c['facts'], 'value')], $got));
        foreach ($got as $c) {
            $this->assertArrayNotHasKey('link', $c);
            $this->assertTrue($c['open'] === null || is_string($c['open']['name'] ?? null), $c['what']);
            $one = $this->getJson(self::MOBILE . '/one?' . http_build_query(['company' => $d['company'], 'what' => $c['what'], 'of' => $c['of']]), $h)->assertOk()->json('data');
            $this->assertSame([$c['title'], $c['open'] === null], [$one['change']['title'], $one['behind'] !== null]);
        }
        $this->getJson(self::MOBILE . '/one?' . http_build_query(['company' => $d['company'], 'what' => 'margin', 'of' => '2020-01']), $h)->assertOk()->assertJsonPath('data.change', null);
        $this->assertTrue($this->getJson('/api/mobile/v1/ops/overview', $h)->assertOk()->json('data.access.changes'));

        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson(self::MOBILE . '/followup', ['company' => $this->co->id, 'what' => 'purchases'], $h + $key)->assertCreated();
        $this->postJson(self::MOBILE . '/followup', ['company' => $this->co->id, 'what' => 'purchases'], $h + $key)->assertHeader('X-Idempotent-Replay');
        $this->assertSame(1, Task::count());
        $this->postJson(self::MOBILE . '/followup/reject', ['company' => $this->co->id, 'what' => 'books', 'reason' => 'إيجارُ معرض'], $h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.rejected', true);

        // من حُجب عنه، ومن ليس من الشركة، ومن أُطفئت عنه
        $s = $this->phone($this->reader([$this->co->id]));
        $d = $this->getJson(self::MOBILE, $s)->assertOk()->json('data');
        $this->assertSame([['sales'], null, 1], [array_column($d['groups'], 'key'), $d['payment_limit'], $d['count']]);
        $this->assertContains('هامش الربح الإجماليّ', $d['hidden']);
        foreach (['مصنع الشرق', 'شركة الواحة', '12.000'] as $no) $this->assertStringNotContainsString($no, json_encode($d, JSON_UNESCAPED_UNICODE));
        $this->getJson(self::MOBILE . '/one?' . http_build_query(['company' => $this->co->id, 'what' => 'margin', 'of' => '2026-05']), $s)->assertNotFound();
        $this->postJson(self::MOBILE . '/followup', ['company' => $this->co->id, 'what' => 'books'], $s + ['Idempotency-Key' => (string) Str::uuid()])->assertNotFound();
        $b = $this->company('شركة باء');
        CompanyFeatures::set($this->owner, ChangeCatalogue::FEATURE, $b->id, true, 'تجربة');
        $t = $this->phone($this->reader([$b->id], self::everything()));
        $this->getJson(self::MOBILE . '?company=' . $this->co->id, $t)->assertNotFound();
        $this->getJson(self::MOBILE . '/one?' . http_build_query(['company' => $this->co->id, 'what' => 'margin', 'of' => '2026-05']), $t)->assertNotFound();
        $this->getJson(self::MOBILE, $this->phone($this->reader([$this->co->id], ['tasks' => ['v' => 1]])))->assertForbidden();
        CompanyFeatures::set($this->owner, ChangeCatalogue::FEATURE, $this->co->id, false, 'إطفاء');
        $this->getJson(self::MOBILE, $this->phone($u->fresh()))->assertForbidden();
    }
}
