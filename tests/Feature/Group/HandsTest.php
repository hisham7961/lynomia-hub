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

    /** ما تقرؤه القوائمُ من خارج `app/Support/Group`. وقارئٌ جديدٌ يُسقط `test_every_table_a_run_reads…` حتى يُضاف هنا فتُقرأ شيفرتُه */
    private const OUTSIDE = ['Finance/Closing/PeriodLock', 'Finance/Currency', 'Law/Facts/FactBook', 'Metrics/Books/Books', 'Metrics/Books/Ledger', 'Metrics/Books/Statements', 'Money/CurrencyConverter', 'Money/HubExchangeRates',
        'Platform/CompanyFeatures', 'Platform/Settings', 'Sources/MirrorFreshness', 'Sources/MirrorScope', 'Sources/RemovedSource'];

    /** جداولُ في هذه الملفّات لا تصلها القوائم ⇒ أين هي منها */
    private const ASIDE = [
        'Group/ArrangementPage' => ['users' => 'أسماءُ من كتب الاتّفاق على شاشته'],
        'Group/Arrangements' => ['intercompany_arrangements' => 'الاتّفاقُ شاشةٌ وحدَه، ولا يدخل القوائم'],
        'Group/Runs' => ['company_group_runs' => 'القوائمُ المحفوظة: تُكتب بعد البناء', 'users' => 'من أعدّ ومن يعتمد'],
        'Group/StatementPage' => ['company_group_runs' => 'القوائمُ المحفوظة على شاشتها', 'users' => 'أسماءُ أصحاب الأيدي'],
        'Group/Hands' => ['audits' => 'يُسأل به عن صاحب اليد، ولا رقمَ منه'],
        'Finance/Closing/PeriodLock' => ['journal_entries' => 'حارسُ الكتابة في فترةٍ مقفلة', 'journal_lines' => 'حارسُ الكتابة في فترةٍ مقفلة', 'fin_documents' => 'حارسُ الكتابة في فترةٍ مقفلة', '؟ self::TABLE' => '`books_closings`، وهو في READS'],
        'Law/Facts/FactBook' => ['compliance_items' => 'موعدُ الوثيقة عند كتابتها'],
        'Platform/CompanyFeatures' => ['users' => 'من فعّل القدرةَ على شاشتها'],
        'Platform/Settings' => ['setting_changes' => 'سجلُّ الإعدادات على شاشتها', 'audits' => 'سجلُّ الإعدادات على شاشتها', 'users' => 'من غيّر الإعدادَ على شاشته'],
        'Sources/MirrorFreshness' => ['؟ ReadModels::spec($entity' => 'أوّلُ يومٍ في جدول ما سُئل عنه، والقوائمُ لا تسأل إلا عن `books`: `odoo_ledger_lines`'],
    ];

    /** كلُّ جدولٍ تقرؤه القوائمُ إمّا يُعدّ من كتب فيه، أو مكتوبٌ لماذا لا يُعدّ. جدولٌ جديدٌ يُسقط هذا حتى يُقال فيه. والأحوالُ شتّى: منها ما لا يُقرأ فيه جدولٌ إلا بشرطه */
    public function test_every_table_a_run_reads_is_counted_or_declared_harmless(): void
    {
        $this->boot('USD');
        foreach (['2026-01-01' => '0.300', '2026-05-20' => '0.310', '2026-06-10' => '0.320'] as $day => $rate) $this->rate('USD', 'KWD', $rate, $day);
        $this->ready($this->maker);
        $read = $from = [];
        $on = false;   // ما تقرؤه القوائمُ لا ما يقرؤه تبديلُ الحال
        DB::listen(function ($q) use (&$read, &$from, &$on) {
            if (! $on) return;
            foreach ($tables = self::tablesOf($q->sql) as $t) $read[$t] = true;
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $f) {
                if (! preg_match('~/app/Support/(.+)\.php$~', $f['file'] ?? '', $m)) continue;
                if ($m[1] !== 'helpers') foreach ($tables as $t) $from[$m[1]][$t] = true;
                break;
            }
        });
        $build = function (string $a = '2026-06-01', string $b = '2026-06-30') use (&$on): array {
            \Illuminate\Support\Facades\Cache::flush();
            \App\Support\Finance\Currency::flush();
            app()->forgetScopedInstances();
            $on = true;
            try {
                return $this->built($a, $b);
            } finally {
                $on = false;
            }
        };
        $c = $build();
        $this->assertSame([], array_column($c['problems'], 'text'));
        $this->assertNotNull($c['minority']);
        $t = fn (string $table) => DB::table($table);
        $sub = (string) $this->sub->id;
        $write = fn (string $kind, array $lines, array $period, array $with = []) => Entries::write($this->maker, $this->group, $with + ['kind' => $kind, 'title' => $kind . count($lines), 'note' => 'ورقة', 'lines' => array_map(fn (array $l) => ['line' => $l[0], 'company' => $l[1], 'debit' => $l[2], 'credit' => $l[3]], $lines)], [(string) $this->head->id, $sub], $period);
        $june = ['2026-06-01', '2026-06-30'];
        $profit = [['income', $sub, '10', ''], ['asset_current', (string) $this->head->id, '', '10']];
        $worlds = [
            'بأسعار آخر الشهر' => fn () => $this->settle($this->maker, ['flow_rate' => 'closing', 'equity_rate' => 'closing']),
            'السعرُ معكوس' => fn () => $t('currency_rates')->update(['from_cur' => 'KWD', 'to_cur' => 'USD', 'rate' => '3.25']),
            'بلا أسعار' => fn () => $t('currency_rates')->delete(),
            'حصّةٌ تبدّلت داخلَ الفترة' => function () use ($t) {
                $t('legal_entity_facts')->where('fact_key', 'shareholder')->update(['effective_to' => '2026-06-15']);
                $this->owns($this->entity['sub'], 'القابضة', '90', $this->entity['head'], [], '2026-06-16');
                $this->owns($this->entity['sub'], 'شريك', '10', null, [], '2026-06-16');
            },
            'حصّةٌ عن طريق كيانٍ خارجَها' => function () use ($t) {
                $far = $this->entityOf($this->stranger, 'الوسيطة');
                $this->owns($far, 'القابضة', '60', $this->entity['head']);
                $t('legal_entity_facts')->where('legal_entity_id', $this->entity['sub']->id)->delete();
                $this->owns($this->entity['sub'], 'الوسيطة', '100', $far);
            },
            'بلا حصص' => fn () => $t('legal_entity_facts')->delete(),
            'بلا كيان' => fn () => $t('legal_entity_companies')->where('company_id', $sub)->delete(),
            'الأمُّ بلا كيان' => fn () => $t('legal_entity_companies')->where('company_id', $this->head->id)->delete(),
            'جهاتٌ لم يُقل فيها' => fn () => $t('intercompany_contacts')->delete(),
            'بلا جهات' => fn () => [$t('intercompany_contacts')->delete(), $t('odoo_partners')->delete()],
            'قيودٌ من كلِّ نوع' => fn () => [$write('unrealised', $profit, $june), $write('intercompany', [['asset_receivable', $sub, '5', ''], ['liability_payable', $sub, '', '5']], $june), $write('other', [['asset_cash', (string) $this->head->id, '8', ''], ['equity', $sub, '', '8']], $june)],
            'قيدٌ محمول' => fn () => $write('unrealised', $profit, ['2026-02-01', '2026-02-28']),
            'قيدٌ مقطوع' => fn () => $write('unrealised', $profit, ['2026-05-01', '2026-06-30']),
            'قيدٌ مسحوب' => fn () => Entries::withdraw($this->maker, $this->group, (string) $write('unrealised', $profit, $june)->id, 'خطأ'),
            'قيدٌ بلا شركة' => fn () => $write('unrealised', [['income', '', '10', ''], ['asset_current', '', '', '10']], $june),
            'قيدٌ بعملةٍ أخرى' => fn () => $t('company_group_entries')->update(['currency' => 'USD']),
            'شركةٌ لا تملكها الأمُّ وحدَها دخلت داخلَ الفترة' => fn () => $this->joined($this->group, $this->stranger, '2026-06-10'),
            'خرجت' => fn () => $t('company_group_members')->where('company_id', $sub)->update(['to_day' => '2026-06-15', 'ended_at' => now(), 'ended_by' => $this->maker->id, 'end_reason' => 'بيعت']),
            'خرجت وعادت' => function () use ($t, $sub) {
                $t('company_group_members')->where('company_id', $sub)->update(['to_day' => '2026-03-31', 'ended_at' => now(), 'ended_by' => $this->maker->id, 'end_reason' => 'بيعت']);
                $this->joined($this->group, $this->sub, '2026-05-01');
            },
            'عضويّةٌ سُحبت' => fn () => $t('company_group_members')->where('company_id', $sub)->update(['withdrawn_at' => now(), 'withdrawn_by' => $this->maker->id, 'withdraw_reason' => 'خطأ']),
            'لم تُقفل' => fn () => $t('books_closings')->delete(),
            'لم يُستورد' => fn () => $t('odoo_sync_cursors')->delete(),
            'استيرادٌ قديم' => fn () => $t('odoo_sync_cursors')->update(['complete_through_utc' => '2026-06-20 00:00:00']),
            'رُفضت المطابقة' => fn () => $t('odoo_sync_cursors')->where('connection_id', $this->by->connection_id)->orderBy('id')->limit(1)->get()->each(fn (object $x) => $t('odoo_sync_cursors')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'entity' => 'ledger#ids', 'failures' => 2, 'last_error' => 'لم يردّ'] + (array) $x)),
            'بلا دليل حسابات' => fn () => $t('odoo_accounts')->delete(),
            'بلا سطور' => fn () => $t('odoo_ledger_lines')->delete(),
            'بلا شركةِ أودو' => fn () => $t('odoo_companies')->where('company_id', $sub)->update(['company_id' => null]),
            'أودو محذوف' => fn () => $t('odoo_companies')->where('company_id', $sub)->update(['removed_at' => now()]),
            'القدرةُ موقوفة' => fn () => $t('company_features')->delete(),
            'مؤرشفة' => fn () => $t('company_groups')->update(['archived_at' => now()]),
            'قيدٌ نقل النتيجة' => fn () => $this->entry('2026-06-30', [[4, '250', '0'], [5, '0', '150'], [6, '0', '100']], ['currency_code' => 'USD'], $this->by),
            'دفترٌ غيرُ متوازن' => fn () => $t('odoo_ledger_lines')->where('odoo_company_id', $this->by->id)->where('account_odoo_id', 1)->delete(),
        ];
        $said = [];
        foreach ($worlds as $world => $change) {
            DB::beginTransaction();
            try {
                $change();
                foreach ([$june, ['2026-05-01', '2026-07-31'], ['2026-07-01', '2026-07-31']] as [$a, $b]) $said[$world][] = json_encode($build($a, $b));
            } finally {
                DB::rollBack();
            }
        }
        $base = array_map(fn (array $p) => json_encode($build(...$p)), [$june, ['2026-05-01', '2026-07-31'], ['2026-07-01', '2026-07-31']]);
        $this->assertSame(['قيدٌ مسحوب', 'مؤرشفة'], array_keys(array_filter($said, fn (array $x) => $x === $base)), 'حالٌ لم تغيّر شيئاً فلا تقيس شيئاً. وهاتان حقُّهما ألّا تُغيّرا');
        // ما يسأل عن المخطّط لا عن صفّ
        $read = array_values(array_filter(array_keys($read), fn (string $t) => \App\Support\Platform\SchemaCache::hasTable($t)));
        sort($read);
        $from = array_filter($from, fn (array $of) => array_intersect(array_keys($of), $read) !== []);
        $this->assertSame([], array_values(array_diff($read, array_keys(Hands::READS))), 'جداولُ تقرؤها القوائمُ ولم يُقل فيها شيء في Hands::READS');
        $this->assertSame([], array_values(array_diff(array_keys(Hands::READS), $read)), 'جداولُ في Hands::READS لا تُقرأ');
        $this->assertSame([], array_values(array_filter(array_keys($from), fn (string $f) => ! str_starts_with($f, 'Group/') && ! in_array($f, self::OUTSIDE, true))), 'قارئٌ خارجَ المجموعات لا تُقرأ شيفرتُه (OUTSIDE)');
        foreach (Hands::READS as $t => $how) is_array($how) ? $this->assertSame([], array_diff($how, array_keys(Hands::WHY)), $t) : $this->assertGreaterThan(20, mb_strlen($how), $t);
        $said = array_merge(...array_values(array_filter(Hands::READS, 'is_array')));
        $this->assertSame([], array_values(array_diff(array_keys(Hands::WHY), $said, ['prepared'])), 'سببٌ لا جدولَ له');
    }

    /** والشيفرةُ نفسُها: جدولٌ أو نموذجٌ يُقرأ في فرعٍ لم يُشغَّل يُسقط هذا */
    public function test_every_table_named_in_the_code_of_a_run_is_counted_or_declared_harmless(): void
    {
        $files = array_map(fn (string $p) => 'Group/' . basename($p, '.php'), glob(app_path('Support/Group/*.php')) ?: []);
        $this->assertGreaterThan(20, count($files));
        $loose = $aside = [];
        foreach ([...$files, ...self::OUTSIDE] as $f) {
            foreach (self::namedIn((string) file_get_contents(app_path("Support/{$f}.php"))) as $t) {
                if (isset(self::ASIDE[$f][$t])) $aside[$f][$t] = true;
                elseif (! isset(Hands::READS[$t])) $loose[] = "{$f}: {$t}";
            }
        }
        $this->assertSame([], $loose, 'جداولُ في شيفرة القوائم لم يُقل فيها شيء: لا في Hands::READS ولا في ASIDE');
        foreach (self::ASIDE as $f => $of) $this->assertSame([], array_values(array_diff(array_keys($of), array_keys($aside[$f] ?? []))), "{$f}: في ASIDE ما لم يعد فيه");
    }

    /** الماسحُ نفسُه يرى ما يُراد أن يراه */
    public function test_the_scan_sees_each_way_of_reading(): void
    {
        $seen = fn (string $code) => self::namedIn("<?php\nuse App\\Models\\Employee;\nuse App\\Models\\Group\\{GroupRun, GroupEntry as Row};\nclass X { const T = 'x'; function y() { {$code} } }");
        foreach (["DB::table('payroll')->get();" => ['payroll'], 'DB::table("payroll as p");' => ['payroll'], "\$q->from('payroll');" => ['payroll'], "\$q->leftJoin('payroll', 'a', 'b');" => ['payroll'], 'DB::table($t);' => ['؟ $t'], "DB::select('select 1 from payroll');" => ['payroll'],
            'Employee::query()->get();' => ['employees'], 'Employee::find(1);' => ['employees'], '(new Employee)->newQuery();' => ['employees'], 'GroupRun::where(1);' => ['company_group_runs'], 'Row::count();' => ['company_group_entries'], '\App\Models\Employee::query();' => ['employees'],
            'app(Employee::class);' => ['employees'], 'fn (Employee $e) => 1;' => [], 'return Employee::SOME;' => []] as $code => $want) $this->assertSame($want, $seen($code), $code);
    }

    /** @return list<string> */
    private static function tablesOf(string $sql): array
    {
        preg_match_all('/\b(?:from|join)\s+[`"]?(\w+)[`"]?(?!\s*\()/i', $sql, $m);

        return array_map('strtolower', $m[1]);
    }

    /** الجداولُ والنماذجُ التي تُسأل في شيفرة. وما سُمّي بمتغيّرٍ يعود بعلامة استفهام @return list<string> */
    private static function namedIn(string $code): array
    {
        $code = implode('', array_map(fn (\PhpToken $t) => $t->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $t->text, \PhpToken::tokenize($code)));
        $out = [];
        // (الجدولُ الفرعيُّ استعلامٌ يُقرأ من أصله، و`static::table` ليست قراءة)
        preg_match_all('/(?:\bDB::table|->(?:from|join|leftJoin|rightJoin|crossJoin|table))\(\s*([^,)]+)/', $code, $m);
        foreach ($m[1] as $x) $out[] = preg_match('/^[\'"](\w+)(?:\s+as\s+\w+)?[\'"]$/', trim($x), $n) ? $n[1] : '؟ ' . trim($x);
        preg_match_all('/\bDB::(?:select|selectOne|scalar|statement)\(\s*([\'"])(.*?)\1/s', $code, $m);
        foreach ($m[2] as $x) array_push($out, ...self::tablesOf($x));
        $known = [];
        preg_match_all('/^use (App\\\\Models\\\\[\w\\\\]+?)(?:\\\\\{([^}]+)\}|(?: as (\w+))?);/m', $code, $m, PREG_SET_ORDER);
        foreach ($m as $u) {
            foreach (($u[2] ?? '') !== '' ? array_map('trim', explode(',', $u[2])) : [''] as $one) {
                [$name, $as] = explode(' as ', $one) + [1 => null];
                $class = $one === '' ? $u[1] : $u[1] . '\\' . $name;
                $known[$as ?? $u[3] ?? class_basename($class)] = $class;
            }
        }
        // نداءٌ ساكنٌ أو إنشاءٌ أو اسمُ الصنف يُمرَّر. وما ذُكر نوعاً أو ثابتاً ليس قراءة
        preg_match_all('/(?<![\w\\\\])(\\\\?App\\\\Models\\\\[\w\\\\]+|[A-Z]\w*)::(?:[a-z]\w*)|\bnew\s+(\\\\?App\\\\Models\\\\[\w\\\\]+|[A-Z]\w*)/', preg_replace('/^use .*$/m', '', $code) ?? '', $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $c = ltrim($x[1] !== '' ? $x[1] : $x[2], '\\');
            $class = str_starts_with($c, 'App\\Models\\') ? $c : ($known[$c] ?? null);
            if ($class !== null && is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) $out[] = (new $class())->getTable();
        }

        return array_values(array_unique($out));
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
