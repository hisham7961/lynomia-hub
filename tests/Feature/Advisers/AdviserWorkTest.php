<?php

namespace Tests\Feature\Advisers;

use App\Models\AccountActivation;
use App\Models\AdviserEngagement;
use App\Models\AdviserOpening;
use App\Models\AdviserQuestion;
use App\Models\AdviserShare;
use App\Models\Attachment;
use App\Models\HubNotification;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Law\Advisers\AdviserDesk;
use App\Support\Law\Advisers\AdviserScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** ما يُسلَّم وكيف، ومن يعتمده، ومتى ينتهي، وما يُكتب عن كلِّ فتح */
class AdviserWorkTest extends AdviserCase
{
    // ── من يعتمد ──

    public function test_لا_يصله_شيء_ولا_يُفتح_له_حساب_حتى_يعتمد_ثانٍ(): void
    {
        $e = $this->invited();
        $this->assertSame(['asked', null, 0], [$e->state, $e->user_id, User::where('email', 'noura@firm.test')->count()]);
        $this->assertSame(0, AccountActivation::query()->count());
        $this->approve($e, $this->asker)->assertSessionHasErrors('seal');
        $this->assertSame('asked', $e->fresh()->state);

        $this->approve($e)->assertSessionHasNoErrors();
        $e = $e->fresh();
        $u = User::findOrFail($e->user_id);
        $this->assertSame(['standing', 'adviser', null], [$e->state, $u->account_type, $u->role_id]);
        $this->assertSame('standing', $this->share($e)->state);
        $this->assertSame(1, AccountActivation::query()->where('user_id', $u->id)->count());
        foreach ([AdviserDesk::ASKED, AdviserDesk::APPROVED] as $what) $this->assertSame(1, \DB::table('audits')->where('action', $what)->count(), $what);
    }

    public function test_المالك_يعتمد_ما_طلبه_ويُكتب_ذلك(): void
    {
        $e = $this->invited([], $this->owner);
        $this->approve($e, $this->owner)->assertSessionHasNoErrors();
        $this->assertSame('standing', $e->fresh()->state);
        $this->assertSame(1, \DB::table('audits')->where('action', \App\Support\Platform\TwoPeople::AUDIT_OWNER_SELF)->count());
    }

    public function test_يُسأل_المعتمد_عن_هويته_قبل_أن_يُفتح_شيء(): void
    {
        $e = $this->invited();
        $this->hubSetting('security.stepup_ops', '1');
        $this->hubSetting('security.stepup_credentials', '1');
        $this->actingAs($this->second)->withSession(['stepup.ok_until' => null])->post(route('law.advisers.act', $e->id), ['do' => 'approve', 'seal' => AdviserDesk::seal($e)])->assertRedirectContains('stepup');
        $this->assertSame('asked', $e->fresh()->state);
    }

    public function test_ما_تغير_بعد_أن_قُرئ_لا_يُعتمد(): void
    {
        $e = $this->invited();
        $seal = AdviserDesk::seal($e);
        $this->act($e, 'add', ['papers' => [$this->other->id => ['give' => '1']]])->assertSessionHasNoErrors();
        $this->act($e, 'approve', ['seal' => $seal], $this->second)->assertSessionHasErrors('seal');
        $this->assertSame('asked', $e->fresh()->state);

        // والملفُّ نفسُه إن تبدّل
        $this->other->forceFill(['checksum' => hash('sha256', 'غيره')])->save();
        $this->approve($e)->assertSessionHasErrors('seal');
        $this->assertSame(0, User::where('account_type', 'adviser')->count());
    }

    public function test_ورقة_تزاد_على_ارتباط_قائم_تنتظر_ثانياً(): void
    {
        [$e, $u] = $this->standing();
        $this->act($e, 'add', ['papers' => [$this->other->id => ['give' => '1']]])->assertSessionHasNoErrors();
        $this->read($u, $e, $this->share($e, $this->other))->assertNotFound();
        $this->approve($e, $this->asker)->assertSessionHasErrors('seal');
        $this->approve($e)->assertSessionHasNoErrors();
        $this->read($u, $e, $this->share($e, $this->other))->assertOk();
        // ومن دعا أوّلاً يعتمد ما سلّمه غيرُه
        $third = $this->paper('cases', $this->case->id, 'ثالثة.pdf', $this->pdf('ثالثة'));
        $this->act($e, 'add', ['papers' => [$third->id => ['give' => '1']]], $this->second)->assertSessionHasNoErrors();
        $this->approve($e, $this->asker)->assertSessionHasNoErrors();
        $this->read($u, $e, $this->share($e, $third))->assertOk();
    }

