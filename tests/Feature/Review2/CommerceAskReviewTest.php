<?php

namespace Tests\Feature\Review2;

use App\Models\Setting;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;

/** الجوابُ المحفوظُ عن المخزون يحمل ما طُلب من المورّد: فيُحجب متى سُحبت رؤيةُ المشتريات */
class CommerceAskReviewTest extends AskReadyCase
{
    use MirrorFixture;

    public function test_سحبُ_رؤية_المشتريات_يحجب_الجوابَ_المحفوظ(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:25', config('app.timezone')));
        $this->co = $this->alpha;
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src);
        $this->supplied();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '10']);
        Cache::forget('settings:all');
        $this->item(11, 'كريم الشمس');
        foreach (['2026-08-01' => '5', '2026-12-01' => '180'] as $d => $q) $this->order($d, [[11, '1', ['quantity' => $q]]]);
        $this->stock(11, '6');
        $this->purchase('2026-12-20', '2027-01-20', [[11, '4321', '0']]);
        $said = ['kind' => 'answer', 'answer' => 'طُلب من المورّد 4321 من كريم الشمس ولم تصل [#1].', 'sources' => [1]];
        $r = AskPipeline::ask('ماذا سينفد؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_stock_cover', 'args' => []], $said, $said]));
        $this->assertTrue($r['ok'], (string) $r['message']);
        $t = AskMemory::record($this->asker, null, 'ماذا سينفد؟', $r);
        $this->assertStringContainsString('4321', (string) AskMemory::turns($this->asker, $t)[0]['answer']);

        $role = $this->asker->role;
        $role->forceFill(['matrix' => ['purchases' => ['v' => 0]] + $role->matrix])->save();
        $u = $this->asker->fresh();
        $this->assertNotNull(MirrorScope::deniedArea('purchases', $u));
        $this->assertStringNotContainsString('4321', json_encode(AskMemory::turns($u, $t), JSON_UNESCAPED_UNICODE), 'الشاشةُ تحجب عنه ما طُلب، والجوابُ المحفوظُ يقوله');
    }
}
