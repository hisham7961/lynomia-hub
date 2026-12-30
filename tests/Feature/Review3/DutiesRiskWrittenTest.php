<?php

namespace Tests\Feature\Review3;

use App\Models\ContinuityExercise;
use App\Models\EvidenceLink;
use App\Models\Flow;
use App\Models\Issue;
use App\Models\Policy;
use App\Models\PolicyAck;
use App\Models\Task;
use App\Models\WrittenVersion;
use App\Support\Insights\Duties\RiskBook;
use App\Support\Insights\Duties\Written;
use App\Support\Platform\FlowRunner;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Duties\DutiesFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلّة: النسخُ والاعتمادُ، وإغلاقُ الخطر من كلِّ باب */
class DutiesRiskWrittenTest extends TestCase
{
    use DutiesFixture;

    private const M = ['issues' => ['v' => 1, 'e' => 1], 'policies' => ['v' => 1, 'e' => 1, 'd' => 1], 'compliance' => ['v' => 1, 'e' => 1], 'tasks' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    private function flow(string $module, array $actions): void
    {
        Flow::create(['name' => 'مسار', 'module' => $module, 'event' => 'update', 'enabled' => true, 'actions' => $actions]);
    }

    // ── الخطر ──

    public function test_الأتمتةُ_لا_تُغلق_خطراً_بلا_دليل(): void
    {
        $r = $this->risk();
        $this->flow('issues', [['type' => 'set', 'field' => 'status', 'value' => 'مغلقة']]);
        FlowRunner::run('update', 'issues', $r);
        $this->assertSame('مفتوحة', $r->fresh()->status, 'مسارُ عملٍ أغلق الخطرَ بلا دليل');
    }

    public function test_تحويلُه_مشكلةً_ثم_إغلاقُه_ثم_إعادتُه_خطراً(): void
    {
        $r = $this->risk();
        try {
            Issue::findOrFail($r->id)->update(['kind' => 'مشكلة']);
            Issue::findOrFail($r->id)->update(['status' => 'مغلقة']);
            Issue::findOrFail($r->id)->update(['kind' => 'خطر']);
        } catch (ValidationException) {
        }
        $x = $r->fresh();
        $this->assertFalse($x->kind === 'خطر' && $x->status === 'مغلقة', 'ثلاثُ حفظاتٍ أغلقت خطراً بلا دليل');
    }

    public function test_ربطُه_بشركةٍ_غير_مفعَّلة_ثم_إغلاقُه_ثم_إعادتُه(): void
    {
        $r = $this->risk();
        try {
            foreach ([['company_id' => $this->other->id], ['status' => 'مغلقة'], ['company_id' => $this->co->id]] as $x) Issue::findOrFail($r->id)->update($x);
        } catch (ValidationException) {
        }
        $x = $r->fresh();
        $this->assertFalse($x->company_id === $this->co->id && $x->status === 'مغلقة');
    }

    public function test_دليلُ_وجود_الخطر_ليس_دليلَ_زواله(): void
    {
        $r = $this->risk();
        $this->actingAs($this->owner)->post(route('compliance.proof', ['issues', $r->id]), ['do' => 'file', 'file' => $this->paper('إنذارُ المورّد.pdf')])->assertSessionHasNoErrors();
        Issue::findOrFail($r->id)->update(['status' => 'مغلقة']);
        Issue::findOrFail($r->id)->update(['status' => 'مفتوحة']);
        $this->travel(200)->days();
        $threw = false;
        try {
            Issue::findOrFail($r->id)->update(['status' => 'مغلقة']);
        } catch (ValidationException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'أُعيد فتحُه ثم أُغلق بدليل الإغلاق الأوّل نفسِه');
    }

    public function test_سحبُ_دليل_خطرٍ_مغلقٍ_يُقال(): void
    {
        $r = $this->risk();
        $this->actingAs($this->owner)->post(route('compliance.proof', ['issues', $r->id]), ['do' => 'file', 'file' => $this->paper()])->assertSessionHasNoErrors();
        Issue::findOrFail($r->id)->update(['status' => 'مغلقة']);
        $this->post(route('compliance.proof', ['issues', $r->id]), ['do' => 'withdraw', 'evidence' => EvidenceLink::sole()->id]);
        $this->assertTrue(EvidenceLink::sole()->withdrawn_at === null || in_array($r->id, array_column(RiskBook::forCompany($this->co->id), 'id'), true), 'مغلقٌ بلا دليلٍ ولا يظهر في مكان');
    }

    public function test_مجموعُ_التعرّض_بعملتين_والمجهولُ_ليس_صفراً(): void
    {
        foreach ([['1000.500', 'د.ك'], ['2000.250', 'د.ك'], ['0', 'د.ك'], ['500', 'دولار'], [null, null], ['70', null]] as [$x, $c]) $this->risk(['exposure' => $x, 'exposure_cur' => $c]);
        $this->assertSame(['known' => ['د.ك' => '3000.750', 'دولار' => '500.000'], 'unknown' => 2], RiskBook::totals(RiskBook::forCompany($this->co->id)));
    }

    // ── النسخ ──

    public function test_أوّلُ_اعتمادٍ_يطلب_الإقرارَ_ممّن_أقرّ_نصّاً_آخر(): void
    {
        $w = $this->person(self::M);
        $this->actingAs($this->owner);
        $p = $this->plan(['title' => 'إجراءُ الصرف', 'ver' => '1.0', 'body' => 'النصُّ القديم', 'ack_required' => true, 'status' => 'مسودة'], Written::PROCEDURE);
        PolicyAck::create(['src_module' => 'policies', 'record_id' => $p->id, 'policy_id' => $p->id, 'user_id' => $w->id, 'title' => 'إجراءُ الصرف', 'ver' => '1.0', 'status' => 'مُقرّة']);
        $this->approved($p, $w, [], 'نصٌّ جديدٌ لم يقرأه أحد');
        $this->assertSame('نصٌّ جديدٌ لم يقرأه أحد', $p->body);
        $this->assertSame(0, PolicyAck::where('user_id', $w->id)->where('ver', $p->ver)->where('status', 'مُقرّة')->count(), 'إقرارُه على النصّ القديم صار إقراراً على الجديد');
    }

    public function test_من_انتهى_إقرارُه_القديم_برقم_١_يُسأل_من_جديد(): void
    {
        $w = $this->person(self::M);
        $this->actingAs($this->owner);
        $p = $this->plan(['title' => 'إجراءُ الصرف', 'ver' => '2.0', 'body' => 'النصُّ الثاني', 'ack_required' => true], Written::PROCEDURE);
        foreach (['1.0' => 'منتهية بتحديث النسخة', '2.0' => 'مُقرّة'] as $v => $s) PolicyAck::create(['src_module' => 'policies', 'record_id' => $p->id, 'policy_id' => $p->id, 'user_id' => $w->id, 'title' => 'س', 'ver' => $v, 'status' => $s]);
        $this->approved($p, $w, [], 'النصُّ الثالث');
        $this->assertSame(1, PolicyAck::where('user_id', $w->id)->where('ver', $p->ver)->where('status', 'بانتظار الإقرار')->count(), 'عاد الرقمُ إلى 1.0 فوُجد إقرارُه المنتهي ولم يُسأل');
    }

    public function test_نسخةٌ_معتمدةٌ_ثانية_تُسقط_إقرارَ_الأولى(): void
    {
        $w = $this->person(self::M);
        $this->actingAs($this->owner);
        $p = $this->plan(['ack_required' => true, 'ver' => '0'], Written::PROCEDURE);
        $this->approved($p, $w, [], 'أ');
        PolicyAck::where('user_id', $w->id)->update(['status' => 'مُقرّة']);
        $n = PolicyAck::where('user_id', $w->id)->count();
        $this->assertSame(1, $n);
        $this->approved($p, $w, [], 'ب');
        $this->assertSame(['1.0' => 'منتهية بتحديث النسخة', '2.0' => 'بانتظار الإقرار'], PolicyAck::where('user_id', $w->id)->orderBy('ver')->pluck('status', 'ver')->all());
    }

    public function test_إجراءٌ_سارٍ_قبل_التفعيل_لا_يُغيَّر_نصُّه_بلا_اعتماد(): void
    {
        $w = $this->person(self::M);
        \App\Support\Platform\CompanyFeatures::set($this->owner, 'compliance.evidence', $this->co->id, false, 'س');
        $p = $this->plan(['status' => 'سارية', 'body' => 'القديم', 'ver' => '3.0'], Written::PROCEDURE);
        \App\Support\Platform\CompanyFeatures::set($this->owner, 'compliance.evidence', $this->co->id, true, 'س');
        try {
            $this->actingAs($w);
            Policy::findOrFail($p->id)->update(['body' => 'غيّره موظّفٌ وحدَه', 'ver' => '4.0']);
        } catch (ValidationException) {
        }
        $this->assertSame('القديم', $p->fresh()->body, 'إجراءٌ «سارية» غُيّر نصُّه ورقمُه بلا شخصٍ ثانٍ');
    }

    public function test_مسارُ_عملٍ_لا_يكتب_نصَّ_المعتمد(): void
    {
        $w = $this->person(self::M);
        $p = $this->plan([], Written::PROCEDURE);
        $this->approved($p, $w, [], 'المعتمد');
        $this->flow('policies', [['type' => 'set', 'field' => 'body', 'value' => 'كتبه مسار']]);
        FlowRunner::run('update', 'policies', $p);
        $this->assertSame('المعتمد', $p->fresh()->body);
    }

    public function test_تاريخُ_السريان_لا_يتغيّر_من_النموذج(): void
    {
        $w = $this->person(self::M);
        $p = $this->plan([], Written::PROCEDURE);
        $this->approved($p, $w);
        try {
            Policy::findOrFail($p->id)->update(['eff_date' => '2020-01-01']);
        } catch (ValidationException) {
        }
        $this->assertSame('2027-03-10', $p->fresh()->eff_date->toDateString(), 'تعليقُ `guard` يعد بأن السريانَ لا يتغيّر إلا باعتماد');
    }

    public function test_استعادةُ_نسخة_السجلّ_لا_تعيد_نصّاً_قديماً(): void
    {
        $w = $this->person(self::M);
        $p = $this->plan(['body' => 'قديم'], Written::PROCEDURE);
        $this->approved($p, $w, [], 'المعتمد');
        $this->actingAs($this->owner);
        foreach ([1, 2] as $n) $this->post(route('m.version.restore', ['policies', $p->id, $n]));
        $this->assertSame('المعتمد', $p->fresh()->body);
        $this->assertSame('سارية', $p->fresh()->status);
    }

    public function test_يُعتمد_ما_رُئي_لا_ما_صار(): void
    {
        $w = $this->person(self::M);
        $p = $this->plan([], Written::PROCEDURE);
        Written::write($w, $p, ['body' => 'أ', 'seen' => null]);
        $seen = Written::send($w, $p)->seen();
        Written::write($w, $p, ['body' => 'ب', 'seen' => $seen]);
        Written::send($w, $p);
        $this->actingAs($this->owner)->post(route('compliance.written', $p->id), ['do' => 'approve', 'seen' => $seen])->assertSessionHasErrors('version');
        $this->assertSame(0, WrittenVersion::where('state', 'in_force')->count());
    }

    public function test_ضغطتان_على_تسجيل_التمرين_تمرينٌ_واحدٌ_ومهمّةٌ_واحدة(): void
    {
        $w = $this->person(self::M);
        $p = $this->plan();
        $this->approved($p, $w);
        $in = ['do' => 'exercise', 'day' => '2027-03-10', 'kind' => 'restore', 'outcome' => 'failed', 'took_minutes' => 300, 'found' => 'النسخةُ تالفة', 'open_task' => 1];
        foreach ([1, 2] as $x) $this->actingAs($w)->post(route('compliance.written', $p->id), $in)->assertSessionHasNoErrors();
        $this->assertSame([1, 1], [ContinuityExercise::count(), Task::count()]);
    }

    public function test_حذفُ_إجراءٍ_له_نسخةٌ_نافذة(): void
    {
        $w = $this->person(self::M);
        $p = $this->plan([], Written::PROCEDURE);
        $this->approved($p, $w);
        $this->actingAs($w)->delete(route('m.destroy', ['policies', $p->id]));
        $this->assertNotNull(Policy::find($p->id), 'من لا يملك تعديلَ المعتمد حذفه وحدَه');
    }
}
