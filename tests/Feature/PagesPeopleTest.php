<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Task;
use Tests\TestCase;

/**
 * صفحاتُ الناس والعمل بتكوينها الخاصّ — وما أُضيف إليها من بيانات (أسبوعُ التقويم،
 * يومُه المختار، ومسارُ الموظف) لا يكشف ما حُجب عن القارئ.
 */
class PagesPeopleTest extends TestCase
{
    public function test_calendar_day_and_week_survive_malformed_input(): void
    {
        $this->seedCore();
        foreach (['d=xx', 'd[]=1', 'v=week&d=2026-13-45', 'v[]=week', 'v=week&m=xx-99', 'v=week&m[]=1', 'v=week&d=2026-02-31', 'v=zzz'] as $q) {
            $this->actingAs($this->owner)->get('/calendar?' . $q)->assertOk();
        }
    }

    public function test_week_crossing_two_months_keeps_company_scope_and_hidden_fields(): void
    {
        $this->seedCore();
        // أسبوعٌ يبدأ الأحد ٣٠ أغسطس وينتهي السبت ٥ سبتمبر ٢٠٢٦ — يعبر شهرين
        $coA = Company::create(['name_ar' => 'ألف', 'status' => 'نشطة']);
        $coB = Company::create(['name_ar' => 'باء', 'status' => 'نشطة']);
        foreach (['2026-08-31', '2026-09-02'] as $i => $d) {
            Client::create(['name' => "لقاءٌ-مسموحٌ-$i", 'company_id' => $coA->id, 'next_date' => $d]);
            Client::create(['name' => "لقاءٌ-معزولٌ-$i", 'company_id' => $coB->id, 'next_date' => $d]);
            Task::create(['title' => "موعدٌ-محجوبٌ-$i", 'due' => $d]);
        }
        $this->employee->update(['companies' => [$coA->id]]);
        $this->employee->role->forceFill(['field_rules' => ['tasks' => ['due' => 'hide']]])->save();

        foreach (['m=2026-08&d=2026-08-31', 'm=2026-09&d=2026-09-02'] as $q) {
            $r = $this->actingAs($this->employee->fresh())->get("/calendar?fresh=1&v=week&$q")->assertOk();
            foreach ([0, 1] as $i) {
                $r->assertSee("لقاءٌ-مسموحٌ-$i")->assertDontSee("لقاءٌ-معزولٌ-$i")->assertDontSee("موعدٌ-محجوبٌ-$i");
            }
        }
        $this->actingAs($this->owner)->get('/calendar?fresh=1&v=week&d=2026-09-02&m=2026-09')->assertOk()
            ->assertSee('لقاءٌ-معزولٌ-0')->assertSee('موعدٌ-محجوبٌ-1');
    }

    public function test_employee_career_path_omits_hidden_dates(): void
    {
        $this->seedCore();
        $emp = Employee::create(['name' => 'صاحبُ المسار', 'status' => 'نشط', 'hired' => '2021-03-17',
            'iqama_exp' => '2031-05-19', 'pass_exp' => '2032-07-23', 'end_date' => '2033-11-29']);
        $dates = ['2021-03-17', '2031-05-19', '2032-07-23', '2033-11-29'];

        $r = $this->actingAs($this->owner)->get("/employee/{$emp->id}")->assertOk();
        foreach ($dates as $d) $r->assertSee($d);

        $role = $this->employee->role;
        $role->forceFill(['matrix' => array_replace((array) $role->matrix, ['hr' => ['v' => true]]),
            'field_rules' => ['hr' => ['hired' => 'hide', 'iqamaExp' => 'hide', 'passExp' => 'hide', 'endDate' => 'hide']]])->save();
        $this->employee->update(['is_monitor' => true]);
        $r = $this->actingAs($this->employee->fresh())->get("/employee/{$emp->id}")->assertOk()->assertSee('صاحبُ المسار');
        foreach ($dates as $d) $r->assertDontSee($d);
    }
}
