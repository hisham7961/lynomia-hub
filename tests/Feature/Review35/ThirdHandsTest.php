<?php

namespace Tests\Feature\Review35;

use App\Models\Group\CompanyGroupMember;
use App\Models\Group\GroupRun;
use App\Models\LegalEntityCompany;
use App\Models\User;
use App\Support\Group\GroupDesk;
use App\Support\Group\Runs;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Law\Facts\FactBook;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** الجولةُ الثالثة: أيُلتفّ على «من له يد»؟ وكلُّ ما قبل القوائم كُتب في مايو، فلا يمنع أحداً إلا ما يفعله الاختبار. والفترةُ يونيو */
class ThirdHandsTest extends TestCase
{
    use ReviewWorld;

    private User $maker;

    private User $one;

    private function boot(string $currency = 'KWD'): void
    {
        $this->bootBooks($currency);
        if ($currency !== 'KWD') foreach (['2026-01-01' => '0.300', '2026-05-20' => '0.310', '2026-06-10' => '0.320'] as $d => $r) $this->rate($currency, 'KWD', $r, $d);
        $this->maker = $this->member();
        $this->one = $this->signer();
        $this->ready($this->maker);
        foreach (['company_group_members', 'company_group_setups', 'intercompany_contacts', 'legal_entity_facts', 'legal_entity_companies', 'currency_rates'] as $t) DB::table($t)->update(['created_at' => '2026-05-01 10:00:00', 'updated_at' => '2026-05-01 10:00:00']);
    }

