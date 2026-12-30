<?php

namespace Tests\Feature\Sources;

use App\Models\Company;
use App\Models\HubNotification;
use App\Models\Mirror\OdooCheck;
use App\Models\Mirror\OdooLedgerLine;
use App\Models\Mirror\OdooSalesOrder;
use App\Models\Role;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Ops\AlertFindings;
use App\Support\Ops\Health;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\MethodAllowlist;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\SourceCheck;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** مطابقةُ المستورد مع أودو، وشاشةُ جودة المصادر: فرقٌ حقيقيٌّ يُقال، وتأخّرٌ لا يُحسب خطأً */
class OdooCheckTest extends TestCase
{
    use FakesOdooServer;

    private const A = 'a.example.com';
    private const BOOKS = 'sources.odoo_books';
    private const SUPPLY = 'sources.odoo_supply';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
    }

    /** شهرا يناير وفبراير بأوامرَ وفواتيرَ وقيود */
    private function closedMonths(string $host = self::A): void
    {
        $this->odooOrder($host, 1, '2026-01-31 22:30:00', '100.125');   // فبراير بتوقيت المنشأة
        $this->odooOrder($host, 2, '2026-02-10 10:00:00', '50', ['currency_id' => [2, 'USD']]);
        $this->odooOrder($host, 3, '2026-02-11 10:00:00', '999', ['state' => 'draft']);
        $this->odooInvoice($host, 10, 'out_invoice', '2026-02-05', '70');
        $this->odooInvoice($host, 11, 'out_refund', '2026-02-06', '20');
        $this->odooEntry($host, 30, '2026-02-07', [301 => [1, '5.5', '0'], 302 => [2, '0', '5.5']]);
        $this->odooEntry($host, 31, '2026-02-07', [311 => [1, '8', '0']], ['state' => 'draft']);
    }

    private function role(string $key, array $modules, array $companies = []): User
    {
        $role = Role::create(['name' => $key, 'scope' => 'all', 'flags' => [], 'matrix' => array_fill_keys($modules, ['v' => 1])]);

        return User::create(['name' => $key, 'email' => $key . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
    }

    public function test_closed_months_agree_by_count_and_sum_in_each_currency(): void
    {
        $a = $this->odooHost(self::A);
        $this->closedMonths();
        $hub = $this->openOdoo($a, areas: [self::BOOKS]);
        MirrorSync::run($a, 30);
        $this->odooCalls = [];
        $r = SourceCheck::run($a, 60);
        $this->assertSame([0, 0, 0, null], [$r['differs'], $r['moved'], $r['left'], $r['error']]);
        $feb = OdooCheck::where('from_day', '2026-02-01')->orderBy('measure')->get()->keyBy('measure');
        $this->assertSame(['agrees', 2, 2], [$feb['orders']->status, (int) $feb['orders']->source_count, (int) $feb['orders']->mirror_count]);
        $this->assertSame(['KWD', 'USD'], array_column($feb['orders']->totals, 'key'), 'جُمعت عملتان في رقم');
        $this->assertSame(['agrees', 2], [$feb['ledger']->status, (int) $feb['ledger']->source_count]);
        $this->assertSame(['agrees', 2], [$feb['invoices']->status, (int) $feb['invoices']->source_count]);
        $this->assertSame(0, OdooCheck::where('from_day', '>=', '2026-03-01')->count(), 'الشهرُ الجاري ليس مغلقاً');
        foreach ($this->odooCalls as $c) $this->assertContains($c['method'], MethodAllowlist::READ_ONLY);
        $this->assertSame([], array_filter($this->odooCalls, fn ($c) => $c['method'] === 'search_read'), 'اتّفقا فلا حاجةَ إلى المعرّفات');

        // قورن اليومَ فلا يُعاد، ويُعاد غداً
        $this->assertSame(0, SourceCheck::run($a, 60)['checked']);
        $this->travel(1)->days();
        $this->assertGreaterThan(0, SourceCheck::run($a, 60)['checked']);
        $this->assertSame(0, SourceCheck::tell());
        $this->assertNotNull(MirrorScope::forCompany($hub->id)->first());
    }

    public function test_a_real_difference_is_named_and_raises_one_alert_then_settles(): void
    {
        $a = $this->odooHost(self::A);
        $this->closedMonths();
        $hub = $this->openOdoo($a, areas: [self::BOOKS]);
        MirrorSync::run($a, 30);
        OdooSalesOrder::where('odoo_id', 1)->delete();                                      // ينقصنا
        OdooSalesOrder::where('odoo_id', 2)->update(['amount_untaxed' => '51']);               // اختلف مبلغُه
        OdooLedgerLine::where('odoo_id', 311)->update(['state' => 'posted']);                  // زائدٌ عندنا
        $reader = $this->role('seller', ['fin'], [$hub->id]);
        $books = $this->role('booker', ['fin', 'entries', 'accounts2'], [$hub->id]);
        $half = $this->role('half', ['fin', 'entries'], [$hub->id]);   // يرى القيودَ ولا يرى دليلَ الحسابات
        $other = $this->role('other', ['fin', 'entries', 'accounts2'], [Company::create(['name_ar' => 'غيرها'])->id]);
        $none = $this->role('none', ['projects', 'entries', 'accounts2']);

        $this->artisan('hub:odoo-check')->assertSuccessful();
        $this->assertSame('ok', setting('heartbeat.odoo-check.meta')['result']);
        $this->assertArrayHasKey('odoo-check', Health::JOBS);
        $o = OdooCheck::where('measure', 'orders')->where('from_day', '2026-02-01')->sole();
        $this->assertSame(['differs', 1, 0, 1], [$o->status, (int) $o->missing, (int) $o->extra, (int) $o->changed]);
        $l = OdooCheck::where('measure', 'ledger')->where('from_day', '2026-02-01')->sole();
        $this->assertSame(['differs', 0, 1, 0], [$l->status, (int) $l->missing, (int) $l->extra, (int) $l->changed]);

        $alerts = DB::table('alert_instances')->where('domain', 'sources')->orderBy('dedup_key')->get();
        $this->assertSame([SourceCheck::key('books', $hub->id), SourceCheck::key('sales', $hub->id)], $alerts->pluck('dedup_key')->all());
        foreach ($alerts as $x) foreach (['100.125', '51', '5.5'] as $amount) $this->assertStringNotContainsString($amount, $x->title . $x->body, 'مبلغٌ في نصِّ تنبيه');
        $got = fn (User $u) => HubNotification::where('user_id', $u->id)->where('link', 'like', '%source-quality%')->count();
        $this->assertSame([1, 2, 1, 0, 0], [$got($reader), $got($books), $got($half), $got($other), $got($none)]);
        $sees = fn (User $u) => AlertFindings::visible(DB::table('alert_instances'), $u)->where('domain', 'sources')->count();
        $this->assertSame([1, 2, 1, 0, 0], [$sees($reader), $sees($books), $sees($half), $sees($other), $sees($none)]);

        // يومٌ آخر والفرقُ نفسُه: لا إشعارَ ثانياً
        $this->travel(1)->days();
        $this->artisan('hub:odoo-check')->assertSuccessful();
        $this->assertSame([1, 2, 2], [$got($reader), $got($books), DB::table('alert_instances')->where('domain', 'sources')->count()]);

        // خرج من الدفتر: لا يقرأ نصَّ تنبيهه القديم
        $n = HubNotification::where('user_id', $books->id)->where('link', 'like', '%area=books%')->sole();
        $this->assertFalse(NotificationLink::withheld($books, $n));
        CompanyFeatures::set($this->owner, self::BOOKS, $hub->id, false, 'إيقاف');
        $this->assertTrue(NotificationLink::withheld($books->fresh(), $n));
        $this->assertSame(1, $sees($books->fresh()));
        CompanyFeatures::set($this->owner, self::BOOKS, $hub->id, true, 'عودة');

        // صُحّح المستورد: يُغلق
        DB::table('odoo_sync_cursors')->update(['transform_version' => 0]);
        MirrorSync::run($a, 60);
        $this->travel(1)->days();
        MirrorSync::run($a, 60);
        $this->artisan('hub:odoo-check')->assertSuccessful();
        $this->assertSame(0, OdooCheck::where('status', 'differs')->count());
        $this->assertSame(['resolved'], DB::table('alert_instances')->where('domain', 'sources')->distinct()->pluck('status')->all());
    }

    public function test_what_changed_after_the_last_import_is_not_a_mistake(): void
    {
        $a = $this->odooHost(self::A);
        $this->closedMonths();
        $this->openOdoo($a, areas: [self::BOOKS]);
        MirrorSync::run($a, 30);
        $this->travel(1)->hours();
        $this->odooOrder(self::A, 2, '2026-02-10 10:00:00', '60', ['currency_id' => [2, 'USD']], '2026-03-10 09:40:00');   // تبدّل
        $this->odooOrder(self::A, 4, '2026-02-10 10:00:00', '1', [], '2026-03-10 09:41:00');                              // جديد
        unset($this->odoo[self::A]['sale.order'][1]);                                                                         // حُذف، والتطابقُ الدوريّ يخرجه
        // عاد القيدُ مسودةً ولم يُمسّ وقتُ تعديل سطوره
        $this->odoo[self::A]['account.move'][30] = ['state' => 'draft', 'write_date' => '2026-03-10 09:42:00'] + $this->odoo[self::A]['account.move'][30];
        $r = SourceCheck::run($a, 60);
        $this->assertSame([0, 2], [$r['differs'], $r['moved']]);
        $this->assertSame(0, SourceCheck::tell());

        // والمحذوفُ الذي يرفض التطابقُ إخراجَه فرقٌ قائم
        DB::table('odoo_sync_cursors')->where('entity', 'orders#ids')->update(['failures' => 1]);
        $r = SourceCheck::run($a, 60, true);
        $this->assertSame(1, (int) OdooCheck::where('measure', 'orders')->where('from_day', '2026-02-01')->sole()->extra);
    }

    public function test_a_row_we_refused_is_a_difference_with_its_reason(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-02-10 10:00:00', '5');
        $this->odooOrder(self::A, 2, '2026-02-10 10:00:00', '7', ['currency_id' => false]);
        $this->openOdoo($a);
        MirrorSync::run($a, 30);
        SourceCheck::run($a, 60);
        $c = OdooCheck::where('from_day', '2026-02-01')->where('measure', 'orders')->sole();
        $this->assertSame(['differs', 1], [$c->status, (int) $c->missing]);
        $this->assertStringContainsString('لم يُحفظ', (string) $c->reason);
    }

    public function test_an_unread_or_disabled_company_is_not_checked_and_a_refusal_says_so(): void
    {
        $a = $this->odooHost(self::A, [1 => ['ألف', 'KWD'], 2 => ['باء', 'KWD']]);
        $this->closedMonths();
        $this->openOdoo($a, 1, areas: [self::BOOKS]);
        $two = $this->openOdoo($a, 2);
        $this->odooCalls = [];
        $this->assertSame(0, SourceCheck::run($a, 60)['checked'], 'قورن ما لم يُستورد بعد');
        $this->assertSame([], $this->odooCalls);
        MirrorSync::run($a, 30);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $two->id, false, 'إيقاف');
        $this->odooCalls = [];
        SourceCheck::run($a, 60);
        foreach ($this->odooCalls as $c) if ($c['method'] !== 'fields_get') $this->assertSame([1], $c['kw']['context']['allowed_company_ids']);

        $this->odooDeny[self::A . '|sale.order'] = 'Access Denied';
        $r = SourceCheck::run($a, 60, true);
        $this->assertNotNull($r['error']);
        $this->assertSame('agrees', OdooCheck::where('measure', 'orders')->where('from_day', '2026-02-01')->sole()->status, 'رفضٌ محا ما عُرف');
        $this->assertGreaterThan(0, $r['checked'], 'رفضُ نموذجٍ أوقف بقيّةَ المقارنات');
        $this->artisan('hub:odoo-check')->assertSuccessful();
    }

    public function test_the_screen_shows_each_reader_what_is_theirs(): void
    {
        $a = $this->odooHost(self::A, [1 => ['ألف', 'KWD'], 2 => ['باء', 'KWD']]);
        $this->closedMonths();
        unset($this->odoo[self::A]['stock.quant']);
        $this->odooPayment(self::A, 1, '2026-02-01', '5', ['currency_id' => false]);
        $one = $this->openOdoo($a, 1, areas: [self::BOOKS, self::SUPPLY]);
        $two = $this->openOdoo($a, 2);
        $one->update(['name_ar' => 'شركة ألف هنا']);
        $two->update(['name_ar' => 'شركة باء هنا']);
        $off = Company::create(['name_ar' => 'شركة بلا ربط']);
        MirrorSync::run($a, 30);
        OdooSalesOrder::where('odoo_id', 2)->update(['amount_untaxed' => '51']);
        SourceCheck::run($a, 60);

        $names = function (User $u): array {   // القائمةُ العلويّةُ تسمّي الشركات أيضاً
            preg_match_all('~<h3 id="q-\d+">([^<]+)~u', $this->actingAs($u)->get(route('sources.quality'))->assertOk()->getContent(), $m);

            return $m[1];
        };
        $this->assertSame(['شركة ألف هنا', 'شركة باء هنا'], $names($this->owner));
        $this->get(route('sources.quality'))->assertSee('غيرُ مثبّتٍ في المصدر')->assertSee('بلا عملةٍ معروفة')->assertSee('لا يطابق أودو')->assertSee('غيرُ مفعَّل')->assertSee('2026-02-07')->assertSee('وعندنا <bdi dir="ltr">51', false);
        $this->get(route('sources.quality', ['company' => $off->id]))->assertNotFound();

        $seller = $this->role('seller', ['fin'], [$one->id]);
        $this->assertSame(['شركة ألف هنا'], $names($seller));
        $this->get(route('sources.quality'))->assertSee('أوامر البيع')->assertDontSee('الدفتر والتسويات')->assertDontSee('المخزون</h3>', false)->assertDontSee('الربط والتفعيل');
        $this->get(route('sources.quality', ['company' => $two->id]))->assertNotFound();
        $this->actingAs($this->role('keeper', ['entries', 'accounts2', 'stock'], [$one->id]))->get(route('sources.quality'))->assertForbidden();

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $one->id, false, 'إيقاف');
        $this->assertSame([], $names($seller->fresh()));
        $this->actingAs($this->owner)->get(route('sources.quality'))->assertOk()->assertSee('متوقّفٌ مع المبيعات');
    }

    public function test_the_owner_turns_each_capability_on_for_one_company_with_a_reason(): void
    {
        $a = $this->odooHost(self::A, [1 => ['ألف', 'KWD']]);
        $hub = $this->openOdoo($a);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $hub->id, false, 'بداية');
        $post = fn (string $switch, string $why = 'تجربة') => $this->post(route('integrations.odoo.feature'), ['company_id' => $hub->id, 'switch' => $switch, 'reason' => $why]);
        $this->actingAs($this->owner);
        $post(self::BOOKS . ':1')->assertRedirect();
        $this->assertFalse(CompanyFeatures::on(self::BOOKS, $hub->id), 'فُعّل بلا تأكيد هويّة');
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
        $post(self::BOOKS . ':1')->assertSessionHasErrors('sources');
        $this->assertFalse(CompanyFeatures::on(self::BOOKS, $hub->id), 'دفاترُ بلا مبيعات');
        $post(MirrorScope::FEATURE . ':1')->assertSessionHasNoErrors();
        $post(self::BOOKS . ':1')->assertSessionHasNoErrors();
        $post(self::SUPPLY . ':1', '')->assertSessionHasErrors('reason');
        $post('sales.decline_watch:1')->assertSessionHasErrors('feature');
        $this->assertSame([true, true, false], array_map(fn ($k) => CompanyFeatures::on($k, $hub->id), [MirrorScope::FEATURE, self::BOOKS, self::SUPPLY]));
        MirrorSync::run($a, 30);
        $this->get(route('integrations.odoo'))->assertOk()->assertSee('أوقف الدفاتر')->assertSee('فعّل المخزون والمشتريات')->assertSee('سطور الدفتر — ألف')->assertDontSee('كميّات المخزون — ألف');
        $post(self::BOOKS . ':0')->assertSessionHasNoErrors();
        $this->assertFalse(CompanyFeatures::on(self::BOOKS, $hub->id));
    }
}