    // ── من يسلّم وماذا ──

    public function test_لا_يسلّم_أحد_ما_لا_يملكه(): void
    {
        $far = $this->lawsuit(['company_id' => $this->sister->id]);
        $paper = $this->paper('cases', $far->id, 'بعيدة.pdf', $this->pdf('بعيدة'));
        $u = $this->asker;
        $this->confirmed($u)->get(route('law.advisers.create', ['of' => 'cases', 'id' => $far->id]))->assertNotFound();
        $this->post(route('law.advisers.store'), $this->form(['id' => $far->id]))->assertNotFound();
        $this->post(route('law.advisers.store'), $this->form(['papers' => [$paper->id => ['give' => '1']]]))->assertSessionHasErrors('papers');
        $this->confirmed($this->person())->get(route('law.advisers.index'))->assertForbidden();
        $this->post(route('law.advisers.store'), $this->form())->assertForbidden();
        // ومن قُيِّد بمشاريعه لا يُخرج أوراقَ الشركة
        $this->confirmed($this->manager(role: ['scope' => 'proj', 'matrix' => ['cases' => ['v' => 1]]]))->post(route('law.advisers.store'), $this->form())->assertForbidden();
        // وما لا ينزّله هو لا يأذن بتنزيله
        \DB::table('document_access_rules')->insert(['resource_type' => 'attachment', 'resource_id' => $this->paper->id, 'created_at' => now(), 'principal_type' => 'user', 'principal_id' => $u->id, 'action' => 'download', 'effect' => 'deny']);
        DocumentPolicy::forget();
        $this->confirmed($u)->post(route('law.advisers.store'), $this->form(['papers' => [$this->paper->id => ['give' => '1', 'download' => '1']]]))->assertSessionHasErrors('papers');
        $this->assertSame(0, AdviserEngagement::query()->count() + AdviserShare::query()->count());
    }

    public function test_شركتان_لا_ترى_إحداهما_مستشاري_الأخرى(): void
    {
        [$e] = $this->standing();
        $there = $this->manager([$this->sister->id]);
        $this->confirmed($there)->get(route('law.advisers.index'))->assertOk()->assertDontSee('نورة المحامية');
        $this->get(route('law.advisers.show', $e->id))->assertNotFound();
        $this->act($e, 'end', ['reason' => 'ليس لي'], $there)->assertNotFound();
        // ومن لا يقرأ القضيةَ لا يرى من سُلِّمت إليه
        $this->confirmed($this->manager(role: ['matrix' => ['contracts' => ['v' => 1]]]))->get(route('law.advisers.index'))->assertOk()->assertDontSee('نورة المحامية');
        $this->confirmed($this->asker)->get(route('law.advisers.index'))->assertOk()->assertSee('نورة المحامية');
        $this->get(route('m.show', ['cases', $this->case->id]))->assertOk()->assertSee('نورة المحامية');
    }

    public function test_بريد_موظف_أو_عميل_لا_يُدعى_به(): void
    {
        $this->confirmed($this->asker)->post(route('law.advisers.store'), $this->form(['email' => mb_strtoupper($this->second->email)]))->assertSessionHasErrors('email');
        $e = $this->invited();
        User::create(['name' => 'سبقه', 'email' => 'Noura@firm.test', 'password' => 'Secret!2026x', 'status' => 'نشط']);
        $this->approve($e)->assertSessionHasErrors('email');
        $this->assertSame('asked', $e->fresh()->state);
    }

