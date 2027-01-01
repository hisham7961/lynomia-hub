<?php

namespace Tests\Feature\Group;

use App\Models\Group\GroupRun;
use App\Models\HubNotification;
use App\Models\User;
use App\Support\Group\Entries;
use App\Support\Group\Groups;
use App\Support\Group\Runs;
use App\Support\Group\Statement;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** B-044: شخصان، وما رآه الثاني هو ما يعتمده، والمعتمدُ مجمَّدٌ ويقول إن تبدّل ما تحته */
class ConsolidationRunTest extends TestCase
{
    use \Tests\Feature\Mobile\MatchesMobileSpec, ConsolidationFixture;

    private User $maker;

    private User $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
        $this->maker = $this->member();
        $this->signer = $this->member(null, ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
        $this->ready($this->maker);
    }

    private function refused(callable $do): string
    {
        try {
            $do();
        } catch (ValidationException $e) {
            return (string) collect($e->errors())->flatten()->first();
        } catch (HttpException $e) {
            return $e->getStatusCode() . ' ' . $e->getMessage();
        }

        return 'مرّ';
    }

    private function approve(User $u, GroupRun $r): GroupRun
    {
        return Runs::decide($u, (string) $r->id, 'approve', $r->hash, null);
    }

    public function test_the_second_person_approves_and_nobody_acts_as_two(): void
    {
        $r = $this->submitted($this->maker);
        $this->assertStringStartsWith('403', $this->refused(fn () => $this->approve($this->maker, $r)));
        $this->maker->role->update(['flags' => ['approve' => 1]]);
        $this->assertStringContainsString('من أعدّ القوائمَ لا يعتمدها', $this->refused(fn () => $this->approve($this->maker->fresh(), $r)));

        // حسابٌ فتحه المُعدُّ: شخصٌ واحدٌ بحسابين
        $second = $this->member(null, [], ['flags' => ['approve' => 1]]);
        $second->forceFill(['password_set_by' => $this->maker->id])->save();
        $this->assertStringStartsWith('403', $this->refused(fn () => $this->approve($second->fresh(), $r)));

        $ok = $this->approve($this->signer, $r);
        $this->assertSame(['approved', (string) $this->signer->id], [$ok->state, $ok->decided_by]);
        $this->assertStringContainsString('حُسمت', $this->refused(fn () => $this->approve($this->signer, $r)));
    }

    public function test_the_owner_who_prepared_needs_another_too(): void
    {
        $r = $this->submitted($this->owner);
        $this->assertStringContainsString('ولو كان المالك', $this->refused(fn () => $this->approve($this->owner, $r)));
        $this->assertSame('approved', $this->approve($this->signer, $r)->state);
    }

    public function test_who_wrote_an_entry_of_the_run_does_not_approve_it(): void
    {
        Entries::write($this->signer, $this->group, ['kind' => 'other', 'title' => 'تصنيف', 'note' => 'x', 'lines' => [['line' => 'asset_cash', 'company' => (string) $this->head->id, 'debit' => '1'], ['line' => 'asset_receivable', 'company' => (string) $this->head->id, 'credit' => '1']]], [(string) $this->head->id, (string) $this->sub->id], ['2026-06-01', '2026-06-30']);
        $r = $this->submitted($this->maker);
        $this->assertStringContainsString('كتبتَ قيداً', $this->refused(fn () => $this->approve($this->signer, $r)));
        // والمالكُ هنا ضمّ الشركاتِ وكتب حصصَها في ١٥ يوليو، بعد أوّل الفترة، فليس الثاني (HandsTest)
        $this->assertSame('approved', $this->approve($this->member(null, [], ['flags' => ['approve' => 1]]), $r)->state);
    }

