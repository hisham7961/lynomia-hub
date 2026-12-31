<?php

namespace Tests\Feature\Law;

use App\Models\AlertRule;
use App\Models\Attachment;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Contract;
use App\Models\Document;
use App\Models\HubNotification;
use App\Models\Project;
use App\Models\Role;
use App\Models\ShareLink;
use App\Models\User;
use App\Models\Webhook;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Sources\DocumentText;
use App\Support\Ai\Sources\ProjectSources;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Insights\DataQuality;
use App\Support\Insights\Duties\ContractDuties;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\FlowRunner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Legal/PrivilegedPaperGoesOutTest.php
 *
 * ما يخرج من النظام لا يحمل ورقةً سريةً مهنياً ولو كان الطالبُ مالكَه: حزمةٌ وتصديرٌ وتكاملٌ وحدثٌ وتنبيهٌ ورابطٌ وعميلٌ وهاتفٌ ونموذج.
 */
class PrivilegeExitsTest extends TestCase
{
    use LawFixture;

    private const NAME = 'مشورةُ المكتب.txt';

    private const DOC = 'مذكرةُ المكتب';

    private Contract $deal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->deal = Contract::create(['title' => 'توريدُ الواحة', 'type' => 'توريد', 'company_id' => $this->co->id]);
    }

    /** المالكُ ومن يحمل إذنَها: كلاهما يقرؤها، ولا يُخرجها @return array<string, User> */
    private function readers(): array
    {
        return ['المالك' => $this->owner, 'حاملُ إذنها' => $this->counsel()];
    }

    private static function say(mixed $x): string
    {
        return (string) json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function test_the_archive_of_a_record_leaves_it_out_and_an_archive_of_it_alone_is_none(): void
    {
        $open = $this->paper('contracts', $this->deal->id, 'ملحق.txt', 'ملحقُ الأسعار');
        $a = $this->privileged($this->paper('contracts', $this->deal->id));
        foreach ($this->readers() as $who => $u) {
            $r = $this->actingAs($u)->get(route('att.zip', ['contracts', $this->deal->id]))->assertOk();
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($r->baseResponse->getFile()->getPathname()) === true);
            $this->assertSame([1, 'ملحقُ الأسعار'], [$zip->numFiles, $zip->getFromName('ملحق.txt')], $who);
            $zip->close();
            // وصفحتُه تقول ما الذي تحمله الحزمة
            $this->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertSee(self::NAME)->assertDontSee('تحميل الكل (ZIP)');
        }
        $this->assertSame(0, DB::table('download_log')->where('attachment_id', $a->id)->count());
        $open->delete();
        $this->actingAs($this->owner)->get(route('att.zip', ['contracts', $this->deal->id]))->assertNotFound();
    }

    public function test_an_export_leaves_it_out_and_says_no_other_number(): void
    {
        $d = $this->privileged($this->signed(['name' => self::DOC]));
        $open = $this->signed(['name' => 'ترخيصُ البلدية']);
        foreach ($this->readers() as $who => $u) {
            $this->actingAs($u);
            foreach (['القائمة' => $this->get(route('m.export', 'files')), 'المحدَّد' => $this->post(route('m.bulk', 'files'), ['do' => 'export', 'ids' => [$d->id, $open->id]])] as $from => $r) {
                $csv = $r->assertOk()->streamedContent();
                $this->assertStringContainsString('ترخيصُ البلدية', $csv, "{$who} من {$from}");
                $this->assertStringNotContainsString(self::DOC, $csv, "{$who} من {$from}");
            }
        }
        $rows = DB::table('audits')->where('action', 'like', '%تصدير%')->orderBy('id')->get();
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) $this->assertStringNotContainsString(self::DOC, self::say($row));
    }

    public function test_an_integration_key_never_meets_it_whoever_it_belongs_to(): void
    {
        $d = $this->privileged($this->signed(['name' => self::DOC]));
        foreach ($this->readers() as $who => $u) {
            $key = $this->withHeader('Authorization', 'Bearer ' . $this->apiToken($u));
            $this->assertStringNotContainsString(self::DOC, self::say($key->getJson('/api/v1/files')->assertOk()->json()), $who);
            $key->getJson('/api/v1/files/' . $d->id)->assertNotFound();
            $key->patchJson('/api/v1/files/' . $d->id, ['name' => 'غيرُه'])->assertNotFound();
            $key->deleteJson('/api/v1/files/' . $d->id)->assertNotFound();
            $this->flushHeaders();
        }
        // وما يُقرأ من واجهةٍ لا يحمل أعمدتَها: لا أنها سرية ولا لماذا
        $this->phone($this->counsel());
        $shape = self::say($this->getJson('/api/mobile/v1/files/' . $d->id)->assertOk()->json());
        $this->assertStringContainsString(self::DOC, $shape);
        foreach (Document::PRIVILEGE as $col) $this->assertStringNotContainsString($col, $shape);
        $this->assertSame(1, DB::table('audits')->where('action', Privilege::OPENED)->count(), 'وفتحُها من الهاتف له أثرُه');
    }

    public function test_no_event_carries_it_out_and_a_minute_goes_only_to_who_names_the_register(): void
    {
        foreach (['*', '*.updated', 'files.*', 'acts'] as $on) Webhook::create(['name' => $on, 'url' => 'https://hook.example.com/x', 'events' => $on, 'secret' => 's', 'active' => true]);
        $sent = fn (string $module) => DB::table('webhook_deliveries')->join('webhooks', 'webhooks.id', '=', 'webhook_deliveries.webhook_id')->where('webhook_deliveries.event', 'like', $module . '.%')->orderBy('webhooks.name')->pluck('webhooks.name')->all();
        $this->actingAs($this->owner);
        $open = $this->signed(['name' => 'ترخيصُ البلدية']);
        FlowRunner::fire('updated', 'files', $open);
        $this->assertSame(['*', '*.updated', 'files.*'], $sent('files'));
        DB::table('webhook_deliveries')->delete();
        $d = $this->privileged($this->signed(['name' => self::DOC]));
        FlowRunner::fire('updated', 'files', $d);
        FlowRunner::fire('deleted', 'files', $d);
        $this->assertSame([], $sent('files'));

        FlowRunner::fire('updated', 'acts', $this->minutes());
        $this->assertSame(['acts'], $sent('acts'), 'والنجمةُ كُتبت قبل المحاضر، فلا تأخذها');
        FlowRunner::fire('updated', 'cases', $this->lawsuit());
        $this->assertSame(['*', '*.updated'], $sent('cases'));
    }

    public function test_no_alert_no_radar_no_quality_scan_and_no_measure_names_or_counts_it(): void
    {
        $d = $this->signed(['name' => self::DOC, 'expiry' => '2027-03-20']);
        $a = $this->paper('contracts', $this->deal->id);
        $a->forceFill(['expires_at' => '2027-03-15'])->save();
        $rule = AlertRule::create(['name' => 'وثائق تنتهي', 'mod' => 'files', 'field' => 'expiry', 'op' => 'أيام متبقية أقل من', 'val' => '30', 'status' => 'مفعّلة', 'chan' => 'داخل النظام']);
        $count = ['a' => ['agg' => 'count', 'module' => 'files'], 'combine' => 'none'];
        $told = function (): string {
            HubNotification::query()->delete();
            DB::table('outbox')->delete();
            (new AlertEngine)->daily();

            return self::say([HubNotification::query()->orderBy('id')->pluck('text')->all(), DB::table('outbox')->orderBy('id')->get()->all(), hub_expiry(true, $this->owner), hub_doc_expiry($this->owner), DataQuality::scan()]);
        };
        $this->actingAs($this->owner);
        $before = $told();
        foreach ($marks = [self::DOC, '"fkey":"doc:'] as $x) $this->assertStringContainsString($x, $before);   // والرادارُ يسمّي سجلَّ المرفق لا المرفق
        $n = hub_kpi_value($count);
        $this->privileged($d);
        $this->privileged($a);
        $this->actingAs($this->owner);
        $after = $told();
        foreach ($marks as $x) $this->assertStringNotContainsString($x, $after);
        $this->assertSame($n - 1, hub_kpi_value($count), 'رقمٌ يُحفظ للجميع لا يعدّها');
        $this->assertSame((float) Document::query()->count(), hub_kpi_value($count, $this->owner), 'ورقمُ من يعرف بها يعدّها');
        $this->assertNotNull($rule->fresh());
    }

    public function test_a_phone_keeps_no_copy_and_drops_the_one_it_had(): void
    {
        $d = $this->signed(['name' => self::DOC]);
        foreach ($this->readers() as $who => $u) {
            $this->phone($u);
            $got = $this->getJson('/api/mobile/v1/sync/files')->assertOk()->json('data');
            $this->assertContains($d->id, array_column($got['records'], 'id'), $who);
            $this->travel(1)->minutes();
            $since = urlencode(now()->toIso8601String());
            $this->travel(1)->minutes();
            $this->privileged($d);
            $this->phone($u);
            foreach (['', '?updated_since=' . $since] as $from) {
                $got = $this->getJson('/api/mobile/v1/sync/files' . $from)->assertOk()->json('data');
                $this->assertSame([[], [$d->id]], [array_values(array_intersect(array_column($got['records'], 'id'), [$d->id])), array_values(array_intersect(array_column($got['tombstones'], 'id'), [$d->id]))], $who . $from);
                $this->assertStringNotContainsString(self::DOC, self::say($got));
                foreach ($got['tombstones'] as $t) $this->assertSame(['id', 'deleted_at'], array_keys($t), 'شاهدُ حذفٍ كغيره');
            }
            // وبعد رفعها تعود
            $this->flushHeaders();
            $this->actingAs($this->owner);
            $this->unasked(fn () => Privilege::lift($this->owner, $d, 'لم تعد مشورة'));
            $this->phone($u);
            $this->assertContains($d->id, array_column($this->getJson('/api/mobile/v1/sync/files')->assertOk()->json('data.records'), 'id'));
            $this->flushHeaders();
        }
    }

    public function test_it_is_not_put_in_a_link_and_a_link_that_already_carries_it_stops_until_it_is_lifted(): void
    {
        $bytes = 'رأيُ المحامي في النزاع';
        $a = $this->paper('contracts', $this->deal->id, self::NAME, $bytes);
        $share = fn (string $title, string $content) => $this->from(route('dataroom.index'))->post(route('dataroom.store'), ['title' => $title, 'file' => UploadedFile::fake()->createWithContent('أيُّ اسم.txt', $content)]);
        $this->actingAs($this->owner);
        $share('قبل الوسم', $bytes)->assertSessionHasNoErrors();
        $share('غيرُها', 'قائمةُ الأسعار')->assertSessionHasNoErrors();
        [$link, $other] = [ShareLink::query()->where('title', 'قبل الوسم')->sole(), ShareLink::query()->where('title', 'غيرُها')->sole()];
        DB::table('share_links')->update(['checksum' => null]);   // كما كانت الروابطُ قبل هذه الهجرة
        auth()->logout();
        $this->get(route('share.show', $link->token))->assertOk();

        $this->privileged($a);
        $dead = ShareLink::create(['token' => str_repeat('z', 48), 'title' => 'منتهٍ', 'path' => $other->path, 'expires_at' => now()->subDay(), 'created_by' => $this->owner->id, 'created_at' => now()]);
        foreach (['share.show', 'share.file'] as $door) {
            $this->assertSame([410, $this->getJson(route($door, $dead->token))->json('message')], [($r = $this->getJson(route($door, $link->token)))->status(), $r->json('message')]);
        }
        $this->get(route('share.show', $other->token))->assertOk();

        // وبعد الوسم لا يُنشأ لها رابطٌ جديدٌ بأيِّ اسم، ولا يُقال لمن لا يعرف بها لماذا
        $sharer = $this->clerk(self::READ, ['flags' => ['dataroomShare' => 1]]);
        foreach ([[$this->owner, 'سريةٌ مهنياً', 'فلا يفتح لأحد. يعود إن رُفعت سريتُها'], [$sharer, 'راجع مالكَ النظام', 'لا يفتح لأحد. راجع مالكَ النظام']] as [$u, $why, $on]) {
            $this->actingAs($u);
            $this->assertStringContainsString($why, (string) $share('مرةً أخرى', $bytes)->assertSessionHasErrors('file')->getSession()->get('errors')->first('file'));
            $page = $this->get(route('dataroom.index'))->assertOk()->assertSee('موقوف')->assertSee($on)->assertDontSee(route('share.show', $link->token))->assertSee(route('share.show', $other->token));
            if ($u !== $this->owner) $page->assertDontSee('سريةٌ مهنياً');
        }
        $this->assertSame(3, ShareLink::query()->count());

        $this->actingAs($this->owner);
        $this->unasked(fn () => Privilege::lift($this->owner, $a, 'لم تعد مشورة'));
        auth()->logout();
        $this->get(route('share.show', $link->token))->assertOk();
    }

    public function test_the_documents_own_file_is_known_by_its_content_too_and_so_is_the_one_put_in_its_place(): void
    {
        $d = $this->signed(['name' => self::DOC]);
        Storage::disk('local')->put($d->att_id, 'نصُّ المذكرة');
        $this->privileged($d);
        $this->assertTrue(Privilege::heldContent(hash('sha256', 'نصُّ المذكرة')));
        $this->actingAs($this->owner);
        Storage::disk('local')->put('hub/second.pdf', 'نسخةٌ ثانية');
        $d->fresh()->update(['att_id' => 'hub/second.pdf']);
        $this->assertSame([true, false], [Privilege::heldContent(hash('sha256', 'نسخةٌ ثانية')), Privilege::heldContent(hash('sha256', 'نصُّ المذكرة'))]);
        $this->assertFalse(Privilege::heldContent(null));
        $this->assertNull(Privilege::sum('https://example.com/x.pdf'));
    }

    public function test_a_client_does_not_receive_it_by_any_name(): void
    {
        $client = Client::create(['name' => 'عميل']);
        $role = Role::create(['name' => 'عميل ' . Str::random(5), 'scope' => 'all', 'flags' => [], 'matrix' => ['companies' => ['v' => 1, DocumentPolicy::PRIVILEGED => 1]]]);
        $u = User::create(['name' => 'حسابُ عميل', 'email' => Str::random(8) . '@client.example', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'account_type' => 'client', 'password_changed_at' => now()]);
        ClientMembership::create(['client_id' => $client->id, 'user_id' => $u->id, 'role' => 'viewer', 'status' => 'active', 'activated_at' => now()]);
        $d = Document::create(['name' => self::DOC, 'audience' => 'client', 'client_id' => $client->id, 'company_id' => $this->co->id]);
        $a = $this->paper('files', $d->id, self::NAME);
        $this->actingAs($u)->get(route('portal.documents'))->assertOk()->assertSee(self::DOC);
        $this->get(route('portal.document.download', $d->id))->assertOk();
        $this->assertFalse(DocumentPolicy::opensPrivileged($u), 'حسابُ عميلٍ لا يحمل إذنَها ولو كُتب في دوره');

        // المرفقُ وحدَه: الوثيقةُ باقيةٌ بلا ملفّ
        $this->privileged($a);
        $this->actingAs($u)->get(route('portal.documents'))->assertOk()->assertSee(self::DOC);
        $this->get(route('portal.document.download', $d->id))->assertNotFound();
        // والوثيقةُ نفسُها، ولو بقي جمهورُها كما كان (صفٌّ كُتب من غير هذا الباب)
        DB::table('documents')->where('id', $d->id)->update(['privileged_at' => now()]);
        DocumentPolicy::forget();
        $this->get(route('portal.documents'))->assertOk()->assertDontSee(self::DOC);
        foreach (['portal.document', 'portal.document.download'] as $door) $this->get(route($door, $d->id))->assertNotFound();
    }

    public function test_a_model_is_told_nothing_whoever_asks_it(): void
    {
        $p = Project::create(['name' => 'توسعةُ المستودع', 'company_id' => $this->co->id, 'status' => 'نشط']);
        $d = $this->signed(['name' => self::DOC, 'project_id' => $p->id]);
        $a = $this->paper('files', $d->id, self::NAME);
        $on = $this->paper('contracts', $this->deal->id, 'رأيُ المكتب في البنود.txt');
        DB::table('attachment_texts')->insert(['id' => (string) Str::uuid(), 'attachment_id' => $a->id, 'status' => 'ok', 'text' => 'رأيُ المحامي', 'chars' => 12, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('project_understanding')->insert(['id' => (string) Str::uuid(), 'project_id' => $p->id, 'sections' => '{"what":"من رأي المحامي"}', 'status' => 'ok', 'uses_docs' => true, 'generated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $told = fn (User $u) => self::say([AskTools::run('hub_list', ['module' => 'files'], $u), AskTools::run('hub_search', ['q' => 'مذكرةُ'], $u), AskTools::run('hub_record', ['module' => 'files', 'id' => $d->id], $u)]);
        foreach ($readers = $this->readers() as $who => $u) {
            $this->actingAs($u);
            $this->assertStringContainsString(self::DOC, $told($u), $who);
        }
        $this->assertSame([$a->id], ProjectSources::attachments($p->id)->pluck('id')->all());
        $this->assertSame([$on->id], ContractDuties::files($this->owner, $this->deal)->pluck('id')->all());
        $this->assertSame('ok', DocumentText::extract($on)['status']);

        $this->privileged($d);
        $this->privileged($on);
        foreach ($readers as $who => $u) {
            $this->actingAs($u);
            $this->assertStringNotContainsString(self::DOC, $told($u), $who);
            $this->assertStringContainsString('لا', (string) (AskTools::run('hub_record', ['module' => 'files', 'id' => $d->id], $u)['error'] ?? ''));
            $this->assertSame([], ContractDuties::files($u, $this->deal)->all(), $who);
        }
        $this->assertSame([], ProjectSources::attachments($p->id)->all());
        foreach ([$a, $on] as $x) $this->assertSame(['failed', '', 'PRIVILEGED'], array_values(array_intersect_key(DocumentText::extract($x), ['status' => 1, 'text' => 1, 'error' => 1])));
        // وما كان قد قُرئ منها أو كُتب عنها يُمحى مع القرار
        $this->assertSame([0, 0], [DB::table('attachment_texts')->where('attachment_id', $a->id)->count(), DB::table('project_understanding')->where('project_id', $p->id)->count()]);
    }
}
