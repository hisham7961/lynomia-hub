<?php

namespace Tests\Feature\Advisers;

use App\Models\AdviserOpening;
use App\Models\Attachment;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Law\Advisers\AdviserDesk;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** ما وجدته المراجعةُ المستقلّة في دفعة المستشارين، كلُّ بابٍ باختباره */
class AdviserReviewTest extends AdviserCase
{
    private function holder(): User
    {
        return $this->manager(more: [DocumentPolicy::PRIVILEGED => 1]);
    }

    /** @return iterable<string, array{0: string}> */
    public static function closings(): iterable
    {
        foreach (['حُذفت الورقة' => 'file', 'حُذفت القضية' => 'case', 'نُقلت القضية' => 'moved', 'تبدّل الملف' => 'changed'] as $k => $v) yield $k => [$v];
    }

    #[DataProvider('closings')]
    public function test_ما_أُغلق_بتغيّر_موضوعه_لا_تفتحه_نسخة_الأمس(string $how): void
    {
        [$e, $u] = $this->standing();
        [$still, $other] = $this->standing(['papers' => [$this->other->id => ['give' => '1']], 'email' => 'two@firm.test']);
        $this->actingAs($this->owner)->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/adv-' . Str::random(8) . '.json'));
        match ($how) {
            'file' => $this->paper->delete(), 'case' => $this->case->delete(),
            'moved' => DB::table('legal_cases')->where('id', $this->case->id)->update(['company_id' => $this->sister->id]),
            'changed' => $this->paper->forceFill(['checksum' => hash('sha256', 'z')])->save(),
        };
        $this->read($u, $e)->assertNotFound();
        $this->actingAs($this->owner);
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $file]));
        $said = Artisan::output();
        @unlink($file);
        $this->read($u, $e)->assertNotFound();
        $this->assertStringContainsString('مستشار', $said);
        // وما كان مفتوحاً يبقى
        $this->read($other, $still, $this->share($still, $this->other))->assertStatus(in_array($how, ['file', 'changed'], true) ? 200 : 404);
    }

    public function test_قضية_نُقلت_ينتهي_ارتباطُها_ولا_يعود_بعودتها(): void
    {
        [$e, $u] = $this->standing();
        $this->actingAs($this->owner);
        $this->case->fresh()->forceFill(['company_id' => $this->sister->id])->save();
        $this->read($u, $e)->assertNotFound();
        $this->actingAs($this->owner);
        $this->case->fresh()->forceFill(['company_id' => $this->co->id])->save();
        $this->read($u, $e)->assertNotFound();
        $this->assertSame('ended', $e->fresh()->state);
    }

    public function test_ربط_الكيان_يُنهى_فينتهي_الارتباط(): void
    {
        $le = $this->entity();
        $link = $this->linked($le, $this->co);
        $deed = $this->paper('companies', $this->co->id, 'عقد التأسيس.pdf', $this->pdf('تأسيس'));
        [$e] = $this->standing(['of' => 'entity', 'id' => $le->id, 'papers' => [$deed->id => ['give' => '1']]]);
        $this->actingAs($this->owner);
        $link->fresh()->forceFill(['state' => 'ended'])->save();
        $this->assertSame('ended', $e->fresh()->state);
    }

    public function test_سرية_تنتظر_على_ارتباط_قائم_لا_يعرف_بها_من_لا_يحمل_إذنها(): void
    {
        [$e] = $this->standing();
        $this->marked($this->other);
        $page = function () use ($e) {
            $this->confirmed($this->second->fresh())->get(route('law.advisers.show', $e->id));   // ورسالةُ من سبقه في هذه الجلسة تُقرأ هنا

            return $this->get(route('law.advisers.show', $e->id))->assertOk()->getContent();
        };
        $plain = fn (string $h) => preg_replace('~name="_token" value="[^"]*"|nonce="[^"]*"|content="[A-Za-z0-9]{40}"~', '', strip_tags((string) preg_replace('~<(script|style)\b.*?</\1>~s', '', $h)));
        $was = $page();
        $this->act($e, 'add', ['papers' => [$this->other->id => ['give' => '1', 'reason' => 'يحتاجها للرد']]], $this->holder())->assertSessionHasNoErrors();
        DocumentPolicy::forget();
        $this->assertStringNotContainsString('ينتظر الاعتماد', $now = $page());
        $this->assertSame($plain($was), $plain($now));
        // والردُّ والاعتمادُ جوابُهما جوابُ من لا شيءَ عنده
        $this->act($e, 'refuse', ['reason' => 'أجسّ وجودها'], $this->second)->assertSessionHasErrors(['reason' => 'لا شيءَ ينتظر.']);
        $this->act($e, 'approve', ['seal' => 'x'], $this->second)->assertSessionHasErrors(['seal' => 'لا شيءَ ينتظر الاعتماد.']);
        $this->assertSame('asked', $this->share($e, $this->other)->state);

        // ومن يعتمد ما يراه لا يمسّ ما لا يراه
        $third = $this->paper('cases', $this->case->id, 'ثالثة.pdf', $this->pdf('ثالثة'));
        $this->act($e, 'add', ['papers' => [$third->id => ['give' => '1']]])->assertSessionHasNoErrors();
        $this->act($e, 'approve', ['seal' => AdviserDesk::seal($e->fresh(), AdviserDesk::waiting($e->fresh(), $this->second))], $this->second)->assertSessionHasNoErrors();
        $this->assertSame(['standing', 'asked'], [$this->share($e, $third)->state, $this->share($e, $this->other)->state]);
    }

    /** طلبٌ أوّلُ فيه ورقتان: من لا يحمل الإذنَ يعتمد ما يراه ولا يعرف بالأخرى، وتبقى تنتظر حاملَه */
    public function test_طلب_أول_فيه_سرية_لا_يقول_لغير_حاملها_شيئاً(): void
    {
        $this->marked($this->other);
        $e = $this->invited(['papers' => [$this->paper->id => ['give' => '1'], $this->other->id => ['give' => '1', 'reason' => 'يحتاجها للرد']]], $this->holder());
        $this->confirmed($this->second)->get(route('law.advisers.show', $e->id))->assertOk()->assertSee('اعتمد وسلّمها إليه')->assertDontSee('سرية')->assertDontSee(self::SECRET)->assertDontSee('لا يعتمده حسابُك');
        $this->approve($e)->assertSessionHasNoErrors();
        $this->assertSame(['standing', 'standing', 'asked'], [$e->fresh()->state, $this->share($e)->state, $this->share($e, $this->other)->state]);
        $this->approve($e, $this->holder())->assertSessionHasNoErrors();
        $this->assertSame('standing', $this->share($e, $this->other)->state);
    }

    public function test_محتوى_وُسم_سرياً_في_شركة_أخرى_لا_يُقال_هنا(): void
    {
        $far = $this->lawsuit(['company_id' => $this->sister->id]);
        $this->paper('cases', $far->id, 'نسخة.pdf', $this->pdf('عقد'))->forceFill(['privileged_at' => now(), 'privileged_by' => $this->owner->id, 'privilege_reason' => 'مشورة'])->saveQuietly();
        DocumentPolicy::forget();
        $this->confirmed($this->asker)->get(route('law.advisers.create', ['of' => 'cases', 'id' => $this->case->id]))->assertOk()->assertDontSee('سريةٌ مهنياً')->assertDontSee('عقد التوريد.pdf');
        $this->post(route('law.advisers.store'), $this->form())->assertSessionHasErrors(['papers' => 'ورقةٌ ممّا اخترت لم تعد في أوراق هذا الموضوع. أعد فتح الصفحة.']);
    }

    public function test_رأي_محتواه_ورقة_هنا_لا_يغلقها_عن_أحد(): void
    {
        $doc = $this->paper('cases', $this->case->id, 'مسودة.txt');
        $give = ['papers' => [$doc->id => ['give' => '1', 'download' => '1']]];
        [$e, $u] = $this->standing($give);
        [$two, $other] = $this->standing($give + ['email' => 'two@firm.test']);
        $same = UploadedFile::fake()->createWithContent('رأي.txt', (string) Storage::disk('local')->get($doc->path));
        $this->actingAs($u)->post(route('adviser.opinion', $e->id), ['file' => $same])->assertSessionHasNoErrors();
        $this->read($u, $e, $this->share($e, $doc), 'download')->assertOk();
        $this->read($other, $two, $this->share($two, $doc), 'download')->assertOk();
        $this->assertFalse(Privilege::heldContent($doc->checksum));
        // والرأيُ نفسُه سريّ، ورأيٌ جديدٌ يتبع محتواه
        $this->assertSame(1, Attachment::query()->whereNotNull('privileged_at')->count());
        $this->actingAs($u)->post(route('adviser.opinion', $e->id), ['file' => UploadedFile::fake()->createWithContent('جديد.txt', 'رأيٌ جديد')])->assertSessionHasNoErrors();
        $this->assertTrue(Privilege::heldContent(hash('sha256', 'رأيٌ جديد')));
    }

    /** السجلُّ وصفحةُ المستشار معاً لا يقولان لمن لا يحمل الإذنَ إنّ ورقةً سريةً سُلّمت أو فُتحت أو سُحبت، ولا إنّ له رأياً */
    public function test_سجل_التدقيق_لا_يكشف_السرية_ولا_الرأي(): void
    {
        [$e, $u] = $this->standing();
        $this->marked($this->other);
        [$holder, $second] = [$this->holder(), $this->holder()];
        $auditor = $this->manager(role: ['flags' => ['audit' => 1]]);
        $sees = fn (?User $who = null) => Privilege::audits(DB::table('audits'), ($who ?? $auditor)->fresh())->orderBy('audits.id')->pluck('audits.id')->all();
        $was = $sees();
        $this->act($e, 'add', ['papers' => [$this->other->id => ['give' => '1', 'reason' => 'يحتاجها للرد']]], $holder)->assertSessionHasNoErrors();
        $this->approve($e, $second)->assertSessionHasNoErrors();
        $this->read($u, $e, $this->share($e, $this->other))->assertOk();
        $this->actingAs($u)->post(route('adviser.opinion', $e->id), ['file' => UploadedFile::fake()->createWithContent('رأي نورة.txt', 'لا مسؤولية على المنشأة')])->assertSessionHasNoErrors();
        $this->act($e, 'take', ['share' => $this->share($e, $this->other)->id, 'reason' => 'انتهت الحاجة'], $holder)->assertSessionHasNoErrors();
        DocumentPolicy::forget();
        $new = DB::table('audits')->whereIn('id', array_diff($sees(), $was))->where('action', 'not like', '%هوية%')->get(['action', 'user_id', 'name'])->all();
        $this->assertSame([], $new);
        $mine = DB::table('audits')->whereIn('id', $sees($holder));
        $this->assertSame([3, 1], [(clone $mine)->where('action', AdviserDesk::HELD)->count(), (clone $mine)->where('action', Privilege::OPENED)->count()]);
        $this->confirmed($auditor)->get(route('audit.index'))->assertOk()->assertDontSee(AdviserDesk::HELD);
    }

    /** قضيةٌ جاءت إلى هذه الشركة بعد النسخة، فأعادتها النسخةُ إلى حيث كانت: ما فُتح عنها ينتهي */
    public function test_نسخة_تنقل_القضية_تنهي_ارتباطَها(): void
    {
        DB::table('legal_cases')->where('id', $this->case->id)->update(['company_id' => $this->sister->id]);
        $this->actingAs($this->owner)->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/adv-' . Str::random(8) . '.json'));
        DB::table('legal_cases')->where('id', $this->case->id)->update(['company_id' => $this->co->id]);
        [$e] = $this->standing();
        $this->actingAs($this->owner);
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $file]));
        @unlink($file);
        $this->assertSame('ended', $e->fresh()->state);
    }

    /** بعد الاعتماد: بريدٌ جديدٌ وبريدُ من يعمل مع شركةٍ أخرى شاشتُهما واحدة */
    public function test_الشاشة_لا_تقول_إنه_يعمل_مع_غيرنا(): void
    {
        $this->standing();
        $far = $this->lawsuit(['company_id' => $this->sister->id]);
        $p = $this->paper('cases', $far->id, 'b.pdf', $this->pdf('ب'));
        [$by, $second] = [$this->manager([$this->sister->id]), $this->manager([$this->sister->id])];
        foreach (['noura@firm.test', 'new@firm.test'] as $email) {
            $e = $this->invited(['id' => $far->id, 'email' => $email, 'papers' => [$p->id => ['give' => '1']]], $by);
            $this->approve($e, $second)->assertSessionHasNoErrors();
            $this->confirmed($by)->get(route('law.advisers.show', $e->id))->assertOk()->assertSee('لم يفتح شيئاً بعد');
            $this->act($e, 'resend', [], $by)->assertSessionHasNoErrors();
        }
    }

    public function test_بريد_محذوف_وبريد_موظف_جوابهما_واحد(): void
    {
        [, $u] = $this->standing();
        $u->delete();
        $far = $this->lawsuit(['company_id' => $this->sister->id]);
        $p = $this->paper('cases', $far->id, 'b.pdf', $this->pdf('ب'));
        $by = $this->manager([$this->sister->id]);
        $say = function (string $email) use ($by, $far, $p) {
            $this->confirmed($by)->post(route('law.advisers.store'), $this->form(['id' => $far->id, 'email' => $email, 'papers' => [$p->id => ['give' => '1']]]))->assertSessionHasErrors('email');

            return session('errors')->first('email');
        };
        $this->assertSame($say($this->second->email), $say('noura@firm.test'));
    }

    public function test_صورة_لا_تُطبع_عليها_العلامة(): void
    {
        $bad = $this->paper('cases', $this->case->id, 'x.png', "\x89PNG\r\n\x1a\nbroken");
        $bad->forceFill(['mime' => 'image/png'])->save();
        $this->confirmed($this->asker)->post(route('law.advisers.store'), $this->form(['papers' => [$bad->id => ['give' => '1']]]))->assertSessionHasErrors('papers');
        [$e, $u] = $this->standing(['papers' => [$bad->id => ['give' => '1', 'download' => '1']]]);
        $this->read($u, $e, $this->share($e, $bad), 'download')->assertOk();
        $this->read($u, $e, $this->share($e, $bad))->assertStatus(415);
        $this->actingAs($u->fresh())->get(route('adviser.show', $e->id))->assertSee('نزّلها')->assertDontSee('اقرأها');
        $this->assertSame(['download'], AdviserOpening::query()->pluck('how')->all());
    }

    public function test_من_يبدأ_لاحقاً_يُرسل_إليه_رابطُه_ثانيةً(): void
    {
        $e = $this->invited(['from' => now()->addDays(5)->toDateString()]);
        $this->approve($e)->assertSessionHasNoErrors();
        $this->confirmed($this->asker)->get(route('law.advisers.show', $e->id))->assertSee('أرسل الرابطَ ثانيةً');
        $this->act($e, 'resend')->assertSessionHasNoErrors();
    }

    public function test_حسابه_حُذف_فلا_يُقال_قائم(): void
    {
        [$e, $u] = $this->standing();
        $u->delete();
        $this->confirmed($this->asker)->get(route('law.advisers.show', $e->id))->assertSee('حسابُه موقوف');
    }

    public function test_رمز_التفعيل_لا_يُعرض_في_التشغيل(): void
    {
        $this->assertStringNotContainsString('482913', \App\Support\Ops\Integrations::outboxPreview('account_activation', 'رمزُك 482913'));
    }
}
