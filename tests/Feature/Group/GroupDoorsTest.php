<?php

namespace Tests\Feature\Group;

use App\Models\Group\CompanyGroupMember;
use App\Models\User;
use App\Support\Group\GroupDesk;
use App\Support\Group\Groups;
use App\Support\Group\Interests;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** D-026: لا اسمَ لمجموعةٍ ولا وجودَ لها عند من لا يصل إلى أعضائها كلِّهم في فترتها، والنِّسبُ من سجلِّ الملّاك في يومها */
class GroupDoorsTest extends TestCase
{
    use GroupFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGroup();
    }

    private function sees(User $u, string $day = '2026-07-15'): bool
    {
        $page = $this->actingAs($u)->get('/company-groups/' . $this->group->id . '?day=' . $day);
        $listed = str_contains((string) $this->actingAs($u)->get('/company-groups')->getContent(), 'مجموعة الواحة');
        if ($day === '2026-07-15') $this->assertSame($page->status() === 200, $listed, 'القائمةُ والصفحةُ بابٌ واحد');

        return $page->status() === 200;
    }

    public function test_only_who_reaches_every_member_knows_the_group_exists(): void
    {
        $this->assertTrue($this->sees($this->member()));
        $this->assertTrue($this->sees($this->owner));
        foreach (['أمّ' => [$this->head], 'ابنة' => [$this->sub], 'غريبة' => [$this->stranger]] as $who => $some) $this->assertFalse($this->sees($this->member($some)), $who);

        // والغيابُ والمنعُ سواء
        $u = $this->member([$this->head]);
        $gone = $this->actingAs($u)->get('/company-groups/00000000-0000-4000-8000-000000000001');
        $shut = $this->actingAs($u)->get('/company-groups/' . $this->group->id);
        $this->assertSame([404, 404], [$gone->status(), $shut->status()]);
        $this->assertStringNotContainsString('المصنع', (string) $shut->getContent());
    }

    public function test_without_the_permission_or_with_a_narrower_account_nothing_opens(): void
    {
        $none = $this->member(null, ['companies' => ['v' => 1]]);
        $this->actingAs($none)->get('/company-groups')->assertForbidden()->assertDontSee('مجموعة الواحة');
        $this->actingAs($this->member(null, [], ['scope' => 'proj']))->get('/company-groups')->assertForbidden();
        $client = $this->member();
        $client->update(['clients' => ['00000000-0000-4000-8000-00000000000c']]);
        $this->actingAs($client->fresh())->get('/company-groups')->assertForbidden();
    }

    /** من سُحب منه الجمعُ يُقال له لماذا، ولا تُعرض له مجموعةٌ فارغة، ولا يُخبَر بقوائمَ تنتظر */
    public function test_who_may_not_combine_companies_reads_no_group(): void
    {
        $u = $this->member(null, [], ['flags' => ['combine' => 0]]);
        $this->assertSame([], Groups::reach($u));
        $this->assertSame(Groups::ONE, \App\Support\Group\Statement::denied($u));
        $this->actingAs($u)->withSession(['hub.company' => (string) $this->head->id]);
        foreach (['/company-groups', '/company-groups/' . $this->group->id] as $at) $this->get($at)->assertForbidden()->assertSee(Groups::ONE)->assertDontSee('مجموعة الواحة');
        $this->assertTrue($this->sees($this->member(null, [], ['flags' => ['combine' => 1]])));
    }

    public function test_the_feature_off_for_one_member_shuts_the_group_for_everyone(): void
    {
        CompanyFeatures::set($this->owner, Groups::FEATURE, (string) $this->sub->id, false, 'تجربة');
        $u = $this->member();
        $this->assertFalse($this->sees($u));
        $this->actingAs($this->owner)->get('/company-groups/' . $this->group->id)->assertNotFound();
        $this->actingAs($this->owner)->get('/company-groups')->assertSee('لا تُفتح لأحد')->assertSee('المصنع');
        $this->actingAs($u)->get('/company-groups')->assertOk()->assertDontSee('مجموعة الواحة')->assertDontSee('لا تُفتح لأحد');
    }

    public function test_a_member_that_left_counts_for_the_days_it_was_in(): void
    {
        $this->joined($this->group, $this->stranger, '2026-02-01', '2026-03-31');
        $u = $this->member();
        $this->assertTrue($this->sees($u));
        $this->assertTrue($this->sees($u, '2026-01-31'));
        foreach (['2026-02-01', '2026-03-31'] as $day) $this->assertFalse($this->sees($u, $day));
        $this->assertTrue($this->sees($u, '2026-04-01'));
        // ولا تمرّ فترةٌ تمسُّ يوماً من أيّامه
        $this->assertFalse(Groups::query($u, '2026-03-31', '2026-04-30')->exists());
        $this->assertTrue(Groups::query($u, '2026-04-01', '2026-04-30')->exists());
        // ومن لا يعرف أعضاءَها كلَّهم لا يغيّرها، ولا يُقال له لماذا
        $page = $this->actingAs($u)->get('/company-groups/' . $this->group->id)->assertDontSee('الغريبة')->assertDontSee('ضُمّ شركة');
        $page->assertOk();
        $this->actingAs($u)->post('/company-groups/' . $this->group->id, ['do' => 'rename', 'name' => 'غيرُها'])->assertNotFound();
        $this->assertSame('مجموعة الواحة', $this->group->fresh()->name);
    }

    public function test_starting_and_changing_a_group(): void
    {
        $u = $this->member([$this->head, $this->stranger]);
        $ask = ['name' => 'الثانية', 'head' => $this->head->id, 'members' => [$this->stranger->id], 'from' => '2026-01-01', 'basis' => 'تعيّن مديرها'];
        $this->actingAs($u)->post('/company-groups', ['members' => [$this->sub->id]] + $ask)->assertSessionHasErrors('members');
        $this->actingAs($u)->post('/company-groups', ['basis' => ''] + $ask)->assertSessionHasErrors('basis');
        $this->actingAs($this->member([$this->head, $this->stranger], ['entries' => ['v' => 1]]))->post('/company-groups', $ask)->assertForbidden();
        $this->assertDatabaseCount('company_groups', 1);
        $this->actingAs($u)->post('/company-groups', $ask)->assertRedirect()->assertSessionHas('ok');

        $o = $this->owner;
        $in = CompanyGroupMember::query()->where('group_id', $this->group->id)->where('company_id', $this->sub->id)->firstOrFail();
        $this->actingAs($o)->post('/company-groups/' . $this->group->id, ['do' => 'add', 'company' => $this->sub->id, 'from' => '2026-05-01', 'basis' => 'x'])->assertSessionHasErrors('company');
        $this->actingAs($o)->post('/company-groups/' . $this->group->id, ['do' => 'add', 'company' => $this->stranger->id, 'from' => '2025-12-31', 'basis' => 'x'])->assertSessionHasErrors('from');
        $this->actingAs($o)->post('/company-groups/' . $this->group->id, ['do' => 'end', 'member' => $in->id, 'to' => '2026-06-30', 'reason' => 'بيعت'])->assertSessionHas('ok');
        // تعود بعد خروجها، لا في يومه
        $this->actingAs($o)->post('/company-groups/' . $this->group->id, ['do' => 'add', 'company' => $this->sub->id, 'from' => '2026-06-30', 'basis' => 'x'])->assertSessionHasErrors('company');
        $this->actingAs($o)->post('/company-groups/' . $this->group->id, ['do' => 'add', 'company' => $this->sub->id, 'from' => '2026-07-01', 'basis' => 'عادت'])->assertSessionHas('ok');
        $head = CompanyGroupMember::query()->where('group_id', $this->group->id)->where('is_head', true)->firstOrFail();
        $this->actingAs($o)->post('/company-groups/' . $this->group->id, ['do' => 'end', 'member' => $head->id, 'to' => '2026-06-30', 'reason' => 'x'])->assertSessionHasErrors('member');
    }

    public function test_the_audit_of_a_group_names_nothing_to_a_stranger(): void
    {
        GroupDesk::act($this->owner, (string) $this->group->id, 'rename', ['name' => 'اسمٌ جديد']);
        $row = DB::table('audits')->where('action', GroupDesk::AUDIT)->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->assertNull($row->company_id);
        $auditor = $this->member([$this->head], [], ['flags' => ['audit' => 1]]);
        $this->assertFalse(\App\Support\Platform\Audit::scopedQuery($auditor)->where('audits.id', $row->id)->exists());
        $this->assertStringNotContainsString('اسمٌ جديد', (string) json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    public function test_shares_come_from_the_register_on_the_day_directly_and_through_members(): void
    {
        [$h, $s] = [$this->entityOf($this->head, 'القابضة ذ.م.م'), $this->entityOf($this->sub, 'المصنع ذ.م.م')];
        $ask = fn (string $day, array $ids) => (new Interests((string) $this->head->id, $ids, $day))->all();
        $two = [(string) $this->head->id, (string) $this->sub->id];
        $this->assertSame(null, $ask('2026-06-30', $two)[$this->sub->id]['percent']);   // سجلٌّ فارغ: مجهولٌ لا مئة

        $this->owns($s, 'القابضة', '80', $h, [], '2025-01-01', '2026-03-31');
        $this->owns($s, 'شريك', '20', null, [], '2025-01-01', '2026-03-31');
        $this->owns($s, 'القابضة', '62.5', $h, [], '2026-04-01');
        $this->owns($s, 'شريك', '37.5', null, [], '2026-04-01');
        $this->assertSame(['80', '62.5'], [$ask('2026-03-31', $two)[$this->sub->id]['percent'], $ask('2026-04-01', $two)[$this->sub->id]['percent']]);

        // حفيدةٌ: للأمّ ١٠٪، وللابنة ٦٠٪ من ٦٢٫٥٪
        $x = $this->entityOf($this->stranger, 'الغريبة ذ.م.م');
        $this->owns($x, 'القابضة', '10', $h);
        $this->owns($x, 'المصنع', '60', $s);
        $this->owns($x, 'آخر', '30');
        $three = [...$two, (string) $this->stranger->id];
        $this->assertSame('47.5', $ask('2026-06-30', $three)[$this->stranger->id]['percent']);
        // وبلا الابنة في المجموعة لا يُعدّ ما تملكه
        $this->assertSame('10', $ask('2026-06-30', [(string) $this->head->id, (string) $this->stranger->id])[$this->stranger->id]['percent']);
    }

    public function test_a_register_that_does_not_say_leaves_the_share_unknown_with_its_reason(): void
    {
        [$h, $s] = [$this->entityOf($this->head, 'القابضة ذ.م.م'), $this->entityOf($this->sub, 'المصنع ذ.م.م')];
        $why = fn () => (new Interests((string) $this->head->id, [(string) $this->head->id, (string) $this->sub->id], '2026-06-30'))->all()[$this->sub->id];
        $this->owns($s, 'القابضة', '70', $h);
        $this->assertNull($why()['percent']);
        $this->assertStringContainsString('بعضُ الملكية غيرُ معروف', (string) $why()['why']);
        $this->owns($s, 'القابضة ذ.م.م', '30');   // هي نفسُها بلا ربط: لا تُعدّ لغير المسيطرين
        $this->assertNull($why()['percent']);
        $this->assertStringContainsString('لم يُربط بكيانها', (string) $why()['why']);
        CompanyFeatures::set($this->owner, \App\Support\Law\EntityScope::FEATURE, (string) $this->sub->id, false, 'تجربة');
        $this->assertStringContainsString('غيرُ مفعَّل', (string) $why()['why']);
    }

    public function test_owners_are_private_and_the_share_is_too(): void
    {
        [$h, $s] = [$this->entityOf($this->head, 'القابضة ذ.م.م'), $this->entityOf($this->sub, 'المصنع ذ.م.م')];
        $this->owns($s, 'القابضة', '62.625', $h);
        $this->owns($s, 'شريك', '37.375');
        $this->actingAs($this->member())->get('/company-groups/' . $this->group->id)->assertSee('62.625%', false);
        $m = self::groupMatrix()['companies'];
        unset($m['lawPrivate']);
        $this->actingAs($this->member(null, ['companies' => $m]))->get('/company-groups/' . $this->group->id)->assertOk()->assertDontSee('62.625')->assertDontSee('نصيبُ الأمّ<', false);
    }

    public function test_membership_rows_are_ended_never_rewritten(): void
    {
        $m = CompanyGroupMember::query()->where('is_head', false)->firstOrFail();
        $this->expectException(\LogicException::class);
        $m->update(['from_day' => '2020-01-01']);
    }

    public function test_code_works_before_its_tables_exist(): void
    {
        foreach (['company_group_members', 'company_groups'] as $t) \Illuminate\Support\Facades\Schema::drop($t);
        \App\Support\Platform\SchemaCache::flush();
        $this->actingAs($this->owner)->get('/company-groups')->assertNotFound();
        $this->actingAs($this->member())->get('/')->assertSuccessful();
    }
}
