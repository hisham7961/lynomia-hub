<?php

namespace Tests\Feature\Law;

use App\Models\Approval;
use App\Models\Decision;
use App\Models\GovernanceAct;
use App\Models\Meeting;
use App\Models\User;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Brain\Brain;
use App\Support\Insights\ActivityFeed;
use App\Support\Insights\CalendarFeed;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\Modules\RecordDesk;
use App\Support\Security\PermissionInspector;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** المحضرُ وحدةُ سجلٍّ خاصّة: لا تُقرأ بلا إذن الخاصّ من أيِّ باب، ولا تُكتب حالُها إلا من صفحتها، ولا يُعدّل بعد اعتماده */
class ActsTest extends TestCase
{
    use LawFixture;

    private const TITLE = 'محضرُ توزيعٍ لم يُعلن';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    /** ما يُقرأ من أبوابه كلِّها @return array<string, string> */
    private function doors(User $u, GovernanceAct $a): array
    {
        $this->travel(1)->minutes();
        $this->actingAs($u);
        $u->forceFill(['prefs' => ['cols' => ['acts' => ['title', 'amount', 'currency', 'status']]]])->save();
        $say = fn ($x) => json_encode($x, JSON_UNESCAPED_UNICODE);
        $export = $this->get(route('m.export', 'acts'));
        $out = ['list' => $this->get(route('m.index', 'acts'))->getContent(), 'record' => $this->get(route('m.show', ['acts', $a->id]))->getContent(),
            'file' => $export->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $export->streamedContent() : $export->getContent(),
            'search' => $this->get(route('search', ['q' => 'لم يُعلن']))->getContent(), 'calendar' => $say(CalendarFeed::range($u, now()->subMonth(), now()->addMonths(2), true)),
            'audit' => $this->get(route('audit.index', ['module' => 'acts']))->getContent(), 'feed' => $say(ActivityFeed::query($u)->get()->map(fn ($x) => [$x->name, $x->action])),
            'paper' => $this->get(route('m.show', ['files', $a->document_id]))->getContent(), 'entity' => $this->get(route('m.show', ['companies', $this->co->id]))->getContent()];
        $this->app['auth']->forgetGuards();
        $out['api'] = $say($this->withHeader('Authorization', 'Bearer ' . $this->apiToken($u))->getJson('/api/v1/acts')->json());
        $this->flushHeaders();

        return $out;
    }

