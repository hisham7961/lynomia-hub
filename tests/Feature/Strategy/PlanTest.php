<?php

namespace Tests\Feature\Strategy;

use App\Models\Decision;
use App\Models\Project;
use App\Models\Strategy\PlanReview;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanDifference;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanReviewing;
use App\Support\Insights\Strategy\PointEvidence;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** الخطةُ من مسودتها إلى مراجعتها: من يعتمد، وما يُقفل، ومن أين يأتي كلُّ رقم */
class PlanTest extends TestCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    /** @return list<string> */
    private function refused(callable $do): array
    {
        try {
            $do();
        } catch (ValidationException $e) {
            return array_merge(...array_values($e->errors()));
        } catch (HttpException $e) {
            return [(string) $e->getStatusCode()];
        }
        $this->fail('مرّ ما كان يجب أن يُرفض');
    }

    public function test_وزنٌ_صفرٌ_أو_غائبٌ_واحدٌ_في_السجل_وفي_الخطة(): void
    {
        $this->kr($this->goal, 'رضا العملاء', '0', '100', '100', ['weight' => 0]);
        $this->kr($this->goal, 'عدد الفروع', '0', '7', '3', ['weight' => 2.5]);
        $p = $this->approved();
        $line = self::line(PlanPage::now($this->writer, $p)['lines'], 'goal');
        $this->assertSame([51, 51], [hub_okr_progress((string) $this->goal->id)['pct'], $line['pct']]);   // (20 + 100 + 43×2.5) ÷ 4.5
    }

    public function test_لا_تُرسل_ناقصةً_ولا_يعتمدها_من_كتبها(): void
    {
        $p = PlanDesk::start($this->writer, (string) $this->co->id, 'خطة', '2026-01-01', '2026-12-31');
        $this->assertCount(3, $this->refused(fn () => PlanDesk::submit($this->writer, $p)), 'إلى أين، والتحليل، والأهداف');

        $p = $this->drafted();
        PlanDesk::submit($this->writer, $p);
        $this->assertSame(['403'], $this->refused(fn () => PlanDesk::decide($this->writer, $p, true, null)));
        // من يحمل الراية وكتب بنداً واحداً لا يعتمد ما كتب
        PlanDesk::withdraw($this->writer, $p);
        PlanDesk::save($this->approver, $p, 'points', null, ['kind' => 'swot', 'place' => 'threat', 'text' => 'منافس جديد']);
        PlanDesk::submit($this->writer, $p);
        $this->assertSame(['403'], $this->refused(fn () => PlanDesk::decide($this->approver, $p, true, null)));
        // والمالكُ مستثنى باستثناءٍ مسجَّل
        PlanDesk::withdraw($this->writer, $p);
        PlanDesk::save($this->owner, $p, 'points', null, ['kind' => 'swot', 'place' => 'weakness', 'text' => 'لا مخزن ثانٍ']);
        PlanDesk::submit($this->writer, $p);
        PlanDesk::decide($this->owner, $p, true, null);
        $this->assertSame('in_force', $p->fresh()->state);
        $this->assertSame(1, DB::table('audits')->where('action', TwoPeople::AUDIT_OWNER_SELF)->count());
    }

    public function test_المعتمدةُ_مغلقة_والتغييرُ_نسخةٌ_بعدها_يُقرأ_فرقُها(): void
    {
        $p = $this->approved();
        $v1 = PlanDesk::inForce($p);
        foreach ([fn () => $v1->update(['aim' => 'غيره']), fn () => $v1->goals()->first()->delete(), fn () => $v1->points()->first()->update(['text' => 'x']), fn () => $v1->delete(), fn () => $p->delete()] as $do) {
            try {
                $do();
                $this->fail('عُدّلت نسخةٌ معتمدة');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNotEmpty($this->refused(fn () => PlanDesk::save($this->writer, $p, 'points', null, ['kind' => 'swot', 'place' => 'threat', 'text' => 'x'])));

        $v2 = PlanDesk::next($this->writer, $p);
        $this->assertNotEmpty($this->refused(fn () => PlanDesk::next($this->writer, $p)), 'مسودةٌ واحدة في الوقت');
        $key = $this->initiativeKey($p);
        PlanDesk::save($this->writer, $p, 'initiatives', $key, ['due_on' => '2026-12-15']);
        $this->kr->update(['target_value' => 60]);
        $this->assertCount(2, $this->refused(fn () => PlanDesk::submit($this->writer, $p)), 'لماذا نغيّر، وما الذي نتركه');
        PlanDesk::draft($this->writer, $p, fn ($v) => $v->update(['because' => 'تأخر الترخيص', 'trade_off' => 'نؤخر فرع الأحمدي']));
        PlanDesk::submit($this->writer, $p);
        $this->assertSame('in_force', $v1->fresh()->state, 'النافذةُ تبقى حتى تُعتمد التالية');
        PlanDesk::decide($this->approver, $p, true, null);
        $this->assertSame(['replaced', 'in_force'], [$v1->fresh()->state, $v2->fresh()->state]);

        $d = PlanDifference::between($this->writer, $v1->fresh(), $v2->fresh());
        $this->assertSame(['سُهّل هدفُ نتيجةٍ في «الوصول إلى مئة عميل».', 'أُجّل موعدُ «فتح فرع الجهراء».'], $d['eased']);
        $row = collect($d['rows'])->firstWhere('name', 'فتح فرع الجهراء');
        $this->assertSame([['label' => 'الموعد', 'from' => '2026-10-31', 'to' => '2026-12-15']], $row['fields']);
        $this->assertCount(2, $d['rows'], 'ما لم يتغيّر لا يظهر');
    }

    public function test_أين_نحن_من_السجلات_لا_من_اليد(): void
    {
        $p = $this->approved();
        $now = PlanPage::now($this->writer, $p);
        $g = self::line($now['lines'], 'goal');
        $this->assertSame([20, 50, 'behind', 'by_hand'], [$g['pct'], $g['expected'], $g['state'], $g['source']]);
        $i = self::line($now['lines'], 'initiative');
        $this->assertSame(['unknown', null, 'بلا مشروعٍ يقيس تقدمها'], [$i['state'], $i['pct'], $i['why']], 'بلا مشروعٍ لا يُخترع تقدم');
        $this->assertSame('تأخر 1 من 2، ولا نعرف حالَ 1.', $now['sentence']);

        // تخفيضُ الهدف بعد الاعتماد لا يحسّن الخطة، ويُقال
        $this->kr->update(['target_value' => 20]);
        $g = self::line(PlanPage::now($this->writer, $p)['lines'], 'goal');
        $this->assertSame([20, true], [$g['pct'], str_contains(implode($g['notes']), 'خُفّض هدفُ نتيجةٍ')]);

        // ونتيجةٌ بلا قيمةٍ مجهولةٌ لا صفر: ما عُرف نصفُ الوزن، فلا رقم
        $this->kr($this->goal, 'أخرى', '0', '10', null);
        $g2 = $this->objective('هدف ثانٍ');
        $this->kr($g2, 'معروفة', '0', '10', '9');
        $this->kr($g2, 'مجهولة', '0', '10', null);
        $q = PlanDesk::next($this->writer, $p);
        PlanDesk::save($this->writer, $p, 'goals', null, ['objective_id' => $g2->id]);
        $line = \App\Support\Insights\Strategy\PlanStanding::of($q->fresh())[1];
        $this->assertSame([null, 'unknown', 'قيس 1 من 2 من نتائجه'], [$line['pct'], $line['state'], $line['why']]);
    }

    public function test_المؤشرُ_الماليُّ_من_محرّكه(): void
    {
        $p = $this->drafted();
        PlanDesk::save($this->writer, $p, 'measures', null, ['metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '1000', 'currency' => 'KWD']);
        $this->order('2026-03-01', [[1, '700']]);
        $m = self::line(PlanPage::now($this->writer, $p)['lines'], 'measure');
        $this->assertSame(['700', 70, 'on_track', 'measured'], [\App\Support\Insights\Strategy\PlanStanding::plain($m['value']), $m['pct'], $m['state'], $m['source']]);
        $this->assertSame('2026-01-01', $m['period']['from']);

        // عملةُ الهدف غيرُ عملة المصدر: لا رقم
        PlanDesk::save($this->writer, $p, 'measures', $m['key'], ['metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '1000', 'currency' => 'USD']);
        $m = self::line(PlanPage::now($this->writer, $p)['lines'], 'measure');
        $this->assertSame([null, 'unknown', 'عملةُ المصدر غيرُ عملة الهدف'], [$m['value'], $m['state'], $m['why']]);
    }

    public function test_مشروعُ_المبادرة_يُربط_أو_يُنشأ_باعتماد_آخر_ومرةً_واحدة(): void
    {
        $p = $this->approved();
        $key = $this->initiativeKey($p);
        PlanDesk::ask($this->writer, $p, $key);
        $this->assertSame(0, Project::count(), 'الطلبُ لا يُنشئ');
        $this->assertSame(['403'], $this->refused(fn () => PlanDesk::answer($this->writer, $p, $key, true)));
        $project = PlanDesk::answer($this->approver, $p, $key, true);
        $this->assertSame(['فتح فرع الجهراء', 'تخطيط', (string) $this->co->id, 'د.ك'], [$project->name, $project->status, (string) $project->company_id, $project->currency]);
        $this->assertNotEmpty($this->refused(fn () => PlanDesk::answer($this->approver, $p, $key, true)));
        $this->assertNotEmpty($this->refused(fn () => PlanDesk::ask($this->writer, $p, $key)));
        $this->assertSame(1, Project::count());

        $project->update(['progress' => 60, 'status' => 'قيد التنفيذ', 'launch_exp' => '2026-11-30']);
        $i = self::line(PlanPage::now($this->writer, $p)['lines'], 'initiative');
        $this->assertSame([60, 'on_track', 'موعدُ المشروع 2026-11-30، بعد موعد المبادرة.'], [$i['pct'], $i['state'], $i['notes'][0]]);
        $project->update(['status' => 'متوقف']);
        $this->assertSame('stopped', self::line(PlanPage::now($this->writer, $p)['lines'], 'initiative')['state']);
    }

    public function test_المراجعةُ_تسأل_لماذا_وتبقى_أرقامُها_وقرارُها_واحد(): void
    {
        $p = $this->approved();
        $goal = self::line(PlanPage::now($this->writer, $p)['lines'], 'goal')['key'];
        $this->assertSame(['اكتب لماذا تأخر «الوصول إلى مئة عميل».'], $this->refused(fn () => PlanReviewing::take($this->writer, $p, [], null, null)));
        $r = PlanReviewing::take($this->writer, $p, [$goal => 'تأخر افتتاح الفرع'], 'نركز على الجهراء', '2026-08-02');
        $this->assertNotEmpty($this->refused(fn () => PlanReviewing::take($this->writer, $p, [$goal => 'x'], null, null)), 'واحدةٌ في اليوم');

        $this->kr->update(['current_value' => 80]);
        $this->assertSame(80, self::line(PlanPage::now($this->writer, $p)['lines'], 'goal')['pct']);
        $was = self::line(PlanPage::review($this->writer, $p, $r->fresh())['lines'], 'goal');
        $this->assertSame([20, 'تأخر افتتاح الفرع'], [$was['pct'], $was['said']], 'رقمُ يومها يبقى');
        try {
            $r->fresh()->update(['note' => 'غيره']);
            $this->fail('عُدّلت مراجعة');
        } catch (\LogicException) {
        }

        $d = PlanReviewing::decide($this->writer, $p, (string) $r->id, 'نقل ميزانية الأحمدي إلى الجهراء', null, null, null);
        $this->assertNotEmpty($this->refused(fn () => PlanReviewing::decide($this->writer, $p, (string) $r->id, 'ثانٍ', null, null, null)));
        $this->assertSame([1, (string) $this->co->id], [Decision::count(), (string) $d->company_id]);

        $this->travelTo('2026-08-02 09:00');
        $again = PlanReviewing::take($this->writer, $p, [], null, null);
        $moved = PlanPage::review($this->writer, $p, $again->fresh())['moved'];
        $this->assertSame([20, 80], [$moved[$goal]['from'], $moved[$goal]['to']]);
        $this->assertSame(['on' => '2026-08-02', 'late' => true], PlanPage::due($p, PlanReview::whereDate('on_day', '2026-07-02')->first()));
    }

    public function test_البندُ_بلا_دليلٍ_رأيٌ_ولا_يُعدّ(): void
    {
        $p = $this->drafted();
        $key = PlanDesk::latest($p)->points()->first()->key;
        $at = fn () => PlanPage::analysis($this->writer, PlanDesk::latest($p));
        $this->assertSame(['بلا دليل', 0, 1], [$at()['groups']['swot']['strength'][0]['label'], $at()['proven'], $at()['all']]);
        Evidence::attach($this->writer, PointEvidence::MODULE, PointEvidence::record($key), ['role' => 'supports', 'kind' => 'statement', 'statement' => 'قاله مدير التوصيل'], (string) $this->co->id);
        $this->assertSame(['رأي', 0], [$at()['groups']['swot']['strength'][0]['label'], $at()['proven']]);
        $mine = $this->project('أسطول التوصيل');
        Evidence::attach($this->writer, PointEvidence::MODULE, PointEvidence::record($key), ['role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['projects', $mine->id])], (string) $this->co->id);
        $this->assertSame(['بدليل', 1], [$at()['groups']['swot']['strength'][0]['label'], $at()['proven']]);

        // سجلُّ شركةٍ أخرى لا يسند خطةَ هذه الشركة، ولو قرأه المالك
        $other = $this->company('شركة باء');
        $theirs = $this->project('مشروعهم', [], $other);
        $this->assertNotEmpty($this->refused(fn () => Evidence::attach($this->owner, PointEvidence::MODULE, PointEvidence::record($key), ['role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['projects', $theirs->id])], (string) $this->co->id)));
        // والدليلُ يبقى مع البند في النسخة التالية
        PlanDesk::submit($this->writer, $p);
        PlanDesk::decide($this->approver, $p, true, null);
        PlanDesk::next($this->writer, $p);
        $this->assertSame('بدليل', $at()['groups']['swot']['strength'][0]['label']);
    }

    public function test_خطةٌ_نافذةٌ_واحدة_للشركة_في_المدة(): void
    {
        $this->approved();
        $p = $this->drafted();
        PlanDesk::submit($this->writer, $p);
        $this->assertSame(['للشركة خطةٌ نافذة في هذه المدة. أنهِها أو غيّر المدة.'], $this->refused(fn () => PlanDesk::decide($this->approver, $p, true, null)));
    }
}