    public function test_only_what_was_seen_is_sent_and_only_what_stands_is_approved(): void
    {
        $hash = Statement::live($this->group, '2026-06-01', '2026-06-30')['hash'];
        $this->entry('2026-06-21', [[1, '777777', '0'], [4, '0', '777777']], [], $this->by);
        $this->assertStringContainsString('تبدّل ما تحت القوائم', $this->refused(fn () => Runs::submit($this->maker, $this->group, '2026-06-01', '2026-06-30', $hash, 'x')));
        $this->assertStringContainsString('لم تتطابق', $this->refused(fn () => $this->submitted($this->maker, '')));

        $r = $this->submitted($this->maker);
        $this->assertSame('لهذه الفترة قوائمُ تنتظر الاعتماد.', $this->refused(fn () => $this->submitted($this->maker)));
        $this->assertStringContainsString('ليست هذه القوائمَ التي فتحتَها', $this->refused(fn () => Runs::decide($this->signer, (string) $r->id, 'approve', str_repeat('0', 64), null)));
        $this->entry('2026-06-22', [[1, '3', '0'], [4, '0', '3']], [], $this->by);
        $this->assertStringContainsString('دفاترُ المصنع', $this->refused(fn () => $this->approve($this->signer, $r)));
        $this->assertSame('waiting', $r->fresh()->state);
    }

    public function test_an_incomplete_statement_is_neither_sent_nor_approved(): void
    {
        $r = $this->submitted($this->maker);
        $this->closedThrough($this->sub, '2026-05-31');
        $this->assertStringContainsString('ناقصة', $this->refused(fn () => $this->submitted($this->maker, 'x', '2026-05-01', '2026-06-30')));
        $this->assertStringContainsString('المصنع: دفاترُها مقفلةٌ', $this->refused(fn () => $this->approve($this->signer, $r)));
    }

    public function test_the_approved_stays_as_it_was_and_says_what_moved_beneath_it(): void
    {
        $r = $this->approve($this->signer, $this->submitted($this->maker));
        $was = $r->fresh()->content;
        $this->assertSame([], Runs::changes($this->maker, $r));
        $this->entry('2026-06-22', [[1, '3', '0'], [4, '0', '3']], [], $this->by);
        $this->owns($this->entity['head'], 'آخر', '100');   // لا يمسّ نسبةً في القوائم
        $this->assertSame(['دفاترُ المصنع'], Runs::changes($this->maker, $r));
        $this->settle($this->maker, ['equity_rate' => 'closing']);
        $this->joined($this->group, $this->company('الثالثة'), '2026-07-01');   // بعد الفترة
        $this->assertSame(['إعدادُ القوائم', 'دفاترُ المصنع'], Runs::changes($this->maker, $r));
        $this->assertSame($was, $r->fresh()->content);
        $page = $this->actingAs($this->maker)->get('/company-groups/runs/' . $r->id)->assertOk();
        $page->assertSee('تبدّل ما تحت هذه القوائم')->assertSee('دفاترُ المصنع')->assertSee('300.000');

        // والجديدةُ تحلّ محلَّها ولا تمحوها
        $n = $this->approve($this->signer, $this->submitted($this->maker));
        $this->assertNotNull($r->fresh()->replaced_at);
        $this->assertNull($n->fresh()->replaced_at);
        $this->expectException(\LogicException::class);
        $r->fresh()->update(['content' => '{}']);
    }

    public function test_a_stored_statement_that_was_altered_is_not_read(): void
    {
        $r = $this->submitted($this->maker);
        DB::table('company_group_runs')->where('id', $r->id)->update(['content' => str_replace('300.000', '999.000', $r->content)]);
        $this->expectException(\RuntimeException::class);
        $r->fresh()->frozen();
    }

