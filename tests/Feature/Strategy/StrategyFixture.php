<?php

namespace Tests\Feature\Strategy;

use App\Models\Company;
use App\Models\KeyResult;
use App\Models\Objective;
use App\Models\Project;
use App\Models\Strategy\Plan;
use App\Models\User;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Platform\CompanyFeatures;
use Tests\Feature\Metrics\MirrorFixture;

/** شركةٌ لها خطةٌ من يناير إلى نهاية 2026، واليومُ أوّلُ يوليو: مضى نصفُها */
trait StrategyFixture
{
    use MirrorFixture;

    protected User $writer;

    protected User $approver;

    protected Objective $goal;

    protected KeyResult $kr;

    protected function bootStrategy(): void
    {
        $this->travelTo('2026-07-02 09:00');
        $this->bootMirror();
        $this->on($this->co);
        $all = array_fill_keys(['okrs', 'krs', 'projects', 'decisions', 'ideas', 'issues', 'fin'], ['v' => 1, 'a' => 1, 'e' => 1]);
        $all['projects']['fieldsec'] = 1;
        $this->writer = $this->reader([$this->co->id], $all);
        $this->approver = $this->reader([$this->co->id], $all, ['flags' => ['approve' => 1]]);
        $this->goal = $this->objective('الوصول إلى مئة عميل');
        $this->kr = $this->kr($this->goal, 'عدد العملاء', '0', '100', '20');
        $this->identityConfirmed();
    }

    protected function on(Company $c, bool $on = true): void
    {
        CompanyFeatures::set($this->owner, PlanAccess::FEATURE, (string) $c->id, $on, 'تجربة');
    }

    protected function objective(string $title, ?Company $c = null, array $x = []): Objective
    {
        return Objective::create($x + ['title' => $title, 'company_id' => ($c ?? $this->co)->id, 'date_start' => '2026-01-01', 'due' => '2026-12-31', 'status' => 'نشط']);
    }

    protected function kr(Objective $o, string $title, ?string $start, ?string $target, ?string $now, array $x = []): KeyResult
    {
        return KeyResult::create($x + ['objective_id' => $o->id, 'company_id' => $o->company_id, 'title' => $title, 'start_value' => $start, 'target_value' => $target, 'current_value' => $now, 'source' => 'manual', 'weight' => 1]);
    }

    /** مسودةٌ فيها ما يلزم للإرسال */
    protected function drafted(): Plan
    {
        $p = PlanDesk::start($this->writer, (string) $this->co->id, 'خطة النمو', '2026-01-01', '2026-12-31');
        PlanDesk::draft($this->writer, $p, fn ($v) => $v->update(['aim' => 'أن نكون المورد الأول لصيدليات المنطقة']));
        PlanDesk::save($this->writer, $p, 'points', null, ['kind' => 'swot', 'place' => 'strength', 'text' => 'فريق توصيل خاص']);
        PlanDesk::save($this->writer, $p, 'goals', null, ['objective_id' => $this->goal->id]);
        PlanDesk::save($this->writer, $p, 'initiatives', null, ['name' => 'فتح فرع الجهراء', 'person_id' => $this->writer->id, 'starts_on' => '2026-02-01', 'due_on' => '2026-10-31', 'budget' => '654321.5', 'currency' => 'KWD']);

        return $p;
    }

    protected function approved(): Plan
    {
        $p = $this->drafted();
        PlanDesk::submit($this->writer, $p);
        PlanDesk::decide($this->approver, $p, true, null);

        return $p->refresh();
    }

    protected function project(string $name, array $x = [], ?Company $c = null): Project
    {
        return Project::create($x + ['name' => $name, 'status' => 'قيد التنفيذ', 'progress' => 60, 'company_id' => ($c ?? $this->co)->id]);
    }

    protected function initiativeKey(Plan $p): string
    {
        return (string) PlanDesk::latest($p)->initiatives()->firstOrFail()->key;
    }

    /** @param list<array<string, mixed>> $lines @return array<string, mixed> */
    protected static function line(array $lines, string $kind): array
    {
        return array_values(array_filter($lines, fn ($l) => $l['kind'] === $kind))[0];
    }
}
