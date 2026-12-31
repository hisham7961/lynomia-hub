<?php

namespace Tests\Feature\Marketing;

use App\Models\Company;
use App\Models\FinDocument;
use App\Models\MarketingCampaign;
use App\Models\MarketingCost;
use App\Models\MarketingExperiment;
use App\Models\MarketingLink;
use App\Models\Role;
use App\Models\User;
use App\Support\Marketing\CampaignMoney;
use App\Support\Marketing\ExperimentReading;
use App\Support\Marketing\MarketScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** E-052: عائدٌ بلا كلفةٍ مسجّلة لا يُحسب، وتجربةٌ يُكتب مقياسُها وحدُّها قبل أن تبدأ وما دونه «لا يكفي بعد» */
class MarketingTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const ALL = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];

    protected Company $co;

    protected Company $other;

    protected User $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-20 10:00:00');
        $this->seedCore();
        $this->co = Company::create(['name_ar' => 'ألِف']);
        $this->other = Company::create(['name_ar' => 'باء']);
        foreach ([$this->co, $this->other] as $c) CompanyFeatures::set($this->owner, MarketScope::FEATURE, (string) $c->id, true, 'تجربة');
        $this->writer = $this->person();
    }

    /** @param array<string, array<string, int>> $m @param array<string, mixed> $role */
    protected function person(array $m = [], ?Company $of = null, array $role = []): User
    {
        $r = Role::create($role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => $m + ['posts' => self::ALL, 'fin' => ['v' => 1]]]);

        return User::create(['name' => 'شخص ' . Str::random(5), 'email' => Str::random(9) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [($of ?? $this->co)->id]]);
    }

    /** @param array<string, mixed> $in */
    protected function send(array $in, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->writer)->from('/')->post(route('marketing.act'), $in);
    }

    /** @param array<string, mixed> $x */
    protected function campaign(array $x = []): MarketingCampaign
    {
        return MarketingCampaign::create($x + ['company_id' => $this->co->id, 'name' => 'حملة الشتاء', 'starts_on' => '2027-03-01', 'currency' => 'KWD', 'written_by' => $this->writer->id]);
    }

    /** @param array<string, mixed> $x */
    protected function paper(string $kind, string $net, array $x = []): FinDocument
    {
        return FinDocument::create($x + ['doc_no' => 'N-' . Str::random(5), 'kind' => $kind, 'date' => '2027-03-05', 'amount' => $net, 'tax' => '10', 'total' => (string) ((float) $net + 10), 'paid' => '0', 'currency' => 'KWD', 'state' => 'مرسلة', 'company_id' => $this->co->id]);
    }

    protected function tie(MarketingCampaign $c, FinDocument $d, string $side): void
    {
        $this->send(['do' => 'link', 'id' => $c->id, 'side' => $side, 'document' => $d->id])->assertSessionHasNoErrors();
    }

    protected function cost(MarketingCampaign $c, string $n, string $day = '2027-03-10'): void
    {
        $this->send(['do' => 'cost', 'id' => $c->id, 'spent_on' => $day, 'amount' => $n, 'note' => 'كشف الإعلان'])->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
    protected function money(MarketingCampaign $c, ?User $u = null): array
    {
        return CampaignMoney::of(($u ?? $this->writer)->fresh(), [$c->fresh()])[(string) $c->id];
    }

    /** @param array<string, mixed> $x @return array<string, mixed> */
    protected function plan(array $x = []): array
    {
        return $x + ['do' => 'plan', 'company' => $this->co->id, 'name' => 'شحن مجاني', 'question' => 'هل يزيد من يشتري؟', 'changed' => 'شحنٌ بلا كلفة', 'measure' => 'bought', 'least_people' => '1000', 'control' => 'chance', 'control_how' => 'رقمُ العميل الزوجي', 'left_out_percent' => '50', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-30'];
    }

    protected function running(): MarketingExperiment
    {
        $this->send($this->plan())->assertSessionHasNoErrors();
        $e = MarketingExperiment::query()->sole();
        $this->send(['do' => 'begin', 'id' => $e->id, 'seen' => '0'])->assertSessionHasNoErrors();

        return $e->fresh();
    }

    protected function count4(MarketingExperiment $e, int $sp, int $sr, int $op, int $or)
    {
        return $this->send(['do' => 'count', 'id' => $e->id, 'seen' => (string) $e->fresh()->lock_version, 'shown_people' => (string) $sp, 'shown_results' => (string) $sr, 'out_people' => (string) $op, 'out_results' => (string) $or]);
    }

    protected function finish(MarketingExperiment $e): MarketingExperiment
    {
        $this->travelTo('2027-03-31 10:00:00');
        $this->send(['do' => 'end', 'id' => $e->id, 'seen' => (string) $e->fresh()->lock_version, 'ends_on' => '2027-03-30'])->assertSessionHasNoErrors();

        return $e->fresh();
    }

    public function test_عائدٌ_بلا_كلفةٍ_مسجّلة_لا_يُحسب(): void
    {
        $c = $this->campaign();
        $this->tie($c, $this->paper('فاتورة مبيعات', '900'), 'sale');
        $m = $this->money($c);
        $this->assertSame([null, '900.000', null, null], [$m['cost'], (string) $m['sales'], $m['return'], $m['left']]);
        $this->assertStringContainsString('لا كلفةَ مسجّلة', implode(' ', $m['notes']));
        $this->actingAs($this->writer)->get(route('marketing.campaign', $c->id))->assertOk()->assertSee('العائدُ لا يُحسب')->assertDontSee('مقابل كلِّ 1');

        $this->cost($c, '300');
        $m = $this->money($c);
        $this->assertSame(['300.000', '3.00', '600.000'], [(string) $m['cost'], $m['return'], (string) $m['left']]);
        $this->actingAs($this->writer)->get(route('marketing.campaign', $c->id))->assertOk()->assertSee('3.00');
        $this->actingAs($this->writer)->get(route('marketing.index', ['company' => $this->co->id]))->assertOk()->assertSee('3.00×');
    }

    public function test_كلفةٌ_بلا_مبيعاتٍ_مربوطة_ليست_عائداً_صفراً(): void
    {
        $c = $this->campaign();
        $this->cost($c, '300');
        $m = $this->money($c);
        $this->assertSame([null, null], [$m['sales'], $m['return']]);
        $this->assertStringContainsString('ولا يعني ذلك أنّها لم تبِع', implode(' ', $m['notes']));
    }

    public function test_عملتان_أو_فاتورةٌ_لا_يراها_القارئ_تجعلان_العائدَ_مجهولاً(): void
    {
        $c = $this->campaign();
        $this->cost($c, '100');
        $this->tie($c, $this->paper('فاتورة مبيعات', '500'), 'sale');
        $this->assertSame('5.00', $this->money($c)['return']);
        $blind = $this->person(['fin' => []]);
        $m = $this->money($c, $blind);
        $this->assertSame([null, null], [$m['sales'], $m['return']]);
        $html = (string) $this->actingAs($blind)->get(route('marketing.campaign', $c->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('500.000', $html);
        $this->tie($c, $this->paper('فاتورة مشتريات', '77', ['currency' => 'USD']), 'cost');
        $m = $this->money($c);
        $this->assertSame([null, null], [$m['cost'], $m['return']]);
        $this->assertStringContainsString('عملتان', implode(' ', $m['notes']));
    }

    public function test_ملغاةٌ_ومحذوفةٌ_لا_تُحسبان_ولا_يُكتب_في_فاتورةٍ_شيء(): void
    {
        $c = $this->campaign();
        $this->cost($c, '100');
        [$a, $b] = [$this->paper('فاتورة مبيعات', '500'), $this->paper('فاتورة مبيعات', '200')];
        $was = DB::table('fin_documents')->orderBy('id')->get()->toJson();
        $this->tie($c, $a, 'sale');
        $this->tie($c, $b, 'sale');
        $this->assertSame($was, DB::table('fin_documents')->orderBy('id')->get()->toJson());
        $this->assertSame('7.00', $this->money($c)['return']);
        $a->update(['state' => 'ملغاة']);
        $this->assertSame('2.00', $this->money($c)['return']);
        $b->delete();
        $this->assertNull($this->money($c)['return']);
    }

    public function test_فاتورةٌ_لحملةٍ_واحدة_وتُفكّ_وتُربط_وليست_لشركةٍ_أخرى_ولا_من_نوعٍ_آخر(): void
    {
        [$c, $d] = [$this->campaign(), $this->campaign(['name' => 'حملة الصيف'])];
        $f = $this->paper('فاتورة مبيعات', '500');
        $this->tie($c, $f, 'sale');
        $this->send(['do' => 'link', 'id' => $d->id, 'side' => 'sale', 'document' => $f->id])->assertSessionHasErrors('document');
        $l = MarketingLink::query()->sole();
        $this->send(['do' => 'unlink', 'id' => $d->id, 'link' => $l->id])->assertSessionHasErrors('link');
        $this->send(['do' => 'unlink', 'id' => $c->id, 'link' => $l->id])->assertSessionHasNoErrors();
        $this->tie($d, $f, 'sale');
        $this->send(['do' => 'link', 'id' => $c->id, 'side' => 'cost', 'document' => $this->paper('فاتورة مبيعات', '9')->id])->assertSessionHasErrors('document');
        $this->send(['do' => 'link', 'id' => $c->id, 'side' => 'sale', 'document' => $this->paper('فاتورة مبيعات', '9', ['company_id' => $this->other->id])->id])->assertSessionHasErrors('document');
        $blind = $this->person(['fin' => []]);
        $this->send(['do' => 'link', 'id' => $c->id, 'side' => 'sale', 'document' => $this->paper('فاتورة مبيعات', '9')->id], $blind)->assertForbidden();
    }

    public function test_ضغطتان_لا_تكتبان_مرّتين_ولا_يُفكّ_ما_لا_يُرى_والسباقُ_جوابٌ_لا_عطل(): void
    {
        $in = ['do' => 'campaign', 'company' => $this->co->id, 'name' => 'حملة مرّتين', 'starts_on' => '2027-03-01', 'currency' => 'KWD'];
        $this->send($in)->assertSessionHasNoErrors();
        $this->send($in)->assertSessionHasErrors('name');
        $this->send($this->plan())->assertSessionHasNoErrors();
        $this->send($this->plan())->assertSessionHasErrors('name');
        $c = MarketingCampaign::query()->sole();
        $this->cost($c, '5');
        $this->send(['do' => 'cost', 'id' => $c->id, 'spent_on' => '2027-03-10', 'amount' => '5', 'note' => 'كشف الإعلان'])->assertSessionHasErrors('note');
        $this->tie($c, $this->paper('فاتورة مبيعات', '50'), 'sale');
        $l = MarketingLink::query()->sole();
        $narrow = $this->person([], null, ['scope' => 'proj']);
        $html = (string) $this->actingAs($narrow)->get(route('marketing.campaign', $c->id))->assertOk()->assertSee('فاتورةٌ لا تظهر لحسابك')->getContent();
        $this->assertStringNotContainsString('value="unlink"', $html);
        $this->send(['do' => 'unlink', 'id' => $c->id, 'link' => $l->id], $narrow)->assertSessionHasErrors('link');
        $this->assertNull($l->fresh()->removed_at);

        $d = $this->paper('فاتورة مبيعات', '70');
        $once = false;
        DB::listen(function ($q) use (&$once, $c, $d) {
            if ($once || ! str_starts_with($q->sql, 'select') || ! str_contains($q->sql, 'live_key')) return;
            $once = true;
            DB::table('marketing_links')->insert(['id' => (string) Str::uuid(), 'campaign_id' => $c->id, 'side' => 'sale', 'fin_document_id' => $d->id, 'live_key' => $d->id, 'created_at' => now(), 'updated_at' => now()]);
        });
        $this->send(['do' => 'link', 'id' => $c->id, 'side' => 'sale', 'document' => $d->id])->assertRedirect()->assertSessionHasErrors('document');
        $this->assertTrue($once);
    }

    public function test_كلفةٌ_تُزال_ولا_تُمحى_ولا_تُكتب_قبل_يومها_ولا_صفراً(): void
    {
        $c = $this->campaign();
        foreach ([['spent_on' => '2027-03-21'], ['amount' => '0'], ['amount' => '1.2345'], ['note' => '']] as $bad) {
            $this->send($bad + ['do' => 'cost', 'id' => $c->id, 'spent_on' => '2027-03-10', 'amount' => '5', 'note' => 'كشف'])->assertSessionHasErrors(array_key_first($bad));
        }
        $this->assertSame(0, MarketingCost::query()->count());
        $this->cost($c, '٥٫٥');
        $x = MarketingCost::query()->sole();
        $this->assertSame('5.500', (string) $x->amount);
        $this->send(['do' => 'uncost', 'id' => $c->id, 'cost' => $x->id])->assertSessionHasNoErrors();
        $this->assertSame([null, 1], [$this->money($c)['cost'], MarketingCost::query()->whereNotNull('removed_at')->count()]);
        $this->send(['do' => 'uncost', 'id' => $c->id, 'cost' => $x->id])->assertSessionHasErrors('cost');
    }

    public function test_عملةُ_الحملة_لا_تتغيّر_وعليها_كلفة_ونسختان_لا_تمحو_إحداهما_الأخرى(): void
    {
        $in = ['do' => 'campaign', 'company' => $this->co->id, 'name' => 'حملة الشتاء', 'starts_on' => '2027-03-01', 'currency' => 'KWD', 'planned' => '50'];
        $this->send($in)->assertSessionHasNoErrors();
        $c = MarketingCampaign::query()->sole();
        $this->cost($c, '80');
        $this->assertSame('30.000', (string) $this->money($c)['over']);
        $this->send(['id' => $c->id, 'seen' => '0', 'currency' => 'USD'] + $in)->assertSessionHasErrors('currency');
        $this->send(['id' => $c->id, 'seen' => '0', 'name' => 'اسمٌ آخر'] + $in)->assertSessionHasNoErrors();
        $this->send(['id' => $c->id, 'seen' => '0', 'name' => 'اسمٌ ثالث'] + $in)->assertSessionHasErrors('seen');
        $this->assertSame('اسمٌ آخر', $c->fresh()->name);
    }

    public function test_لا_تبدأ_تجربةٌ_بلا_مقياسٍ_وحدّ_ولا_يتغيّران_بعد_البدء(): void
    {
        foreach (['measure' => '', 'least_people' => '', 'control_how' => '', 'left_out_percent' => '0'] as $k => $v) $this->send($this->plan([$k => $v]))->assertSessionHasErrors($k);
        $this->send($this->plan(['least_people' => '99']))->assertSessionHasErrors('least_people');
        $this->assertSame(0, MarketingExperiment::query()->count());
        $this->send($this->plan(['starts_on' => '2027-03-21']))->assertSessionHasNoErrors();
        $e = MarketingExperiment::query()->sole();
        $this->send(['do' => 'begin', 'id' => $e->id, 'seen' => '0'])->assertSessionHasErrors('id');   // لم يأتِ يومُها
        $this->count4($e, 1, 1, 1, 1)->assertSessionHasErrors('id');
        $this->send($this->plan(['id' => $e->id, 'seen' => '0']))->assertSessionHasNoErrors();
        $this->send(['do' => 'begin', 'id' => $e->id, 'seen' => '1'])->assertSessionHasNoErrors();
        $this->send($this->plan(['id' => $e->id, 'seen' => '2', 'measure' => 'visited', 'least_people' => '100']))->assertSessionHasErrors('id');
        $this->assertSame(['bought', 1000, 'running'], [$e->fresh()->measure, $e->fresh()->least_people, $e->fresh()->state]);
    }

    public function test_دون_الحدّ_لا_يكفي_بعد_ولا_تُقال_نسبة_وبعده_تُقرأ_حين_تنتهي(): void
    {
        $e = $this->running();
        $this->assertSame('لا يكفي بعد', ExperimentReading::of($e)['label']);
        $this->count4($e, 999, 200, 1000, 100)->assertSessionHasNoErrors();
        $this->assertSame(['too_little', null], [ExperimentReading::of($e->fresh())['verdict'], ExperimentReading::of($e->fresh())['rates']]);
        $this->actingAs($this->writer)->get(route('marketing.experiment', $e->id))->assertOk()->assertSee('لا يكفي بعد')->assertDontSee('من كلِّ مئة');
        $this->count4($e, 1000, 200, 1000, 100)->assertSessionHasNoErrors();
        $this->assertSame(['running', null], [ExperimentReading::of($e->fresh())['verdict'], ExperimentReading::of($e->fresh())['rates']], 'ولا تُقرأ وهي جارية');
        $e = $this->finish($e);
        $r = ExperimentReading::of($e);
        $this->assertSame(['more', '20.00', '10.00', '10.00', true], [$r['verdict'], $r['rates']['shown'], $r['rates']['out'], $r['rates']['difference'], $r['by_chance']]);
        $this->actingAs($this->writer)->get(route('marketing.experiment', $e->id))->assertOk()->assertSee('20.00 من كلِّ مئة');
        $this->count4($e, 1000, 1001, 1000, 1)->assertSessionHasErrors('shown_results');
        $this->send(['do' => 'read', 'id' => $e->id, 'seen' => (string) $e->fresh()->lock_version, 'conclusion' => 'زاد الشراء، ولا نعرف أثره بعد شهر'])->assertSessionHasNoErrors();
        $this->count4($e, 5000, 1, 5000, 1)->assertSessionHasErrors('id');
        $this->assertSame(1000, $e->fresh()->shown_people);
    }

    public function test_لا_يُنسب_الفرقُ_إلى_التغيير_إلا_بقرعةٍ_كما_قُسمت_وخطّةٍ_قبلها(): void
    {
        $base = ['state' => 'ended', 'control' => 'chance', 'left_out_percent' => 50, 'least_people' => 100, 'planned_at' => '2027-03-20 08:00:00', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-30', 'shown_people' => 1000, 'shown_results' => 200, 'out_people' => 1000, 'out_results' => 100];
        $of = fn (array $x) => ExperimentReading::of((new MarketingExperiment)->forceFill($x + $base));
        $this->assertTrue($of([])['by_chance']);
        foreach ([['control' => 'chosen'], ['planned_at' => '2027-03-22 08:00:00'], ['out_people' => 700], ['left_out_percent' => null]] as $x) $this->assertSame(['more', false], [$of($x)['verdict'], $of($x)['by_chance']]);
        $this->assertSame('no_difference', $of(['out_results' => 195])['verdict']);
        $this->assertSame('less', $of(['shown_results' => 50])['verdict']);
        $this->assertSame('too_little', $of(['out_results' => 9])['verdict']);
        $this->assertSame('too_little', $of(['shown_people' => 0, 'shown_results' => 0])['verdict']);
    }

    public function test_شركةٌ_أخرى_ومن_لا_يرى_والمطفأةُ_والعميلُ_لا_يصلون_والجوابُ_واحد(): void
    {
        $c = $this->campaign();
        $e = $this->running();
        $far = $this->person([], $this->other);
        $auth = $this->bearer((string) $this->mobileLogin($far)['access_token']);
        foreach ([(string) $c->id, (string) Str::uuid()] as $id) {
            $this->actingAs($far)->get(route('marketing.campaign', $id))->assertNotFound();
            $this->withHeaders($auth)->getJson('/api/mobile/v1/ops/marketing/campaigns/' . $id)->assertNotFound();
            $this->send(['do' => 'cost', 'id' => $id, 'spent_on' => '2027-03-10', 'amount' => '5', 'note' => 'كشف'], $far)->assertNotFound();
        }
        $this->actingAs($far)->get(route('marketing.experiment', $e->id))->assertNotFound();
        $this->actingAs($far)->get(route('marketing.index', ['company' => $this->co->id]))->assertNotFound();
        $this->send(['do' => 'campaign', 'company' => $this->co->id, 'name' => 'حملة', 'starts_on' => '2027-03-01', 'currency' => 'KWD'], $far)->assertNotFound();
        $this->send($this->plan(['campaign' => $c->id, 'company' => $this->other->id]), $far)->assertSessionHasErrors('campaign');
        foreach ([$this->person(['posts' => []]), $this->person([], null, ['field_rules' => ['posts' => ['spend' => 'hide']]])] as $u) {
            $this->actingAs($u)->get(route('marketing.index'))->assertForbidden();
            $this->actingAs($u)->get(route('marketing.campaign', $c->id))->assertForbidden();
            $this->withHeaders($this->bearer((string) $this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/ops/marketing')->assertForbidden();
        }
        $see = $this->person(['posts' => ['v' => 1]]);
        $this->actingAs($see)->get(route('marketing.campaign', $c->id))->assertOk()->assertDontSee('اكتب الكلفة');
        $this->send(['do' => 'cost', 'id' => $c->id], $see)->assertForbidden();
        CompanyFeatures::set($this->owner, MarketScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->actingAs($this->writer)->get(route('marketing.campaign', $c->id))->assertNotFound();
        $this->assertSame(0, MarketingCost::query()->count());
    }

    public function test_الجوالُ_يقرأ_ويكتب_كالويب(): void
    {
        $auth = $this->bearer((string) $this->mobileLogin($this->writer)['access_token']);
        $post = fn (array $in) => $this->withHeaders($auth + ['Idempotency-Key' => (string) Str::uuid()])->postJson('/api/mobile/v1/ops/marketing', $in);
        $id = $post(['do' => 'campaign', 'company' => $this->co->id, 'name' => 'حملة الجوال', 'starts_on' => '2027-03-01', 'currency' => 'KWD'])->assertOk()->json('data.campaign');
        $post(['do' => 'cost', 'id' => $id, 'spent_on' => '2027-03-02', 'amount' => '10', 'note' => 'كشف'])->assertOk();
        $this->withHeaders($auth)->getJson('/api/mobile/v1/ops/marketing')->assertOk()->assertJsonPath('data.campaigns.0.cost', '10.000')->assertJsonPath('data.campaigns.0.return', null);
        $d = $this->paper('فاتورة مبيعات', '25');
        $post(['do' => 'link', 'id' => $id, 'side' => 'sale', 'document' => $d->id])->assertOk();
        $x = $this->withHeaders($auth)->getJson('/api/mobile/v1/ops/marketing/campaigns/' . $id)->assertOk()->assertJsonPath('data.campaign.return', '2.50');
        $this->assertArrayNotHasKey('url', $x->json('data.links.0.doc'));
        $e = $post($this->plan())->assertOk()->json('data.experiment');
        $this->withHeaders($auth)->getJson('/api/mobile/v1/ops/marketing/experiments/' . $e)->assertOk()->assertJsonPath('data.reading.verdict', 'planned')->assertJsonPath('data.least_people', 1000);
        $post(['do' => 'plan', 'company' => $this->co->id])->assertStatus(422);
    }

    public function test_الأثرُ_بلا_اسمٍ_ولا_مبلغ_وعددُ_الأسئلة_لا_يكبر_بالحملات(): void
    {
        $many = function (int $n): int {
            for ($i = 0; $i < $n; $i++) {
                $c = $this->campaign(['name' => 'سرّية ' . $i]);
                $this->cost($c, '7777.5');
                $this->tie($c, $this->paper('فاتورة مبيعات', '50'), 'sale');
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->writer)->get(route('marketing.index', ['company' => $this->co->id]))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $few = $many(2);
        $this->assertLessThanOrEqual($few + 1, $many(8));
        $said = DB::table('audits')->where('action', 'تسويق')->orderBy('id')->get()->toJson(JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('كُتبت كلفةٌ على حملة', $said);
        $this->assertStringNotContainsString('سرّية', $said);
        $this->assertStringNotContainsString('7777', str_replace((string) $this->writer->id, '', preg_replace('/[0-9a-f-]{36}/', '', $said)));
    }

    public function test_قبل_الهجرة_لا_يسقط_شيءٌ_قائم_وتُشغَّل_مرّتين(): void
    {
        (require database_path('migrations/2027_01_15_000102_create_marketing_campaigns.php'))->up();
        foreach (['marketing_campaigns', 'marketing_costs', 'marketing_links', 'marketing_experiments'] as $t) Schema::drop($t);
        SchemaCache::flush();
        $this->actingAs($this->owner)->get(route('marketing.index'))->assertOk();
        $this->actingAs($this->writer)->get(route('marketing.campaign', (string) Str::uuid()))->assertNotFound();
        $this->actingAs($this->owner)->get('/m/posts')->assertOk();
        (require database_path('migrations/2027_01_15_000102_create_marketing_campaigns.php'))->up();
        SchemaCache::flush();
        $this->campaign();
        $this->actingAs($this->writer)->get(route('marketing.index', ['company' => $this->co->id]))->assertOk()->assertSee('حملة الشتاء');
        MarketingCampaign::query()->delete();
        if (DB::getDriverName() === 'mysql') \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
    }
}
