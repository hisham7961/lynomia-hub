<?php

namespace Tests\Feature\Review3;

use App\Models\Idea;
use App\Models\Project;
use App\Models\Strategy\OpportunityPaper;
use App\Models\Strategy\Plan;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Strategy\ChanceDesk;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanReviewing;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\PointEvidence;
use Tests\Feature\Strategy\StrategyFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلة لدفعة الاستراتيجية: كلُّ اختبارٍ هنا يقول السلوكَ الصحيح، ويسقط على الكود الحاليّ */
class StrategyDefectsTest extends TestCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    /** ما في نموذج الفعل كما فتحه صاحبُه @return array<string, string> */
    private function form(string $html, string $do): array
    {
        foreach (preg_split('/<form/', $html) as $f) {
            if (! str_contains($f, 'name="do" value="' . $do . '"')) continue;
            preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', explode('</form', $f)[0], $m);

            return array_diff_key(array_combine($m[1], $m[2]), ['_token' => 1]);
        }
        $this->fail("لا نموذجَ «{$do}» في الصفحة");
    }

    private function goalLine(Plan $p, $u = null): array
    {
        return self::line(PlanPage::now($u ?? $this->writer, $p)['lines'], 'goal');
    }

    /* ── النسخ والاعتماد ── */

    public function test_يعتمد_ما_رآه_لا_ما_صار_بعد_فتح_الصفحة(): void
    {
        $p = $this->drafted();
        PlanDesk::submit($this->writer, $p);
        $form = $this->form((string) $this->actingAs($this->approver)->get(route('strategy.show', $p->id))->assertOk()->assertSee('654,321.5')->getContent(), 'approve');

        PlanDesk::withdraw($this->writer, $p);
        PlanDesk::save($this->writer, $p, 'initiatives', $this->initiativeKey($p), ['budget' => '9000000']);
        PlanDesk::submit($this->writer, $p);

        $this->actingAs($this->approver)->post(route('strategy.act', $p->id), $form);
        $this->assertSame('waiting', PlanDesk::latest($p)->state, 'اعتُمدت ميزانيةٌ ٩ ملايين والمعتمِدُ رأى ٦٥٤ ألفاً');
    }

    public function test_المعتمِدُ_يرى_ميزانيةَ_ما_أُضيف_في_النسخة_الثانية(): void
    {
        $p = $this->approved();
        PlanDesk::next($this->writer, $p);
        PlanDesk::save($this->writer, $p, 'initiatives', null, ['name' => 'مصنع جديد', 'person_id' => $this->writer->id, 'due_on' => '2026-11-30', 'budget' => '7770000', 'currency' => 'KWD']);
        PlanDesk::draft($this->writer, $p, fn ($v) => $v->update(['because' => 'فرصة', 'trade_off' => 'لا شيء']));
        PlanDesk::submit($this->writer, $p);
        $this->actingAs($this->approver);
        $seen = $this->get(route('strategy.show', $p->id))->assertOk()->getContent() . $this->get(route('strategy.difference', [$p->id, 'to' => 2]))->assertOk()->assertSee('مصنع جديد')->getContent();
        $this->assertStringContainsString('7,770,000', $seen, 'لا صفحةَ تعرض للمعتمِد ميزانيةَ المبادرة المضافة ولا موعدَها');
    }

    public function test_خفضُ_هدف_المؤشر_من_الشاشة_يُقال_إنه_خُفّض(): void
    {
        $p = $this->drafted();
        $post = route('strategy.act', $p->id);
        $m = ['do' => 'measures', 'metric' => 'sales.confirmed', 'span' => 'plan', 'currency' => 'KWD'];
        $this->actingAs($this->writer)->post($post, $m + ['target' => '1000000'])->assertSessionHasNoErrors();
        PlanDesk::submit($this->writer, $p);
        PlanDesk::decide($this->approver, $p, true, null);
        PlanDesk::next($this->writer, $p);
        // الشاشةُ لا تعرض تعديلاً للمؤشر: يُحذف ثم يُضاف، وهو الطريقُ الوحيد فيها
        $this->post($post, ['do' => 'drop', 'part' => 'measures', 'key' => PlanDesk::latest($p)->measures()->sole()->key])->assertSessionHasNoErrors();
        $this->post($post, $m + ['target' => '100000'])->assertSessionHasNoErrors();
        $html = $this->get(route('strategy.difference', [$p->id, 'to' => 2]))->assertOk()->getContent();
        $this->assertStringContainsString('خُفّض هدفُ «المبيعات المؤكدة»', $html);
        $this->assertStringContainsString('1,000,000', $html);
    }

    public function test_المشروعُ_يُنشأ_بميزانية_النسخة_المعتمدة_لا_المسودة(): void
    {
        $p = $this->approved();
        $key = $this->initiativeKey($p);
        PlanDesk::ask($this->writer, $p, $key);
        PlanDesk::next($this->writer, $p);
        PlanDesk::save($this->writer, $p, 'initiatives', $key, ['name' => 'فتح خمسة فروع', 'budget' => '9000000']);
        $this->actingAs($this->approver)->get(route('strategy.show', $p->id))->assertSee('654,321.5')->assertDontSee('9,000,000');
        $this->post(route('strategy.act', $p->id), ['do' => 'project_yes', 'key' => $key])->assertSessionHasNoErrors();
        $this->assertSame(['فتح فرع الجهراء', '654321.5'], [Project::sole()->name, PlanStanding::plain(Project::sole()->budget)]);
    }

    public function test_سحبُ_دليلٍ_في_مسودةٍ_لا_يغيّر_النسخةَ_المعتمدة(): void
    {
        $p = $this->drafted();
        $key = PlanDesk::latest($p)->points()->sole()->key;
        Evidence::attach($this->writer, PointEvidence::MODULE, PointEvidence::record($key), ['role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['projects', $this->project('الأسطول')->id])], (string) $this->co->id);
        PlanDesk::submit($this->writer, $p);
        PlanDesk::decide($this->approver, $p, true, null);
        $this->assertSame(1, PlanPage::analysis($this->writer, PlanDesk::inForce($p))['proven']);
        PlanDesk::next($this->writer, $p);
        $e = PointEvidence::read($this->writer, $key)['rows']->first();
        $this->actingAs($this->writer)->post(route('strategy.act', $p->id), ['do' => 'withdraw_evidence', 'key' => $key, 'evidence' => $e['id']])->assertSessionHasNoErrors();
        $this->assertSame(1, PlanPage::analysis($this->writer, PlanDesk::inForce($p))['proven'], 'النافذةُ صارت «بلا دليل» من مسودةٍ لم تُعتمد');
    }

    /* ── ما يتغيّر في السجلات بعد الاعتماد ── */

    public function test_تأخيرُ_بداية_الهدف_بعد_الاعتماد_لا_يمحو_التأخر(): void
    {
        $p = $this->approved();
        $this->assertSame('behind', $this->goalLine($p)['state']);   // ٢٠٪ والمنتظر ٥٠٪
        $this->goal->update(['date_start' => '2026-06-01']);
        $g = $this->goalLine($p);
        $this->assertTrue($g['state'] === 'behind' || str_contains(implode($g['notes']), 'بداي'), "صار «{$g['state']}» والمنتظر {$g['expected']}٪ بلا كلمة");
    }

    public function test_حذفُ_هدفٍ_متأخر_لا_يخفيه_من_الخطة(): void
    {
        $p = $this->approved();
        $this->assertStringContainsString('تأخر 1 من 2', PlanPage::now($this->owner, $p)['sentence']);
        $r = PlanReviewing::take($this->writer, $p, [$this->goalLine($p)['key'] => 'تأخر الترخيص'], null, null);
        $this->goal->delete();
        $g = $this->goalLine($p, $this->owner);
        $was = self::line(PlanPage::review($this->owner, $p, $r->fresh())['lines'], 'goal');
        $this->assertSame(['الهدفُ حُذف من سجل الأهداف', 20], [$g['why'], $was['pct']], 'المالكُ يُقال له «لا تقرأ هذا الهدف»: ' . PlanPage::now($this->owner, $p)['sentence']);
    }

    public function test_نتيجةٌ_حُذفت_بعد_الاعتماد_يُقال_إنها_حُذفت(): void
    {
        $other = $this->kr($this->goal, 'رضا العملاء', '0', '100', '10');
        $p = $this->approved();
        $other->delete();
        $g = $this->goalLine($p, $this->owner);
        $this->assertContains('حُذفت بعد اعتماد الخطة', array_column($g['parts'], 'why'), implode(' ', $g['notes']));
    }

    public function test_إلغاءُ_النتيجة_المتعثرة_لا_يجعل_الهدفَ_متحققاً(): void
    {
        $this->kr->update(['current_value' => 100, 'weight' => 60]);
        $bad = $this->kr($this->goal, 'رضا العملاء', '0', '100', '0', ['weight' => 40]);
        $p = $this->approved();
        $this->assertSame([60, 'on_track'], [$this->goalLine($p)['pct'], $this->goalLine($p)['state']]);
        $bad->update(['status' => 'ملغاة']);
        $g = $this->goalLine($p);
        $this->assertNotSame('done', $g['state'], "صار {$g['pct']}٪ «تحقق» وأربعون في المئة من وزنه ملغى");
    }

    /* ── صدق الأرقام ── */

    public function test_مؤشرُ_الشهر_لا_يقرأ_شهراً_خارج_مدة_الخطة(): void
    {
        $p = $this->drafted();
        PlanDesk::draft($this->writer, $p, fn ($v) => $v->update(['ends_on' => '2026-08-31']));
        PlanDesk::save($this->writer, $p, 'measures', null, ['metric' => 'sales.confirmed', 'span' => 'month', 'target' => '1000', 'currency' => 'KWD']);
        PlanDesk::submit($this->writer, $p);
        PlanDesk::decide($this->approver, $p, true, null);
        $this->order('2026-08-10', [[1, '2000']]);
        $this->order('2026-10-10', [[1, '100']]);
        $this->travelTo('2026-11-05 09:00');
        $m = self::line(PlanPage::now($this->writer, $p)['lines'], 'measure');
        $this->assertLessThanOrEqual('2026-08-31', $m['period']['to'], "الخطةُ انتهت في أغسطس، والسطرُ يقول «{$m['state']}» من أكتوبر");
    }

    public function test_نتيجةٌ_أُعلن_اكتمالُها_باليد_لا_تُقال_مقيسة(): void
    {
        $this->project('أ');
        $this->project('ب');
        $this->kr->update(['source' => 'count', 'src_module' => 'projects', 'start_value' => null, 'target_value' => 1, 'current_value' => null, 'status' => 'مكتملة']);
        $p = $this->approved();
        $g = $this->goalLine($p);
        $this->assertSame([100, true], [$g['pct'], $g['source'] !== 'measured'], 'القيمةُ 2 والهدفُ 1 بلا بداية: المئةُ من كلمة «مكتملة» لا من القياس');
    }

    public function test_قياسٌ_قديم_لا_يُقال_إنه_من_اليوم(): void
    {
        $x = $this->project('المتجر');
        hub_metric_put('projects', (string) $x->id, 'users', 40, '2026-01-15', 'auto');
        $this->kr->update(['source' => 'metric', 'src_module' => 'projects', 'src_record' => $x->id, 'src_metric' => 'users']);
        $part = $this->goalLine($this->approved())['parts'][0];
        $this->assertSame(['40', '2026-01-15'], [$part['value'], $part['as_of']]);
    }

    public function test_هدفٌ_أُغلق_مكتملاً_في_سجله_لا_يُقال_متأخراً(): void
    {
        $p = $this->approved();
        $this->goal->update(['status' => 'مكتمل']);
        $g = $this->goalLine($p);
        $this->assertTrue($g['state'] !== 'behind' || filled($g['why']) || $g['notes'] !== [], 'صفحةُ الأهداف تعدّه مغلقاً، والخطةُ تقول متأخر بلا أن تذكر الخلاف');
    }

    public function test_تحفّظُ_الدفاتر_يصل_إلى_سطر_الربح(): void
    {
        $this->booksOn();
        $all = self::booksMatrix() + ['okrs' => ['v' => 1, 'e' => 1], 'krs' => ['v' => 1]];
        $u = $this->reader([$this->co->id], $all);
        $this->account(10, '4000', 'مبيعات', 'income');
        $this->account(11, '9999', 'حساب بلا نوع', null);
        $this->account(12, '1000', 'بنك', 'asset_cash');
        $this->entry('2025-01-05', [[12, '1', '0'], [10, '0', '1']]);
        $this->entry('2026-03-05', [[12, '600', '0'], [10, '0', '1000'], [11, '400', '0']]);
        $p = PlanDesk::start($u, (string) $this->co->id, 'خطة', '2026-01-01', '2026-12-31');
        PlanDesk::save($u, $p, 'measures', null, ['metric' => 'books.net', 'span' => 'plan', 'target' => '1000', 'currency' => 'KWD']);
        $m = self::line(PlanPage::now($u, $p)['lines'], 'measure');
        $this->assertSame('1000', PlanStanding::plain($m['value']));
        $this->assertTrue($m['state'] !== 'done' && count($m['notes']) > 1, 'شاشةُ الدفاتر تقول إن ٤٠٠ بلا موضع قد تغيّر الربح، والخطةُ تقول «تحقق» مقيساً بلا تحفّظ');
    }

    public function test_هدفٌ_أوزانُ_نتائجه_أصفار_لا_يبقى_رقمُه_القديم_في_القوائم(): void
    {
        $this->kr->update(['weight' => 0, 'current_value' => 40]);
        $this->goal->forceFill(['progress' => 90])->saveQuietly();   // ما حُسب قبل التغيير
        hub_okr_progress((string) $this->goal->id, true, false, true);
        $this->assertSame(hub_okr_progress((string) $this->goal->id)['pct'], $this->goal->fresh()->progress === null ? null : (int) $this->goal->fresh()->progress, 'صفحةُ الأهداف «—» والقائمةُ والجوالُ ٩٠٪');
    }

    public function test_رقمُ_المؤشر_يقول_فترتَه_حين_يتأخر_المصدر(): void
    {
        $p = $this->drafted();
        PlanDesk::save($this->writer, $p, 'measures', null, ['metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '1000', 'currency' => 'KWD']);
        $this->order('2026-02-01', [[1, '300']]);
        $this->synced($this->src, '2026-04-10 20:59:59');
        $this->assertSame('2026-04-09', self::line(PlanPage::now($this->writer, $p)['lines'], 'measure')['as_of']);
        $this->actingAs($this->writer)->get(route('strategy.show', $p->id))->assertOk()->assertSee('300')->assertSee('2026-04-09');
    }

    /* ── الدرجات ── */

    public function test_صفرٌ_على_صفر_ليس_أعلى_درجة(): void
    {
        $i = Idea::create(['title' => 'بلا أثر', 'impact' => 5, 'confidence' => 5, 'ease' => 5]);
        OpportunityPaper::create(['idea_id' => $i->id, 'company_id' => $this->co->id, 'version' => 1, 'gain_low' => 0, 'cost_high' => 0, 'currency' => 'KWD']);
        $x = ChanceDesk::scores($this->writer, Idea::whereKey($i->id)->get())[$i->id]['parts']['money'];
        $this->assertNotSame('100', $x['value'], $x['why']);
    }

    /* ── الحجب ── */

    public function test_موعدُ_المشروع_المحجوب_لا_يظهر_في_ملاحظة(): void
    {
        $p = $this->approved();
        PlanDesk::link($this->writer, $p, $this->initiativeKey($p), (string) $this->project('المخزن', ['launch_exp' => '2026-12-19'])->id);
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1], 'krs' => ['v' => 1], 'projects' => ['v' => 1]]);
        $this->hideField($u, 'projects', 'launchExp');
        $this->assertSame('hide', hub_field_mode($u, 'projects', 'launchExp'));
        $this->actingAs($u)->get(route('strategy.show', $p->id))->assertOk()->assertDontSee('2026-12-19');
    }

    public function test_من_حُجب_عنه_تقدمُ_الأهداف_لا_يقرأ_سببَ_تأخرها(): void
    {
        $p = $this->approved();
        $r = PlanReviewing::take($this->writer, $p, [$this->goalLine($p)['key'] => 'تأخر الترخيص'], null, null);
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1], 'krs' => ['v' => 1]]);
        $this->hideField($u, 'okrs', 'progress');
        $this->assertSame('hide', hub_field_mode($u, 'okrs', 'progress'));
        $this->actingAs($u)->get(route('strategy.review', [$p->id, $r->id]))->assertOk()->assertDontSee('تأخر الترخيص');
    }

    public function test_وجودُ_ورقة_شركةٍ_أخرى_لا_يظهر_في_سجل_الفكرة(): void
    {
        $i = Idea::create(['title' => 'توصيل مبرد', 'impact' => 5, 'confidence' => 5, 'ease' => 5]);
        ChanceDesk::write($this->writer, (string) $i->id, (string) $this->co->id, ['known' => 'x']);
        $other = $this->company('شركة باء');
        $this->on($other);
        $them = $this->reader([$other->id], ['okrs' => ['v' => 1], 'ideas' => ['v' => 1, 'e' => 1]], ['flags' => ['audit' => 1]]);
        $this->actingAs($them)->get(route('m.show', ['ideas', $i->id]))->assertOk()->assertDontSee('النسخة 1: توصيل مبرد');
        $this->get(route('audit.index'))->assertOk()->assertDontSee('النسخة 1: توصيل مبرد');
        $this->assertDoesNotMatchRegularExpression('/>\s*ورقة جدوى\s*</u', (string) $this->get(route('m.show', ['ideas', $i->id]))->getContent(), 'سطرُ «ورقة جدوى» في «ما جرى على هذا السجل»');
    }

    public function test_موعدُ_الهدف_المحجوب_لا_يظهر_في_الخطة(): void
    {
        $this->goal->update(['due' => '2026-12-17']);
        $p = $this->approved();
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1], 'krs' => ['v' => 1]]);
        $this->hideField($u, 'okrs', 'due');
        $this->actingAs($u)->get(route('m.show', ['okrs', $this->goal->id]))->assertOk()->assertDontSee('2026-12-17');
        $this->get(route('strategy.show', $p->id))->assertOk()->assertDontSee('2026-12-17');
    }

    public function test_خطةٌ_أُنهيت_لا_يُنشأ_منها_مشروع(): void
    {
        $p = $this->approved();
        $key = $this->initiativeKey($p);
        PlanDesk::ask($this->writer, $p, $key);
        PlanDesk::end($this->approver, $p, 'تغيّر السوق');
        $this->actingAs($this->approver)->post(route('strategy.act', $p->id), ['do' => 'project_yes', 'key' => $key]);
        $this->assertSame(0, Project::count());
    }

    public function test_مراجعةٌ_محفوظة_تبقى_أرقامُها_بعد_حذف_المشروع(): void
    {
        $p = $this->approved();
        $x = $this->project('المخزن');
        PlanDesk::link($this->writer, $p, $this->initiativeKey($p), (string) $x->id);
        $r = PlanReviewing::take($this->writer, $p, [$this->goalLine($p)['key'] => 'x'], null, null);
        $x->delete();
        $this->assertSame(60, self::line(PlanPage::review($this->owner, $p, $r->fresh())['lines'], 'initiative')['pct']);
    }

    public function test_زرُّ_اعرضها_للقرار_لا_يظهر_لمن_يُردّ_عنه(): void
    {
        $this->hubSetting('approval.rules', 'decisions:a');
        $i = Idea::create(['title' => 'توصيل مبرد', 'impact' => 5, 'confidence' => 5, 'ease' => 5]);
        ChanceDesk::write($this->writer, (string) $i->id, (string) $this->co->id, ['gain_low' => '10', 'cost_high' => '5', 'currency' => 'KWD', 'figures_from' => 'x', 'serves' => 'none', 'risk' => 'x', 'risk_likelihood' => 'low', 'risk_effect' => 'low', 'known' => 'x']);
        Evidence::attach($this->writer, 'ideas', $i, ['role' => 'supports', 'kind' => 'statement', 'statement' => 'x'], (string) $this->co->id);
        $this->actingAs($this->writer)->post(route('opportunities.act', $i->id), ['do' => 'decision'])->assertForbidden();
        $this->get(route('m.show', ['ideas', $i->id]))->assertOk()->assertDontSee('اعرضها للقرار');
    }

    /* ── لا سجلين، ولا طريقَ مسدود ── */

    public function test_ضغطتان_على_ابدأ_الخطة_خطةٌ_واحدة_أو_مسودةٌ_تُزال(): void
    {
        $in = ['company' => $this->co->id, 'name' => 'خطة 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'];
        $this->actingAs($this->writer)->post(route('strategy.store'), $in);
        $this->post(route('strategy.store'), $in);
        if (Plan::count() > 1) {
            $extra = Plan::query()->first();
            $this->post(route('strategy.act', $extra->id), ['do' => 'end', 'why' => 'كُررت خطأً']);
            $this->actingAs($this->approver)->post(route('strategy.act', $extra->id), ['do' => 'end', 'why' => 'كُررت خطأً']);
        }
        $this->assertSame(1, Plan::query()->where('state', '!=', 'ended')->count(), 'مسودتان باسمٍ واحد، ولا طريقَ لإزالة إحداهما');
    }

    private function hideField($u, string $module, string $field): void
    {
        $u->role->update(['field_rules' => [$module => [$field => 'hide']]]);
        $u->unsetRelation('role');
    }
}