    private function signer(): User
    {
        return $this->member(null, ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
    }

    /** @return array<string, mixed> أدوارٌ تُمنح المالكَ: الأسعارُ لمالك */
    private function owner2(): User
    {
        $u = $this->member();
        $u->update(['role_id' => $this->owner->role_id]);

        return $u->fresh();
    }

    private function why(?User $u = null): ?string
    {
        $r = $this->submitted($this->maker);

        return Runs::whyNotApprove($u ?? $this->one, $r, Runs::companiesOf($r));
    }

    public function test_the_world_itself_blocks_nobody(): void
    {
        $this->boot();
        $this->assertNull($this->why());
    }

    /** للمصنع كيانٌ قديمٌ ثانٍ حصصُه غيرُها. من بدّل الربطَ في يوليو بدّل نصيبَ غير المسيطرين، ولم يكتب حصّة */
    public function test_who_linked_the_company_to_another_legal_entity_has_a_hand(): void
    {
        $this->boot();
        $before = $this->built()['minority'];
        $e = $this->entityOf($this->stranger, 'المصنع القديم');
        LegalEntityCompany::query()->where('legal_entity_id', $e->id)->sole()->update(['state' => 'ended', 'ended_by' => $this->owner->id, 'ended_at' => now()]);
        $this->owns($e, 'القابضة', '55', $this->entity['head']);
        $this->owns($e, 'شريك', '45');
        DB::table('legal_entity_facts')->update(['created_at' => '2026-05-01 10:00:00', 'updated_at' => '2026-05-01 10:00:00']);
        LegalEntityCompany::query()->where('legal_entity_id', $this->entity['sub']->id)->sole()->update(['state' => 'ended', 'ended_by' => $this->one->id, 'ended_at' => now(), 'end_reason' => 'كيانٌ آخر']);
        LegalEntityCompany::query()->create(['legal_entity_id' => $e->id, 'company_id' => $this->sub->id, 'created_by' => $this->owner->id, 'state' => 'verified', 'verified_by' => $this->one->id, 'verified_at' => now()]);
        $after = $this->built();
        $this->assertSame([], self::why_($after));
        $this->assertNotSame($before['profit'], $after['minority']['profit']);
        $this->assertNotNull($this->why(), "نصيبُ غير المسيطرين صار {$after['minority']['profit']} بعد {$before['profit']} بيد من يعتمدها");
    }

    /** @param array<string, mixed> $c @return list<string> */
    private static function why_(array $c): array
    {
        return array_column($c['problems'], 'text');
    }

    public function test_a_share_written_now_with_an_old_date(): void
    {
        $this->boot();
        FactBook::insert($this->entity['sub'], 'shareholder', ['name' => 'ثالث', 'percentage' => '0'], '2024-01-01', null, ['provenance' => 'asserted', 'created_by' => $this->one->id]);
        $this->assertStringContainsString('حصّةً', (string) $this->why());
    }

    /** سُحبت العضويّةُ وأُعيدت كما هي بتاريخٍ قديم */
    public function test_a_membership_deleted_and_written_again_with_an_old_date(): void
    {
        $this->boot();
        $this->joined($this->group, $this->stranger, '2026-01-01', '2026-02-28');
        $this->one = $this->member([$this->head, $this->sub, $this->stranger], ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
        $m = CompanyGroupMember::query()->where('company_id', $this->sub->id)->sole();
        GroupDesk::act($this->one, (string) $this->group->id, 'withdraw', ['member' => (string) $m->id, 'reason' => 'خطأ']);
        $this->assertSame([(string) $this->one->id], CompanyGroupMember::query()->whereNotNull('withdrawn_at')->pluck('withdrawn_by')->map('strval')->all());
        GroupDesk::act($this->one, (string) $this->group->id, 'add', ['company' => (string) $this->sub->id, 'from' => '2026-01-01', 'basis' => 'أصوات']);
        $this->assertStringContainsString('عضويّةَ شركة', (string) $this->why());
    }

    /** السعرُ من أبوابه الحقيقيّة: نموذجٌ، وحذفٌ ثم كتابة، وملفّ. وحسابٌ آخرُ يكتب بعده لا يمحو يدَه */
    public function test_rates_through_their_real_doors(): void
    {
        $this->boot('USD');
        [$fix, $drop, $file] = [$this->owner2(), $this->owner2(), $this->owner2()];
        $ok = ['stepup.ok_until' => now()->addMinutes(10)->timestamp];
        $put = fn (User $u, string $day, string $rate) => $this->actingAs($u)->withSession($ok)->post('/admin/currency-rates', ['from_cur' => 'USD', 'to_cur' => 'KWD', 'rate' => $rate, 'as_of' => $day, 'source' => 'البنك'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($this->why($fix));
        Runs::decide($this->maker, (string) ($r = GroupRun::query()->sole())->id, 'withdraw', $r->hash, null);
        $put($fix, '2026-05-20', '0.3111');   // تصحيحُ سعرٍ قديمٍ يحكم أوّلَ يونيو
        $id = (string) DB::table('currency_rates')->whereDate('as_of', '2026-06-10')->value('id');
        $this->actingAs($drop)->withSession($ok)->delete("/admin/currency-rates/{$id}")->assertRedirect();
        $this->actingAs($file)->withSession($ok)->post('/admin/currency-rates/file', ['source' => 'البنك', 'file' => UploadedFile::fake()->createWithContent('r.csv', "USD,KWD,2026-06-12,0.3222\n")])->assertSessionHasNoErrors();
        $r = $this->submitted($this->maker);
        foreach ([$fix, $drop, $file] as $n => $u) $this->assertStringContainsString('سعرَ صرف', (string) Runs::whyNotApprove($u, $r, Runs::companiesOf($r)), (string) $n);
        $this->assertNull(Runs::whyNotApprove($this->signer(), $r, Runs::companiesOf($r)));
    }

    /** الحسابُ الثاني: من وضع كلمةَ مرور من كتب الحصّة */
    public function test_a_second_account_does_not_get_around_it(): void
    {
        $this->boot();
        $other = $this->member();
        $other->forceFill(['password_set_by' => $this->one->id])->save();
        DB::table('legal_entity_facts')->update(['created_by' => $other->id, 'created_at' => now()]);
        $this->assertNotNull($this->why());
    }

    /** قوائمُ تنتظر، ثم بُدِّلت الحصّة: لا تُعتمد. ثم أُعيدت للمُعِدّ فأُرسلت: له يد */
    public function test_a_waiting_run_is_not_approved_over_a_later_change(): void
    {
        $this->boot();
        $r = $this->submitted($this->maker);
        foreach (['القابضة' => '70', 'شريك' => '30'] as $n => $p) {
            $f = \App\Models\LegalEntityFact::query()->where('legal_entity_id', $this->entity['sub']->id)->whereNull('effective_to')->get()->first(fn ($x) => $x->said()['name'] === $n);
            $f->update(['effective_to' => '2026-06-14', 'closed_by' => $this->one->id]);
            $this->owns($this->entity['sub'], $n, $p, $n === 'القابضة' ? $this->entity['head'] : null, [], '2026-06-15');
        }
        try {
            Runs::decide($this->one, (string) $r->id, 'approve', $r->hash, null);
            $this->fail('اعتُمدت');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('تبدّل ما تحت القوائم', $e->getMessage());
        }
        Runs::decide($this->maker, (string) $r->id, 'withdraw', $r->hash, null);
        $this->assertStringContainsString('حصّةً', (string) $this->why());
    }

    /** اعتُمدت ثم بُدِّل ما تحتها: تقوله صفحتُها والجوال. أتقوله القائمةُ و`/capital` حيث تُقرأ أرقامُها؟ */
    public function test_an_approved_run_touched_later_says_so_wherever_its_figures_are_read(): void
    {
        $this->boot();
        foreach ([$this->head, $this->sub] as $c) CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $c->id, true, 'تجربة');
        $r = $this->submitted($this->maker);
        Runs::decide($this->one, (string) $r->id, 'approve', $r->hash, null);
        $this->entry('2026-06-25', [[1, '654321', '0'], [4, '0', '654321']], ['currency_code' => 'KWD'], $this->by);
        $u = $this->member(null, ['okrs' => ['v' => 1]]);
        $this->actingAs($u)->get('/company-groups/runs/' . $r->id)->assertOk()->assertSee('تبدّل ما تحت هذه القوائم');
        $html = (string) $this->actingAs($u)->get('/capital')->assertOk()->assertSee('القوائم المعتمدة')->getContent();
        $this->assertStringContainsString('تبدّل', $html, 'أرقامٌ قديمةٌ «من القوائم المعتمدة» بلا كلمة');
    }

    /** من لا يجمع، ومن يصل إلى بعضها: لا رقمَ ولا اسمَ مجموعةٍ ولا أسماءَ من له يد، من أيِّ باب */
    public function test_who_does_not_combine_or_reaches_some_sees_no_hands(): void
    {
        $this->boot();
        foreach ([$this->head, $this->sub] as $c) CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $c->id, true, 'تجربة');
        $this->maker->update(['name' => 'معدٌّ فريدُ الاسم']);
        $r = $this->submitted($this->maker);
        $g = '/company-groups/' . $this->group->id;
        foreach ([$this->member(null, ['okrs' => ['v' => 1]], ['flags' => ['combine' => 0, 'approve' => 1]]), $this->member([$this->head], ['okrs' => ['v' => 1]])] as $n => $u) {
            $this->actingAs($u)->withSession(['hub.company' => (string) $this->head->id]);
            $seen = [];
            foreach (['/company-groups', $g, $g . '/statement?from=2026-06&to=2026-06', $g . '/entries', $g . '/setup', '/company-groups/runs/' . $r->id, '/capital'] as $at) {
                $x = $this->get($at);
                $seen[$at] = $x->getStatusCode();
                foreach (['معدٌّ فريدُ الاسم', 'مجموعة الواحة', '350.000'] as $s) $this->assertStringNotContainsString($s, (string) $x->getContent(), $n . $at);
            }
            $this->assertSame([], array_keys(array_diff_key($seen, ['/company-groups' => 1, '/capital' => 1]), 200), json_encode($seen));
            $this->assertCount(0, Runs::of($u));
            $h = $this->bearer($this->mobileLogin($u)['access_token']) + ['X-Lynomia-Company' => (string) $this->head->id];
            $this->assertContains($this->withHeaders($h)->getJson('/api/mobile/v1/ops/groups/runs/' . $r->id)->getStatusCode(), [403, 404, 422]);
            $this->assertStringNotContainsString('مجموعة الواحة', json_encode($this->withHeaders($h)->getJson('/api/mobile/v1/ops/groups')->json(), JSON_UNESCAPED_UNICODE));
        }
    }
}
