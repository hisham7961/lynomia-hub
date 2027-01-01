<?php

namespace Tests\Feature\Review31;

use App\Models\AiPlan;
use App\Models\AiRunStep;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Plans;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use Tests\Feature\Workforce\DigitalCase;

/** مراجعة 6أ: الخطط */
class PlanLeaksTest extends DigitalCase
{
    private function asked(string $q = 'راجع المخزون سرّ-النخلة'): AiPlan
    {
        $r = Plans::propose($this->lead, (string) $this->alpha->id, $q);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));

        return $r['plan'];
    }

    private function given2(AiPlan $p): Task
    {
        $r = Plans::give($this->lead, $p, Plans::show($this->lead, $p)['seal']);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));

        return Task::query()->sole();
    }

    private function blind(array $matrix, array $rules): User
    {
        $u = $this->person('مدير ' . \Illuminate\Support\Str::random(4), [$this->alpha->id], $matrix, ['aiAdmin' => 1]);
        $this->setRole($u, ['field_rules' => $rules]);

        return $u->fresh();
    }

    /** نصُّ الطلب هو وصفُ مهامّه: من لا يرى المهامَّ لا يقرؤه من باب الخطة */
    public function test_من_لا_يرى_المهام_لا_يقرأ_نصَّ_الطلب(): void
    {
        $this->hired();
        $p = $this->asked();
        $this->given2($p);
        $u = $this->blind(['tasks' => ['v' => 0]] + self::RIGHTS, []);
        $this->actingAs($u)->get(route('ai.workforce'))->assertOk()->assertDontSee('سرّ-النخلة');
        $this->assertStringNotContainsString('سرّ-النخلة', (string) $this->get(route('ai.workforce.plans.show', $p->id))->getContent());
    }

    public function test_من_حُجب_عنه_وصفُ_المهمة_لا_يقرؤه_من_الخطة(): void
    {
        $this->hired();
        $p = $this->asked();
        $this->given2($p);
        $u = $this->blind(self::RIGHTS, ['tasks' => ['description' => 'hide']]);
        $this->assertStringNotContainsString('سرّ-النخلة', (string) $this->actingAs($u)->get(route('ai.workforce.plans.show', $p->id))->getContent());
    }

    /** كتب خطةً ثم حُجب عنه مسؤولُ المهام ولم يعد مسؤولاً: الخطةُ ما زالت تسمّي من بيده كلُّ مهمّة */
    public function test_من_حُجب_عنه_مسؤولُ_المهمة_لا_تسمّيه_له_الخطة(): void
    {
        $d = $this->hired();
        $p = $this->asked();
        $this->given2($p);
        $new = $this->person('مسؤول جديد', [$this->alpha->id]);
        $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['responsible' => (string) $new->id]))['ok']);
        $this->assertTrue(Staff::approve($new, $d->fresh(), $d->versions()->where('state', 'draft')->sole())['ok']);
        $this->setRole($this->lead, ['field_rules' => ['tasks' => ['assigneeId' => 'hide']]]);
        $x = Plans::show($this->lead->fresh(), $p->fresh(['steps', 'company']));
        $this->assertNull($x['steps'][0]['name']);
    }

    /** اختار إنسانٌ كتيّباً والنموذجُ ما زال يجيب: كلمةُ الإنسان تبقى */
    public function test_جوابُ_النموذج_لا_يمحو_ما_اختاره_إنسانٌ_وهو_يُسأل(): void
    {
        $this->hired();
        $p = $this->asked('الرفوف تكاد تفرغ');
        $this->assertNull($p->playbook);
        $this->replies = [function () use ($p) {
            $this->assertTrue(Plans::choose($this->lead, $p->fresh(), 'collecting')['ok']);

            return ['playbook' => ['reorder']];
        }];
        Plans::askModel($this->lead, $p);
        $this->assertSame(['collecting', 'person'], [$p->fresh()->playbook, $p->fresh()->chosen_by]);
    }

    /** سُحبت خطوةُ خطةٍ وسُلّمت إلى موظفٍ ليس في شروطه مهارتُها: يعمل بقراءات دوره كأيّ مهمّة */
    public function test_خطوةٌ_سُلّمت_إلى_غير_صاحبها_يعمل_فيها_بمهاراته(): void
    {
        $this->hired();
        $t = $this->given2($this->asked());
        $two = $this->hired(['role' => 'sales_follower', 'skills' => ['hub_customers_stopped'], 'name' => 'منى']);
        $this->assertTrue(Orders::take($this->lead, (string) $t->id)['ok']);
        $h = Orders::hand($this->lead, $two, (string) $t->id);
        $this->assertTrue($h['ok'], (string) ($h['why'] ?? ''));
        Runner::tick();
        $r = $this->run1($t);
        $this->assertGreaterThan(0, AiRunStep::query()->where('run_id', $r->id)->where('kind', 'read')->count(), $r->state . ': ' . $r->why);
    }

    /** طلبٌ طويلٌ مسموحٌ به: «اكتب في هذه الخطوة وحدها» في آخر الوصف، والنموذجُ يُعطى أوّلَ ألفَي حرفٍ منه */
    public function test_طلبٌ_طويلٌ_لا_يُسقط_تعليمةَ_خطوته(): void
    {
        $this->hired();
        $this->given2($this->asked('راجع المخزون. ' . str_repeat('كلمة ', 390)));
        Runner::tick();
        $this->assertStringContainsString('اكتب في هذه الخطوة وحدها', (string) $this->sent[0]['messages'][1]['content']);
    }
}
