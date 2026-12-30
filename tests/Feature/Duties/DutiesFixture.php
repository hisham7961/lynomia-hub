<?php

namespace Tests\Feature\Duties;

use App\Models\Company;
use App\Models\ComplianceItem;
use App\Models\Issue;
use App\Models\Policy;
use App\Models\Role;
use App\Models\User;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\PlanBook;
use App\Support\Insights\Duties\Written;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** شركتان، والمفعَّلةُ أولاهما وحدَها. واليومُ ثابت */
trait DutiesFixture
{
    protected Company $co;

    protected Company $other;

    protected function bootDuties(string $now = '2027-03-10 09:00'): void
    {
        $this->travelTo(CarbonImmutable::parse($now, config('app.timezone')));
        $this->seedCore();
        Storage::fake('local');
        $this->co = Company::create(['name_ar' => 'شركةُ الواحة', 'country' => 'الكويت', 'status' => 'نشطة']);
        $this->other = Company::create(['name_ar' => 'شركةُ التلّ', 'country' => 'الكويت', 'status' => 'نشطة']);
        foreach ([DutyBook::FEATURE, PlanBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, $this->co->id, true, 'تجربة');
        $this->identityConfirmed();
    }

    /** @param array<string, array<string, int>> $matrix @param array<string, mixed> $role */
    protected function person(array $matrix, array $companies = [], array $role = []): User
    {
        $r = Role::create($role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => $matrix]);

        return User::create(['name' => 'شخص ' . Str::random(4), 'email' => Str::random(8) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(),
            'companies' => $companies ?: [$this->co->id]]);
    }

    /** @param array<string, mixed> $a */
    protected function duty(array $a = []): ComplianceItem
    {
        return ComplianceItem::create($a + ['title' => 'رخصةُ المتجر', 'kind' => 'ضريبة', 'company_id' => $this->co->id, 'status' => 'مطلوب إجراء', 'due' => '2027-06-30']);
    }

    /** @param array<string, mixed> $a */
    protected function risk(array $a = []): Issue
    {
        return Issue::create($a + ['title' => 'توقّفُ المورّد', 'kind' => 'خطر', 'status' => 'مفتوحة', 'severity' => 'عالية', 'likelihood' => 'مرجّح', 'company_id' => $this->co->id]);
    }

    /** @param array<string, mixed> $a */
    protected function plan(array $a = [], string $cat = Written::PLAN): Policy
    {
        return Policy::create($a + ['title' => 'خطّةُ المتجر', 'cat' => $cat, 'company_id' => $this->co->id, 'status' => 'مسودة']);
    }

    /** نسخةٌ معتمدة: يكتبها الأوّل ويعتمدها المالك @param array<string, mixed> $facts */
    protected function approved(Policy $p, User $writer, array $facts = [], string $body = 'الخطوات'): void
    {
        $in = ['body' => $body, 'seen' => null];
        if ($p->cat === Written::PLAN) $in['facts'] = $facts + ['covers' => 'المتجر', 'rto_hours' => 4, 'rpo_hours' => 1, 'every_days' => 90, 'deps' => []];
        Written::write($writer, $p, $in);
        $v = Written::send($writer, $p);
        Written::approve($this->owner, $p, $v->seen());
        $p->refresh();
    }

    protected function paper(string $name = 'رخصة.pdf', string $body = 'نص'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n" . $body . Str::random(6));
    }
}
