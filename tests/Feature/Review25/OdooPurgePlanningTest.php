<?php

namespace Tests\Feature\Review25;

use App\Models\Company;
use App\Models\OdooConnection;
use App\Support\Insights\Planning\BudgetWatch;
use App\Support\Insights\Planning\CashWatch;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\Planning\Track;
use App\Support\Metrics\Unavailable;
use App\Support\Ops\AlertEngine;
use App\Support\Sources\Odoo\ConnectionPurge;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** ما بُني من الموازنة والتوقع على مصدرٍ مُسح */
class OdooPurgePlanningTest extends TestCase
{
    use FakesOdooServer;

    private OdooConnection $c;

    private Company $co;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->bootOdooServer();
        $this->c = $this->odooHost('a.example.com');
        $this->co = $this->openOdoo($this->c);
    }

    public function test_تنبيها_النقد_والموازنة_يبقيان_مفتوحين_بعد_المسح(): void
    {
        foreach ([new CashWatch(), new BudgetWatch()] as $w) {
            AlertEngine::raise($w->key($this->co->id, $w::CASE), ['title' => 'x', 'domain' => $w->domain(), 'company_id' => $this->co->id, 'recipients' => []]);
        }
        $open = fn () => DB::table('alert_instances')->where('company_id', $this->co->id)->where('status', '!=', 'resolved')->orderBy('id')->pluck('domain')->all();
        $this->assertCount(2, $open());
        $this->assertSame('done', ConnectionPurge::order($this->c));
        $this->assertSame([], $open(), 'تقول الشاشةُ إن تنبيهاتِ الشركة تُغلق مع المسح');
    }

    public function test_توقعُ_المبيعات_يقول_لا_مصدر_بدل_المصدر_حُذف(): void
    {
        $this->assertSame('done', ConnectionPurge::order($this->c));
        $this->assertSame(Unavailable::SOURCE_REMOVED, Track::for($this->owner, $this->co->id, MetricRegistry::CONFIRMED)->state);
        $this->assertSame(Unavailable::SOURCE_REMOVED, Track::forCompany($this->co->id, MetricRegistry::CONFIRMED)->state);
    }
}
