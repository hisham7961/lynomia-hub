<?php

namespace Tests\Feature\Marketing;

use App\Models\Company;
use App\Models\FinDocument;
use App\Models\MarketingCampaign;
use App\Models\MarketingExperiment;
use App\Models\Role;
use App\Models\User;
use App\Support\Marketing\CampaignMoney;
use App\Support\Marketing\MarketScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** شركتان وكاتبٌ وحملةٌ وتجربة */
abstract class MarketingCase extends TestCase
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
}
