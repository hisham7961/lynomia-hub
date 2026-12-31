<?php

namespace Tests\Feature\AiHub;

use App\Models\AiModel;
use App\Models\AiProvider;
use App\Support\Ai\Catalog\AiProviders;
use App\Support\Ai\Center\AiDiagnostics;
use App\Support\Ai\Center\AiOverview;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\Sensitivity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** (C-013) السقفُ من الشاشة: يُطلب عند إضافة مزوّد، ويبقى القائمُ «لم يُحدَّد» حتى يُكتب */
class AiCeilingScreenTest extends AiGuardCase
{
    private function stepped(): static
    {
        return $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->actingAs($this->owner);
    }

    private function page(string $route, mixed $param = []): string
    {
        return (string) $this->actingAs($this->owner)->get(route($route, $param))->assertOk()->getContent();
    }

    public function test_مزوّدٌ_جديدٌ_لا_يُضاف_بلا_سقف(): void
    {
        $form = ['catalog_key' => 'openai', 'label' => 'جديد', 'f' => ['api_key' => 'sk-test-ceiling-00112233445566']];
        foreach ([[], ['max_classification' => ''], ['max_classification' => 'سري']] as $bad) {
            $this->stepped()->post(route('ai.providers.store'), $form + $bad)->assertSessionHasErrors('max_classification');
        }
        Http::assertNothingSent();
        $this->assertSame(2, AiProvider::query()->count());

        $this->stepped()->post(route('ai.providers.store'), $form + ['max_classification' => C::INTERNAL, 'is_local' => '1'])->assertSessionHasNoErrors();
        $p = AiProvider::query()->where('label', 'جديد')->sole();
        $this->assertSame([C::INTERNAL, true], [$p->max_classification, $p->is_local]);
        $this->assertStringContainsString('name="max_classification" required', $this->page('ai.providers.index', ['add' => 'openai']));
    }

    public function test_القائمُ_لم_يُحدَّد_ثم_يُكتب_ويُعاد(): void
    {
        $html = $this->page('ai.providers.index');
        $this->assertSame(2, substr_count($html, 'سقف الحساسية: لم يُحدَّد'));
        $this->assertStringNotContainsString('بهذا السقف لا يخدم', $html);
        $this->assertStringContainsString('سقف الحساسية لم يُحدَّد: مزوّد أول، مزوّد ثان', (string) json_encode(AiOverview::attention(), JSON_UNESCAPED_UNICODE));

        $this->stepped()->post(route('ai.providers.ceiling', $this->first), ['max_classification' => C::INTERNAL, 'is_local' => '1'])->assertSessionHas('ok');
        $html = $this->page('ai.providers.index');
        $this->assertStringContainsString('يستقبل حتى «داخلي»', $html);
        $this->assertStringContainsString('داخل الشركة', $html);
        preg_match('/بهذا السقف لا يخدم: ([^<]+)/u', $html, $m);
        $this->assertStringContainsString('«اسأل Hub»', $m[1]);
        $this->assertStringNotContainsString('قراءة المؤشرات', $m[1], 'مؤشّراتٌ داخلية');

        $this->stepped()->post(route('ai.providers.ceiling', $this->first), ['max_classification' => ''])->assertSessionHas('ok');
        $this->assertSame([null, false], [$this->first->fresh()->max_classification, $this->first->fresh()->is_local]);

        $rows = DB::table('audits')->where('action', AiProviders::CEILING)->orderBy('id')->pluck('after')->map(fn ($j) => json_decode((string) $j, true));
        $this->assertSame([[C::INTERNAL, null], [null, C::INTERNAL]], $rows->map(fn ($r) => [$r['ceiling'], $r['before']['ceiling']])->all());
    }

    public function test_درجةٌ_لا_نعرفها_تُرَدّ_ولا_تُكتب(): void
    {
        $this->stepped()->post(route('ai.providers.ceiling', $this->first), ['max_classification' => 'top'])->assertSessionHasErrors('max_classification');
        $this->assertFalse(AiProviders::setCeiling($this->first, 'top', false)['ok']);
        $this->assertFalse(AiProviders::add('openai', 'س', ['api_key' => 'sk-x'], 'top')['ok']);
        $this->assertNull($this->first->fresh()->max_classification);
        Http::assertNothingSent();
    }

    public function test_سقفُ_النموذج_من_تهيئته(): void
    {
        $m = AiModel::query()->where('litellm_model_name', 'hub-first')->sole();
        $this->stepped()->post(route('ai.models.configure', $m), ['display_name' => 'أول', 'max_classification' => C::INTERNAL])->assertSessionHas('ok');
        $this->assertSame(C::INTERNAL, $m->fresh()->max_classification);
        $this->assertStringContainsString('يستقبل حتى «داخلي»', $this->page('ai.models.index', $this->first));

        $this->stepped()->post(route('ai.models.configure', $m), ['display_name' => 'أول'])->assertSessionHas('ok');
        $this->assertSame(C::INTERNAL, $m->fresh()->max_classification, 'نموذجٌ قديمٌ للشاشة لا يمحو السقف');
        $this->stepped()->post(route('ai.models.configure', $m), ['max_classification' => 'provider'])->assertSessionHas('ok');
        $this->assertNull($m->fresh()->max_classification);
    }

