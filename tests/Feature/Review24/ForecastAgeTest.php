<?php

namespace Tests\Feature\Review24;

use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\FigureAge;
use App\Support\Insights\Planning\Outlook;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Planning\Story;

/** C-030: ما تأخّر مصدرُه يُقال في الجواب ولو سكت النموذج. وأدواتُ التوقع الثلاثُ تمرّر يوماً بلا ساعة */
class ForecastAgeTest extends AskReadyCase
{
    use MirrorFixture;
    use Story;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-09-10 09:00', config('app.timezone')));
        $this->co = $this->alpha;
        foreach ([MirrorScope::FEATURE, Outlook::BUDGETS, Outlook::FORECAST] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->co->id, true, 'تجربة');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src, '2026-09-09 20:59:59', '2023-01-01');
        DB::table('odoo_sales_orders')->where('name', 'أوّلُ مستند')->update(['lines_subtotal' => '0']);
        $this->story('5000', $this->src, $this->co);
        $this->asker->role->forceFill(['matrix' => self::booksMatrix(true, true) + $this->asker->role->matrix])->save();
        $this->asker = $this->asker->fresh();
        // خمسةُ أيّامٍ بلا مزامنة: دون حدِّ السبعة الذي تتوقف عنده الأدوات
        $this->travelTo(Carbon::parse('2026-09-14 09:00', config('app.timezone')));
        DB::table('users')->update(['password_changed_at' => now()->subDay()]);
    }

    public function test_أدواتُ_التوقع_الثلاثُ_لا_تقول_إن_مصدرَها_متأخرٌ_خمسةَ_أيّام(): void
    {
        $out = [];
        foreach (['hub_sales_forecast' => [], 'hub_cash_ahead' => [], 'hub_what_if' => ['delay' => '30']] as $tool => $args) {
            $r = AskTools::run($tool, $args, $this->asker);
            $out[$tool] = $r['ok'] ? array_values(array_unique(array_map(fn (array $m) => FigureAge::of($m)['age'] . ' ' . $m['as_of'], $r['measured']))) : $r['error'];
        }
        foreach (['hub_sales_forecast', 'hub_cash_ahead', 'hub_what_if'] as $t) $this->assertStringContainsString('late', json_encode($out[$t]), $t);
    }

    public function test_وجوابُ_هل_يكفي_النقد_يصدر_بلا_ملاحظةِ_عمره(): void
    {
        $said = ['kind' => 'answer', 'answer' => 'النقدُ يكفي 13 أسبوعاً [#1].', 'sources' => [1]];
        $r = AskPipeline::ask('هل يكفي النقد؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_cash_ahead', 'args' => []], $said, $said]));
        $this->assertTrue($r['ok'], (string) $r['message']);
        $this->assertStringContainsString('متأخر', (string) $r['answer']);
    }
}
