<?php

namespace Tests\Feature\Platform;

use App\Models\KpiDef;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Kpi\KpiInsights;
use App\Support\Insights\KpiCentre;
use App\Support\Insights\KpiMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * **من أين جاء هذا الرقم، وبأيِّ قاعدة؟** (E-048)
 *
 * معادلةُ المؤشّر تُعدَّل واسمُه باقٍ. فكان خطُّ الاتّجاه يصل ما حُسب بالقاعدة القديمة بما حُسب بالجديدة، ويرسم صعوداً
 * صنعه التعديل لا العمل؛ ويبقى تحليلُ الذكاء يفسّر رقماً لم يعد يُحسب، وخطُّ الأساس يُسمّى «مقيساً» وهو قياسُ غيره.
 */
class KpiRuleTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const LIVE = ['a' => ['agg' => 'count', 'module' => 'projects', 'col' => null, 'st' => 'قيد التنفيذ'], 'combine' => 'none'];

    private const ALL = ['a' => ['agg' => 'count', 'module' => 'projects', 'col' => null, 'st' => ''], 'combine' => 'none'];

    private function kpi(array $over = []): KpiDef
    {
        return KpiDef::create($over + ['name' => 'مشاريع جارية', 'unit' => 'مشروع', 'target' => 10, 'good' => 'up', 'formula' => self::LIVE, 'sort' => 0]);
    }

    /** النموذجُ كما يرسله الباني */
    private function form(KpiDef $k, array $over = []): array
    {
        $a = $k->formula['a'];

        return $over + ['name' => $k->name, 'unit' => $k->unit, 'target' => $k->target, 'good' => $k->good, 'target_note' => $k->target_note,
            'a_agg' => $a['agg'], 'a_module' => $a['module'], 'a_col' => $a['col'], 'a_st' => $a['st'], 'combine' => 'none'];
    }

    private function row(KpiDef $k, ?User $u = null): array
    {
        return collect(KpiCentre::rows($u ?? $this->owner))->firstWhere('id', $k->id);
    }

    private function insight(KpiDef $k, $at): void
    {
        DB::table('kpi_insights')->insert(['id' => (string) Str::uuid(), 'kind' => 'kpi', 'kpi_id' => $k->id, 'status' => 'ok', 'explanation' => 'تفسيرُ الرقم القديم',
            'actions' => '[]', 'target' => json_encode(['value' => 77, 'why' => 'من تاريخه']), 'hash' => str_repeat('a', 64),
            'generated_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    }

    public function test_كلُّ_مؤشّرٍ_يعيد_قاعدتَه_ونسختَها_ومصدرَها_والمصدرُ_يفتح(): void
    {
        $this->seedCore();
        $this->artisan('hub:kpis-starter --all')->assertSuccessful();
        $rows = KpiCentre::rows($this->owner);
        $this->assertGreaterThan(40, count($rows));

        $links = [];
        foreach ($rows as $r) {
            $f = $r['formula'];
            $this->assertSame(hub_kpi_explain($f), $r['rule']['words'], $r['name']);
            $this->assertSame(1, $r['rule']['version'], $r['name']);
            $this->assertCount(($f['combine'] ?? 'none') === 'none' ? 1 : 2, $r['rule']['sources'], $r['name']);
            foreach ($r['rule']['sources'] as $x) {
                $this->assertSame(hub_mod($x['module'])['label'], $x['label'], $r['name']);
                $this->assertNotNull($x['url'], $r['name']);
                $links[$x['url']] = $r['name'];
            }
        }
        foreach (array_slice($links, 0, 12, true) as $url => $name) $this->actingAs($this->owner)->get($url)->assertOk();
        $this->actingAs($this->owner)->get('/kpis')->assertOk()->assertSee('من أين جاء الرقم')->assertSee('القاعدة رقم')->assertSee('لم تتغيّر منذ بُني المؤشر');
    }

    public function test_الرابطُ_يعدّ_ما_عدّه_المؤشّر(): void
    {
        $this->seedCore();
        foreach (['قيد التنفيذ', 'قيد التنفيذ', 'مكتمل'] as $i => $st) \App\Models\Project::create(['name' => 'مشروعُ عدٍّ ' . $i, 'status' => $st]);
        $r = $this->row($this->kpi());
        $this->assertSame(2.0, $r['value']);
        $page = $this->actingAs($this->owner)->get($r['rule']['sources'][0]['url'])->assertOk();
        $page->assertSee('مشروعُ عدٍّ 0')->assertSee('مشروعُ عدٍّ 1')->assertDontSee('مشروعُ عدٍّ 2');
    }

    /** المؤشّرُ يعدّ كلَّ ما يراه قارئُه، فرابطُه يفتحها كلَّها ولو اختار شركةً من الشريط، ويقول ذلك، ولا يُري أحداً غيرَ ما يراه */
    public function test_الرابطُ_يرفع_اختيارَ_الشريط_ويقوله_ولا_يوسّع_نطاقَ_أحد(): void
    {
        $this->seedCore();
        [$a, $b] = [\App\Models\Company::create(['name_ar' => 'شركة ألف'])->id, \App\Models\Company::create(['name_ar' => 'شركة باء'])->id];
        foreach ([$a, $a, $b] as $i => $co) \App\Models\Project::create(['name' => 'مشروعُ عدٍّ ' . $i, 'status' => 'قيد التنفيذ', 'company_id' => $co]);
        \App\Models\Project::create(['name' => 'انتهى', 'status' => 'مكتمل', 'company_id' => $b]);
        $r = $this->row($this->kpi());
        $url = $r['rule']['sources'][0]['url'];

        $page = $this->actingAs($this->owner)->withSession(['hub.company' => $a])->get($url)->assertOk()->assertSee('كل الشركات والعملاء')->assertSee('name="org" value="1"', false);
        $this->assertSame([3.0, 3], [$r['value'], $page->viewData('rows')->total()]);
        $this->assertSame([3, 1], collect($page->viewData('stations'))->whereIn('name', ['قيد التنفيذ', 'مكتمل'])->pluck('n')->all(), 'والمحطّاتُ فوقها تعدّ ما تعرضه');
        foreach ($page->viewData('stations') as $x) $this->assertStringContainsString('org=1', $x['url']);
        $chip = collect($page->viewData('filters'))->firstWhere('key', 'org');
        $this->assertSame(2, $this->get($chip['rmurl'])->assertOk()->assertDontSee('كل الشركات والعملاء')->viewData('rows')->total(), 'وإزالتُها ترجع إلى الشركة المختارة');

        // بلا اختيارٍ في الشريط لا شيءَ رُفع، فلا يُقال
        $this->withSession(['hub.company' => ''])->get($url)->assertOk()->assertDontSee('كل الشركات والعملاء');

        // وعميلٌ مختارٌ كالشركة
        $kid = \App\Models\Client::create(['name' => 'عميل'])->id;
        \App\Models\Project::where('name', 'مشروعُ عدٍّ 0')->update(['client_id' => $kid]);
        $this->withSession(['hub.client' => $kid]);
        $this->assertSame([1, 3], [$this->get(route('m.index', ['projects', 'status' => 'قيد التنفيذ']))->viewData('rows')->total(), $this->get($url)->assertSee('كل الشركات والعملاء')->viewData('rows')->total()]);

        $one = User::create(['name' => 'محدود', 'email' => 'one@test.local', 'password' => 'Secret!2026x', 'status' => 'نشط', 'companies' => [$b],
            'role_id' => Role::create(['name' => 'يرى المشاريع', 'scope' => 'all', 'flags' => [], 'matrix' => ['projects' => ['v' => 1]]])->id]);
        $this->actingAs($one)->withSession(['hub.client' => '', 'hub.company' => '']);
        $this->assertSame(1, $this->get($url)->assertOk()->viewData('rows')->total(), 'العزلُ ليس اختياراً في الشريط، فلا يُرفع');
    }

    /** ألفُ دولارٍ أمسَ وتسعُمئة دينارٍ اليومَ ليست نزولاً */
    public function test_اتّجاهُ_المال_بعملةٍ_واحدة(): void
    {
        $this->seedCore();
        $doc = fn (string $no, float $total, string $cur, string $state = 'مرسلة') => \App\Models\FinDocument::create(['doc_no' => $no, 'kind' => 'فاتورة مبيعات',
            'total' => $total, 'paid' => 0, 'state' => $state, 'date' => now()->toDateString(), 'currency' => $cur]);
        $k = $this->kpi(['name' => 'المستحقّ', 'unit' => 'د.ك', 'target' => null, 'formula' => ['a' => ['agg' => 'sum', 'module' => 'fin', 'col' => 'total', 'st' => 'مرسلة'], 'combine' => 'none']]);
        $says = 'خط الاتجاه يبدأ من حيث صارت اللقطات بعملة الرقم الحالي';

        // لقطاتٌ سبقت حفظَ العملة: ما دام لم يُكتب في الوحدة إلا الدينارُ فهي دنانير، ويبقى الخطّ
        $doc('K1', 900, 'KWD');
        foreach ([6 => 0.0, 5 => 800.0, 4 => 850.0] as $days => $v) hub_metric_put('kpis', $k->id, 'value', $v, now()->subDays($days), 'auto');
        $r = $this->row($k);
        $this->assertSame([3, 850.0, false], [$r['trend']['points'], $r['trend']['delta'], $r['trend_restarts']]);

        // فاتورةٌ بالدولار كُتبت يوماً ولو حُذفت: لا يُعرف بأيِّ العملتين كانت اللقطاتُ القديمة
        $doc('U1', 10, 'دولار', 'مسودة')->delete();
        $r = $this->row($k);
        $this->assertSame([900.0, 0, true], [$r['value'], $r['trend']['points'], $r['trend_restarts']]);
        $this->actingAs($this->owner)->get('/kpis')->assertOk()->assertSee($says);

        // ونسبةٌ بين مبلغين لا عملةَ لها، فتاريخُها يبقى
        $side = fn (string $col) => ['agg' => 'sum', 'module' => 'fin', 'col' => $col, 'st' => 'مرسلة'];
        $share = $this->kpi(['name' => 'نسبة المحصَّل', 'unit' => '%', 'target' => null, 'formula' => ['a' => $side('paid'), 'b' => $side('total'), 'combine' => 'ratio_pct']]);
        foreach ([3 => 10.0, 2 => 20.0] as $days => $v) hub_metric_put('kpis', $share->id, 'value', $v, now()->subDays($days), 'auto');
        $r = $this->row($share);
        $this->assertSame([2, 10.0, false], [$r['trend']['points'], $r['trend']['delta'], $r['trend_restarts']]);

        // ومن اليوم تُحفظ العملةُ مع المبلغ، فيُوصل ما اتّفقت عملتُه ولو كُتبت برمزٍ آخر
        KpiCentre::snapshot();
        $this->travel(1)->days();
        \App\Models\FinDocument::where('doc_no', 'K1')->update(['total' => 950, 'currency' => 'د.ك']);
        KpiCentre::snapshot();
        $r = $this->row($k);
        $this->assertSame([2, 50.0, true], [$r['trend']['points'], $r['trend']['delta'], $r['trend_restarts']]);

        // وصفرٌ بلا مستندٍ لا عملةَ له فلا يقطع، ثم الدولارُ يقطع
        $this->travel(1)->days();
        \App\Models\FinDocument::where('doc_no', 'K1')->update(['state' => 'مدفوعة']);
        KpiCentre::snapshot();
        $r = $this->row($k);
        $this->assertSame([0.0, 3, -900.0], [$r['value'], $r['trend']['points'], $r['trend']['delta']]);
        $this->travel(1)->days();
        $doc('U2', 1000, 'USD');
        KpiCentre::snapshot();
        $r = $this->row($k);
        $this->assertSame([1000.0, 2, 1000.0], [$r['value'], $r['trend']['points'], $r['trend']['delta']], 'من الصفر إلى ألف دولار، ولا دينارَ قبله');
        $this->assertSame([0.0, 1000.0], array_column(KpiCentre::inCurrency(KpiCentre::series([$k->refresh()], KpiInsights::HISTORY_DAYS)[$k->id], $r['cur']), 'value'));
    }

    /** مستندٌ بصفرٍ ليس مبلغاً، فلا يُشكّك في عملة ما قبله. ولقطةٌ لا تُعرف عملتُها تقطع الخطَّ ولو كان الرقمُ القائمُ بلا عملة */
    public function test_ما_لا_مبلغَ_فيه_لا_يقطع_وما_لا_تُعرف_عملتُه_يقطع(): void
    {
        $this->seedCore();
        foreach ([['K1', 900, 'KWD'], ['U0', 0, 'USD']] as [$no, $total, $cur]) {
            \App\Models\FinDocument::create(['doc_no' => $no, 'kind' => 'فاتورة مبيعات', 'total' => $total, 'paid' => 0, 'state' => 'مرسلة', 'date' => now()->toDateString(), 'currency' => $cur]);
        }
        $k = $this->kpi(['name' => 'المستحقّ', 'unit' => 'د.ك', 'target' => null, 'formula' => ['a' => ['agg' => 'sum', 'module' => 'fin', 'col' => 'total', 'st' => 'مرسلة'], 'combine' => 'none']]);
        foreach ([5 => 800.0, 4 => 850.0] as $days => $v) hub_metric_put('kpis', $k->id, 'value', $v, now()->subDays($days), 'auto');
        $this->assertSame('د.ك', \App\Support\Insights\KpiMath::onlyCurrency((array) $k->formula));
        $r = $this->row($k);
        $this->assertSame([2, false], [$r['trend']['points'], $r['trend_restarts']]);

        $at = fn (float $v, ?string $cur) => ['at' => now(), 'value' => $v, 'source' => 'auto', 'cur' => $cur];
        $this->assertSame([0.0], array_column(KpiCentre::inCurrency([$at(800, null), $at(0, '')], ''), 'value'));
    }

    public function test_النسخةُ_ترتفع_حين_تتغيّر_القاعدةُ_وحدَها(): void
    {
        $this->seedCore();
        $k = $this->kpi();
        $this->actingAs($this->owner)->put('/kpis/' . $k->id, $this->form($k, ['name' => 'باسمٍ آخر', 'target' => 12]))->assertSessionHasNoErrors();
        $this->assertSame([1, null], [$k->refresh()->rule_version, $k->rule_since], 'الاسمُ والهدفُ ليسا القاعدة');

        // ترتيبُ المفاتيح والخانةُ الغائبةُ بدل الفارغة: القاعدةُ نفسُها (MySQL يعيد ترتيبَ مفاتيح JSON)
        $k->update(['formula' => ['combine' => 'none', 'a' => ['st' => 'قيد التنفيذ', 'module' => 'projects', 'agg' => 'count']]]);
        $this->assertSame(1, $k->refresh()->rule_version);

        $this->put('/kpis/' . $k->id, $this->form($k->fill(['formula' => self::LIVE]), ['a_st' => '']))->assertSessionHasNoErrors();
        $k = KpiDef::findOrFail($k->id);
        $this->assertSame(2, $k->rule_version);
        $this->assertNotNull($k->rule_since);
        $was = $k->rules_before[0];
        $this->assertSame([1, hub_kpi_explain(self::LIVE), $this->owner->id], [$was['v'], $was['words'], $was['by']]);

        $this->get('/kpis')->assertOk()->assertSee('كانت قاعدته قبلها')->assertSee(hub_kpi_explain(self::LIVE));
    }

    public function test_كلُّ_كاتبٍ_يرفع_النسخة_لا_الشاشةُ_وحدَها(): void
    {
        $this->seedCore();
        $this->artisan('hub:kpis-starter --all')->assertSuccessful();
        $k = KpiDef::where('name', '⛔ المهام المتوقفة')->orderBy('id')->firstOrFail();
        DB::table('kpi_defs')->where('id', $k->id)->update(['name' => '🔥 المهام المتأخرة',
            'formula' => json_encode(['a' => ['agg' => 'count', 'module' => 'tasks', 'col' => null, 'st' => 'متأخرة'], 'combine' => 'none'], JSON_UNESCAPED_UNICODE)]);
        $this->artisan('hub:kpis-starter --all --repair')->assertSuccessful();
        $this->assertSame(2, $k->refresh()->rule_version);
    }

    public function test_الاتّجاهُ_لا_يصل_رقمين_بقاعدتين(): void
    {
        $this->seedCore();
        $k = $this->kpi();
        foreach ([5 => 4.0, 4 => 4.0, 3 => 4.0] as $days => $v) hub_metric_put('kpis', $k->id, 'value', $v, now()->subDays($days), 'auto');
        $this->assertSame(3, $this->row($k)['trend']['points']);

        $this->travel(-2)->days();
        $k->update(['formula' => self::ALL]);
        $this->travelBack();
        $this->assertSame(0, $this->row($k)['trend']['points'], 'ما قبل القاعدة ليس من اتّجاهها');

        hub_metric_put('kpis', $k->id, 'value', 90.0, now()->subDay(), 'auto');
        $this->assertNull($this->row($k)['trend']['delta'], 'كان يقول: ارتفع ٨٦');
        hub_metric_put('kpis', $k->id, 'value', 93.0, now(), 'auto');
        $this->assertSame(3.0, $this->row($k)['trend']['delta']);
        // والذكاءُ يُعطى السلسلةَ نفسَها: لا يفسّر قفزةً صنعها التعديل
        $this->assertSame([90.0, 93.0], array_column(KpiCentre::series([$k->refresh()], KpiInsights::HISTORY_DAYS)[$k->id], 'value'));
        $this->actingAs($this->owner)->get('/kpis')->assertOk()->assertSee('خط الاتجاه يبدأ من اليوم الذي تغيّرت فيه القاعدة');
    }

    public function test_تحليلُ_القاعدة_السابقة_لا_يُعرض_وهدفُه_لا_يُعتمد(): void
    {
        $this->seedCore();
        $k = $this->kpi();
        $this->insight($k, now()->subDays(2));
        $this->assertArrayHasKey($k->id, KpiInsights::byKpi());

        $k->update(['formula' => self::ALL]);
        $this->assertArrayNotHasKey($k->id, KpiInsights::byKpi());
        $this->actingAs($this->owner)->get('/kpis')->assertOk()->assertDontSee('تفسيرُ الرقم القديم');
        $this->post(route('kpis.aiTarget', $k->id), ['action' => 'applied'])->assertSessionHas('err');
        $this->assertSame(10.0, $k->refresh()->target);

        DB::table('kpi_insights')->where('kpi_id', $k->id)->update(['generated_at' => now()->addMinute()]);
        $this->assertArrayHasKey($k->id, KpiInsights::byKpi());
    }

    public function test_خطُّ_أساسٍ_قيس_بقاعدةٍ_أخرى_لا_يبقى_مقيساً(): void
    {
        $this->seedCore();
        $made = ['target_basis' => 'baseline', 'target_note' => 'قِيس ١٠', 'baseline_at' => now()->subWeek()];
        [$k, $same] = [$this->kpi($made), $this->kpi($made + ['name' => 'آخر'])];
        $this->actingAs($this->owner);
        $this->put('/kpis/' . $same->id, $this->form($same, ['name' => 'آخرُ باسمٍ جديد']))->assertSessionHasNoErrors();
        $this->assertSame('baseline', $same->refresh()->target_basis);

        $this->put('/kpis/' . $k->id, $this->form($k, ['a_st' => '']))->assertSessionHasNoErrors();
        $k->refresh();
        $this->assertSame([10.0, 'manual', null], [$k->target, $k->target_basis, $k->baseline_at]);
        $this->assertStringContainsString('بالقاعدة السابقة', (string) $k->target_note);
    }

    public function test_من_لا_يرى_الوحدةَ_لا_رابطَ_له_والهاتفُ_يقول_القاعدةَ_ومصدرَها(): void
    {
        $this->seedCore();
        $k = $this->kpi();
        $k->update(['formula' => self::ALL]);
        $role = Role::create(['name' => 'محلّل', 'scope' => 'all', 'flags' => ['opsAnalytics' => 1, 'monitor' => 1], 'matrix' => ['tasks' => ['v' => 1]]]);
        $u = User::create(['name' => 'محلّل', 'email' => 'an' . uniqid() . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->assertSame([null], array_column($this->row($k, $u)['rule']['sources'], 'url'));

        $tok = $this->mobileLogin($this->owner, 'inst-kpi')['access_token'];
        $rule = $this->withHeaders($this->bearer($tok))->getJson('/api/mobile/v1/ops/kpis')->assertOk()->json('data.items.0.rule');
        $this->assertSame([2, 'projects', true], [$rule['version'], $rule['sources'][0]['module'], $rule['sources'][0]['visible']]);
        $this->assertNotNull($rule['since']);
    }

    public function test_ما_تغيّر_قبل_الترقية_يُستعاد_من_التدقيق(): void
    {
        $this->seedCore();
        [$k, $named] = [$this->kpi(), $this->kpi(['name' => 'لم تتغيّر قاعدتُه'])];
        $this->actingAs($this->owner);
        $log = fn (KpiDef $x, string $was, string $is) => hub_audit('تعديل مؤشر KPI', null, $x->id, $x->name, ['before' => ['formula' => $was], 'after' => ['formula' => $is]]);
        $log($k, 'عدد سجلات أ', 'عدد سجلات ب');
        $log($k, 'عدد سجلات ب', 'عدد سجلات ب');
        $log($k, 'عدد سجلات ب', 'عدد سجلات ج');
        $log($named, 'عدد سجلات أ', 'عدد سجلات أ');

        $m = require database_path('migrations/2027_01_08_000102_add_rule_version_to_kpis.php');
        (fn () => $this->recall([$k->id, $named->id]))->call($m);
        $this->assertSame(3, $k->refresh()->rule_version);
        $this->assertSame([[1, 'عدد سجلات أ'], [2, 'عدد سجلات ب']], array_map(fn ($r) => [$r['v'], $r['words']], $k->rules_before));
        $this->assertNotNull($k->rule_since);
        $this->assertSame([1, null], [$named->refresh()->rule_version, $named->rule_since]);
    }

    public function test_القاعدتان_سواءٌ_بلا_نظرٍ_إلى_ترتيبٍ_أو_فراغ(): void
    {
        $this->assertTrue(KpiMath::same(self::LIVE, ['combine' => 'none', 'a' => ['st' => ' قيد التنفيذ ', 'module' => 'projects'], 'b' => ['module' => 'tasks']]));
        $this->assertFalse(KpiMath::same(self::LIVE, self::ALL));
        $this->assertTrue(KpiMath::same(self::LIVE, self::LIVE + ['x' => 1]), 'مفتاحٌ لا تعرفه المعادلةُ لا يغيّرها');
        $this->assertFalse(KpiMath::same(self::LIVE, ['combine' => 'sum', 'b' => ['module' => 'tasks']] + self::LIVE));
    }
}