    public function test_المدة_سنة_على_الأكثر_ولا_تبدأ_قبل_اليوم(): void
    {
        foreach ([['until' => '2028-03-11'], ['until' => '2027-03-09'], ['until' => ''], ['until' => '2027-02-31'], ['from' => '2027-03-09']] as $bad) {
            $this->confirmed($this->asker)->post(route('law.advisers.store'), $this->form($bad))->assertSessionHasErrors();
        }
        $this->assertSame('2028-03-09', $this->invited(['until' => '2028-03-09'])->ends_on->toDateString());
    }

    // ── الأوراق السرية مهنياً ──

    public function test_السرية_لا_تُسلّم_إلا_باسمها_وسببها_ويعتمدها_حامل_إذنها(): void
    {
        $this->marked($this->other);
        DocumentPolicy::forget();
        $plain = $this->form(['papers' => [$this->other->id => ['give' => '1', 'reason' => 'يحتاجها للرد']]]);
        $this->confirmed($this->asker)->get(route('law.advisers.create', ['of' => 'cases', 'id' => $this->case->id]))->assertOk()->assertDontSee(self::SECRET);
        $this->post(route('law.advisers.store'), $plain)->assertSessionHasErrors('papers')->assertSessionMissing('ok');

        $a = $this->manager(more: [DocumentPolicy::PRIVILEGED => 1]);
        $b = $this->manager(more: [DocumentPolicy::PRIVILEGED => 1]);
        $this->confirmed($a)->post(route('law.advisers.store'), $this->form(['papers' => [$this->other->id => ['give' => '1']]]))->assertSessionHasErrors('papers');
        $e = $this->invited($plain, $a);
        $share = $this->share($e, $this->other);
        // يعتمد الطلبَ بلا السرية: لا يعرف بها، وتبقى تنتظر حاملَ إذنها
        $this->approve($e)->assertSessionHasNoErrors();
        $this->assertSame('asked', $share->fresh()->state);
        $page = $this->confirmed($this->second)->get(route('law.advisers.show', $e->id))->assertOk()->assertDontSee(self::SECRET)->assertDontSee('يحتاجها للرد');
        $this->act($e, 'take', ['share' => $share->id, 'reason' => 'لا أراها'], $this->second)->assertNotFound();
        $u = User::findOrFail($e->fresh()->user_id);
        $u->forceFill(['totp_enabled' => true, 'password_changed_at' => now()])->save();
        $this->read($u, $e, $share)->assertNotFound();
        $this->approve($e, $b)->assertSessionHasNoErrors();
        $this->read($u, $e, $share)->assertOk();
        unset($page);
    }

    public function test_ورقة_صارت_سرية_بعد_تسليمها_تُغلق_في_الحال(): void
    {
        [$e, $u] = $this->standing();
        $this->read($u, $e)->assertOk();
        $this->marked($this->paper);
        $this->read($u, $e)->assertNotFound();
        $this->actingAs($u)->get(route('adviser.show', $e->id))->assertOk()->assertDontSee('العقد الأصلي');
    }

    // ── ما يفتحه، وما يُكتب عنه ──

    public function test_يفتح_ما_سُلّم_بعلامته_ولا_يعرف_بما_لم_يُسلّم(): void
    {
        [$e, $u] = $this->standing();
        $this->actingAs($u)->get(route('adviser.home'))->assertOk()->assertSee('مراجعة عقد')->assertDontSee($this->case->title);
        $this->get(route('adviser.show', $e->id))->assertOk()->assertSee('العقد الأصلي')->assertDontSee('عقد التوريد.pdf')->assertDontSee(self::SECRET)->assertDontSee($this->case->title)->assertDontSee('رأيٌ في مسؤولية المورّد')->assertDontSee($this->asker->name);
        $r = $this->read($u, $e)->assertOk();
        $this->assertStringStartsWith('%PDF', $r->getContent());
        $this->assertNotSame(Storage::disk('local')->get($this->paper->path), $r->getContent());
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertStringNotContainsString(rawurlencode('عقد التوريد'), (string) $r->headers->get('Content-Disposition'));
        $this->read($u, $e, null, 'download')->assertNotFound();

        $one = AdviserOpening::query()->sole();
        $this->assertSame([$e->id, $this->paper->id, $u->id, 'read'], [$one->engagement_id, $one->attachment_id, $one->user_id, $one->how]);
        $this->confirmed($this->asker)->get(route('law.advisers.show', $e->id))->assertOk()->assertSee('قرأها');
        // وما لم يُكتب فتحُه لا يُعطى
        AdviserOpening::creating(fn () => throw new \RuntimeException('تعطّل السجل'));
        $this->assertSame(500, $this->read($u, $e)->getStatusCode());
        AdviserOpening::flushEventListeners();
        AdviserOpening::clearBootedModels();
    }