    public function test_minutes_are_read_only_with_the_private_key(): void
    {
        $this->linked($this->entity(), $this->co);
        $a = $this->minutes(['title' => self::TITLE, 'effective_on' => '2027-03-20']);
        $may = $this->secretary(role: ['flags' => ['audit' => true]]);
        foreach ($this->doors($may, $a) as $door => $said) $this->assertStringContainsString(self::TITLE, $said, $door);
        // صلاحياتُ الوحدة كلُّها، وراءها إذنُ الخاصّ
        $not = $this->person(['v' => 1, 'lawView' => 1], null, ['matrix' => ['acts' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'approve' => 1, 'export' => 1, 'fieldsec' => 1], 'files' => ['v' => 1]], 'flags' => ['audit' => true, 'approve' => true]]);
        foreach ($this->doors($not, $a) as $door => $said) $this->assertStringNotContainsString(self::TITLE, $said, $door);
        $this->actingAs($not)->get(route('m.show', ['acts', $a->id]))->assertForbidden();
        $this->get(route('m.index', 'acts'))->assertForbidden();
        $this->post(route('m.store', 'acts'), ['title' => 'x', 'companyId' => $this->co->id, 'kind' => 'أخرى'])->assertForbidden();
        foreach (['v', 'a', 'e', 'd', 'approve', 'fieldsec'] as $op) $this->assertFalse(hub_can($not, 'acts', $op), $op);
        $this->assertStringNotContainsString('المحاضر الرسمية', json_encode(hub_nav($not), JSON_UNESCAPED_UNICODE));
        // ومن سأل القاعدةَ بلا أن يسأل عن الصلاحية لا يصله صفّ
        $this->assertSame(0, hub_scope(GovernanceAct::query(), 'acts', $not)->count());
        $this->assertSame(1, hub_scope(GovernanceAct::query(), 'acts', $may)->count());
        // وشرحُ الصلاحية يسمّي ما ينقص
        $why = json_encode(PermissionInspector::explain($not, 'acts', 'v'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('companies', $why);
        $this->assertStringContainsString('lawPrivate', $why);
        // ومحرّرُ الأدوار يقوله حيث تُمنح، فلا يُظنّ العرضُ كافياً
        $this->actingAs($this->owner)->get(route('roles.create'))->assertOk()->assertSee('ومعها «الخاصّ في الملف القانوني» في الشركات');
    }

    public function test_minutes_stay_in_their_company_and_vanish_with_the_feature(): void
    {
        $this->linked($this->entity(), $this->co);
        $a = $this->minutes(['title' => self::TITLE]);
        $there = $this->secretary(only: [$this->sister->id]);
        foreach ($this->doors($there, $a) as $door => $said) $this->assertStringNotContainsString(self::TITLE, $said, $door);
        $this->actingAs($there)->get(route('m.show', ['acts', $a->id]))->assertNotFound();
        $this->post(route('law.minute', $a->id), ['do' => 'ask'])->assertNotFound();
        $this->post(route('m.store', 'acts'), ['title' => 'x', 'companyId' => $this->co->id, 'kind' => 'أخرى'])->assertSessionHasErrors('companyId');
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        foreach ($this->doors($this->owner, $a) as $door => $said) if ($door !== 'audit') $this->assertStringNotContainsString(self::TITLE, $said, $door);
        $this->actingAs($this->owner)->post(route('law.minute', $a->id), ['do' => 'ask'])->assertNotFound();
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->sister->id, false, 'تجربة');
        $this->actingAs($this->owner)->get(route('m.index', 'acts'))->assertNotFound();
        $this->assertFalse(ModuleGate::isOn($this->owner, 'acts'));
    }

