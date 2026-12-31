<?php

namespace Tests\Feature\Review3;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\FinDocument;
use App\Models\JournalEntry;
use App\Models\KeyResult;
use App\Models\KpiDef;
use App\Models\LedgerAccount;
use App\Models\Objective;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Finance\FinPayment;
use App\Support\Insights\KpiCentre;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ما أُصلح بعد المراجعة المستقلّة لـv2.635.3 ولم يكن في اختباراتها — بابٌ لكلِّ فرعٍ أضافه الإصلاح */
class MoneyFollowUpTest extends TestCase
{
    private function person(array $matrix, array $extra = [], array $rules = [], array $flags = []): User
    {
        $role = Role::create(['name' => 'دور', 'scope' => 'all', 'flags' => $flags, 'field_rules' => $rules, 'matrix' => $matrix]);

        return User::create($extra + ['name' => 'شخص', 'email' => 'mf' . uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function doc(array $extra = []): FinDocument
    {
        return FinDocument::create($extra + ['doc_no' => 'MF-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'فاتورة مبيعات',
            'date' => now()->toDateString(), 'total' => 1000, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'د.ك']);
    }

    private function bank(string $name, array $extra = []): BankAccount
    {
        return BankAccount::create($extra + ['name' => $name, 'balance' => 0, 'currency' => 'د.ك']);
    }

    private function act(FinDocument $doc, array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post('/fin/' . $doc->id . '/act', $body);
    }

    private function kpi(array $a, array $extra = []): KpiDef
    {
        return KpiDef::create($extra + ['name' => 'مؤشّر', 'unit' => 'د.ك', 'good' => 'down', 'target' => 500, 'sort' => 1,
            'formula' => ['a' => $a + ['agg' => 'sum', 'module' => 'fin', 'col' => 'total', 'st' => ''], 'combine' => 'none']]);
    }

    /* ────────── العكسُ من حسابٍ محذوف ────────── */

    public function test_عكسُ_ما_دُفع_من_حسابٍ_محذوف_لا_يمسّ_حساباً_قائماً_وقيدُه_على_البنك_لا_الصندوق(): void
    {
        $this->seedCore();
        foreach (['1010' => 'الصندوق', '1020' => 'البنك', '4100' => 'المبيعات', '5200' => 'مصروفات'] as $c => $n) {
            LedgerAccount::create(['code' => $c, 'name' => $n, 'type' => 'أصول']);
        }
        $this->artisan('hub:set', ['key' => 'finance.accounts', 'value' => json_encode(['cash' => '1010', 'bank' => '1020', 'sales' => '4100', 'exp' => '5200'])]);
        $this->artisan('hub:set', ['key' => 'finance.auto_journal', 'value' => '1']);
        [$a, $b] = [$this->bank('الوطني'), $this->bank('بيتك')];
        $doc = $this->doc();
        $this->act($doc, ['do' => 'pay', 'amount' => 60, 'bankId' => $a->id])->assertRedirect();
        $this->act($doc, ['do' => 'pay', 'amount' => 40, 'bankId' => $b->id])->assertRedirect();
        $a->delete();

        $choices = FinPayment::reverseChoices($this->owner, $doc->fresh());
        $this->assertSame('حساب محذوف (حتى 60.000)', $choices[$a->id] ?? null);
        $this->assertSame('بيتك (حتى 40.000)', $choices[$b->id] ?? null);
        $this->actingAs($this->owner)->get('/m/fin/' . $doc->id)->assertOk()->assertSee('حساب محذوف');

        $this->act($doc, ['do' => 'reverse', 'amount' => 60, 'reason' => 'خطأ', 'bankId' => $a->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([60.0, 40.0, 40.0], [(float) BankAccount::withTrashed()->find($a->id)->balance, (float) $b->fresh()->balance, (float) $doc->fresh()->paid]);
        $this->assertSame([(string) $b->id => 40.0], FinPayment::bankNets($doc->fresh()));
        $this->assertStringContainsString('من حساب محذوف، فلم يتحرّك رصيد',
            (string) DB::table('audits')->where('action', 'عكس دفعة')->orderByDesc('id')->value('name'));

        $bankLedger = LedgerAccount::where('code', '1020')->value('id');
        $cash = LedgerAccount::where('code', '1010')->value('id');
        $lines = JournalEntry::where('fin_id', $doc->id)->with('lines')->get()->flatMap->lines;
        $this->assertSame(0, $lines->where('acc_id', $cash)->count(), 'العكسُ خرج من الصندوق');
        $this->assertSame(40.0, round($lines->where('acc_id', $bankLedger)->sum(fn ($l) => (float) $l->debit - (float) $l->credit), 3));
    }

    public function test_من_حُجب_عنه_المدفوع_لا_يقرؤه_في_أيِّ_سقف(): void
    {
        $this->seedCore();
        $a = $this->bank('أ');
        $doc = $this->doc();
        $this->act($doc, ['do' => 'pay', 'amount' => '123.457', 'bankId' => $a->id])->assertRedirect();
        $u = $this->person(['fin' => ['v' => 1, 'e' => 1], 'banks' => ['v' => 1, 'bankPost' => 1]], [], ['fin' => ['paid' => 'hide']]);
        $r = $this->act($doc, ['do' => 'reverse', 'amount' => 900, 'reason' => 'خطأ', 'bankId' => $a->id], $u)->assertStatus(422);
        $this->assertStringContainsString('أكبر من المدفوع', (string) $r->exception?->getMessage());
        $this->assertStringNotContainsString('123.457', (string) $r->exception?->getMessage());
        $this->assertSame([(string) $a->id => 'أ'], FinPayment::reverseChoices($u, $doc->fresh()));
    }

    /** المدفوعُ الذي سبق السجلَّ يبقى على بنكه بعد دفعتين من بنكٍ آخر، ويُعكَس منه */
    public function test_بنكُ_المدفوع_القديم_يُحفَظ_مرّةً_ويُعكَس_منه(): void
    {
        $this->seedCore();
        [$a, $b, $c] = [$this->bank('أ', ['balance' => 100]), $this->bank('ب'), $this->bank('ج')];
        $doc = $this->doc(['paid' => 100, 'state' => 'مدفوعة جزئياً', 'bank_id' => $a->id]);
        $this->act($doc, ['do' => 'pay', 'amount' => 50, 'bankId' => $b->id])->assertRedirect();
        $this->act($doc, ['do' => 'pay', 'amount' => 20, 'bankId' => $c->id])->assertRedirect();
        $this->act($doc, ['do' => 'reverse', 'amount' => 100, 'reason' => 'خطأ', 'bankId' => $a->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([0.0, 50.0, 20.0], array_map(fn ($k) => (float) $k->fresh()->balance, [$a, $b, $c]));
    }

    /* ────────── مؤشّرٌ عملةُ ماله غيرُ عملةِ هدفه ────────── */

    public function test_مؤشّرٌ_كلُّ_مبالغه_بعملةٍ_أخرى_يُعرض_بها_ولا_يُحكم_عليه(): void
    {
        $this->seedCore();
        $this->doc(['currency' => 'USD', 'total' => 1000]);
        $k = $this->kpi([]);
        $row = KpiCentre::rows($this->owner)[0];
        // والمبلغُ بمنازل عملته هو (قرارُ F-001): الدولارُ خانتان
        $this->assertSame([1000.0, '1,000.00 دولار', true, null, null, 'notarget', 'لا يُقارَن بهدفه'],
            [$row['value'], $row['shown'], $row['foreign'], $row['variance'], $row['delta'], $row['health'], $row['health_label']]);
        $this->assertStringContainsString('مبالغُه كلُّها بعملة دولار', implode(' · ', $row['missing']));
        $this->assertSame([], KpiCentre::offTarget([$row]), 'ألفُ دولارٍ ليست «خارج هدف» خمسِمئةِ دينار');
        $this->assertSame('', collect(hub_kpis($this->owner))->firstWhere('id', $k->id)['tone']);
        $html = (string) $this->actingAs($this->owner)->get('/kpis')->assertOk()->assertSee('1,000.00 دولار')->assertSee('لا يُقارَن بهدفه')->getContent();
        $this->assertStringContainsString('class="dial nil', $html, 'قوسٌ يقيس دولاراً على دينار');

        // والعملةُ نفسُها باسمِها الآخر ليست أجنبيّة
        $k->update(['unit' => 'USD']);
        $row = KpiCentre::rows($this->owner)[0];
        $this->assertSame([false, 'off'], [$row['foreign'], $row['health']]);
    }

    public function test_هدفٌ_لا_يُعرض_للقارئ_لا_يُسمّى_بلا_هدف_ولا_يمحوه_حفظُه(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->doc(['company_id' => $a->id, 'total' => 100]);
        $this->doc(['company_id' => $b->id, 'total' => 900]);
        $k = $this->kpi([], ['target' => 1000, 'target_basis' => 'baseline', 'target_note' => 'قِيس 1,000']);
        $iso = $this->person(['fin' => ['v' => 1]], ['companies' => [$a->id]], [], ['opsAnalytics' => 1]);
        $row = KpiCentre::rows($iso)[0];
        $this->assertSame([null, 'notarget', 'هدفُه خارج نطاقك'], [$row['target'], $row['health'], $row['health_label']]);
        $this->assertStringContainsString('هدفُه قياسُ المنشأة كلِّها', implode(' · ', $row['missing']));

        // يحفظ النموذجَ كما عُرض عليه (خانةُ الهدف فارغة) ويغيّر الاسمَ وحدَه
        $this->actingAs($iso)->put('/kpis/' . $k->id, ['name' => 'اسمٌ أوضح', 'unit' => 'د.ك', 'good' => 'down', 'combine' => 'none',
            'target' => '', 'a_agg' => 'sum', 'a_module' => 'fin', 'a_col' => 'total', 'a_st' => ''])->assertSessionHasNoErrors()->assertRedirect();
        $k->refresh();
        $this->assertSame(['اسمٌ أوضح', 1000.0, 'baseline', 'قِيس 1,000'], [$k->name, (float) $k->target, $k->target_basis, $k->target_note]);
    }

    /* ────────── النتيجةُ الرئيسية: مداها، ومن يبدّله ────────── */

    private function objective(array $extra = []): Objective
    {
        return Objective::create($extra + ['title' => 'نموّ', 'status' => 'جارٍ', 'due' => now()->addMonths(2)->toDateString()]);
    }

    private const WRITER = ['okrs' => ['v' => 1, 'e' => 1], 'krs' => ['v' => 1, 'a' => 1, 'e' => 1], 'fin' => ['v' => 1], 'companies' => ['v' => 1]];

    /** معزولٌ على شركةٍ واحدة: النموذجُ يملأ له شركتَه (والخادمُ يفرضها)، فنتيجتُه الآليّةُ تقيسها وحدَها ولا تُردّ */
    public function test_المعزولُ_على_شركةٍ_يربط_نتيجتَه_بما_يراه_ولا_يُردّ(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->doc(['company_id' => $a->id, 'total' => 111]);
        $this->doc(['company_id' => $b->id, 'total' => 645]);
        $u = $this->person(self::WRITER, ['companies' => [$a->id]]);
        $body = ['source' => 'sum', 'srcModule' => 'fin', 'srcCol' => 'total', 'startValue' => 0, 'targetValue' => 900];

        $this->assertMatchesRegularExpression('/<option[^>]*value="' . $a->id . '"[^>]*selected/u',
            (string) $this->actingAs($u)->get('/m/krs/create')->assertOk()->getContent(), 'الشركةُ الوحيدةُ لا تُملأ له');
        $this->actingAs($u)->post('/m/krs', $body + ['title' => 'إيرادنا', 'companyId' => $a->id, 'objectiveId' => $this->objective(['company_id' => $a->id])->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        auth()->logout();
        $this->artisan('hub:automation')->run();
        $this->assertSame(111.0, (float) KeyResult::where('title', 'إيرادنا')->firstOrFail()->current_value);
    }

    public function test_نقلُ_الهدف_إلى_شركةٍ_أخرى_لا_يفتح_لناقله_ما_لا_يراه(): void
    {
        $this->seedCore();
        [$a, $b] = [Company::create(['name_ar' => 'ألف']), Company::create(['name_ar' => 'باء'])];
        $this->doc(['company_id' => $a->id, 'total' => 111]);
        $this->doc(['company_id' => $b->id, 'total' => 645]);
        $o = $this->objective(['company_id' => $a->id]);
        $kr = KeyResult::create(['title' => 'إيراد', 'objective_id' => $o->id, 'source' => 'sum', 'src_module' => 'fin', 'src_col' => 'total',
            'start_value' => 0, 'target_value' => 900]);
        $kr->forceFill(['company_id' => null])->saveQuietly();      // نتيجةٌ قديمةٌ بلا شركةٍ مكتوبة

        $blind = $this->person(['fin' => []] + self::WRITER);
        $move = fn (User $as, string $to) => $this->actingAs($as)->put('/m/okrs/' . $o->id, ['title' => 'نموّ', 'level' => 'الشركة', 'status' => 'على المسار',
            'due' => now()->addMonths(2)->toDateString(), 'companyId' => $to]);
        $move($blind, $b->id)->assertSessionHasErrors('companyId');
        $this->assertSame($a->id, $o->fresh()->company_id);

        // ومن يراها كلَّها ينقله، فتقيس شركتَه الجديدة
        $move($this->owner, $b->id)->assertSessionHasNoErrors();
        auth()->logout();
        $this->artisan('hub:automation')->run();
        $this->assertSame(645.0, (float) $kr->fresh()->current_value);
    }

    /** نتيجةٌ قديمةٌ عليها `kpi_id` بلا مصدرٍ مكتوبٍ آليّةٌ كذلك: معادلةُ مؤشّرها لا يبدّلها من يرى بعضَ مداها، واسمُه له */
    public function test_معادلةُ_مؤشّرٍ_تقيس_به_نتيجةٌ_لا_يبدّلها_من_يرى_بعضَ_مداها(): void
    {
        $this->seedCore();
        $a = Company::create(['name_ar' => 'ألف']);
        $k = $this->kpi(['agg' => 'count', 'col' => null], ['unit' => null]);
        $kr = KeyResult::create(['title' => 'عدد', 'objective_id' => $this->objective()->id, 'start_value' => 0, 'target_value' => 9, 'kpi_id' => $k->id]);
        $kr->forceFill(['source' => null])->saveQuietly();
        $iso = $this->person(['fin' => ['v' => 1]], ['companies' => [$a->id]], [], ['opsAnalytics' => 1]);
        $put = fn (array $x) => $this->actingAs($iso)->put('/kpis/' . $k->id, $x + ['name' => 'عدد', 'good' => 'down', 'combine' => 'none',
            'target' => '500', 'a_agg' => 'count', 'a_module' => 'fin', 'a_col' => '', 'a_st' => '']);

        $put(['a_agg' => 'sum', 'a_col' => 'total'])->assertStatus(422);
        $this->assertSame('count', $k->fresh()->formula['a']['agg']);
        $put(['name' => 'عدد الفواتير'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('عدد الفواتير', $k->fresh()->name);

        // ونتيجةُ شركته هو يراها كلَّها، فلا تمنعه
        $kr->forceFill(['company_id' => $a->id])->saveQuietly();
        $put(['a_agg' => 'sum', 'a_col' => 'total'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('sum', $k->fresh()->formula['a']['agg']);
    }

    public function test_هامشُ_المشروع_لا_يُقرأ_من_واجهة_التكامل_بلا_الماليّة(): void
    {
        $this->seedCore();
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        hub_metric_put('projects', (string) $p->id, 'pl_margin', 37.77, now()->startOfDay(), 'auto');
        hub_metric_put('projects', (string) $p->id, 'health', 80, now()->startOfDay(), 'auto');
        $get = fn (User $u, string $q = '') => $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiToken($u)])->getJson('/api/v1/metrics/projects/' . $p->id . $q);

        $pm = $this->person(['projects' => ['v' => 1]]);
        $this->assertSame(['health'], $get($pm)->assertOk()->json('metrics'));
        $this->assertStringNotContainsString('37.77', (string) $get($pm, '?metric=pl_margin')->assertStatus(403)->getContent());
        $get($pm, '?metric=health')->assertOk()->assertJsonPath('latest', 80);
        $this->assertSame(['health', 'pl_margin'], $get($this->owner)->assertOk()->json('metrics'));
        $get($this->owner, '?metric=pl_margin')->assertOk();
    }

    /* ────────── ما يخرج من المؤشّر إلى غير شاشته ────────── */

    public function test_مهمّةُ_المعالجة_لا_تحمل_أرقاماً_يقرؤها_من_حُجبت_عنه(): void
    {
        $this->seedCore();
        $this->doc(['total' => 734521]);
        $k = $this->kpi([], ['name' => 'مجموع الفواتير']);
        $this->actingAs($this->owner)->post('/remediation', ['kind' => 'kpi', 'ref' => $k->id])->assertRedirect();
        $body = (string) Task::orderBy('id')->firstOrFail()->description;
        $this->assertStringContainsString('مجموع الفواتير', $body);
        $this->assertStringContainsString(route('kpis.index'), $body);
        foreach (['734,521', '734521', '734,021'] as $n) $this->assertStringNotContainsString($n, $body);
    }

    public function test_ردُّ_عنوانٍ_داخليٍّ_يقول_من_أين_يُسمح_به(): void
    {
        $why = hub_outbound_ok('http://100.101.102.103/')['why'];
        $this->assertStringContainsString('Tailscale', $why);
        $this->assertStringContainsString('السماح بمراقبة عناوين داخلية', $why);
        $this->hubSetting('monitor.allow_private', '1');
        $this->assertTrue(hub_outbound_ok('http://100.101.102.103/')['ok']);
    }

    /* ────────── أسعارُ الصرف ────────── */

    public function test_تصحيحُ_السعر_باسمِ_العملة_الآخر_يحكم_ولا_يبقى_سطران(): void
    {
        $this->seedCore();
        $enter = fn (string $f, string $t, float $r) => $this->actingAs($this->owner)->identityConfirmed()
            ->post(route('currency.rates.store'), ['from_cur' => $f, 'to_cur' => $t, 'rate' => $r, 'as_of' => '2026-06-01', 'source' => 'نشرة'])->assertRedirect()->assertSessionHasNoErrors();

        $enter('USD', 'KWD', 0.31);
        $enter('دولار', 'د.ك', 0.30);
        $this->assertSame([0.3, 1], [Currency::rate('USD', 'KWD', '2026-06-02'), DB::table('currency_rates')->count()]);
        $enter('د.ك', 'KWD', 2);
        $this->assertSame(1, DB::table('currency_rates')->count(), 'عملةٌ بنفسها لا سعرَ لها وإن كُتبت باسمين');

        // سطران من قبلُ لليوم نفسِه: الرمزُ يغلب، وهو الذي يُصحَّح مهما كُتب الاسم
        DB::table('currency_rates')->insert(['id' => '00000000-0000-4000-8000-000000000001', 'from_cur' => 'دولار', 'to_cur' => 'د.ك', 'rate' => 0.9,
            'as_of' => '2026-06-01', 'source' => 'قديم', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('currency_rates')->insert(['id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'from_cur' => 'دولار', 'to_cur' => 'KWD', 'rate' => 0.8,
            'as_of' => '2026-06-01', 'source' => 'قديم', 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
        $this->assertSame(0.3, Currency::rate('دولار', 'د.ك', '2026-06-02'));
        $enter('دولار', 'د.ك', 0.32);
        $this->assertSame(0.32, Currency::rate('دولار', 'د.ك', '2026-06-02'));
    }

    public function test_سعرٌ_حُذف_يُدخَل_ثانيةً_ليومه(): void
    {
        $this->seedCore();
        $enter = fn (float $r) => $this->actingAs($this->owner)->identityConfirmed()
            ->post(route('currency.rates.store'), ['from_cur' => 'دولار', 'to_cur' => 'د.ك', 'rate' => $r, 'as_of' => '2026-06-01', 'source' => 'نشرة']);
        $enter(0.31)->assertRedirect();
        $this->delete(route('currency.rates.destroy', DB::table('currency_rates')->value('id')))->assertRedirect();
        $this->assertNull(Currency::rate('دولار', 'د.ك', '2026-06-02'));
        $enter(0.29)->assertRedirect()->assertSessionHas('ok');
        $this->assertSame([0.29, 1], [Currency::rate('دولار', 'د.ك', '2026-06-02'), DB::table('currency_rates')->whereNull('deleted_at')->count()]);
    }
}
