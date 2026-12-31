<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Competitor;
use App\Models\Idea;
use App\Models\Incident;
use App\Models\InternalRequest;
use App\Models\PricingPlan;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/**
 * الحسابُ المعزول على شركته لا يقرأ أسماءَ شركاتٍ أخرى في **قوائم الاختيار والتصفية**: ما لا عمودَ شركةٍ له
 * (الأفكارُ والطلباتُ والحوادثُ والخططُ والمنافسون) شركتُه شركةُ أبيه (`hub_tenancy.via`).
 */
class IsolatedPickersTest extends TestCase
{
    use MasksReader;

    /** @var array<string, Company> */
    private array $co = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        foreach (['ألف', 'باء'] as $n) {
            $this->co[$n] = Company::create(['name_ar' => "شركة $n", 'status' => 'نشطة']);
            $by = ['company_id' => $this->co[$n]->id];
            $p = Project::create(['name' => "مشروع $n"] + $by);
            Client::create(['name' => "عميل $n"] + $by);
            $s = Service::create(['name' => "خدمة $n", 'price' => 10, 'cost' => 90, 'cycle' => 'شهري', 'currency' => 'د.ك', 'project_id' => $p->id, 'status' => 'نشطة'] + $by);
            Idea::create(['title' => "فكرة $n", 'project_id' => $p->id]);
            Incident::create(['title' => "حادثة $n", 'project_id' => $p->id, 'status' => 'مفتوحة']);
            InternalRequest::create(['title' => "طلب $n", 'description' => 'وصف', 'project_id' => $p->id]);
            PricingPlan::create(['name' => "خطة $n", 'service_id' => $s->id, 'price' => 10]);
            Competitor::create(['name' => "منافس $n", 'service_id' => $s->id]);
        }
    }

    /** @param list<string> $flags */
    private function isolated(array $flags = []): User
    {
        return $this->reader([], $flags, ['companies' => [$this->co['ألف']->id]]);
    }

    public function test_new_record_pickers_offer_the_readers_company_only(): void
    {
        $u = $this->isolated();
        foreach (['services' => ['فكرة', 'منافس'], 'contracts' => ['خطة'], 'feats' => ['طلب'], 'deploys' => ['حادثة']] as $m => $kinds) {
            $html = $this->seenBy($u, "/m/$m/create");
            foreach ($kinds as $k) $this->assertShows($html, ["$k باء"], ["$k ألف"], $m);
            $this->assertShows($this->seenBy($this->owner, "/m/$m/create"), [], array_merge(...array_map(fn ($k) => ["$k ألف", "$k باء"], $kinds)), "$m للمالك");
        }
    }

    public function test_the_new_account_form_names_only_companies_its_writer_may_grant(): void
    {
        $this->assertShows($this->seenBy($this->isolated(['users']), '/admin/users/create'), ['شركة باء'], ['شركة ألف']);
        $this->assertShows($this->seenBy($this->owner, '/admin/users/create'), [], ['شركة ألف', 'شركة باء']);
    }

    public function test_audit_filters_and_the_control_page_name_the_readers_company_only(): void
    {
        $u = $this->isolated(['audit', 'monitor', 'opsAnalytics', 'finAnalytics', 'secOps']);
        $this->assertShows($this->seenBy($u, '/admin/audit'), ['مشروع باء', 'عميل باء', 'شركة باء'], ['مشروع ألف', 'عميل ألف']);
        $this->assertShows($this->seenBy($this->owner, '/admin/audit'), [], ['مشروع باء', 'عميل باء']);
        $this->assertShows($this->seenBy($u, '/admin/control'), ['خدمة باء', 'شركة باء', 'مشروع باء']);
        $this->assertShows($this->seenBy($this->owner, '/admin/control'), [], ['خدمة باء']);
    }
}