    public function test_the_distributed_amount_is_for_who_holds_the_sensitive_fields(): void
    {
        $a = $this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '48213.500', 'currency' => 'د.ك']);
        $this->assertStringContainsString('48,213', $this->doors($this->secretary(), $a)['record']);
        foreach ($this->doors($this->secretary(['v' => 1, 'e' => 1, 'export' => 1]), $a) as $door => $said) foreach (['48213', '48,213'] as $n) $this->assertMaskedValueAbsent($said, $n, $door);
    }

    public function test_what_minutes_say_goes_to_no_model_and_no_index(): void
    {
        $u = $this->secretary();
        $this->hubSetting('brain.scope', 'all');
        $this->assertTrue(hub_can($u, 'acts', 'v'));
        $this->assertArrayNotHasKey('acts', AskTools::catalog($u));
        $this->assertArrayNotHasKey('acts', Brain::sources());
    }

    public function test_what_cannot_be_is_refused(): void
    {
        $u = $this->secretary();
        $this->actingAs($u);
        $good = ['title' => 'قرارُ الشركاء', 'companyId' => $this->co->id, 'kind' => 'قرار شركاء'];
        $no = function (array $in, string $field) use ($good) {
            $n = GovernanceAct::count();
            $this->post(route('m.store', 'acts'), $in + $good)->assertSessionHasErrors($field);
            $this->assertSame($n, GovernanceAct::count());
        };
        $no(['companyId' => ''], 'companyId');
        $no(['amount' => '100', 'currency' => 'د.ك'], 'amount');
        $dividend = ['kind' => GovernanceAct::DIVIDEND];
        $no(['amount' => '100'] + $dividend, 'currency');
        $no(['amount' => '0', 'currency' => 'د.ك'] + $dividend, 'amount');
        $no(['amount' => '10.1255', 'currency' => 'د.ك'] + $dividend, 'amount');
        $no(['amount' => '10.125', 'currency' => 'دولار'] + $dividend, 'amount');
        // وما يستند إليه من الشركة نفسِها
        $no(['documentId' => $this->signed(['company_id' => $this->sister->id])->id], 'documentId');
        $no(['meetingId' => Meeting::create(['title' => 'اجتماعُ الأخت', 'dt' => '2027-03-01 10:00', 'company_id' => $this->sister->id])->id], 'meetingId');
        $no(['decisionId' => Decision::create(['title' => 'قرارُ الأخت', 'company_id' => $this->sister->id])->id], 'decisionId');
        // ورقمُ المحضر مرّةً واحدةً للشركة، ولغيرها رقمُها
        $this->post(route('m.store', 'acts'), ['minuteNo' => '14', 'documentId' => $this->signed()->id, 'amount' => '10.125', 'currency' => 'د.ك'] + $dividend + $good)->assertSessionHasNoErrors();
        $no(['minuteNo' => '14'], 'minuteNo');
        $this->minutes(['company_id' => $this->sister->id, 'document_id' => null]);
        $a = GovernanceAct::where('title', 'قرارُ الشركاء')->firstOrFail();
        $this->assertSame([GovernanceAct::DRAFT, [(string) $u->id]], [$a->status, $a->meta['prepared_by']]);
        // ومحضرٌ حُذف ثم أُخذ رقمُه لا يعود به
        $a->delete();
        $this->post(route('m.store', 'acts'), ['minuteNo' => '14'] + $good)->assertSessionHasNoErrors();
        $this->assertArrayHasKey('minuteNo', $this->refusal(fn () => GovernanceAct::onlyTrashed()->findOrFail($a->id)->restore()));
        // والنوعُ لا يتغيّر عن توزيع الأرباح وعليه مبلغُه
        $b = $this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '5', 'currency' => 'د.ك', 'minute_no' => '15']);
        $this->assertArrayHasKey('kind', $this->refusal(fn () => $b->fresh()->update(['kind' => 'قرار شركاء'])));
        $b->fresh()->update(['kind' => 'قرار شركاء', 'amount' => null, 'currency' => null]);
        // ولا إلى شركةٍ مطفأة
        $this->assertArrayHasKey('companyId', $this->refusal(fn () => $b->fresh()->update(['company_id' => $this->off->id, 'document_id' => null])));
    }

    public function test_no_form_card_import_or_version_writes_the_state(): void
    {
        $a = $this->minutes();
        $u = $this->secretary(['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'fieldsec' => 1, 'approve' => 1]);
        foreach ([$u, $this->owner] as $who) {
            $this->actingAs($who);
            $this->post(route('m.store', 'acts'), ['title' => 'من نموذجٍ ' . $who->id, 'companyId' => $this->co->id, 'kind' => 'أخرى', 'status' => 'معتمد'])->assertSessionHasNoErrors();
            $this->assertSame(GovernanceAct::DRAFT, GovernanceAct::where('title', 'من نموذجٍ ' . $who->id)->firstOrFail()->status);
            $this->put(route('m.update', ['acts', $a->id]), ['title' => $a->title, 'companyId' => $this->co->id, 'kind' => $a->kind, 'status' => 'معتمد', '_version' => $a->fresh()->version]);
            $this->post(route('m.bulk', 'acts'), ['do' => 'status', 'ids' => [$a->id], 'status' => 'معتمد']);
            $this->post(route('m.status', ['acts', $a->id]), ['status' => 'معتمد'])->assertForbidden();
            $this->app['auth']->forgetGuards();
            $this->withHeader('Authorization', 'Bearer ' . $this->apiToken($who))->patchJson('/api/v1/acts/' . $a->id, ['status' => 'معتمد']);
            $this->flushHeaders();
            $this->assertSame(GovernanceAct::DRAFT, $a->fresh()->status, $who->name);
        }
        // ولا كودٌ خارج مكتبها، ولو على محضرٍ جديد
        foreach ([fn () => $a->fresh()->update(['status' => 'معتمد']), fn () => $this->minutes(['status' => 'معتمد', 'minute_no' => null]),
            fn () => RecordDesk::writing('acts', 'غيرُه', fn () => $a->fresh()->update(['status' => 'معتمد'])), fn () => RecordDesk::writing('acts', $a->id, fn () => $a->fresh()->update(['status' => 'ملغى']))] as $do) $this->assertArrayHasKey('status', $this->refusal($do));
        $this->assertFalse(RecordDesk::writes('acts'));
        // ولا تُبدّل الأعمدةُ التي يختمها المكتبُ من نموذج
        $a->fresh()->update(['approved_by' => $u->id, 'approved_at' => now(), 'cancel_reason' => 'x']);
        $this->assertNull($a->fresh()->approved_at);
    }

    public function test_what_was_approved_stays_as_it_was(): void
    {
        $a = $this->approved();
        $u = $this->secretary();
        $this->actingAs($u);
        $form = ['title' => 'عنوانٌ آخر', 'companyId' => $this->co->id, 'kind' => $a->kind, 'body' => $a->body, 'minuteNo' => $a->minute_no, 'decidedOn' => '2027-03-01', 'resolution' => $a->resolution, 'documentId' => $a->document_id, '_version' => $a->version];
        $this->put(route('m.update', ['acts', $a->id]), $form)->assertSessionHasErrors('title');
        $this->delete(route('m.destroy', ['acts', $a->id]))->assertSessionHasErrors();
        $this->post(route('m.bulk', 'acts'), ['do' => 'delete', 'ids' => [$a->id]]);
        $this->post(route('m.version.restore', ['acts', $a->id, 1]));
        $was = $a->fresh();
        $this->assertSame([GovernanceAct::APPROVED, 'محضرُ الجمعية العادية', false], [$was->status, $was->title, $was->trashed()]);
        $this->assertArrayHasKey('title', $this->refusal(fn () => GovernanceAct::findOrFail($a->id)->forceDelete()));
        // وما لا شأنَ له بما قُرّر يُكتب
        $was->update(['tags' => ['أرشيف'], 'archived' => true]);
        $this->assertTrue($was->fresh()->archived);
        // ولا تعرض الشاشةُ ما يُردّ
        $was->update(['archived' => false]);
        $page = (string) $this->get(route('m.show', ['acts', $a->id]))->assertOk()->getContent();
        $list = (string) $this->get(route('m.index', 'acts'))->assertOk()->getContent();
        $table = (string) $this->get(route('m.index', ['acts', 'shape' => 'table']))->assertOk()->assertSee('<table', false)->getContent();
        foreach ([$page, $list, $table] as $html) {
            $this->assertStringNotContainsString(route('m.edit', ['acts', $a->id]) . '"', $html);
            $this->assertStringNotContainsString('versions/', $html);
        }
        $this->assertStringNotContainsString('action="' . route('m.destroy', ['acts', $a->id]) . '"', $list . $table);
        $this->get(route('m.edit', ['acts', $a->id]))->assertRedirect(route('m.show', ['acts', $a->id]));
        // والمسودةُ يُعدّلها ويحذفها من يكتبها
        $b = $this->minutes(['minute_no' => '15']);
        $this->assertStringContainsString(route('m.edit', ['acts', $b->id]) . '"', (string) $this->get(route('m.show', ['acts', $b->id]))->getContent());
        foreach ([['acts'], ['acts', 'shape' => 'table']] as $at) $this->assertStringContainsString('action="' . route('m.destroy', ['acts', $b->id]) . '"', (string) $this->get(route('m.index', $at))->getContent());
        // والجوالُ مثلُها: نسخةُ المسودة تُستعاد، ونسخةُ المعتمد تُقرأ وحدَها
        $b->fresh()->update(['title' => 'عنوانٌ صُحِّح']);
        $this->phone($u);
        foreach ([[$a, false], [$b, true]] as [$x, $may]) {
            $old = array_values(array_filter($this->getJson('/api/mobile/v1/acts/' . $x->id . '/versions')->assertOk()->json('data.versions'), fn (array $v) => ! $v['current']));
            $this->assertSame([$may], array_values(array_unique(array_column($old, 'restorable'))));
        }
        $this->actingAs($u);
        $this->delete(route('m.destroy', ['acts', $b->id]))->assertSessionHasNoErrors();
        $this->assertTrue($b->fresh()->trashed());
    }

    public function test_an_edit_begun_before_the_approval_does_not_land_after_it(): void
    {
        $a = $this->minutes();
        [$mine, $gone] = [GovernanceAct::findOrFail($a->id), GovernanceAct::findOrFail($a->id)];
        $this->approved($a);
        $this->assertArrayHasKey('title', $this->refusal(fn () => $mine->update(['resolution' => 'قرارٌ آخر'])));
        $this->assertArrayHasKey('title', $this->refusal(fn () => $gone->delete()));
        $this->assertSame('إقرارُ الميزانية', $a->fresh()->resolution);
        // وتعديلان على مسودةٍ واحدة: الثاني لا يمحو الأول
        $b = $this->minutes(['minute_no' => '16']);
        [$x, $y] = [GovernanceAct::findOrFail($b->id), GovernanceAct::findOrFail($b->id)];
        $x->update(['resolution' => 'الأول']);
        $this->assertArrayHasKey('title', $this->refusal(fn () => $y->update(['resolution' => 'الثاني'])));
        $this->assertSame('الأول', $b->fresh()->resolution);
    }

    public function test_an_edit_that_waits_for_approval_is_not_copied_into_the_request(): void
    {
        $a = $this->minutes();
        $this->hubSetting('approval.rules', "acts:ed\ncases:ed");
        $this->actingAs($this->secretary())->put(route('m.update', ['acts', $a->id]), ['title' => self::TITLE, 'companyId' => $this->co->id, 'kind' => $a->kind, '_version' => $a->version])->assertSessionHasErrors('approval');
        $this->delete(route('m.destroy', ['acts', $a->id]))->assertSessionHasErrors('approval');
        $this->assertSame([0, 'محضرُ الجمعية العادية'], [Approval::where('mod', 'acts')->count(), $a->fresh()->title]);
        // وغيرُها كما كان
        $c = $this->lawsuit();
        $this->actingAs($this->person(['v' => 1], null, ['matrix' => ['cases' => ['v' => 1, 'e' => 1]]]))->put(route('m.update', ['cases', $c->id]), ['title' => 'آخر', 'companyId' => $this->co->id, 'kind' => 'نزاع', 'status' => 'قيد النظر', '_version' => $c->version])->assertSessionHasNoErrors();
        $this->assertSame(1, Approval::where('mod', 'cases')->count());
    }

    public function test_the_entity_file_lists_them_for_who_reads_them(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $a = $this->approved($this->minutes(['title' => self::TITLE]));
        $this->minutes(['title' => 'محضرُ الأخت', 'company_id' => $this->sister->id, 'document_id' => null]);
        $u = $this->secretary();
        $this->actingAs($u)->get(route('law.entity', $e->id))->assertOk()->assertSee(self::TITLE)->assertSee('معتمد')->assertDontSee('محضرُ الأخت');
        $this->get(route('law.entity', [$e->id, 'on' => '2027-03-05']))->assertOk()->assertDontSee(self::TITLE);
        $this->actingAs($this->person(self::WRITE))->get(route('law.entity', $e->id))->assertOk()->assertDontSee(self::TITLE)->assertDontSee('محاضرُه الرسمية');
        $this->assertSame(1, DB::table('legal_acts')->where('id', $a->id)->count());
    }
}