    public function test_who_may_not_see_one_member_or_one_kind_of_figure_sees_none(): void
    {
        $r = $this->approve($this->signer, $this->submitted($this->maker));
        $to = ['/company-groups/runs/' . $r->id, '/company-groups/' . $this->group->id . '/statement?from=2026-06&to=2026-06', '/company-groups/' . $this->group->id . '/setup', '/company-groups/' . $this->group->id . '/entries?from=2026-06&to=2026-06'];
        $try = function (User $u) use ($to): array {
            return array_map(function (string $url) use ($u) {
                $p = $this->actingAs($u)->get($url);
                if ($p->status() !== 200) foreach (['300.000', '1,900.000', 'المصنع', 'مجموعة الواحة'] as $x) $this->assertStringNotContainsString($x, (string) $p->getContent());

                return $p->status();
            }, $to);
        };
        $this->assertSame([200, 200, 200, 200], $try($this->maker));
        foreach ([[$this->head], [$this->sub], [$this->stranger]] as $some) $this->assertSame([404, 404, 404, 404], $try($this->member($some)));
        // مبالغُ البنوك أو الضريبة أو القيودُ أو المستنداتُ محجوبة
        foreach (['banks' => ['v' => 1], 'entries' => [], 'fin' => [], 'accounts2' => []] as $m => $w) $this->assertSame([404, 403, 403, 403], $try($this->member(null, [$m => $w])), $m);
        $tax = $this->member(null, [], ['field_rules' => ['fin' => ['tax' => 'hide']]]);
        $this->assertSame([404, 403, 403, 403], $try($tax));

        // ثم أُطفئ ما تحت المحفوظ: لا يبقى جوابُه مفتوحاً
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], (string) $this->sub->id, false, 'تجربة');
        $this->actingAs($this->maker)->get($to[0])->assertNotFound();
        $this->actingAs($this->owner)->get($to[0])->assertNotFound();
        $this->booksOn($this->sub, $this->by);
        CompanyFeatures::set($this->owner, Groups::FEATURE, (string) $this->sub->id, false, 'تجربة');
        $this->assertSame([404, 404, 404, 404], $try($this->owner));
    }

    public function test_the_minority_is_for_who_sees_the_owners(): void
    {
        $r = $this->submitted($this->maker);
        $m = self::groupMatrix()['companies'];
        unset($m['lawPrivate']);
        $u = $this->member(null, ['companies' => $m]);
        $this->actingAs($u)->get('/company-groups/runs/' . $r->id)->assertOk()->assertSee('300.000')->assertDontSee('ومنه لغير المسيطرين')->assertDontSee('1,780.000')->assertDontSee('80%');
        $this->actingAs($this->maker)->get('/company-groups/runs/' . $r->id)->assertOk()->assertSee('ومنه لغير المسيطرين')->assertSee('1,780.000');
        // ولا يُعدّها ولا يعتمدها من لا يرى كلَّ ما فيها
        $this->assertFalse(Runs::mayPrepare($u, [(string) $this->head->id, (string) $this->sub->id]));
        // وسجلٌّ ناقصٌ لا يُشرح له
        $this->owns($this->entity['sub'], 'ثالث', '5', null, [], '2026-06-01');
        $page = '/company-groups/' . $this->group->id . '/statement?from=2026-06&to=2026-06';
        $this->actingAs($u)->get($page)->assertSee('نصيبُ الأمِّ فيها غيرُ معروف')->assertDontSee('مجموعُها فوق المئة');
        $this->actingAs($this->maker)->get($page)->assertSee('مجموعُها فوق المئة');
    }

    public function test_who_does_not_read_party_names_or_owners_is_told_neither(): void
    {
        $this->settle($this->maker);
        \App\Support\Group\Contacts::say($this->maker, collect([$this->by]), (string) $this->by->connection_id, 30, (string) $this->head->id, false, null);
        $this->partner(31, 'القابضة', $this->by);
        $this->entry('2026-06-28', [[1, '1', '0', ['partner_odoo_id' => 31]], [4, '0', '1', ['partner_odoo_id' => 31]]], [], $this->by);
        $page = '/company-groups/' . $this->group->id . '/statement?from=2026-06&to=2026-06';
        $this->actingAs($this->maker)->get($page)->assertSee('ولم يُقل أهي هي')->assertSee('هي «القابضة»');
        $u = $this->member(null, ['clients' => []]);
        $this->actingAs($u)->get($page)->assertOk()->assertSee('ولم يُقل أهي هي')->assertDontSee('هي «القابضة»');
        $this->actingAs($u)->get('/company-groups/' . $this->group->id . '/setup')->assertForbidden();
    }

    public function test_the_phone_reads_what_the_screen_reads(): void
    {
        $r = $this->submitted($this->maker);
        $at = fn (User $u) => $this->flushHeaders()->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
        $list = $this->assertMatchesSpec('mobile.ops.groups', $at($this->signer)->getJson('/api/mobile/v1/ops/groups')->assertOk());
        $this->assertSame([1, (string) $r->id, true], [$list->json('data.waiting'), $list->json('data.runs.0.id'), $list->json('data.runs.0.mine')]);
        $at($this->signer)->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.groups', true);
        $one = $this->assertMatchesSpec('mobile.ops.groups.run', $at($this->maker)->getJson('/api/mobile/v1/ops/groups/runs/' . $r->id)->assertOk());
        $this->assertSame('300.000', collect($one->json('data.income'))->firstWhere('label', 'ربحُ الفترة')['total']);
        $this->assertNotNull(collect($one->json('data.income'))->firstWhere('level', 'part'));
        $this->assertNotNull($one->json('data.why'));
        foreach ([$this->member([$this->head]), $this->member(null, ['banks' => ['v' => 1]])] as $u) {
            $at($u)->getJson('/api/mobile/v1/ops/groups/runs/' . $r->id)->assertNotFound();
            $no = $at($u)->getJson('/api/mobile/v1/ops/groups');
            $no->status() === 200 ? $no->assertJsonPath('data.runs', []) : $no->assertForbidden();
        }
    }

    public function test_the_backup_returns_the_approved_as_it_was(): void
    {
        $r = $this->approve($this->signer, $this->submitted($this->maker));
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/group-' . \Illuminate\Support\Str::random(8) . '.json'));
        try {
            $before = [$r->fresh()->content, $r->fresh()->hash];
            foreach (['company_group_runs', 'company_group_entries', 'company_group_setups', 'intercompany_contacts'] as $t) DB::table($t)->delete();
            $this->actingAs($this->owner);
            $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('hub:import', ['file' => $file]));
        } finally {
            @unlink($file);
        }
        $back = GroupRun::query()->findOrFail($r->id);
        $this->assertSame($before, [$back->content, $back->hash]);
        $this->assertSame([], Runs::changes($this->maker, $back));
    }

    public function test_the_group_opens_before_the_statements_tables_exist(): void
    {
        foreach (['company_group_runs', 'company_group_entries', 'company_group_setups', 'intercompany_contacts'] as $t) \Illuminate\Support\Facades\Schema::drop($t);
        \App\Support\Platform\SchemaCache::flush();
        $this->actingAs($this->maker)->get('/company-groups/' . $this->group->id)->assertOk()->assertDontSee('قوائمُها المالية');
        $this->actingAs($this->maker)->get('/company-groups/' . $this->group->id . '/statement')->assertNotFound();
    }

    public function test_the_screens_do_the_whole_round(): void
    {
        $at = '/company-groups/' . $this->group->id;
        $page = $this->actingAs($this->maker)->get($at . '/statement?from=2026-06&to=2026-06')->assertOk()->assertSee('أرسلها للاعتماد')->assertSee('20.000');
        preg_match('/name="seen" value="([0-9a-f]{64})"/', (string) $page->getContent(), $m);
        $this->actingAs($this->maker)->identityConfirmed()->post($at . '/statement', ['from' => '2026-06', 'to' => '2026-06', 'seen' => $m[1], 'note' => 'فاتورةٌ في الطريق'])->assertRedirect()->assertSessionHasNoErrors();
        $r = GroupRun::query()->firstOrFail();
        $told = HubNotification::query()->where('user_id', $this->signer->id)->where('kind', 'approval')->orderByDesc('id')->firstOrFail();
        $this->assertStringNotContainsString('الواحة', $told->text);
        $this->actingAs($this->signer)->flushSession()->post('/company-groups/runs/' . $r->id, ['do' => 'approve', 'seen' => $r->hash]);
        $this->assertSame('waiting', $r->fresh()->state, 'الاعتمادُ بعد تأكيد الهويّة');
        $this->actingAs($this->signer)->identityConfirmed()->post('/company-groups/runs/' . $r->id, ['do' => 'approve', 'seen' => $r->hash])->assertSessionHas('ok');
        $this->assertSame('approved', $r->fresh()->state);
        $this->actingAs($this->maker)->get($at)->assertSee('معتمدة');
    }

    /** قيدٌ أطولُ من أن يُعرف على من يقع: يُردّ عند كتابته، وما كان مكتوباً يوقف القوائم. لا رقمَ يخرج منه */
    public function test_an_entry_too_long_to_read_is_refused_and_stops_a_run_that_holds_it(): void
    {
        $u = $this->member();
        $sub = (string) $this->sub->id;
        $lines = [['line' => 'asset_cash', 'company' => (string) $this->head->id, 'debit' => '7', 'credit' => ''], ['line' => 'equity', 'company' => $sub, 'debit' => '', 'credit' => '7']];
        for ($i = 1; $i <= 9; $i++) array_push($lines, ['line' => 'expense', 'company' => $sub, 'debit' => (string) (10 ** $i), 'credit' => ''], ['line' => 'liability_payable', 'company' => $sub, 'debit' => '', 'credit' => (string) (10 ** $i)]);
        $in = ['from' => '2026-06', 'to' => '2026-06', 'kind' => 'other', 'title' => 'طويل', 'note' => 'ورقة'];
        $at = '/company-groups/' . $this->group->id . '/entries';
        $this->actingAs($u)->from($at)->post($at, $in + ['lines' => $lines])->assertSessionHasErrors('lines');
        $this->assertStringContainsString('اقسم القيد', session('errors')->first('lines'));
        $this->assertSame(1, \App\Models\Group\GroupEntry::query()->count());
        // وبسطرين أقلَّ يُكتب وتخرج القوائم
        $this->post($at, $in + ['lines' => array_slice($lines, 0, 18)])->assertSessionHasNoErrors();
        $this->assertSame([], self::why($this->built()));
        $e = \App\Models\Group\GroupEntry::query()->where('kind', 'other')->sole();
        \Illuminate\Support\Facades\DB::table('company_group_entries')->where('id', $e->id)->update(['lines' => json_encode(array_map(fn (array $l) => ['debit' => $l['debit'] ?: '0', 'credit' => $l['credit'] ?: '0'] + $l, $lines))]);
        $x = $this->built();
        $this->assertCount(1, self::why($x));
        $this->assertStringContainsString('اقسم القيد', self::why($x)[0]);
        $this->assertNull($x['minority']);
    }

    /** تحت كلِّ قيدٍ ما غيّره في كلِّ شركة، لمن يعتمد. والفحصُ لا يرى مبلغاً على شركةٍ غير شركته، وتقوله الصفحة */
    public function test_the_run_page_shows_what_each_entry_did_to_each_company(): void
    {
        $u = $this->member();
        [$head, $sub] = [(string) $this->head->id, (string) $this->sub->id];
        $write = fn (string $title, array $lines) => \App\Support\Group\Entries::write($u, $this->group, ['kind' => 'other', 'title' => $title, 'note' => 'ورقة', 'lines' => array_map(fn (array $l) => ['line' => $l[0], 'company' => $l[1], 'debit' => $l[2], 'credit' => $l[3]], $lines)], [$head, $sub], ['2026-06-01', '2026-06-30']);
        $write('بضاعةٌ لم تُبع', [['income', $sub, '61.5', ''], ['asset_current', $head, '', '61.5']]);
        $write('توزيعٌ في الطريق', [['asset_cash', $head, '48', ''], ['equity', $sub, '', '48']]);
        $write('توزيعٌ وصل', [['income_other', $head, '33', ''], ['equity', $sub, '', '33']]);
        $r = $this->submitted($u);
        $falls = array_column($r->frozen()['entries'], 'falls', 'title');
        $this->assertSame([['company' => $sub, 'worth' => '-61.500', 'result' => '-61.500']], array_map(fn (array $f) => ['company' => $f['company'], 'worth' => $f['worth'], 'result' => $f['result']], $falls['بضاعةٌ لم تُبع']));
        $page = preg_replace('/\s+/u', ' ', html_entity_decode(preg_replace('/<[^>]*>/', ' ', (string) $this->actingAs($this->signer)->get('/company-groups/runs/' . $r->id)->assertOk()->assertSee('مبلغاً كُتب على شركةٍ غير شركته')->assertSee('href="#cg-e"', false)->assertSee('id="cg-e"', false)->getContent())));
        $this->assertMatchesRegularExpression('/بضاعةٌ لم تُبع.+?ما غيّره في كلِّ شركة الشركة صافي أصولها ربحُها المصنع −61\.500 −61\.500/u', $page);
        $this->assertMatchesRegularExpression('/توزيعٌ في الطريق.+?ربحُها القابضة 48\.000 —/u', $page);
        $this->assertMatchesRegularExpression('/توزيعٌ وصل.+?ربحُها القابضة — −33\.000/u', $page);
        // وقوائمُ حُفظت قبل هذا تُفتح كما كانت
        $old = $r->frozen();
        foreach ($old['entries'] as $i => $x) unset($old['entries'][$i]['falls']);
        $html = view('companygroups._entry', ['e' => $old['entries'][0], 'names' => [$head => 'القابضة', $sub => 'المصنع'], 'labels' => [], 'title' => null])->render();
        $this->assertStringNotContainsString('ما غيّره', $html);
    }
}