    public function test_التنزيل_بإذنه_ويُكتب(): void
    {
        $doc = $this->paper('cases', $this->case->id, 'مسودة.txt');
        [$e, $u] = $this->standing(['papers' => [$this->paper->id => ['give' => '1', 'download' => '1'], $doc->id => ['give' => '1', 'download' => '1']]]);
        $this->read($u, $e, null, 'download')->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->read($u, $e, $this->share($e, $doc), 'download')->assertOk();
        $this->read($u, $e, $this->share($e, $doc))->assertStatus(415);
        $this->assertSame(['download', 'download'], AdviserOpening::query()->orderBy('created_at')->orderBy('id')->pluck('how')->all());
        // وما لا يُعرض لا يُسلَّم بلا تنزيل
        $this->confirmed($this->asker)->post(route('law.advisers.store'), $this->form(['email' => 'x@firm.test', 'papers' => [$doc->id => ['give' => '1']]]))->assertSessionHasErrors('papers');
    }

    // ── الانتهاء والسحب ──

    /** @return iterable<string, array{0: string}> */
    public static function ends(): iterable
    {
        foreach (['expired', 'ended', 'taken', 'feature', 'deleted', 'moved', 'file', 'changed', 'infected', 'refiled', 'company', 'closed'] as $k) yield $k => [$k];
    }

    #[DataProvider('ends')]
    public function test_يُغلق_في_الطلب_التالي_ورابطُه_المحفوظ_معه(string $how): void
    {
        [$e, $u] = $this->standing(['papers' => [$this->paper->id => ['give' => '1', 'label' => 'العقد الأصلي', 'download' => '1']]]);
        $this->read($u, $e)->assertOk();
        match ($how) {
            'expired' => $this->travelTo('2027-04-11 00:00:01'),
            'ended' => $this->act($e, 'end', ['reason' => 'انتهت القضية'])->assertSessionHasNoErrors(),
            'taken' => $this->act($e, 'take', ['share' => $this->share($e)->id, 'reason' => 'سُلّمت خطأً'])->assertSessionHasNoErrors(),
            'feature' => CompanyFeatures::set($this->owner, AdviserScope::FEATURE, (string) $this->co->id, false, 'إيقاف'),
            'deleted' => $this->case->delete(),
            'moved' => \DB::table('legal_cases')->where('id', $this->case->id)->update(['company_id' => $this->sister->id]),
            'file' => $this->paper->delete(),
            'changed' => $this->paper->forceFill(['checksum' => hash('sha256', 'غيره')])->save(),
            'infected' => $this->paper->forceFill(['av_status' => 'infected'])->save(),
            'refiled' => $this->paper->forceFill(['record_id' => $this->lawsuit()->id])->save(),
            'company' => \DB::table('companies')->where('id', $this->co->id)->update(['deleted_at' => now()]),
            'closed' => $u->forceFill(['status' => 'موقوف'])->save(),
            default => $this->fail($how),
        };
        foreach (['paper', 'download'] as $door) $this->assertNotSame(200, $this->read($u, $e, null, $door)->getStatusCode(), $door);
        $this->assertStringNotContainsString('العقد الأصلي', $this->actingAs($u->fresh())->get(route('adviser.home'))->getContent());
        $this->assertSame(1, AdviserOpening::query()->count());
    }

