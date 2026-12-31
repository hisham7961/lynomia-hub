<?php

namespace Tests\Feature\Workforce;

use App\Models\AiReview;
use App\Models\AiRun;
use App\Models\Employee;
use App\Models\User;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Quality;
use App\Support\Ai\Workforce\Reviews;

/** (E-011) يراجع المسودةَ من لا يدَ له فيها، ومكتبٌ يطلب المراجعة لا يقبل بلاها، والجودةُ من قرارات البشر */
class ReviewTest extends DigitalCase
{
    /** زميلٌ يرى المهمّةَ ومصادرَها ولا يدَ له فيها */
    private function colleague(string $name = 'مراجع'): User
    {
        return $this->person($name, [$this->alpha->id]);
    }

    private function works(User $u, ?User $manager): void
    {
        Employee::query()->forceCreate(['name' => $u->name, 'user_id' => $u->id, 'manager_id' => $manager?->id, 'company_id' => $this->alpha->id]);
    }

    public function test_لا_يراجعها_من_له_يدٌ_فيها_ولا_مديرُه_ولا_تابعُه(): void
    {
        $r = $this->reviewed($this->hired());
        $c = $this->colleague();
        $this->assertNull(Reviews::mayNotReview($c, $r));
        $this->assertNotNull(Reviews::mayNotReview($this->lead->fresh(), $r));
        $this->assertNotNull(Reviews::mayNotReview($this->boss->fresh(), $r));   // كتب شروطَه

        // تابعٌ لتابع المسؤول: تابعٌ له
        $mid = $this->colleague('وسيط');
        $this->works($c, $mid);
        $this->works($mid, $this->lead);
        $this->assertStringContainsString('تابع', Reviews::mayNotReview($c->fresh(), $r));
        Employee::query()->delete();
        $this->works($this->lead, $c);
        $this->assertNotNull(Reviews::mayNotReview($c->fresh(), $r));
        Employee::query()->delete();
        $this->assertNull(Reviews::mayNotReview($c->fresh(), $r));

        // ومن لا يرى مصادرَها لا يراجعها
        $far = $this->person('غريب', [$this->beta->id]);
        $this->assertFalse(Reviews::write($far, $r, 'ok', null, '')['ok']);
        $this->assertSame(0, AiReview::query()->count());
    }

    public function test_مكتبٌ_يطلبها_لا_يقبل_بلاها_ولا_يقبل_المراجعُ_ما_راجعه(): void
    {
        $r = $this->reviewed($this->hired());
        $o = \App\Models\AiOffice::query()->forceCreate(['company_id' => $this->alpha->id, 'name' => 'المخازن', 'responsible_user_id' => $this->lead->id, 'state' => 'open', 'needs_review' => true]);
        $r->deployment->forceFill(['office_id' => $o->id])->save();
        $r = $r->fresh(['deployment']);
        $this->assertSame('تنتظر مراجعة مستقلة قبل قبولها', Orders::accept($this->lead, $r)['why']);
        $this->assertFalse(Board::run($this->lead, $r)['can_decide']);
        $c = $this->colleague();
        $this->assertTrue(Board::run($c, $r)['review']['can']);
        $admin = $this->person('مدير ثان', [$this->alpha->id], self::RIGHTS, ['aiAdmin' => 1]);
        $this->assertSame(['check'], array_column(Board::overview($admin)['waiting'], 'kind'));
        $this->assertSame(['تنتظر مراجعة مستقلة قبل قبولها'], array_column(Board::overview($this->lead)['waiting'], 'why'));
        $this->assertFalse(Reviews::write($c, $r, 'faults', null, 'رقم')['ok']);
        $this->assertTrue(Reviews::write($c, $r, 'ok', null, '')['ok']);
        $this->assertFalse(Reviews::write($c, $r, 'ok', null, '')['ok']);
        $this->assertSame('راجعتها أنت، فيقبلها غيرك', Orders::accept($c, $r->fresh(['deployment']))['why'] ?? null);
        $this->assertTrue(Orders::accept($this->lead, $r->fresh(['deployment']))['ok']);
        $this->assertSame('accepted', $r->fresh()->state);
    }

    public function test_عيبٌ_وجده_المراجعُ_يمنع_القبول_ويُعاد(): void
    {
        $r = $this->reviewed($this->hired());
        $o = \App\Models\AiOffice::query()->forceCreate(['company_id' => $this->alpha->id, 'name' => 'المخازن', 'responsible_user_id' => $this->lead->id, 'state' => 'open', 'needs_review' => true]);
        $r->deployment->forceFill(['office_id' => $o->id])->save();
        $this->assertTrue(Reviews::write($this->colleague(), $r->fresh(['deployment']), 'faults', 'figure', 'رقم المخزون قديم')['ok']);
        $this->assertFalse(Orders::accept($this->lead, $r->fresh(['deployment']))['ok']);
        $this->assertTrue(Orders::giveBack($this->lead, $r->fresh(['deployment']), 'صحح الرقم', 'figure')['ok']);
        $this->assertSame('figure', $r->fresh()->fault);
        $q = Quality::of($r->deployment_id);
        $this->assertSame([1, null, [['label' => 'رقم خاطئ', 'n' => 1]], 1, 0], [$q['returned'], $q['first'], $q['faults'], $q['reviewed'], $q['reviewed_ok']]);
    }

    public function test_نسبةُ_أوّل_مرّة_من_خمسٍ_فأكثر(): void
    {
        $r = $this->reviewed($this->hired());
        $put = fn (string $state, int $n) => AiRun::query()->forceCreate(['id' => (string) \Illuminate\Support\Str::uuid(), 'state' => $state, 'number' => $n, 'decided_by' => $this->lead->id, 'decided_at' => now(), 'task_id' => (string) \Illuminate\Support\Str::uuid()] + \Illuminate\Support\Arr::except($r->getAttributes(), ['id', 'open_key']));
        foreach (['accepted', 'accepted', 'accepted', 'returned'] as $s) $put($s, 1);
        $put('accepted', 2);
        $this->assertNull(Quality::of($r->deployment_id)['first']);
        $put('returned', 1);
        $this->assertSame(60, Quality::of($r->deployment_id)['first']);
    }

    public function test_من_الويب_والجوال(): void
    {
        $r = $this->reviewed($this->hired());
        $c = $this->colleague();
        $this->actingAs($c)->get('/tasks/' . $r->task_id . '/work');
        $this->actingAs($c)->post("/ai/workforce/runs/{$r->id}/review", ['verdict' => 'ok', 'note' => 'راجعت الأرقام'])->assertRedirect();
        $this->assertSame((string) $c->id, AiReview::query()->sole()->reviewer_id);
        $this->actingAs($this->lead)->post("/ai/workforce/runs/{$r->id}/return", ['why' => 'أوضح', 'fault' => 'unclear'])->assertRedirect();
        $this->assertSame('unclear', $r->fresh()->fault);
        $this->actingAs($this->boss)->get('/ai/workforce/' . $r->deployment_id)->assertOk()->assertSee('جودة عمله')->assertSee('غير واضحة 1');
    }
}
