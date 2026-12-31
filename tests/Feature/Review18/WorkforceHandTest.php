<?php

namespace Tests\Feature\Review18;

use App\Models\AiDeployment;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Workforce\Orders;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Workforce\DigitalCase;

/** إسنادُ مهمّةٍ قائمةٍ إلى موظفٍ رقميٍّ من الجوال، وحقلُ «المسؤول» في المهام */
class WorkforceHandTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    private const M = '/api/mobile/v1/ops/workforce';

    private function phone(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    /** ثلاثُ مهامَّ يراها: بلا مسؤول، وبيد إنسان، وبيد موظفٍ رقميٍّ لا يُسأل عنه @return array{0: AiDeployment, 1: array<string, Task>} */
    private function three(): array
    {
        $mine = $this->hired();
        $other = $this->person('مسؤولٌ ثانٍ', [$this->alpha->id]);
        $his = $this->hired(['name' => 'سَعدان الرقميّ', 'responsible' => (string) $other->id]);
        $new = fn (string $title, array $x = []) => Task::create(['title' => $title, 'status' => 'جديدة', 'company_id' => $this->alpha->id] + $x);
        $t = ['بيد إنسان' => $new('أ', ['assignee_id' => $this->boss->id]), 'بيد موظفٍ رقمي' => $new('ب'), 'بلا مسؤول' => $new('ج')];
        $t['بيد موظفٍ رقمي']->forceFill(['assignee_deployment_id' => $his->id])->save();

        return [$mine, $t];
    }

    public function test_من_حُجب_عنه_المسؤولُ_يعرف_من_ردِّ_الإسناد_بيد_من_المهمّة(): void
    {
        [$d, $t] = $this->three();
        $this->setRole($this->lead, ['field_rules' => ['tasks' => ['assigneeId' => 'hide']]]);
        $h = $this->phone($this->lead->fresh());
        // ما تقوله صفحةُ المهمّة: لا شيءَ عن مسؤولها، ولا من يأخذها
        foreach ($t as $k => $x) {
            $see = $h->getJson(self::M . '/tasks/' . $x->id)->assertOk()->json('data');
            $this->assertSame([null, false, []], [$see['task']['digital'], $see['can_take'], $see['give_to']], $k);
        }
        // وما يقوله بابُ الإسناد عن الثلاث
        $says = array_map(fn (Task $x) => ($r = $h->postJson(self::M . '/' . $d->id . '/tasks', ['task' => $x->id]))->getStatusCode() . ' ' . $r->json('message'), $t);
        $this->assertCount(1, array_unique($says), json_encode($says, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    public function test_من_له_قراءةُ_المسؤول_فقط_يغيّره_بإسناد_المهمّة_إلى_موظفٍ_رقمي(): void
    {
        [$d, $t] = $this->three();
        $this->setRole($this->lead, ['field_rules' => ['tasks' => ['assigneeId' => 'ro']]]);
        $this->assertFalse(hub_field_mode($this->lead->fresh(), 'tasks', 'assigneeId') === '');
        $free = $t['بلا مسؤول'];
        $r = $this->phone($this->lead->fresh())->postJson(self::M . '/' . $d->id . '/tasks', ['task' => $free->id]);
        $this->assertSame([403, null], [$r->getStatusCode(), $free->fresh()->assignee_deployment_id], 'تغيّر المسؤولُ بيد من ليس له أن يغيّره');
    }
}