    /** تُجهَّز الورقةُ قبل المعاملة: من سُحبت منه بينهما لا تصله، ولا يُكتب أنه فتحها */
    public function test_سحب_يقع_والورقة_تُجهَّز_يمنعها(): void
    {
        [$e, $u] = $this->standing();
        $id = $this->share($e)->id;
        $hit = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$hit, $id) {
            if ($hit) return;
            $hit = true;
            \DB::table('adviser_shares')->where('id', $id)->update(['state' => 'taken']);
        });
        $this->read($u, $e)->assertNotFound();
        $this->assertTrue($hit);
        $this->assertSame(0, AdviserOpening::query()->count());
    }

    /** نسخةٌ جديدةٌ من الورقة لا تصله: عنده ما اختير له حتى يُختار غيرُه */
    public function test_النسخة_الجديدة_لا_تصله_حتى_تُسلّم(): void
    {
        [$e, $u] = $this->standing();
        $new = $this->paper('cases', $this->case->id, 'عقد التوريد.pdf', $this->pdf('نسخة ثانية'));
        $new->forceFill(['version' => 2])->save();
        $this->read($u, $e)->assertOk();
        $this->assertSame([$this->paper->id], AdviserOpening::query()->pluck('attachment_id')->all());
        $this->assertFalse(DocumentPolicy::allows($u->fresh(), $new, 'preview'));
        $this->actingAs($u)->get(route('adviser.show', $e->id))->assertOk()->assertDontSee('عقد التوريد');
    }

    public function test_المنتهي_يُقال_له_إنه_انتهى_بلا_ما_فيه(): void
    {
        [$e, $u] = $this->standing();
        $this->act($e, 'end', ['reason' => 'خلافٌ على الأتعاب'])->assertSessionHasNoErrors();
        $this->actingAs($u)->get(route('adviser.home'))->assertOk()->assertSee('مراجعة عقد')->assertSee('لا شيءَ مفتوحٌ لك اليوم')->assertDontSee('خلافٌ على الأتعاب');
        $this->get(route('adviser.show', $e->id))->assertNotFound();
        $this->act($e, 'add', ['papers' => [$this->other->id => ['give' => '1']]])->assertSessionHasErrors('papers');
        $this->act($e, 'ask', ['question' => 'ما رأيك في الآتي؟'])->assertSessionHasErrors('question');
    }

    public function test_لا_يفتح_قبل_يوم_بدايته_ولا_ارتباط_غيره(): void
    {
        [$e, $u] = $this->standing(['from' => '2027-03-12']);
        $this->read($u, $e)->assertNotFound();
        $this->travelTo('2027-03-12 08:00');
        $this->read($u, $e)->assertOk();
        [$far, $other] = $this->standing(['email' => 'other@firm.test', 'papers' => [$this->other->id => ['give' => '1']]]);
        $this->read($u, $far, $this->share($far, $this->other))->assertNotFound();
        $this->read($u, $e, $this->share($far, $this->other))->assertNotFound();
        $this->assertNotSame($u->id, $other->id);
    }

    public function test_الرد_يغلق_الطلب_بلا_حساب(): void
    {
        $e = $this->invited();
        $this->act($e, 'refuse', ['reason' => ''], $this->second)->assertSessionHasErrors('reason');
        $this->act($e, 'refuse', ['reason' => 'لا حاجة إليه'], $this->second)->assertSessionHasNoErrors();
        $this->assertSame(['refused', 'refused'], [$e->fresh()->state, $this->share($e)->state]);
        $this->approve($e)->assertSessionHasErrors('seal');
        $this->assertSame(0, User::where('account_type', 'adviser')->count());
    }

    // ── السؤال والرأي ──

    public function test_سؤال_وجوابه_ولا_يقول_البريد_ولا_الإشعار_عمّ_هو(): void
    {
        [$e, $u] = $this->standing();
        $this->act($e, 'ask', ['question' => 'هل نُسأل عن التأخير؟'])->assertSessionHasNoErrors();
        $mail = OutboxMessage::query()->where('kind', 'adviser')->sole();
        $this->assertSame([$u->email, 'mail'], [$mail->target, $mail->channel]);
        foreach (['التأخير', $this->case->title, 'مراجعة عقد'] as $x) $this->assertStringNotContainsString($x, $mail->text);

        $q = AdviserQuestion::query()->sole();
        $this->actingAs($u)->get(route('adviser.show', $e->id))->assertOk()->assertSee('هل نُسأل عن التأخير؟');
        $this->post(route('adviser.answer', [$e->id, $q->id]), ['answer' => 'لا، بحكم المادة الرابعة'])->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('adviser.answer', [$e->id, $q->id]), ['answer' => 'غيّرت رأيي'])->assertSessionHasErrors('answer');
        $this->assertSame('لا، بحكم المادة الرابعة', $q->fresh()->answer);
        $told = HubNotification::query()->where('user_id', $this->asker->id)->where('kind', 'adviser')->sole();
        $this->assertStringNotContainsString('المادة', $told->text);
        $this->confirmed($this->asker)->get(route('law.advisers.show', $e->id))->assertOk()->assertSee('بحكم المادة الرابعة');
        // والمسحوبُ لا يُجاب
        $this->act($e, 'ask', ['question' => 'وسؤالٌ ثانٍ؟']);
        $two = AdviserQuestion::query()->whereNull('answered_at')->sole();
        $this->act($e, 'unask', ['on' => $two->id])->assertSessionHasNoErrors();
        $this->actingAs($u)->post(route('adviser.answer', [$e->id, $two->id]), ['answer' => 'جواب'])->assertNotFound();
        $this->get(route('adviser.show', $e->id))->assertDontSee('وسؤالٌ ثانٍ؟');
    }

    public function test_رأيه_سري_مهنياً_من_ساعته(): void
    {
        [$e, $u] = $this->standing();
        $this->actingAs($u)->post(route('adviser.opinion', $e->id), ['file' => UploadedFile::fake()->createWithContent('رأي.pdf', $this->pdf('الرأي')), 'note' => 'الموقفُ ضعيف'])->assertSessionHasNoErrors()->assertRedirect();
        $a = Attachment::query()->orderBy('created_at')->whereNotIn('id', [$this->paper->id, $this->other->id])->sole();
        $this->assertSame(['cases', $this->case->id], [$a->module, $a->record_id]);
        $this->assertNotNull($a->privileged_at);
        DocumentPolicy::forget();
        $this->assertFalse(DocumentPolicy::allows($this->asker, $a));
        $this->assertTrue(DocumentPolicy::allows($this->manager(more: [DocumentPolicy::PRIVILEGED => 1]), $a));
        // ومن لا يحمل إذنَ السرية لا يعرف به: لا من صفحته، ولا من إشعار، ولا من صفحة القضية
        $this->confirmed($this->asker)->get(route('law.advisers.show', $e->id))->assertOk()->assertDontSee('الموقفُ ضعيف')->assertDontSee('آراؤه');
        $this->get(route('m.show', ['cases', $this->case->id]))->assertOk()->assertDontSee('رأي.pdf');
        $this->assertSame(0, HubNotification::query()->where('user_id', $this->asker->id)->where('kind', 'adviser')->count());
        // ولا يفتحه هو ثانيةً: لم يُسلَّم إليه
        $this->assertFalse(DocumentPolicy::allows($u->fresh(), $a));
    }

    // ── حسابُه ──

    public function test_حساب_واحد_لارتباطين_ورابط_يُرسل_ثانية(): void
    {
        $e = $this->invited();
        $this->approve($e)->assertSessionHasNoErrors();
        $this->act($e, 'resend')->assertSessionHasNoErrors();
        $this->assertSame([2, 1], [AccountActivation::query()->count(), AccountActivation::query()->whereNull('consumed_at')->count()]);
        $u = User::findOrFail($e->fresh()->user_id);
        $u->forceFill(['password_changed_at' => now(), 'totp_enabled' => true])->save();
        // ومن دخل يصله تذكيرٌ بلا رابط تفعيل
        $this->act($e, 'resend')->assertSessionHasNoErrors();
        $this->assertSame([2, 1], [AccountActivation::query()->count(), OutboxMessage::query()->where('kind', 'adviser')->count()]);

        $two = $this->invited(['email' => 'NOURA@firm.test', 'title' => 'عملٌ ثانٍ', 'papers' => [$this->other->id => ['give' => '1']]]);
        $this->approve($two)->assertSessionHasNoErrors();
        $this->assertSame($u->id, $two->fresh()->user_id);
        $this->assertSame(1, User::where('account_type', 'adviser')->count());
        $this->assertSame(2, OutboxMessage::query()->where('kind', 'adviser')->count());
        $this->act($e, 'end', ['reason' => 'انتهى الأول']);
        $this->read($u, $two, $this->share($two, $this->other))->assertOk();
        $this->read($u, $e)->assertNotFound();
    }

    // ── الكيان والعقد ──

    public function test_ورقة_الكيان_من_شركته_المتحقق_منها_وحدها(): void
    {
        $le = $this->entity();
        $link = $this->linked($le, $this->co);
        $deed = $this->paper('companies', $this->co->id, 'عقد التأسيس.pdf', $this->pdf('تأسيس'));
        [$e, $u] = $this->standing(['of' => 'entity', 'id' => $le->id, 'papers' => [$deed->id => ['give' => '1']]]);
        $this->read($u, $e, $this->share($e, $deed))->assertOk();
        \DB::table('legal_entity_companies')->where('id', $link->id)->update(['state' => 'ended']);
        $this->read($u, $e, $this->share($e, $deed))->assertNotFound();
    }

    // ── الاستعادة ──

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function ways(): iterable
    {
        yield 'دمجاً' => [[]];
        yield 'بالتفريغ' => [['--truncate' => true]];
    }

    /** @param array<string, mixed> $with */
    #[DataProvider('ways')]
    public function test_نسخة_الأمس_لا_تعيد_فتح_ما_أُغلق(array $with): void
    {
        [$e, $u] = $this->standing();
        [$still] = $this->standing(['papers' => [$this->other->id => ['give' => '1']], 'email' => 'two@firm.test']);
        $this->read($u, $e)->assertOk();
        $this->actingAs($this->owner)->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/adv-' . Str::random(8) . '.json'));
        $this->act($e, 'end', ['reason' => 'انتهت القضية'])->assertSessionHasNoErrors();
        $this->act($still, 'take', ['share' => $this->share($still, $this->other)->id, 'reason' => 'سُحبت بعدها'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner);
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $file] + $with));
        @unlink($file);
        $this->assertSame(['ended', 'taken', 1], [$e->fresh()->state, $this->share($still, $this->other)->state, AdviserOpening::query()->count()]);
        $this->read($u, $e)->assertNotFound();
        $this->assertSame('adviser', $u->fresh()->account_type);
    }

    // ── الشاشات ──

    public function test_الشاشات_تُفتح_وأزرارها_حيث_تُقبل(): void
    {
        $this->confirmed($this->asker)->get(route('law.advisers.index'))->assertOk()->assertSee('لم تُسلَّم أوراقٌ إلى أحد');
        $this->get(route('law.advisers.create', ['of' => 'cases', 'id' => $this->case->id]))->assertOk()->assertSee('عقد التوريد.pdf')->assertSee('اطلب الاعتماد');
        $e = $this->invited();
        $this->get(route('law.advisers.show', $e->id))->assertOk()->assertDontSee('اعتمد وسلّمها إليه')->assertSee('رُدّ الطلب');
        $this->confirmed($this->second)->get(route('law.advisers.show', $e->id))->assertOk()->assertSee('اعتمد وسلّمها إليه');
        $this->approve($e);
        $this->get(route('law.advisers.show', $e->id))->assertOk()->assertSee('أرسل الرابطَ ثانيةً')->assertSee('لم يفتح شيئاً')->assertSee('أنهِ ارتباطَه');
        CompanyFeatures::set($this->owner, AdviserScope::FEATURE, (string) $this->co->id, false, 'إيقاف');
        CompanyFeatures::set($this->owner, AdviserScope::FEATURE, (string) $this->sister->id, false, 'إيقاف');
        $this->confirmed($this->asker)->get(route('law.advisers.index'))->assertNotFound();
        $this->get(route('m.show', ['cases', $this->case->id]))->assertOk()->assertDontSee('سلّم أوراقاً لمستشار');
    }
}
