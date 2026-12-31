<?php

namespace Tests\Feature\Review31;

use App\Models\{AiBudget, AiOffice};
use App\Models\Strategy\Plan;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Str;
use Tests\Feature\Workforce\DigitalCase;

/** سقفُ مهمّةٍ أو خطّةٍ أو مكتب: من لا يراه يُجاب كما يُجاب عمّا لا وجودَ له */
class ScopeOracleTest extends DigitalCase
{
    public function test_a_hidden_record_answers_like_a_missing_one(): void
    {
        $task = $this->given($this->hired());
        $office = AiOffice::query()->forceCreate(['company_id' => $this->alpha->id, 'name' => 'مكتب ألفا', 'responsible_user_id' => $this->lead->id, 'state' => 'open']);
        $plan = Plan::query()->forceCreate(['company_id' => $this->alpha->id, 'name' => 'خطة ألفا', 'state' => 'draft']);
        CompanyFeatures::set($this->owner, PlanAccess::FEATURE, (string) $this->alpha->id, true, 'تجربة');
        $there = ['order' => (string) $task->id, 'office' => (string) $office->id, 'research' => (string) $plan->id];

        $far = $this->person('مدير ذكاء في شركة أخرى', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1]);
        $this->actingAs($far)->identityConfirmed();
        foreach ($there as $type => $id) {
            $said = [];
            foreach ([$id, (string) Str::uuid()] as $i => $of) {
                $this->post(route('ai.budgets.store'), $this->cap($type, $of, "f-$type-$i"))->assertSessionHasErrors('scope_id');
                $said[] = session('errors')->first('scope_id');
                session()->forget('errors');
            }
            $this->assertSame($said[0], $said[1], $type);
        }
        $this->assertSame(0, AiBudget::query()->whereIn('scope_type', array_keys($there))->count());

        // ومن يراه يضع سقفه
        $this->actingAs($this->owner)->identityConfirmed();
        foreach ($there as $type => $id) $this->post(route('ai.budgets.store'), $this->cap($type, $id, "o-$type"))->assertSessionHasNoErrors();
        $this->assertSame(3, AiBudget::query()->whereIn('scope_type', array_keys($there))->count());
    }

    /** @return array<string, string> */
    private function cap(string $type, string $id, string $key): array
    {
        return ['key' => $key, 'label' => 'سقف', 'scope_type' => $type, 'scope_id' => $id, 'period' => 'total', 'limit_amount' => '1'];
    }
}