    /** المديرُ يعرف قبل أن يسأل أحد: لا نموذجَ في السلسلة يحمل سؤالاً */
    public function test_شاشةُ_التوجيه_تقول_إن_المساعد_متوقف(): void
    {
        $this->assertStringNotContainsString('متوقف على هذه السلسلة', $this->page('ai.profiles.index'));
        $this->ceiling($this->first, C::INTERNAL);
        $html = $this->page('ai.profiles.index');
        $this->assertStringContainsString('يستقبل حتى «داخلي»', $html);
        $this->assertStringNotContainsString('متوقف على هذه السلسلة', $html, 'والثاني يحملها');
        $this->ceiling($this->second, C::PUBLIC);
        $this->assertStringContainsString('متوقف على هذه السلسلة', $this->page('ai.profiles.index'));
    }

    /** وتقوله نظرةُ المركز والتشخيص، لا «يعمل» و«سليم» وكلُّ سؤالٍ يُردّ */
    public function test_المركزُ_والتشخيصُ_يقولان_إن_السقف_يردّ_كلَّ_سؤال(): void
    {
        $said = fn () => [AiOverview::snapshot()['status'], AiOverview::nextStep()['route'], collect(AiOverview::acceptancePath())->firstWhere('key', 'Ask')['done'],
            in_array('سقفُ الحساسية يردّ كلَّ سؤالٍ في «اسأل Hub»', array_column(AiOverview::attention(), 'title'), true),
            collect(AiDiagnostics::chain())->firstWhere('key', 'ceiling')['state']];
        $fine = ['ENABLED', 'ask.index', true, false, 'ok'];
        $this->assertSame($fine, $said(), 'لم يُحدَّد');
        $this->ceiling($this->first, C::INTERNAL);
        $this->assertSame($fine, $said(), 'والثاني يحمله');
        $this->ceiling($this->second, C::INTERNAL);
        $this->assertSame(['CEILING', 'ai.providers.index', false, true, 'broken'], $said());

        $page = $this->page('ai.index');
        $this->assertStringContainsString('<h3>البوّابةُ تعمل، والسقفُ يردّ الأسئلة</h3>', $page);
        $this->assertStringContainsString('كلُّ سؤالٍ درجتُه «سري» على الأقل، ولا مزوّدَ في سلسلة', $page);
        $this->assertStringNotContainsString('كلُّ شيءٍ جاهز', $page);
        $this->assertStringContainsString('ارفع سقفَ مزوّدٍ في السلسلة', $this->page('ai.diagnostics'));

        $this->ceiling($this->second, C::CONFIDENTIAL);
        $this->assertSame($fine, $said(), 'رُفع سقفُ أحدهما');
    }

    /** ولا سلسلةَ بعدُ: السقفُ ليس هو السبب، فلا يُقال */
    public function test_بلا_سلسلة_لا_يُتّهم_السقف(): void
    {
        $this->ceiling($this->first, C::INTERNAL);
        $this->ceiling($this->second, C::INTERNAL);
        AiProvider::query()->update(['enabled' => false]);
        $this->assertSame('unknown', collect(AiDiagnostics::chain())->firstWhere('key', 'ceiling')['state']);
        $this->assertStringNotContainsString('يردّ كلَّ سؤال', (string) json_encode(AiOverview::snapshot(), JSON_UNESCAPED_UNICODE));
    }

    public function test_صفحةُ_الدرجات_تعرض_ما_في_الملف(): void
    {
        $html = $this->page('ai.levels');
        foreach (C::MEANS as $means) $this->assertStringContainsString($means, $html);
        // كلُّ وحدةٍ باسمها، وعددُ حقولِها في كلِّ درجةٍ يُقال قبل فتحها
        foreach (hub_modules() as $m => $def) {
            $count = array_count_values(array_map(fn (array $f) => Sensitivity::field($m, (string) $f['key']), $def['fields']));
            $said = implode(' ', array_map(fn (string $k) => C::LABELS[$k] . ': ' . $count[$k] . '.', array_filter(array_reverse(C::levels()), fn (string $k) => isset($count[$k]))));
            $this->assertMatchesRegularExpression('~<summary><span>' . preg_quote(e($def['label']), '~') . '\s*<small class="mut">\s*' . str_replace(' ', '\s*', preg_quote($said, '~')) . '\s*</small></span></summary>~u', $html, $m);
        }
        $this->actingAs($this->employee)->get(route('ai.levels'))->assertForbidden();
    }
}
