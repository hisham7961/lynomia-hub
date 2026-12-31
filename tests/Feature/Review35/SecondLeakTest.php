<?php

namespace Tests\Feature\Review35;

use App\Models\Group\GroupRun;
use App\Support\Group\Arrangements;
use App\Support\Group\Entries;
use App\Support\Group\Runs;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ج في المجموعة حتى آخر مارس، ولها قيدان وقوائمُ معتمَدة. من يصل إلى أ وب وحدَهما لا يعرف عنها شيئاً من أيِّ باب */
class SecondLeakTest extends TestCase
{
    use ReviewWorld;

    private GroupRun $old;

    private GroupRun $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
        foreach ([$this->head, $this->sub, $this->stranger] as $c) foreach ([EntityScope::FEATURE, Arrangements::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
        $s = $this->source($this->stranger, 'KWD');
        $this->synced($s);
        $this->booksOn($this->stranger, $s);
        $this->closedThrough($this->stranger, '2026-06-30');
        foreach (self::CHART as $id => [$code, $kind]) $this->account($id, $code, 'حساب ' . $code, $kind, $s);
        $this->entry('2026-03-05', [[1, '777123', '0'], [4, '0', '777123']], [], $s);
        $e = $this->entityOf($this->stranger, 'كيان الغريبة');
        $this->owns($e, 'القابضة', '100', $this->entity['head']);
        $m = $this->joined($this->group, $this->stranger, '2026-01-01');
        $this->ready($this->owner);
        $ids = array_map(fn ($c) => (string) $c->id, [$this->head, $this->sub, $this->stranger]);
        $this->settle($this->owner, ['investments' => [$ids[1] => 'carried', $ids[2] => 'none']]);
        DB::table('company_group_setups')->where('group_id', $this->group->id)->update(['investments' => json_encode([$ids[1] => 'carried', $ids[2] => 'none'])]);
        Entries::write($this->owner, $this->group, ['kind' => 'unrealised', 'title' => 'بضاعةُ الغريبة', 'note' => 'سرّيّ الغريبة', 'lines' => [['line' => 'income', 'company' => $ids[2], 'debit' => '654321'], ['line' => 'asset_cash', 'company' => $ids[0], 'credit' => '654321']]], $ids, ['2026-03-01', '2026-03-31']);
        $this->assertSame([], self::why($this->built('2026-03-01', '2026-03-31')));
        $maker = $this->member([$this->head, $this->sub, $this->stranger]);
        $this->old = $this->submitted($maker, 'ملاحظةُ الغريبة', '2026-03-01', '2026-03-31');
        $signer = $this->member([$this->head, $this->sub, $this->stranger], ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
        Runs::decide($signer, (string) $this->old->id, 'approve', $this->old->hash, null);
        $m->update(['to_day' => '2026-03-31', 'ended_at' => now(), 'ended_by' => $this->owner->id, 'end_reason' => 'بيعت الغريبة']);
        $this->now = $this->submitted($maker);
        Runs::decide($signer, (string) $this->now->id, 'approve', $this->now->hash, null);
    }

    private function clean(string $html, string $at): void
    {
        foreach (['الغريبة', (string) $this->stranger->id, '654,321', '777,123'] as $secret) $this->assertStringNotContainsString($secret, $html, $at);
        self::assertMaskedValueAbsent('654321', $html);
        self::assertMaskedValueAbsent('777123', $html);
    }

    public function test_no_door_speaks_of_the_member_that_left(): void
    {
        $g = '/company-groups/' . $this->group->id;
        $u = $this->member(null, ['okrs' => ['v' => 1]], ['flags' => ['audit' => 1]]);
        $open = [];
        foreach (['/company-groups', $g, $g . '?day=2026-02-15', $g . '/statement?from=2026-06&to=2026-06', $g . '/statement?from=2026-03&to=2026-03', $g . '/statement?from=2026-03&to=2026-06', $g . '/entries?from=2026-06&to=2026-06', $g . '/setup',
            '/company-groups/runs/' . $this->old->id, '/company-groups/runs/' . $this->now->id, '/intercompany?from=2026-03&to=2026-03', '/capital', '/admin/audit', '/admin/audit?q=' . $this->group->id, '/search?q=' . urlencode('بضاعة'), '/search?q=' . urlencode('الواحة'), '/search/mini?q=' . urlencode('بضاعة')] as $at) {
            $r = $this->actingAs($u)->get($at);
            $this->assertLessThan(500, $r->getStatusCode(), $at);
            $this->clean((string) $r->getContent(), $at);
            $open[$at] = $r->getStatusCode();
        }
        $this->assertSame([200, 200, 404], [$open[$g . '/statement?from=2026-06&to=2026-06'], $open['/company-groups/runs/' . $this->now->id], $open['/company-groups/runs/' . $this->old->id]], json_encode($open));
        $this->assertSame([(string) $this->now->id], Runs::of($u)->pluck('id')->map('strval')->all());
        // والجوال
        $h = $this->bearer($this->mobileLogin($u)['access_token']);
        $list = $this->withHeaders($h)->getJson('/api/mobile/v1/ops/groups')->assertOk();
        $one = $this->withHeaders($h)->getJson('/api/mobile/v1/ops/groups/runs/' . $this->now->id)->assertOk();
        $this->withHeaders($h)->getJson('/api/mobile/v1/ops/groups/runs/' . $this->old->id)->assertNotFound();
        foreach ([$list, $one] as $r) $this->clean(json_encode($r->json(), JSON_UNESCAPED_UNICODE), 'الجوال');
        $this->clean(json_encode($this->withHeaders($h)->getJson('/api/mobile/v1/search?q=' . urlencode('بضاعة'))->json(), JSON_UNESCAPED_UNICODE), 'بحثُ الجوال');
    }

    /** والأثرُ في السجلّ بلا اسمٍ ولا مبلغ، ولو لمن يقرؤه كلَّه */
    public function test_the_audit_log_keeps_no_amount_and_no_title(): void
    {
        $rows = json_encode(DB::table('audits')->whereIn('action', ['قوائم مجموعة', Entries::AUDIT, \App\Support\Group\Contacts::AUDIT, \App\Support\Group\Setups::AUDIT])->get(), JSON_UNESCAPED_UNICODE);
        $this->assertGreaterThan(100, strlen($rows));
        foreach (['654321', 'بضاعة', 'سرّيّ', 'ملاحظة'] as $x) $this->assertStringNotContainsString($x, $rows);
    }

    /** من حُجبت عنه الضريبةُ لا يفتح قوائمَ، حيّةً ولا محفوظةً ولا في مقارنةٍ ولا جوال */
    public function test_hidden_tax_closes_every_door(): void
    {
        $u = $this->member(null, ['okrs' => ['v' => 1]], ['field_rules' => ['fin' => ['tax' => 'hide']]]);
        $g = '/company-groups/' . $this->group->id;
        foreach ([$g . '/statement?from=2026-06&to=2026-06', $g . '/entries?from=2026-06&to=2026-06', $g . '/setup', '/company-groups/runs/' . $this->now->id] as $at) $this->assertContains($this->actingAs($u)->get($at)->getStatusCode(), [403, 404], $at);
        $this->assertCount(0, Runs::of($u));
        $this->assertSame([], \App\Support\Insights\Strategy\Capital\GroupComparison::of($u));
        $h = $this->bearer($this->mobileLogin($u)['access_token']);
        $this->assertContains($this->withHeaders($h)->getJson('/api/mobile/v1/ops/groups/runs/' . $this->now->id)->getStatusCode(), [403, 404]);
    }

    /** من لا يرى الملّاك لا يعرف نسبةً ولا نصيباً ولا عنوانَ قيدٍ من قوائمَ محفوظة */
    public function test_a_saved_run_hides_the_owners_and_the_entries(): void
    {
        $u = $this->member(null, ['companies' => ['v' => 1, 'groupView' => 1, 'lawView' => 1]]);
        $html = (string) $this->actingAs($u)->get('/company-groups/runs/' . $this->now->id)->assertOk()->getContent();
        foreach (['استثمارُ المصنع', 'عقدُ التأسيس', 'غير المسيطرين', '80%', 'لملّاك الأمّ'] as $x) $this->assertStringNotContainsString($x, $html);
        $h = $this->bearer($this->mobileLogin($u)['access_token']);
        $json = json_encode($this->withHeaders($h)->getJson('/api/mobile/v1/ops/groups/runs/' . $this->now->id)->assertOk()->json(), JSON_UNESCAPED_UNICODE);
        foreach (['استثمارُ المصنع', 'عقدُ التأسيس', 'المسيطرين', 'لملّاك'] as $x) $this->assertStringNotContainsString($x, $json);
    }
}
