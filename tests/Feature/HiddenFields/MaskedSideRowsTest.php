<?php

namespace Tests\Feature\HiddenFields;

use App\Models\Application;
use App\Models\Competitor;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\Project;
use App\Models\Service;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** صفوفٌ تُعرض في غير صفحتها ولا يبلغها المسحُ العام (رُفع حجبُها فبقي أخضر): الالتزامُ في المركز القانوني، والمنافسُ في صفحة الخدمة، والتطبيقُ في اللوحة */
class MaskedSideRowsTest extends TestCase
{
    use MasksReader;

    /** @param array<string, list<string>> $hide @param list<string> $values */
    private function both(string $url, array $hide, array $values): void
    {
        $this->assertShows($this->seenBy($this->reader(), $url), [], $values, "$url مكشوفاً");
        $this->assertShows($this->seenBy($this->reader($hide), $url), $values, [], "$url محجوباً");
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    public function test_an_obligation_in_the_legal_centre_keeps_its_amount_hidden(): void
    {
        $c = Contract::create(['title' => 'عقدُ التوريد', 'type' => 'توريد', 'status' => 'ساري']);
        ContractObligation::create(['title' => 'دفعةُ الربع', 'contract_id' => $c->id, 'due' => now()->addDays(5)->toDateString(), 'amount' => 773311, 'status' => 'قائم']);
        $this->both('/legal', ['obligations' => ['amount']], ['773,311']);
    }

    public function test_a_rival_on_the_service_page_keeps_its_site_and_trial_hidden(): void
    {
        $s = Service::create(['name' => 'خدمةُ الاستضافة', 'status' => 'نشطة']);
        Competitor::create(['name' => 'المنافسُ الأوّل', 'service_id' => $s->id, 'website' => 'https://rival-7731.example', 'trial_days' => 773]);
        $this->both("/m/services/{$s->id}", ['competitors' => ['website', 'trialDays']], ['rival-7731.example', '773 يوم تجربة']);
    }

    public function test_an_app_on_the_dashboard_keeps_its_version_hidden(): void
    {
        $p = Project::create(['name' => 'المتجر', 'status' => 'قيد التنفيذ']);
        Application::create(['name' => 'تطبيقُ المتجر', 'project_id' => $p->id, 'ver' => '7.73.11', 'status' => 'منشور']);
        $this->both('/', ['apps' => ['ver']], ['7.73.11']);
    }
}
