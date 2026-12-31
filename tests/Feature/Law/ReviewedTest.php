<?php

namespace Tests\Feature\Law;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\Client;
use App\Models\Company;
use App\Models\Document;
use App\Models\FinDocument;
use App\Models\GovernanceAct;
use App\Models\HubNotification;
use App\Models\LegalDividendPayment;
use App\Models\LegalEntityGrant;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Ai\Brain\Brain;
use App\Support\Ai\Brain\BrainFiles;
use App\Support\Ai\Brain\PhpVectorStore;
use App\Support\Documents\Privilege;
use App\Support\Insights\KpiMath;
use App\Support\Law\ActDesk;
use App\Support\Law\Dividends;
use App\Support\Law\EntityScope;
use App\Support\Law\GrantDesk;
use App\Support\Law\LinkDesk;
use App\Support\Law\SpendPaper;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Settings;
use App\Support\Security\PermissionInspector;
use Tests\TestCase;

/** أشقّاءُ ما أثبتته المراجعةُ المستقلّة (Review28): الخطأُ نفسُه عند بقيّة الأبواب */
class ReviewedTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    private function text(User $u, string $module, string $id, string $kind = 'case'): string
    {
        hub_notify((string) $u->id, $kind, 'عن: السرُّ المكتوب', $module, $id);

        return hub_notification_text(User::findOrFail($u->id), HubNotification::where('user_id', $u->id)->where('record_id', $id)->firstOrFail());
    }

    public function test_what_belongs_to_the_whole_company_is_shut_at_every_door_to_who_is_limited(): void
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'export' => 1];
        $rows = ['acts' => $this->minutes(['title' => 'محضرٌ لا يُقرأ']), 'cases' => $this->lawsuit(['title' => 'قضيةٌ لا تُقرأ']),
            'letters' => LegalLetter::query()->create(['title' => 'كتابٌ لا يُقرأ', 'company_id' => $this->co->id, 'direction' => 'واردة', 'authority' => 'وزارة التجارة', 'handed_on' => '2027-03-01', 'ref_no' => '9'])];
        $role = fn (string $scope) => ['scope' => $scope, 'matrix' => ['acts' => $all, 'cases' => $all, 'letters' => $all, 'files' => ['v' => 1]]];
        $clients = $this->person(self::WRITE, null, $role('all'));
        $clients->update(['clients' => [Client::create(['name' => 'عميل'])->id]]);
        $free = $this->person(self::WRITE, null, $role('all'));
        foreach ([$this->person(self::WRITE, null, $role('proj')), User::findOrFail($clients->id)] as $u) {
            foreach ($rows as $m => $row) {
                $this->assertTrue(hub_can($free, $m, 'v'));
                foreach (['v', 'a', 'e', 'd', 'export'] as $op) $this->assertFalse(hub_can($u, $m, $op), "{$m}.{$op}");
                $this->assertStringContainsString('على مستوى الشركة', PermissionInspector::explain($u, $m, 'v')['reason']);
                foreach ([route('m.index', $m), route('m.show', [$m, $row->id]), route('m.edit', [$m, $row->id])] as $url) $this->assertContains($this->actingAs($u)->get($url)->status(), [403, 404], $url);
                $this->actingAs($u)->get(route('search', ['q' => $row->title]))->assertDontSee(route('m.show', [$m, $row->id]));
            }
        }
        foreach ($rows as $m => $row) {
            $this->app['auth']->forgetGuards();
            $this->phone($free)->getJson('/api/mobile/v1/' . $m . '/' . $row->id)->assertOk();
            $this->app['auth']->forgetGuards();
            $h = $this->phone(User::findOrFail($clients->id));
            $this->assertContains($h->getJson('/api/mobile/v1/sync/' . $m)->status(), [403, 404], $m);
            $r = $h->getJson('/api/mobile/v1/' . $m . '/' . $row->id);
            $this->assertContains($r->status(), [403, 404], $m);
            $this->assertStringNotContainsString((string) $row->title, $this->words($r));
        }
    }

    public function test_a_request_on_minutes_is_read_by_who_reads_minutes_while_the_feature_is_on(): void
    {
        $a = $this->minutes(['title' => 'السرُّ المكتوب']);
        $this->actingAs($by = $this->secretary());
        ActDesk::ask($by, $a, GovernanceAct::APPROVED);
        $ap = Approval::query()->sole();
        $see = ['matrix' => ['approvals' => ['v' => 1], 'acts' => ['v' => 1], 'files' => ['v' => 1]]];
        [$u, $limited] = [$this->person(self::READ, null, $see), $this->person(self::READ, null, $see)];
        $limited->update(['clients' => [Client::create(['name' => 'عميل'])->id]]);
        $count = fn (User $x) => hub_scope(Approval::query(), 'approvals', User::findOrFail($x->id))->count();
        $this->assertSame([1, 0], [$count($u), $count($limited)]);
        $this->assertStringContainsString('السرُّ', $this->text($u, 'approvals', (string) $ap->id, 'approval'));
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'أُطفئت');
        $this->assertSame([0, 0], [$count($u), $count($this->owner)]);
        $this->assertStringNotContainsString('السرُّ', hub_notification_text(User::findOrFail($u->id), HubNotification::where('user_id', $u->id)->firstOrFail()));
    }

    public function test_a_notification_does_not_name_a_record_of_a_company_its_reader_lost(): void
    {
        $u = $this->clerk();
        $c = $this->lawsuit();
        $p = \App\Models\Project::create(['name' => 'مشروع', 'company_id' => $this->co->id]);
        $own = \App\Models\Project::create(['name' => 'مشروعُه', 'company_id' => $this->co->id]);
        \Illuminate\Support\Facades\DB::table('projects')->where('id', $own->id)->update(['created_by' => $u->id]);
        foreach ([['cases', $c->id], ['projects', $p->id], ['projects', $own->id]] as [$m, $id]) $this->assertStringContainsString('السرُّ', $this->text($u, $m, (string) $id));
        $u->update(['companies' => [$this->sister->id]]);
        $now = User::findOrFail($u->id);
        $say = fn (string $id) => str_contains(hub_notification_text($now, HubNotification::where('user_id', $u->id)->where('record_id', $id)->firstOrFail()), 'السرُّ');
        $this->assertSame([false, false, true], [$say((string) $c->id), $say((string) $p->id), $say((string) $own->id)]);
        // ودفعةً واحدةً كما في صفحته
        $this->actingAs($now)->get(route('notifications.index'))->assertOk()->assertSee('لم يعد متاحاً لك');
    }

    public function test_every_saved_number_leaves_out_companies_whose_feature_is_off(): void
    {
        $this->minutes();
        $this->lawsuit();
        $of = fn (string $m) => KpiMath::metric(['module' => $m, 'agg' => 'count'])['value'];
        $this->assertSame([1.0, 1.0], [$of('cases'), $of('acts')]);
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'أُطفئت');
        $this->assertSame([0.0, 0.0], [$of('cases'), $of('acts')]);
    }

    public function test_who_changed_the_companys_identity_while_a_link_waited_does_not_verify_it(): void
    {
        $e = $this->entity(['status' => 'draft']);
        [$one, $other] = [$this->person(self::WRITE), $this->person(self::WRITE)];
        foreach ([$one, $other] as $u) LegalEntityGrant::query()->create(['legal_entity_id' => $e->id, 'user_id' => $u->id, 'areas' => ['private', 'write'], 'purpose' => 'كتابةُ الملفّ', 'starts_on' => '2027-01-01']);
        $this->confirmed($this->owner);
        $l = LinkDesk::propose($this->owner, $e, (string) $this->co->id, null, false);
        $this->actingAs($one);
        Company::findOrFail($this->co->id)->update(['reg_no' => '777']);
        $this->assertNotNull(LinkDesk::unverifiable($one, $l->fresh()));
        $this->assertNull(LinkDesk::unverifiable($other, $l->fresh()));
        // وما ليس من الهويّة لا يمنعه
        $this->actingAs($other);
        Company::findOrFail($this->co->id)->update(['currency' => 'USD']);
        $this->assertNull(LinkDesk::unverifiable($other, $l->fresh()));
    }

    public function test_who_put_or_replaced_the_signed_paper_does_not_approve_the_minutes(): void
    {
        $a = $this->minutes();
        [$put, $replaced, $free] = [$this->approver(), $this->approver(), $this->approver()];
        $this->actingAs($replaced);
        Document::findOrFail($a->document_id)->update(['att_id' => 'hub/another.pdf']);
        Attachment::create(['module' => 'files', 'record_id' => $a->document_id, 'path' => 'hub/more.pdf', 'original_name' => 'more.pdf', 'checksum' => 'bb', 'uploaded_by' => $put->id]);
        $this->actingAs($by = $this->secretary());
        ActDesk::ask($by, $a, GovernanceAct::APPROVED);
        foreach ([$put, $replaced] as $u) {
            $this->actingAs($u)->get(route('m.show', ['acts', $a->id]))->assertOk()->assertDontSee('value="approve"', false);
            $this->confirmed($u)->from('/')->post(route('law.minute', $a->id), ['do' => 'approve', 'seen' => ActDesk::seen($a->fresh())])->assertForbidden();
        }
        $this->confirmed($free)->from('/')->post(route('law.minute', $a->id), ['do' => 'approve', 'seen' => ActDesk::seen($a->fresh())])->assertSessionHasNoErrors();
        $this->assertSame(GovernanceAct::APPROVED, $a->fresh()->status);
    }

    public function test_an_outgoing_payment_whose_paid_was_left_at_zero_is_paid(): void
    {
        $paper = fn (array $a) => FinDocument::create($a + ['doc_no' => 'P-' . (FinDocument::count() + 1), 'kind' => 'دفعة صادرة', 'company_id' => $this->co->id, 'date' => '2027-03-04', 'total' => '250.000', 'currency' => 'KWD', 'state' => 'معتمدة'])->fresh();
        $of = fn (array $a) => array_map(fn ($x) => (string) \Brick\Math\BigDecimal::of((string) $x)->toScale(3), array_values(array_intersect_key(SpendPaper::read($paper($a), (string) $this->co->id), ['paid' => 1, 'owed' => 1])));
        $this->assertSame(['250.000', '0.000'], $of(['paid' => '0']));
        $this->assertSame(['250.000', '0.000'], $of(['paid' => '0', 'kind' => 'مصروف', 'state' => 'مدفوعة']));
        $this->assertSame(['100.000', '150.000'], $of(['paid' => '100']));
        $this->assertSame(['0.000', '250.000'], $of(['paid' => '0', 'kind' => 'مصروف']));
    }

    public function test_a_narrower_giver_neither_replaces_nor_ends_a_wider_grant(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $to = $this->person(self::WRITE, [$this->sister->id]);
        $giver = $this->person(self::READ + ['lawGrant' => 1]);
        $this->confirmed($this->owner);
        $wide = GrantDesk::give($this->owner, $e, ['user' => (string) $to->id, 'purpose' => 'مراجعةُ عقد التأسيس', 'areas' => ['private']]);
        $this->confirmed($giver);
        $this->assertArrayHasKey('user', $this->refusal(fn () => GrantDesk::give($giver, $e, ['user' => (string) $to->id, 'purpose' => 'قراءةٌ فقط من اليوم'])));
        $this->assertArrayHasKey('grant', $this->refusal(fn () => GrantDesk::takeBack($giver, $e, (string) $wide->id, 'لا حاجةَ لها')));
        $this->assertNull($wide->fresh()->revoked_at);
        $this->confirmed($this->owner);
        GrantDesk::give($this->owner, $e, ['user' => (string) $to->id, 'purpose' => 'قراءةٌ فقط من اليوم']);
        $this->confirmed($giver);
        GrantDesk::give($giver, $e, ['user' => (string) $to->id, 'purpose' => 'قراءةٌ حتى نهاية الشهر', 'until' => '2027-03-31']);
        $this->assertSame(1, LegalEntityGrant::standing()->count());
    }

    public function test_what_was_paid_under_a_name_no_longer_among_the_owners_stops_the_next_payment(): void
    {
        $this->linked($e = $this->entity(), $this->co);
        $salem = $this->fact($e, 'shareholder', ['name' => 'سالم الراشد', 'percentage' => '100']);
        $a = $this->approved($this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']));
        $clerk = $this->secretary();
        $pay = fn (string $to, string $amount) => $this->actingAs($clerk)->from('/')->post(route('law.minute', $a->id), ['do' => 'pay', 'owner' => $to, 'amount' => $amount, 'paid_on' => '2027-03-05', 'reference' => 'TR-' . $amount]);
        $pay((string) $salem->id, '500')->assertSessionHasNoErrors();
        $salem->forceFill(['withdrawn_at' => now()])->save();
        $huda = $this->fact($e, 'shareholder', ['name' => 'هدى الراشد', 'percentage' => '100']);
        $now = Dividends::of($clerk, $a->fresh());
        $this->assertSame([1, false, '0'], [$now['stray'], $now['payable'], $now['owners'][0]['paid']]);
        $pay((string) $huda->id, '100')->assertSessionHasErrors('do');
        $this->actingAs($clerk)->get(route('m.show', ['acts', $a->id]))->assertOk()->assertSee('لا يُعرف لمن هي من ملّاك يوم القرار')->assertDontSee('name="owner"', false);
        $this->assertSame(1, LegalDividendPayment::count());
    }

    public function test_two_holdings_of_one_person_are_paid_as_one(): void
    {
        $this->linked($e = $this->entity(), $this->co);
        $own = fn (string $share, string $from) => $this->fact($e, 'shareholder', ['name' => 'سالم الراشد', 'identifier' => '285010112345', 'percentage' => $share], $from);
        [$one, $two] = [$own('30', '2024-01-01'), $own('70', '2025-01-01')];
        $a = $this->approved($this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']));
        $clerk = $this->secretary();
        $pay = fn (string $to, string $amount) => $this->actingAs($clerk)->from('/')->post(route('law.minute', $a->id), ['do' => 'pay', 'owner' => $to, 'amount' => $amount, 'paid_on' => '2027-03-05', 'reference' => 'TR-' . $amount]);
        $pay((string) $one->id, '900')->assertSessionHasNoErrors();
        $pay((string) $two->id, '101')->assertSessionHasErrors('amount');
        $pay((string) $two->id, '100')->assertSessionHasNoErrors();
    }

    public function test_a_privileged_paper_leaves_the_file_index_when_marked_and_does_not_enter_it(): void
    {
        Settings::put('brain.files', '1', 'test');
        $p = \App\Models\Project::create(['name' => 'مشروع', 'company_id' => $this->co->id]);
        [$secret, $plain] = [$this->paper('projects', (string) $p->id), $this->paper('projects', (string) $p->id, 'عرض.txt')];
        PhpVectorStore::ensureTable();
        $row = fn (Attachment $f) => ['module' => 'projects', 'record_id' => (string) $p->id, 'field' => BrainFiles::PREFIX . $f->id, 'chunk' => 0, 'company_id' => (string) $this->co->id, 'vector' => [1.0, 0.0], 'hash' => 'h', 'model' => 'm'];
        Brain::store()->upsert([$row($secret), $row($plain)]);
        $this->assertCount(2, BrainFiles::of('projects')[(string) $p->id]);
        $this->actingAs($by = $this->counsel());
        Privilege::mark($by, $secret, 'مشورةُ المكتب في النزاع');
        $this->assertSame([BrainFiles::PREFIX . $plain->id . '#0'], array_keys(Brain::store()->hashes('projects', (string) $p->id)));
        $this->assertSame([(string) $plain->id], array_map(fn ($f) => (string) $f->id, BrainFiles::of('projects')[(string) $p->id]));
    }
}
