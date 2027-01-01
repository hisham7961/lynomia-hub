<?php

namespace Tests\Feature\Connect\Build;

use App\Models\Connect\ConnectManifest;
use App\Models\Connect\ConnectProposal;
use App\Models\User;
use App\Support\Connect\Build\StepForm;
use App\Support\Connect\Build\VersionDesk;
use App\Support\Connect\Build\Words;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\Concerns\WritesConnectors;
use Tests\TestCase;

/** من أوّل اسمٍ إلى نسخةٍ معمولٍ بها، من الصفحات وحدَها؛ ومن يفتح كلَّ بابٍ منها ومن يُردّ. */
class TheBuilderOnItsPagesTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;
    use WritesConnectors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheBuilder();
    }

    #[Test]
    public function one_writes_it_and_another_approves_it_from_the_pages(): void
    {
        $this->actingAs($this->insider);
        $this->get(route('connectbuild.index'))->assertOk()->assertSee('موصل جديد');
        $this->post(route('connectbuild.store'), ['company' => $this->ours->id, 'name' => 'desk', 'name_ar' => 'مكتب', 'name_en' => 'Desk'])->assertRedirect();
        $draft = ConnectProposal::query()->sole();
        $this->get(route('connectbuild.draft', $draft->id))->assertOk()->assertSee('مكتب')->assertSee('قبل التسليم')->assertDontSee('سلّم النسخة');
        foreach (['system', 'host', 'sign_in', 'account', 'questions', 'pages', 'fields', 'changes', 'rhythm'] as $step) {
            $told = ['key' => $draft->key, 'version' => 1] + self::small();
            $page = StepForm::of($told, $step);
            $f = [];
            foreach (array_merge([], ...array_values($page['fields'])) as $one) $f[$one['at']] = $one['value'];
            // الأسئلةُ تُضاف أوّلاً نوعاً، ثمّ تُملأ
            if ($step === 'questions') $this->post(route('connectbuild.step', [$draft->id, $step]), ['lock' => $draft->refresh()->lock_version, 'more' => 'orders', 'rest' => ''])->assertSessionHas('ok');
            $this->post(route('connectbuild.step', [$draft->id, $step]), ['lock' => $draft->refresh()->lock_version, 'f' => $f, 'rest' => $page['rest'], 'sets' => ['orders']])->assertSessionHas('ok');
            $this->get(route('connectbuild.draft', [$draft->id, 'step' => $step]))->assertOk();
        }
        $this->get(route('connectbuild.draft', $draft->id))->assertSee('سلّم النسخة');
        $this->post(route('connectbuild.hand_in', $draft->id), ['lock' => $draft->refresh()->lock_version, 'because' => 'نظام مكتبنا'])->assertSessionHas('ok');
        $version = ConnectManifest::query()->sole();
        $this->get(route('connectbuild.draft', $draft->id))->assertOk()->assertSee('سُلّمت هذه المسودة');

        // من كتبها لا يُعرض عليه أن يعتمدها، ولو أرسلها بيده
        $this->get(route('connectbuild.version', $version->id))->assertOk()->assertSee(Words::problem('you_prepared_it'))->assertDontSee('value="approve"', false)->assertSee('اسحب النسخة');
        $shown = VersionDesk::seen($version, null);
        $this->confirmed()->post(route('connectbuild.decide', $version->id), ['do' => 'approve', 'shown' => $shown])->assertSessionHas('err');
        self::assertSame(ConnectManifest::WAITING, $version->refresh()->state);

        $this->actingAs($this->approver)->withSession(['stepup.ok_until' => 0]);
        $page = $this->get(route('connectbuild.version', $version->id))->assertOk()->assertSee('api.desk.example')->assertSee('نظام مكتبنا')->assertSee('value="approve"', false)->assertSee($shown);
        self::assertLessThan(strpos($page->getContent(), 'id="decide"'), strpos($page->getContent(), 'id="difference"'), 'الفرقُ قبل القرار');
        // يُسأل من هو قبل أن يُعتمد شيء
        $this->post(route('connectbuild.decide', $version->id), ['do' => 'approve', 'shown' => $shown])->assertRedirectContains(route('stepup.show'));
        self::assertSame(ConnectManifest::WAITING, $version->refresh()->state);
        $this->confirmed()->post(route('connectbuild.decide', $version->id), ['do' => 'approve', 'shown' => 'غيرُ ما عُرض'])->assertSessionHas('err');
        $this->post(route('connectbuild.decide', $version->id), ['do' => 'approve', 'shown' => $shown])->assertSessionHas('ok');
        self::assertSame(ConnectManifest::IN_FORCE, $version->refresh()->state);
        $this->get(route('connect.provider', $version->key))->assertOk()->assertSee('مكتب');
    }

    /** نسخةٌ ثانيةٌ بخادمٍ جديد: الخادمُ أوّلُ ما يُرى، والرجوعُ خطوةٌ واحدة */
    #[Test]
    public function what_changed_is_shown_first_and_going_back_is_one_step(): void
    {
        $first = $this->inForce();
        $second = $this->nextOf($first, 'host', ['hosts' => ['api.desk.example', 'new.desk.example']]);
        $this->actingAs($this->approver)->confirmed();
        $html = $this->get(route('connectbuild.version', $second->id))->assertOk()->assertSee('ما تغيّر عن النسخة 1')->assertSee('new.desk.example')->getContent();
        self::assertSame(1, substr_count(substr($html, (int) strpos($html, 'id="difference"'), (int) strpos($html, 'id="decide"') - (int) strpos($html, 'id="difference"')), '<summary>'), 'ما لم يتبدّل لا يُعرض تبدّلاً');
        $this->approved($second);
        $this->get(route('connectbuild.version', $second->id))->assertOk()->assertSee('ارجع إلى النسخة 1');
        $this->post(route('connectbuild.act', $second->id), ['do' => 'back'])->assertSessionHas('ok');
        self::assertSame([ConnectManifest::IN_FORCE, ConnectManifest::LEFT], [$first->refresh()->state, $second->refresh()->state]);
        $this->post(route('connectbuild.act', $first->id), ['do' => 'go_on'])->assertSessionHas('ok');
        $this->post(route('connectbuild.act', $first->id), ['do' => 'stop'])->assertSessionHas('ok');
        $this->get(route('connect.provider', $first->key))->assertNotFound();
    }

    /** شركةٌ ليس فيها من يعتمد: يُقال ذلك من أوّل صفحة، والتسليمُ مقفل */
    #[Test]
    public function a_company_with_one_person_keeps_a_draft_and_is_told_so(): void
    {
        $alone = $this->personWith(['v' => 1, 'connect' => 1], [$this->ownBooks]);
        $draft = $this->begun('alone', null, $this->owner, $this->ownBooks);
        User::query()->whereNotIn('id', [$this->owner->id])->get()->each(fn (User $one) => $one->forceFill(['status' => 'موقوف'])->save());
        $this->actingAs($this->owner)->confirmed();
        $this->get(route('connectbuild.draft', $draft->id))->assertOk()->assertSee('لا يوجد في هذه الشركة شخص آخر')->assertDontSee('سلّم النسخة');
        $this->post(route('connectbuild.hand_in', $draft->id), ['lock' => $draft->lock_version, 'because' => 'س'])->assertSessionHas('err');
        self::assertSame(0, ConnectManifest::query()->count());
        $alone->forceFill(['status' => User::STATUS_ACTIVE])->save();
        $this->get(route('connectbuild.draft', $draft->id))->assertDontSee('لا يوجد في هذه الشركة شخص آخر')->assertSee('سلّم النسخة');
    }

    /** الخطأُ عند حقله، وما كُتب يعود، وما يشبه مفتاحاً لا يعود ولا يُحفظ */
    #[Test]
    public function a_fault_is_said_at_its_field_and_a_key_is_never_shown_again(): void
    {
        $draft = $this->begun();
        $this->actingAs($this->insider);
        $at = route('connectbuild.step', [$draft->id, 'host']);
        $this->post($at, ['lock' => $draft->lock_version, 'f' => ['hosts' => '127.0.0.1'], 'rest' => ''])->assertSessionHas('ok');
        $html = $this->get(route('connectbuild.draft', [$draft->id, 'step' => 'host']))->assertOk()->getContent();
        self::assertMatchesRegularExpression('/id="f-hosts"[^>]*aria-invalid="true"[^>]*>127\.0\.0\.1<\/textarea>\s*<small class="cw-bad">/u', $html);
        $key = 'sk_live_'.str_repeat('a1B2', 8);
        $this->from(route('connectbuild.draft', $draft->id))->post(route('connectbuild.step', [$draft->id, 'sign_in']), ['lock' => $draft->refresh()->lock_version, 'f' => ['auth.before' => $key], 'rest' => ''])->assertSessionHas('err');
        self::assertStringNotContainsString($key, $this->get(route('connectbuild.draft', [$draft->id, 'step' => 'sign_in']))->getContent());
        self::assertStringNotContainsString($key, (string) json_encode([session()->all(), $draft->refresh()->told]));
        // ومن فتح الصفحة قبل أن يغيّرها غيرُه يُقال له، ويعود ما كتبه
        $this->from(route('connectbuild.draft', $draft->id))->post($at, ['lock' => $draft->lock_version - 1, 'f' => ['hosts' => 'b.desk.example'], 'rest' => ''])->assertSessionHas('err');
        $this->get(route('connectbuild.draft', [$draft->id, 'step' => 'host']))->assertSee('b.desk.example');
    }

    #[Test]
    public function every_door_turns_away_whoever_may_not(): void
    {
        $draft = $this->begun();
        $version = $this->handedIn($this->begun('other'));
        $pages = [route('connectbuild.index'), route('connectbuild.draft', $draft->id), route('connectbuild.version', $version->id)];
        $doors = [
            [route('connectbuild.store'), ['company' => $this->ours->id, 'name' => 'mine', 'name_ar' => 'س', 'name_en' => 'S']], [route('connectbuild.step', [$draft->id, 'rhythm']), ['lock' => $draft->lock_version, 'f' => ['limits.every_ms' => '900'], 'rest' => '']],
            [route('connectbuild.hand_in', $draft->id), ['lock' => $draft->lock_version, 'because' => 'س']], [route('connectbuild.drop', $draft->id), []],
            [route('connectbuild.decide', $version->id), ['do' => 'approve', 'shown' => VersionDesk::seen($version, null)]], [route('connectbuild.decide', $version->id), ['do' => 'turn_down', 'why' => 'س']],
            [route('connectbuild.act', $version->id), ['do' => 'go_on']], [route('connectbuild.act', $version->id), ['do' => 'stop']], [route('connectbuild.act', $version->id), ['do' => 'back']],
        ];
        $before = $this->kept();
        foreach ([[$this->personWith([], [$this->ours]), 403, 403], [$this->personWith(['v' => 1], [$this->ours]), 200, 403], [$this->stranger, 404, 404]] as [$who, $read, $write]) {
            $this->actingAs($who)->confirmed();
            foreach ($pages as $nth => $page) self::assertSame($nth === 0 && $read === 404 ? 200 : $read, $this->get($page)->status(), $page);
            foreach ($doors as [$at, $sent]) self::assertSame($write, $this->post($at, $sent)->status(), $at);
        }
        $this->actingAs($this->stranger)->get($pages[0])->assertDontSee('مكتب مخترع')->assertDontSee($this->ours->name_ar);
        // ومن يقرأ ولا يكتب لا يُعرض عليه زرّ
        $this->actingAs($this->personWith(['v' => 1], [$this->ours]));
        foreach ($pages as $page) self::assertStringNotContainsString('action="'.url('/admin/connect'), $this->get($page)->getContent(), $page);
        // والمشاركةُ للمالك وحدَه
        $this->actingAs($this->approver)->confirmed();
        foreach (['share', 'keep'] as $do) $this->post(route('connectbuild.act', $version->id), ['do' => $do])->assertForbidden();
        self::assertSame($before, $this->kept());

        $this->mayBuild($this->ours, false);
        foreach ([$this->insider, $this->owner] as $who) {
            $this->actingAs($who)->confirmed();
            foreach ([$pages[1], $pages[2]] as $page) $this->get($page)->assertNotFound();
            foreach ($doors as [$at, $sent]) $this->post($at, $sent)->assertNotFound();
        }
        self::assertSame($before, $this->kept());
    }

    /** @return array<string, mixed> */
    private function kept(): array
    {
        return ['drafts' => ConnectProposal::query()->orderBy('id')->get()->toArray(), 'versions' => ConnectManifest::query()->orderBy('id')->get()->toArray()];
    }
}
