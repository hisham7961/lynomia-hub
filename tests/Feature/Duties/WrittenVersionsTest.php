<?php

namespace Tests\Feature\Duties;

use App\Models\ContinuityExercise;
use App\Models\Dependency;
use App\Models\Issue;
use App\Models\Policy;
use App\Models\Project;
use App\Models\Task;
use App\Models\WrittenVersion;
use App\Support\Insights\Duties\PlanBook;
use App\Support\Insights\Duties\RiskClosure;
use App\Support\Insights\Duties\Written;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** النسخةُ المعتمدةُ لا تتغيّر، وكاتبُها لا يعتمدها، والخطّةُ تُتمرَّن، والخطرُ لا يُغلق بلا دليل */
class WrittenVersionsTest extends TestCase
{
    use DutiesFixture;

    private const M = ['policies' => ['v' => 1, 'a' => 1, 'e' => 1, 'approve' => 1], 'deps' => ['v' => 1], 'issues' => ['v' => 1, 'a' => 1, 'e' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    public function test_كاتبُ_النسخة_لا_يعتمدها_ولو_ملك_الاعتماد_والمالكُ_استثناءٌ_مسجَّل(): void
    {
        [$writer, $second] = [$this->person(self::M), $this->person(self::M)];
        $p = $this->plan(['title' => 'إقفالُ الشهر'], Written::PROCEDURE);
        $to = route('compliance.written', $p->id);
        $this->actingAs($writer)->post($to, ['do' => 'write', 'body' => 'الخطوةُ الأولى'])->assertSessionHasNoErrors()->assertRedirect();
        $this->post($to, ['do' => 'send'])->assertSessionHasNoErrors();
        $seen = Written::versions($p)->first()->seen();
        $this->get(route('m.show', ['policies', $p->id]))->assertOk()->assertSee('كتبتَها أنت، فيعتمدها شخصٌ آخر')->assertDontSee('اعتمد النسخة');
        $this->post($to, ['do' => 'approve', 'seen' => $seen])->assertForbidden();
        $this->assertNull(Written::inForce($p));
        // من رآها قبل تعديلها لا يعتمد ما لم يره
        $this->actingAs($second)->post($to, ['do' => 'approve', 'seen' => 'قديم'])->assertSessionHasErrors('version');
        $this->get(route('m.show', ['policies', $p->id]))->assertOk()->assertSee('اعتمد النسخة')->assertSee('الخطوةُ الأولى');
        $this->post($to, ['do' => 'approve', 'seen' => $seen])->assertSessionHasNoErrors();
        $p->refresh();
        $this->assertSame(['سارية', '1.0', 'الخطوةُ الأولى'], [$p->status, $p->ver, $p->body]);
        $this->assertFalse((bool) Written::inForce($p)->owner_exception);

        // نسخةٌ ثانيةٌ يكتبها المالك ويعتمدها: مسموحٌ ومسجَّل
        $this->actingAs($this->owner)->post($to, ['do' => 'write', 'body' => 'نصٌّ ثانٍ', 'changed' => 'خطوة'])->assertSessionHasNoErrors();
        $this->post($to, ['do' => 'send'])->assertSessionHasNoErrors();
        $this->post($to, ['do' => 'approve', 'seen' => Written::versions($p)->first()->seen()])->assertSessionHasNoErrors();
        $this->assertTrue((bool) Written::inForce($p)->owner_exception);
        $this->assertSame(['replaced', 'in_force'], WrittenVersion::orderBy('number')->pluck('state')->all());
        $this->assertSame(1, DB::table('audits')->where('action', \App\Support\Platform\TwoPeople::AUDIT_OWNER_SELF)->where('record_id', $p->id)->count());
        $this->get(route('m.show', ['policies', $p->id]))->assertOk()->assertSee('نسخة واحدة سابقة');
    }

    public function test_المعتمدُ_لا_يُعدَّل_من_أيِّ_باب(): void
    {
        $writer = $this->person(self::M);
        $p = $this->plan([], Written::PROCEDURE);
        try {
            $p->update(['status' => 'سارية']);
            $this->fail('سرى بلا نسخةٍ معتمدة');
        } catch (ValidationException) {
        }
        $p = $p->fresh();
        $this->approved($p, $writer);
        foreach ([['body' => 'آخر'], ['ver' => '9'], ['cat' => 'عام'], ['company_id' => $this->other->id]] as $x) {
            try {
                Policy::findOrFail($p->id)->update($x);
                $this->fail('تغيّر المعتمدُ من الباب العامّ: ' . key($x));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $v = Written::inForce($p);
        foreach ([fn () => $v->update(['body' => 'آخر']), fn () => $v->delete()] as $try) {
            try {
                $try();
                $this->fail('مُسّت نسخةٌ معتمدة');
            } catch (\LogicException|ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('الخطوات', $v->fresh()->body);
        // وسياسةٌ عاديّةٌ وشركةٌ غيرُ مفعَّلة كما كانتا
        $this->plan(['cat' => 'عام'])->update(['status' => 'سارية', 'body' => 'حرّ']);
        $this->plan(['company_id' => $this->other->id])->update(['status' => 'سارية', 'body' => 'حرّ']);
        CompanyFeatures::set($this->owner, 'compliance.evidence', $this->co->id, false, 'إطفاء');
        $this->actingAs($writer)->post(route('compliance.written', $p->id), ['do' => 'write', 'body' => 'س'])->assertNotFound();
    }

    public function test_الخطّةُ_بما_تعتمد_عليه_وتمرينُها_وتأخّرُها_ومهمّةُ_ما_كشف(): void
    {
        $u = $this->person(self::M);
        $mine = Project::create(['name' => 'المتجر', 'company_id' => $this->co->id]);
        $theirs = Project::create(['name' => 'غيرُه', 'company_id' => $this->other->id]);
        $dep = Dependency::create(['title' => 'بوابةُ الدفع', 'dep_name' => 'بوابة', 'project_id' => $mine->id, 'rto_hours' => 12]);
        $far = Dependency::create(['title' => 'سرُّ التلّ', 'dep_name' => 'سرّ', 'project_id' => $theirs->id]);
        $p = $this->plan();
        $to = route('compliance.written', $p->id);
        $in = ['do' => 'write', 'body' => 'نُحوّل إلى الاحتياطيّ', 'covers' => 'البيع', 'rto_hours' => 4, 'every_days' => 90];
        $this->actingAs($u)->post($to, $in + ['deps' => [$far->id]])->assertSessionHasErrors('deps');
        $this->post($to, ['every_days' => null] + $in + ['deps' => [$dep->id]])->assertSessionHasNoErrors();
        $this->post($to, ['do' => 'send'])->assertSessionHasErrors('version');
        $this->post($to, $in + ['deps' => [$dep->id], 'seen' => Written::versions($p)->first()->seen()])->assertSessionHasNoErrors();
        $this->post($to, ['do' => 'exercise', 'day' => '2027-03-10', 'kind' => 'full', 'outcome' => 'passed'])->assertSessionHasErrors('day');
        $v = Written::send($u, $p);
        Written::approve($this->owner, $p, $v->seen());

        $one = fn () => PlanBook::one($u, $p->fresh());
        $this->assertSame(['untried', '2027-06-08', 1], [$one()['state'], $one()['due'], $one()['slower']]);
        $this->travel(100)->days();
        $this->assertSame('late', $one()['state']);
        // تمرينٌ لم ينجح يُكتب ما كشفه، والطاولةُ لا تقيس زمناً
        $day = today()->toDateString();
        $this->post($to, ['do' => 'exercise', 'day' => $day, 'kind' => 'full', 'outcome' => 'failed'])->assertSessionHasErrors('found');
        $this->post($to, ['do' => 'exercise', 'day' => $day, 'kind' => 'tabletop', 'outcome' => 'passed', 'took_minutes' => 5])->assertSessionHasErrors('took_minutes');
        $this->post($to, ['do' => 'exercise', 'day' => $day, 'kind' => 'full', 'outcome' => 'failed', 'took_minutes' => 300, 'found' => 'النسخةُ الاحتياطيّةُ قديمة', 'open_task' => 1])->assertSessionHasNoErrors();
        $this->assertSame([1, 1], [ContinuityExercise::count(), Task::count()]);
        $this->assertSame('failed', $one()['state']);
        $this->assertFalse($one()['last']['in_time']);
        $this->get(route('m.show', ['policies', $p->id]))->assertOk()->assertSee('النسخةُ الاحتياطيّةُ قديمة')->assertSee('أبطأ من المستهدف')->assertSee('بوابةُ الدفع');
        $this->travel(1)->minutes();
        $this->post($to, ['do' => 'exercise', 'day' => $day, 'kind' => 'full', 'outcome' => 'passed', 'took_minutes' => 90])->assertSessionHasNoErrors();
        $this->assertSame('ok', $one()['state']);
        // من لا يرى الاعتماديّات يُقال له عددُها لا أسماؤها
        $blind = $this->person(['policies' => ['v' => 1]]);
        $this->assertSame([[], 1], [PlanBook::one($blind, $p->fresh())['deps'], PlanBook::one($blind, $p->fresh())['deps_hidden']]);
        $this->actingAs($blind)->get(route('m.show', ['policies', $p->id]))->assertOk()->assertDontSee('بوابةُ الدفع')->assertDontSee('سجّل تمريناً');
        $this->post($to, ['do' => 'exercise', 'day' => $day, 'kind' => 'full', 'outcome' => 'passed'])->assertForbidden();
        $this->actingAs($this->person(self::M, [$this->other->id]))->post($to, ['do' => 'exercise', 'day' => $day, 'kind' => 'full', 'outcome' => 'passed'])->assertNotFound();
        $this->assertSame([], PlanBook::forReader($this->person(self::M, [$this->other->id]), $this->co->id));
    }

    public function test_لا_يُغلق_خطرٌ_بلا_دليلٍ_من_أيِّ_باب(): void
    {
        $u = $this->person(self::M);
        $r = $this->risk();
        foreach (RiskClosure::CLOSED as $s) {
            try {
                Issue::findOrFail($r->id)->update(['status' => $s, 'kind' => 'مشكلة']);
                $this->fail('أُغلق بلا دليل');
            } catch (ValidationException $e) {
                $this->assertSame(RiskClosure::WHY, $e->errors()['status'][0]);
            }
        }
        // شركةٌ غيرُ مفعَّلة: كما كانت. وقبل أن يدخل من تحدّه الأخرى، فهو لا يكتب فيها
        $this->risk(['company_id' => $this->other->id])->update(['status' => 'مغلقة']);
        $this->actingAs($u)->postJson(route('m.status', ['issues', $r->id]), ['status' => 'مغلقة'])->assertStatus(422);
        $this->post(route('m.bulk', 'issues'), ['do' => 'status', 'ids' => [$r->id], 'status' => 'مغلقة'])->assertRedirect();
        $this->assertSame('مفتوحة', $r->fresh()->status);
        // مشكلةٌ لا خطر: كما كانت
        $this->risk(['kind' => 'مشكلة'])->update(['status' => 'مغلقة']);
        $this->post(route('compliance.proof', ['issues', $r->id]), ['do' => 'file', 'file' => $this->paper('عقدُ مورّدٍ ثانٍ.pdf')])->assertSessionHasNoErrors()->assertRedirect();
        Issue::findOrFail($r->id)->update(['status' => 'مغلقة']);
        $this->assertSame('مغلقة', $r->fresh()->status);
    }
}
