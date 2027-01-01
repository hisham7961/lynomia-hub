<?php

namespace Tests\Feature\Group;

use App\Models\Group\CompanyGroupMember;
use App\Models\Group\GroupEntry;
use App\Models\User;
use App\Support\Group\Contacts;
use App\Support\Group\Entries;
use App\Support\Group\GroupDesk;
use App\Support\Group\Hands;
use App\Support\Group\Runs;
use App\Support\Law\Facts\FactBook;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** من كتب شيئاً بُنيت عليه القوائم لا يكون معتمدَها، إن كان يومُه من أيّامها أو كُتب من أوّلها فصاعداً. واليومُ في العالم ١٥ يوليو، والفترةُ يونيو */
class HandsTest extends TestCase
{
    use ConsolidationFixture;

    private User $maker;

    private User $one;

    private function boot(string $currency = 'KWD'): void
    {
        $this->bootBooks($currency);
        $this->maker = $this->member();
        $this->one = $this->signer();
    }

    private function signer(): User
    {
        return $this->member(null, ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
    }

    /** يُمنع بسببه، ويعتمدها غيرُه */
    private function blocked(string $why): void
    {
        $r = $this->submitted($this->maker);
        $this->assertStringContainsString($why, (string) Runs::whyNotApprove($this->one, $r, Runs::companiesOf($r)));
        $this->assertSame('approved', Runs::decide($this->signer(), (string) $r->id, 'approve', $r->hash, null)->state);
    }

    private function free(): void
    {
        $r = $this->submitted($this->maker);
        $this->assertNull(Runs::whyNotApprove($this->one, $r, Runs::companiesOf($r)));
    }

    public function test_who_linked_a_contact(): void
    {
        $this->boot();
        $this->settle($this->maker);
        $this->investment($this->maker);
        $this->identified($this->one);
        $this->blocked('جهةَ اتصال');
    }

    /** كلُّ ما كُتب قبل الأوّل من يونيو بيومٍ سابق: من أنشأ المجموعةَ قديماً يعتمد */
    public function test_what_was_written_and_in_force_before_the_period_is_no_hand(): void
    {
        $this->boot('USD');
        foreach (['2026-01-01', '2026-05-20', '2026-06-10'] as $day) $this->rate('USD', 'KWD', '0.300', $day);
        $this->ready($this->one);
        DB::table('company_group_entries')->update(['made_by' => $this->maker->id]);
        DB::table('company_group_members')->update(['added_by' => $this->one->id]);
        DB::table('legal_entity_facts')->update(['created_by' => $this->one->id]);
        DB::table('currency_rates')->whereDate('as_of', '<', '2026-06-01')->update(['created_by' => $this->one->id]);
        $tables = ['company_group_members', 'company_group_setups', 'intercompany_contacts', 'legal_entity_facts', 'currency_rates'];
        foreach ($tables as $t) DB::table($t)->update(['created_at' => '2026-05-31 23:00:00', 'updated_at' => '2026-05-31 23:00:00']);
        $this->free();
        $r = \App\Models\Group\GroupRun::query()->sole();
        Runs::decide($this->maker, (string) $r->id, 'withdraw', $r->hash, null);
        // وكلُّ واحدٍ منها وحدَه يكفي متى كُتب في أوّل يومٍ فيها
        foreach (['عضويّةَ شركة', 'كتبتَ إعدادَ', 'جهةَ اتصال', 'حصّةً', 'سعرَ صرف'] as $n => $why) {
            DB::table($tables[$n])->update(['created_at' => '2026-06-01 00:00:00']);
            $r = $this->submitted($this->maker);
            $said = (string) Runs::whyNotApprove($this->one, $r, Runs::companiesOf($r));
            $this->assertStringContainsString($why, $said);
            $this->assertStringNotContainsString('، و', $said);
            Runs::decide($this->maker, (string) $r->id, 'withdraw', $r->hash, null);
            DB::table($tables[$n])->update(['created_at' => '2026-05-31 23:00:00']);
        }
    }

    public function test_a_contact_in_books_outside_the_group_is_no_hand(): void
    {
        $this->boot();
        $this->ready($this->maker);
        $far = $this->source($this->stranger, 'KWD');
        $this->partner(40, 'طرفٌ بعيد', $far);
        Contacts::say($this->one, collect([$far]), (string) $far->connection_id, 40, (string) $this->sub->id, true, null);
        $this->free();
    }

    public function test_who_added_a_member(): void
    {
        $this->boot();
        $this->ready($this->maker);
        CompanyGroupMember::query()->where('is_head', false)->toBase()->update(['added_by' => $this->one->id]);
        $this->blocked('عضويّةَ شركة');
    }

    /** خرجت قبل الفترة وقيل ذلك بعد أوّلها: أُخرجت من قوائمَ كانت تدخلها */
    public function test_who_ended_a_member_late(): void
    {
        $this->boot();
        $m = $this->joined($this->group, $this->stranger, '2026-01-01');
        $this->ready($this->maker);
        $m->update(['to_day' => '2026-05-31', 'ended_at' => now(), 'ended_by' => $this->one->id, 'end_reason' => 'بيعت']);
        $this->blocked('عضويّةَ شركة');
    }

    public function test_who_ended_a_member_long_before_has_no_hand(): void
    {
        $this->boot();
        $m = $this->joined($this->group, $this->stranger, '2026-01-01');
        $this->ready($this->maker);
        $m->update(['to_day' => '2026-03-31', 'ended_at' => now(), 'ended_by' => $this->one->id, 'end_reason' => 'بيعت']);
        $this->blocked('عضويّةَ شركة');
        DB::table('company_group_members')->where('id', $m->id)->update(['ended_at' => '2026-04-02 10:00:00']);
        $this->free();
    }

    public function test_who_withdrew_a_membership(): void
    {
        $this->boot();
        $m = $this->joined($this->group, $this->stranger, '2026-01-01');
        $this->ready($this->maker);
        $m->update(['withdrawn_at' => now(), 'withdrawn_by' => $this->one->id, 'withdraw_reason' => 'خطأ']);
        $this->blocked('عضويّةَ شركة');
    }

    public function test_who_wrote_or_withdrew_a_share(): void
    {
        $this->boot();
        $this->ready($this->maker);
        DB::table('legal_entity_facts')->where('fact_key', 'shareholder')->orderBy('id')->update(['created_by' => $this->one->id]);
        $this->blocked('حصّةً');
        DB::table('legal_entity_facts')->update(['created_by' => $this->owner->id]);
        $this->one = $this->signer();
        $this->free();
    }

    public function test_who_withdrew_a_share_that_covered_the_period(): void
    {
        $this->boot();
        $this->ready($this->maker);
        $f = FactBook::insert($this->entity['sub'], 'shareholder', ['name' => 'خطأ', 'percentage' => '5'], '2026-01-01', null, ['provenance' => 'asserted', 'created_by' => $this->owner->id]);
        $f->update(['withdrawn_at' => now(), 'closed_by' => $this->one->id]);
        $this->blocked('حصّةً');
    }

    /** حصّةٌ انتهت قبل الفترة بزمنٍ أو بدأت بعدها ليست منها، وملّاكُ الأمِّ لا يدخلون النِّسب */
    public function test_shares_of_other_times_and_of_the_head_are_no_hand(): void
    {
        $this->boot();
        $this->ready($this->maker);
        foreach ([[$this->entity['sub'], '2020-01-01', '2020-12-31'], [$this->entity['sub'], '2026-07-01', null], [$this->entity['head'], '2025-01-01', null]] as [$e, $from, $to]) FactBook::insert($e, 'shareholder', ['name' => 'آخر', 'percentage' => '1'], $from, $to, ['provenance' => 'asserted', 'created_by' => $this->one->id] + ($to === null ? [] : ['closed_by' => $this->one->id]));
        $this->free();
    }

    public function test_who_withdrew_an_entry(): void
    {
        $this->boot();
        $this->ready($this->maker);
        $write = fn () => Entries::write($this->maker, $this->group, ['kind' => 'other', 'title' => 'تصنيف', 'note' => 'x', 'lines' => [['line' => 'asset_cash', 'company' => (string) $this->head->id, 'debit' => '1'], ['line' => 'asset_receivable', 'company' => (string) $this->head->id, 'credit' => '1']]], [(string) $this->head->id, (string) $this->sub->id], ['2026-06-01', '2026-06-30']);
        Entries::withdraw($this->one, $this->group, (string) $write()->id, 'خطأ');
        $this->blocked('سحبتَ قيداً');
        // وقيدُ ما بعد الفترة ليس منها
        $this->one = $this->signer();
        GroupEntry::query()->create(['group_id' => $this->group->id, 'kind' => 'other', 'title' => 'يوليو', 'from_day' => '2026-07-01', 'to_day' => '2026-07-31', 'currency' => 'KWD', 'lines' => [['line' => 'asset_cash', 'company' => (string) $this->sub->id, 'debit' => '1', 'credit' => '0']], 'made_by' => $this->maker->id, 'withdrawn_by' => $this->one->id, 'withdrawn_at' => now()]);
        $this->free();
    }

    /** من لا يرى الملّاكَ لا يُسمّى له من كتبهم، ومن لا يصل إلى شركةٍ خرجت لا يُقال له إنها خرجت */
    public function test_the_page_names_no_cause_its_reader_may_not_see(): void
    {
        $this->boot();
        $m = $this->joined($this->group, $this->stranger, '2026-01-01');
        $this->ready($this->maker);
        $m->update(['to_day' => '2026-04-30', 'ended_at' => now(), 'ended_by' => $this->one->id, 'end_reason' => 'بيعت']);
        $r = $this->submitted($this->maker);
        $at = '/company-groups/runs/' . $r->id;
        $this->actingAs($this->owner)->get($at)->assertOk()->assertSee('أنهى عضويّةَ شركة')->assertSee('كتب حصّةً');
        $this->actingAs($this->member())->get($at)->assertOk()->assertDontSee('أنهى عضويّةَ شركة')->assertSee('كتب حصّةً')->assertSee('لا يراه حسابُك');
        $blind = ['companies' => ['lawPrivate' => 0] + self::groupMatrix()['companies']];
        $this->actingAs($this->member(null, $blind))->get($at)->assertOk()->assertDontSee('كتب حصّةً')->assertSee('لا يراه حسابُك');
    }

    public function test_who_set_or_corrected_or_deleted_a_rate_of_the_period(): void
    {
        $this->boot('USD');
        foreach (['2026-01-01' => '0.300', '2026-05-20' => '0.310', '2026-06-10' => '0.320'] as $day => $rate) $this->rate('USD', 'KWD', $rate, $day);
        $this->rate('EUR', 'KWD', '0.350', '2026-06-10');
        $this->ready($this->maker);
        $by = fn (string $day, ?User $u, string $from = 'USD') => DB::table('currency_rates')->where('from_cur', $from)->whereDate('as_of', $day)->update(['created_by' => $u?->id]);
        // سعرُ عشرين مايو يحكم أوّلَ يونيو
        $by('2026-05-20', $this->one);
        $this->blocked('سعرَ صرف');
        $by('2026-05-20', null);
        $this->one = $this->signer();
        $by('2026-06-10', $this->one, 'EUR');   // عملةٌ ليست في القوائم
        $this->free();
        Runs::decide($this->maker, (string) \App\Models\Group\GroupRun::query()->where('state', 'waiting')->sole()->id, 'withdraw', \App\Models\Group\GroupRun::query()->where('state', 'waiting')->sole()->hash, null);
        // ومن صحّحه لا يُكتب في صفِّه، بل في التدقيق
        $this->one = $this->signer();
        $this->actingAs($this->one);
        hub_audit('تصحيح سعر صرف', 'fin', (string) DB::table('currency_rates')->where('from_cur', 'USD')->whereDate('as_of', '2026-06-10')->value('id'), 'x');
        $this->blocked('سعرَ صرف');
        $this->one = $this->signer();
        $this->rate('USD', 'KWD', '0.330', '2026-06-15');
        $id = (string) DB::table('currency_rates')->whereDate('as_of', '2026-06-15')->value('id');
        DB::table('currency_rates')->where('id', $id)->update(['deleted_at' => now()]);
        \App\Support\Finance\Currency::flush();
        $this->actingAs($this->one);
        hub_audit('حذف سعر صرف', 'fin', $id, 'x');
        $this->blocked('سعرَ صرف');
    }

    /** بأسعار آخر الأشهر وحدَها لا يدَ لمن سجّل سعرَ وسط الشهر */
    public function test_a_rate_the_policy_does_not_use_is_no_hand(): void
    {
        $this->boot('USD');
        foreach (['2026-01-01' => '0.300', '2026-06-10' => '0.320', '2026-06-29' => '0.330'] as $day => $rate) $this->rate('USD', 'KWD', $rate, $day);
        $this->ready($this->maker, ['flow_rate' => 'closing']);
        DB::table('currency_rates')->whereDate('as_of', '2026-06-10')->update(['created_by' => $this->one->id]);
        $this->free();
    }

    /** سعرُ يوم الدخول يدخل حقوقَ الملكيّة: من بدّله الآن غيّر القوائم */
    public function test_an_old_rate_rewritten_now_is_a_hand(): void
    {
        $this->boot('USD');
        foreach (['2026-01-01' => '0.300', '2026-05-20' => '0.310', '2026-06-10' => '0.320'] as $day => $rate) $this->rate('USD', 'KWD', $rate, $day);
        $this->ready($this->maker);
        DB::table('currency_rates')->whereDate('as_of', '2026-01-01')->update(['created_by' => $this->one->id]);
        $this->blocked('سعرَ صرف');
    }

    /** المالكُ ضمّ الشركاتِ في يوليو: ليس الثاني في يونيو. ويُقال له قبل أن يكتب، ويُسمّى */
    public function test_the_owner_who_built_the_group_is_told_and_the_screens_say_it_first(): void
    {
        $this->boot();
        $this->ready($this->maker);
        $r = $this->submitted($this->maker);
        $this->assertStringContainsString('عضويّةَ شركة', (string) Runs::whyNotApprove($this->owner, $r, Runs::companiesOf($r)));
        $g = '/company-groups/' . $this->group->id;
        $this->actingAs($this->owner)->get($g)->assertOk()->assertSee(Hands::BEFORE);
        $this->get('/company-groups')->assertOk()->assertSee(Hands::BEFORE);
        $this->get(route('law.fact', ['of' => 'entity', 'id' => $this->entity['sub']->id, 'key' => 'shareholder']))->assertOk()->assertSee(Hands::BEFORE);
        $this->get(route('law.fact', ['of' => 'entity', 'id' => $this->entity['sub']->id, 'key' => 'share_capital']))->assertOk()->assertDontSee(Hands::BEFORE);
        $this->get(route('currency.rates'))->assertOk()->assertSee(Hands::BEFORE);
        $page = $this->get('/company-groups/runs/' . $r->id)->assertOk()->assertSee('لا يعتمدها، ولا حسابٌ ثانٍ لأحدهم');
        $page->assertSeeInOrder([$this->owner->name, 'كتب عضويّةَ شركةٍ فيها، وكتب حصّةً'])->assertSee($this->maker->name)->assertSee('أعدّها');
        $this->get($g . '/setup')->assertOk()->assertSee('ومن قالها لا يعتمد');
        $this->get($g . '/entries')->assertOk()->assertSee('أو سحبه');
        Runs::decide($this->maker, (string) $r->id, 'withdraw', $r->hash, null);
        $this->actingAs($this->maker)->get($g . '/statement?from=2026-06&to=2026-06')->assertOk()->assertSee('أو سعراً من أيّامها');
    }

    public function test_the_desk_itself_leaves_the_name_that_blocks(): void
    {
        $this->boot();
        $this->ready($this->maker);
        $m = CompanyGroupMember::query()->where('is_head', false)->sole();
        $this->joined($this->group, $this->stranger, '2026-01-01', '2026-02-28');
        $this->one = $this->member([$this->head, $this->sub, $this->stranger], ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
        GroupDesk::act($this->one, (string) $this->group->id, 'end', ['member' => (string) $m->id, 'to' => '2026-06-30', 'reason' => 'بيعت']);
        $this->blocked('عضويّةَ شركة');
    }

    /** كلُّ جدولٍ تقرؤه القوائمُ إمّا يُعدّ من كتب فيه، أو مكتوبٌ لماذا لا يُعدّ. جدولٌ جديدٌ يُسقط هذا حتى يُقال فيه */
    public function test_every_table_a_run_reads_is_counted_or_declared_harmless(): void
    {
        $this->boot('USD');
        foreach (['2026-01-01' => '0.300', '2026-05-20' => '0.310', '2026-06-10' => '0.320'] as $day => $rate) $this->rate('USD', 'KWD', $rate, $day);
        $this->ready($this->maker);
        $read = [];
        DB::listen(function ($q) use (&$read) {
            preg_match_all('/\b(?:from|join)\s+[`"]?(\w+)[`"]?(?!\s*\()/i', $q->sql, $m);
            foreach ($m[1] as $t) $read[strtolower($t)] = true;
        });
        \Illuminate\Support\Facades\Cache::flush();
        app()->forgetScopedInstances();
        $c = $this->built();
        $this->assertSame([], array_column($c['problems'], 'text'));
        $this->assertNotNull($c['minority']);
        // ما يسأل عن المخطّط لا عن صفّ
        $read = array_values(array_filter(array_keys($read), fn (string $t) => \App\Support\Platform\SchemaCache::hasTable($t)));
        sort($read);
        $this->assertSame([], array_values(array_diff($read, array_keys(Hands::READS))), 'جداولُ تقرؤها القوائمُ ولم يُقل فيها شيء في Hands::READS');
        $this->assertSame([], array_values(array_diff(array_keys(Hands::READS), $read)), 'جداولُ في Hands::READS لا تُقرأ');
        foreach (Hands::READS as $t => $how) is_array($how) ? $this->assertSame([], array_diff($how, array_keys(Hands::WHY)), $t) : $this->assertGreaterThan(20, mb_strlen($how), $t);
        $said = array_merge(...array_values(array_filter(Hands::READS, 'is_array')));
        $this->assertSame([], array_values(array_diff(array_keys(Hands::WHY), $said, ['prepared'])), 'سببٌ لا جدولَ له');
    }

    public function test_who_proposed_or_verified_the_link_to_the_legal_entity(): void
    {
        $this->boot();
        $this->ready($this->maker);
        foreach (['created_by' => 'created_at', 'verified_by' => 'verified_at'] as $who => $when) {
            foreach (['2026-05-31 23:00:00' => false, '2026-06-01 00:00:00' => true] as $at => $counts) {
                DB::table('legal_entity_companies')->where('company_id', $this->sub->id)->update(['created_by' => null, 'verified_by' => null]);
                DB::table('legal_entity_companies')->where('company_id', $this->sub->id)->update([$who => $this->one->id, $when => $at]);
                $r = $this->submitted($this->maker);
                $this->assertSame($counts, str_contains((string) Runs::whyNotApprove($this->one, $r, Runs::companiesOf($r)), 'بكيانها القانونيّ'), $who . $at);
                Runs::decide($this->maker, (string) $r->id, 'withdraw', $r->hash, null);
            }
        }
    }

    /** من بابه: ربطَ ثم فكَّ ثم أعاد غيرُه الربط. كلاهما */
    public function test_who_mapped_a_company_of_odoo(): void
    {
        $this->boot();
        $this->ready($this->maker);
        $owner = fn () => tap($this->member(), fn (User $u) => $u->update(['role_id' => $this->owner->role_id]))->fresh();
        [$off, $on] = [$owner(), $owner()];
        $put = fn (User $u, string $to) => $this->actingAs($u)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->post(route('integrations.odoo.map', $this->by->id), ['company_id' => $to])->assertSessionHasNoErrors()->assertRedirect();
        // حسابا الدفترين على عنوانٍ واحدٍ في هذا العالَم، فيُفرَّقان
        DB::table('odoo_connections')->where('id', $this->by->connection_id)->update(['db' => 'factory']);
        $put($off, '');
        $put($on, (string) $this->sub->id);
        $r = $this->submitted($this->maker);
        foreach ([$off, $on] as $u) $this->assertStringContainsString('شركةً من أودو', (string) Runs::whyNotApprove($u, $r, Runs::companiesOf($r)));
        $this->assertNull(Runs::whyNotApprove($this->one, $r, Runs::companiesOf($r)));
        $this->actingAs($on)->get(route('integrations.odoo'))->assertOk()->assertSee(Hands::BEFORE);
    }

    /** اسمٌ بُدِّل أسكت سؤالاً عن جهةٍ في الدفتر */
    public function test_who_renamed_a_company_or_its_legal_entity(): void
    {
        $this->boot();
        $this->ready($this->maker);
        $this->actingAs($this->one);
        $this->sub->fresh()->update(['phone' => '12345678']);
        $r = $this->submitted($this->maker);
        $this->assertNull(Runs::whyNotApprove($this->one, $r, Runs::companiesOf($r)));
        Runs::decide($this->maker, (string) $r->id, 'withdraw', $r->hash, null);
        $two = $this->signer();
        \App\Support\Law\EntityDesk::update($this->actingAs($two)->app['auth']->user(), $this->entity['sub']->fresh(), ['name_ar' => 'مصنعٌ آخر'] + array_filter(\App\Support\Law\EntityDesk::said($this->entity['sub']->fresh())), null, 'خطأ كتابة');
        $this->actingAs($this->one);
        $this->sub->fresh()->update(['name_ar' => 'معملٌ آخر']);
        $r = $this->submitted($this->maker);
        foreach ([$this->one, $two] as $u) $this->assertStringContainsString('اسمَ شركةٍ منها', (string) Runs::whyNotApprove($u, $r, Runs::companiesOf($r)));
        $this->assertNull(Runs::whyNotApprove($this->signer(), $r, Runs::companiesOf($r)));
    }

    /** اعتُمدت ثم بُدِّل ما تحتها: تقوله قائمةُ المجموعات وقائمةُ قوائمها */
    public function test_the_lists_mark_an_approved_run_that_was_touched(): void
    {
        $this->boot();
        $this->ready($this->maker);
        $r = $this->submitted($this->maker);
        Runs::decide($this->signer(), (string) $r->id, 'approve', $r->hash, null);
        $at = ['/company-groups', '/company-groups/' . $this->group->id];
        foreach ($at as $x) $this->actingAs($this->owner)->get($x)->assertOk()->assertSee('/company-groups/runs/' . $r->id)->assertDontSee('تبدّل ما تحتها');
        $this->entry('2026-06-25', [[1, '654321', '0'], [4, '0', '654321']], ['currency_code' => 'KWD'], $this->by);
        foreach ($at as $x) $this->get($x)->assertOk()->assertSee('تبدّل ما تحتها');
    }
}
