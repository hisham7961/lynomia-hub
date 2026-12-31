<?php

namespace Tests\Feature\Law;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\Contract;
use App\Models\Document;
use App\Models\Employee;
use App\Models\HubNotification;
use App\Models\User;
use App\Models\Webhook;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Insights\ActivityFeed;
use App\Support\Ops\Correlation;
use App\Support\Platform\Audit;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\RecordTimeline;
use App\Support\Platform\Workspaces;
use App\Support\Workforce\EmployeeDocuments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Legal/{PrivilegedPaperTest,PrivilegedPaperElsewhereTest}.php
 *
 * ورقةٌ سريةٌ مهنياً لمن لا يحمل إذنَها: لا اسمَ لها ولا عددَ ولا أثر، وكلُّ بابٍ يسأل عنه برقمها يجيب كما يجيب عن رقمٍ لم يكن قط.
 */
class PrivilegeDoorsTest extends TestCase
{
    use LawFixture;

    private const NAME = 'مشورةُ المكتب.txt';

    private Contract $deal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->deal = Contract::create(['title' => 'توريدُ الواحة', 'type' => 'توريد', 'company_id' => $this->co->id]);
    }

    /** ما قيل، بلا مواضع الكود التي تظهر في التطوير وحدَه @return array{0: int, 1: string} */
    private static function said(TestResponse $r, string $id): array
    {
        return [$r->status(), str_replace([$id, rawurlencode($id)], '#', (string) json_encode(self::stable(array_diff_key((array) $r->json(), ['trace' => 1, 'line' => 1, 'file' => 1])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))];
    }

    /** مساحةُ العمل التي فيها الملفات */
    private static function desk(User $u): string
    {
        foreach (Workspaces::for($u) as $k => $w) if (in_array('files', $w['modules'], true)) return $k;
        self::fail('لا مساحةَ فيها الملفات');
    }

    /** قائمةُ الجوال تقول لحامل الإذن أيُّها سريٌّ وهل يقرّر فيه، ولا تذكر السريةَ لغيره */
    public function test_the_phone_is_told_which_paper_is_privileged_only_when_it_may_know(): void
    {
        foreach (['عقدٌ موقَّع.txt', self::NAME] as $n) $this->actingAs($this->owner)->post(route('att.store'), ['module' => 'contracts', 'record_id' => $this->deal->id, 'file' => UploadedFile::fake()->createWithContent($n, $n)]);
        $this->privileged(Attachment::query()->where('original_name', self::NAME)->sole());
        $files = function (User $u): array {
            $this->phone($u);
            $f = $this->getJson('/api/mobile/v1/attachments?module=contracts&record_id=' . $this->deal->id)->assertOk()->json('data.files');

            return collect($f)->mapWithKeys(fn ($x) => [$x['original_name'] => [$x['privileged'] ?? 'none', $x['can']['privilege'] ?? 'none']])->sortKeys()->all();
        };
        $this->assertEquals([self::NAME => [true, true], 'عقدٌ موقَّع.txt' => [false, true]], $files($this->owner));
        $this->assertSame(['عقدٌ موقَّع.txt' => ['none', 'none']], $files($this->clerk()));
        // يُرفع ولو أُطفئت القدرة، ولا يُوسم جديد
        CompanyFeatures::set($this->owner, \App\Support\Law\EntityScope::FEATURE, $this->co->id, false, 'تجربة');
        $this->assertEquals([self::NAME => [true, true], 'عقدٌ موقَّع.txt' => [false, false]], $files($this->owner));
    }

    public function test_it_is_not_on_its_record_nor_in_what_the_record_tells_about_itself(): void
    {
        $this->actingAs($this->owner)->post(route('att.store'), ['module' => 'contracts', 'record_id' => $this->deal->id, 'file' => UploadedFile::fake()->createWithContent(self::NAME, 'رأيُ المحامي')])->assertSessionHasNoErrors();
        $a = Attachment::query()->sole();
        $clerk = $this->clerk();
        $before = $this->actingAs($clerk)->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertSee(self::NAME)->getContent();
        $this->assertStringContainsString('المرفقات <small>1</small>', $before);

        $this->privileged($a);
        $after = $this->actingAs($clerk)->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertDontSee(self::NAME)->assertDontSee('سرية مهنية')->assertDontSee('السرية المهنية')->getContent();
        $this->assertStringContainsString('المرفقات <small>0</small>', $after);
        $line = fn (User $u) => $this->say(function () use ($u) {
            $this->actingAs($u);

            return array_column(RecordTimeline::build('contracts', $this->deal->id), 'label');
        });
        $this->assertStringNotContainsString('رفق', $line($clerk), 'ولا يقول خطُّه الزمنيُّ إن ملفاً أُرفق');
        $this->assertStringContainsString('مرفق', $line($this->counsel()));
        $this->phone($clerk);
        $this->assertSame([0, []], [($d = $this->getJson('/api/mobile/v1/attachments?module=contracts&record_id=' . $this->deal->id)->assertOk()->json('data'))['count'], $d['files']]);

        $this->flushHeaders();
        $holds = $this->actingAs($this->counsel())->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertSee(self::NAME)->getContent();
        $this->assertStringContainsString('<span class="bdg wn">سرية مهنية</span>', $holds);
        $this->assertStringContainsString('مشورةُ المكتب في نزاع التوريد', $holds, 'وحاملُ إذنها يقرأ لماذا');
    }

    private function say(callable $do): string
    {
        return (string) json_encode($do(), JSON_UNESCAPED_UNICODE);
    }

    public function test_every_door_answers_as_it_does_for_a_number_that_never_was(): void
    {
        $a = $this->privileged($this->paper('contracts', $this->deal->id));
        $d = $this->privileged($this->signed(['name' => 'مذكرةُ المكتب']));
        $none = (string) Str::uuid();
        $clerk = $this->clerk();
        $doors = [
            'تنزيل' => fn (string $id) => $this->getJson(route('att.dl', $id)), 'معاينة' => fn (string $id) => $this->getJson(route('att.view', $id)), 'حذف' => fn (string $id) => $this->deleteJson(route('att.destroy', $id)),
            'ترتيب' => fn (string $id) => $this->postJson(route('att.move', $id), ['dir' => 'up']), 'سماح' => fn (string $id) => $this->postJson(route('att.access', $id), ['effect' => 'allow', 'users' => [$clerk->id]]),
            'إزالةُ قاعدة' => fn (string $id) => $this->deleteJson(route('att.access.clear', [$id, $none])), 'السريةُ نفسُها' => fn (string $id) => $this->postJson(route('law.paper', ['attachment', $id]), ['do' => 'lift', 'reason' => 'سبب']),
        ];
        $records = [
            'سجلّ' => fn (string $id) => $this->getJson(route('m.show', ['files', $id])), 'نموذج' => fn (string $id) => $this->getJson(route('m.edit', ['files', $id])), 'تعديل' => fn (string $id) => $this->putJson(route('m.update', ['files', $id]), ['name' => 'غيرُه']),
            'حذفُ سجل' => fn (string $id) => $this->deleteJson(route('m.destroy', ['files', $id])), 'حزمة' => fn (string $id) => $this->getJson(route('att.zip', ['files', $id])),
            'إرفاق' => fn (string $id) => $this->postJson(route('att.store'), ['module' => 'files', 'record_id' => $id, 'file' => UploadedFile::fake()->createWithContent('x.txt', 'x')]),
            'تعليق' => fn (string $id) => $this->postJson(route('comments.store'), ['module' => 'files', 'record_id' => $id, 'body' => 'ما هذه؟']), 'السريةُ على وثيقة' => fn (string $id) => $this->postJson(route('law.paper', ['document', $id]), ['do' => 'lift', 'reason' => 'سبب']),
        ];
        foreach ([[$a->id, $doors], [$d->id, $records]] as [$held, $all]) {
            foreach ($all as $name => $door) {
                $this->actingAs($clerk);
                $this->assertSame(self::said($door($none), $none), self::said($door($held), $held), $name);
            }
        }
        // ومن هاتفه
        $this->phone($clerk);
        $mobile = [[$a->id, ['get' => ['files/#/download', 'files/#/stream'], 'delete' => ['attachments/#']]], [$d->id, ['get' => ['files/#', 'files/#/versions'], 'patch' => ['files/#'], 'delete' => ['files/#']]]];
        foreach ($mobile as [$held, $all]) {
            foreach ($all as $verb => $paths) {
                foreach ($paths as $path) {
                    $ask = fn (string $id) => array_diff_key($this->json($verb, '/api/mobile/v1/' . str_replace('#', $id, $path), $verb === 'patch' ? ['name' => 'غيرُه'] : [])->json(), ['request_id' => 1, 'meta' => 1]);
                    $this->assertSame(str_replace($none, '#', json_encode(self::stable($ask($none)))), str_replace($held, '#', json_encode(self::stable($ask($held)))), $verb . ' ' . $path);
                }
            }
        }
        $this->assertNotNull(Attachment::query()->find($a->id), 'لم يُحذف');
        $this->assertSame('مذكرةُ المكتب', $d->fresh()->name);
    }

    /** بلا ما يتغيّر من طلبٍ إلى طلب @param array<string, mixed> $x @return array<string, mixed> */
    private static function stable(array $x): array
    {
        array_walk_recursive($x, function (&$v, $k) { if (in_array($k, ['request_id', 'server_time', 'timestamp', 'error_id'], true)) $v = null; });

        return $x;
    }

    public function test_its_file_by_path_is_a_path_the_system_does_not_know(): void
    {
        $a = $this->privileged($this->paper('contracts', $this->deal->id));
        $d = $this->signed(['name' => 'مذكرةُ المكتب']);
        \Illuminate\Support\Facades\Storage::disk('local')->put($d->att_id, 'نصُّ المذكرة');
        $clerk = $this->clerk();
        $ask = fn (string $path) => self::said($this->actingAs($clerk)->getJson(route('file.show', $path)), $path);
        $this->assertNotSame(403, $ask($d->att_id)[0], 'كان يفتحه');
        $this->privileged($d);
        $unknown = $ask('hub/never-was.pdf');
        $this->assertSame(403, $unknown[0]);
        foreach ([$a->path, $d->att_id] as $path) $this->assertSame($unknown, $ask($path), $path);
    }

    public function test_neither_a_rule_nor_having_uploaded_it_opens_it(): void
    {
        $clerk = $this->clerk();
        $a = $this->paper('contracts', $this->deal->id);
        $a->forceFill(['uploaded_by' => $clerk->id])->save();
        DB::table('document_access_rules')->insert(['resource_type' => 'attachment', 'resource_id' => $a->id, 'principal_type' => 'user', 'principal_id' => $clerk->id, 'action' => '*', 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($clerk)->get(route('att.dl', $a->id))->assertOk();
        $this->privileged($a);
        $this->assertSame([false, DocumentPolicy::HELD], array_values(array_intersect_key(DocumentPolicy::decide($clerk, $a), ['allowed' => 1, 'state' => 1])));
        $this->actingAs($clerk)->get(route('att.dl', $a->id))->assertNotFound();
        // ومن يحملها لا يفتحها لغيره بقاعدة، ويمنع بها
        $this->actingAs($holds = $this->counsel());
        $this->from('/')->post(route('att.access', $a->id), ['effect' => 'allow', 'users' => [$clerk->id]])->assertStatus(422);
        $this->post(route('att.access', $a->id), ['effect' => 'deny', 'users' => [$holds->id]])->assertSessionHasNoErrors();
        $this->get(route('att.dl', $a->id))->assertForbidden();
    }

    public function test_a_marked_document_is_not_in_its_register_nor_in_any_list_of_it(): void
    {
        $d = $this->signed(['name' => 'مذكرةُ المكتب', 'expiry' => '2027-03-20', 'project_id' => null]);
        $clerk = $this->clerk();
        $say = fn ($x) => json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $lists = function (User $u) use ($d, $say): array {
            $this->flushHeaders();
            $this->actingAs($u);
            $out = ['face' => $this->get(route('m.index', ['files', 'shape' => 'face']))->getContent(), 'table' => $this->get(route('m.index', ['files', 'shape' => 'table']))->getContent(),
                'search' => $this->get(route('search', ['q' => 'مذكرةُ']))->getContent(), 'mini' => $this->get(route('search.mini', ['q' => 'مذكرةُ']))->getContent(),
                'pick' => $say(hub_ref_options('files')), 'scoped pick' => $say(hub_ref_options_scoped('files')), 'label' => $say(hub_ref_labels('files', [$d->id])), 'graph' => $say(\App\Support\Insights\RelationshipProjection::expand('companies', (string) $this->co->id)),
                'calendar' => $say(\App\Support\Insights\CalendarFeed::range($u, now()->subMonth(), now()->addMonths(2), true)), 'home' => $this->get(route('dashboard'))->getContent(), 'work' => $this->get(route('workspace', self::desk($u)))->getContent()];
            $this->phone($u);
            $out['mobile'] = $say($this->getJson('/api/mobile/v1/files')->json());
            $out['mobile search'] = $say($this->getJson('/api/mobile/v1/search?q=' . urlencode('مذكرةُ'))->json());
            $this->flushHeaders();

            return array_map(fn (string $x) => str_contains($x, 'مذكرةُ المكتب'), $out);
        };
        $was = $lists($clerk);
        foreach (['face', 'table', 'search', 'mini', 'pick', 'scoped pick', 'label', 'graph', 'mobile', 'mobile search'] as $k) $this->assertTrue($was[$k], "كان في «{$k}»");
        $this->privileged($d);
        $this->assertSame([], array_keys(array_filter($lists($clerk))));
        $holds = $lists($this->counsel());
        foreach (['face', 'table', 'search', 'pick', 'mobile'] as $k) $this->assertTrue($holds[$k], "ولحامل إذنها في «{$k}»");
        $this->assertStringContainsString('سرية مهنية', $this->actingAs($this->counsel())->get(route('m.index', ['files', 'shape' => 'face']))->getContent());
    }

    public function test_no_trail_names_it_to_who_does_not_hold_the_right(): void
    {
        $this->actingAs($this->owner)->post(route('att.store'), ['module' => 'contracts', 'record_id' => $this->deal->id, 'file' => UploadedFile::fake()->createWithContent(self::NAME, 'رأيُ المحامي')])->assertSessionHasNoErrors();
        $a = Attachment::query()->sole();
        $other = $this->paper('contracts', $this->deal->id, 'ملحق.txt');
        hub_audit('إرفاق ملف', 'contracts', $this->deal->id, 'ملحق.txt', ['request_id' => 'req-law-paper-1']);
        hub_audit('وصول لبيانات مصنَّفة', 'contracts', $this->deal->id, self::NAME . ' (سري)', ['request_id' => 'req-law-paper-1']);
        $d = $this->signed(['name' => 'مذكرةُ المكتب']);
        $clerk = $this->clerk(self::READ, [], []);   // غيرُ مقيَّدٍ بشركة: يقرأ قيوداً لا شركةَ لها
        $say = fn ($x) => json_encode($x, JSON_UNESCAPED_UNICODE);
        $trails = function (User $u) use ($say): array {
            $this->flushHeaders();
            $this->actingAs($u);
            $this->travel(1)->minutes();
            $out = ['audit' => $this->get(route('audit.index'))->assertOk()->getContent(), 'scoped' => $say(Audit::scopedQuery($u)->orderBy('audits.id')->pluck('audits.name')->all()), 'feed' => $say(ActivityFeed::query($u)->orderByDesc('audits.id')->get()->all()),
                'request' => $say(Correlation::forRequestId('req-law-paper-1', $u)), 'workspace' => $this->get(route('workspace', self::desk($u)))->getContent(),
                'record' => $this->get(route('m.show', ['contracts', $this->deal->id]))->getContent()];
            $this->phone($u);
            $out['phone'] = $say($this->getJson('/api/mobile/v1/ops/activity')->json());
            $this->flushHeaders();

            return $out;
        };
        $was = $trails($clerk);
        $this->assertStringContainsString(self::NAME, $was['audit']);
        $this->assertStringContainsString('مذكرةُ المكتب', $was['feed']);
        $this->privileged($a);
        $this->privileged($d);
        foreach ($trails($clerk) as $where => $x) {
            foreach ([self::NAME, 'مذكرةُ المكتب'] as $name) $this->assertStringNotContainsString($name, $x, $where);
            if (in_array($where, ['scoped', 'request', 'record'], true)) $this->assertStringContainsString('ملحق.txt', $x, "وما سواها على السجل نفسِه باقٍ في «{$where}»");
        }
        $this->assertStringContainsString(self::NAME, $trails($this->clerk(self::READ + [DocumentPolicy::PRIVILEGED => 1], [], []))['scoped']);
        $this->assertNotNull($other->fresh());
    }

    public function test_a_notice_written_before_says_only_that_the_record_is_gone(): void
    {
        $d = $this->signed(['name' => 'مذكرةُ المكتب']);
        $clerk = $this->clerk();
        hub_notify($clerk->id, 'assign', 'أُسندت إليك مذكرةُ المكتب', 'files', $d->id);
        hub_notify($clerk->id, 'assign', 'أُسند إليك توريدُ الواحة', 'contracts', $this->deal->id);
        $n = HubNotification::query()->where('record_id', $d->id)->sole();
        $this->actingAs($clerk);
        $this->assertSame('أُسندت إليك مذكرةُ المكتب', hub_notification_text($clerk, $n));
        $this->privileged($d);
        $this->actingAs($clerk);
        $page = $this->get(route('notifications.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('مذكرةُ المكتب', $page);
        $this->assertStringContainsString('إشعارٌ عن سجلٍّ لم يعد متاحاً', $page);
        $this->assertStringContainsString('أُسند إليك توريدُ الواحة', $page);
        $this->phone($clerk);
        $this->assertStringNotContainsString('مذكرةُ المكتب', json_encode($this->getJson('/api/mobile/v1/notifications')->assertOk()->json(), JSON_UNESCAPED_UNICODE));
        $this->flushHeaders();
        $this->assertSame('أُسندت إليك مذكرةُ المكتب', hub_notification_text($holds = $this->counsel(), $n->fresh()), 'وحاملُ إذنها يقرؤه');
        $this->assertNotNull($holds);
    }

    public function test_a_request_to_change_it_is_not_in_the_requests_of_who_does_not_know_of_it(): void
    {
        $d = $this->signed(['name' => 'مذكرةُ المكتب']);
        $this->hubSetting('approval.rules', 'files:e');
        $judge = ['matrix' => ['files' => ['v' => 1, 'e' => 1], 'approvals' => ['v' => 1, 'e' => 1]], 'flags' => ['approve' => 1, 'audit' => 1]];
        [$plain, $holds] = [$this->person(self::READ, [], $judge), $this->person(self::READ + [DocumentPolicy::PRIVILEGED => 1], [], $judge)];   // طلبُ الطابور بلا شركة، فلا يقرؤه المقيَّدُ بشركاته
        Webhook::create(['name' => 'موافقات', 'url' => 'https://hook.example.com/x', 'events' => 'approvals.*', 'secret' => 's', 'active' => true]);
        $this->actingAs($this->clerk())->put(route('m.update', ['files', $d->id]), ['name' => 'مذكرةُ المكتب', 'companyId' => $this->co->id, 'desc' => 'ملاحظةٌ جديدة'])->assertSessionHasNoErrors();
        $ap = Approval::query()->sole();
        $say = fn ($x) => (string) json_encode($x, JSON_UNESCAPED_UNICODE);
        $told = function (User $u) use ($ap, $say): array {
            $this->flushHeaders();
            $this->actingAs($u);
            $this->travel(1)->minutes();
            $out = ['قائمة' => $this->get(route('m.index', ['approvals', 'shape' => 'table']))->assertOk()->getContent(), 'سجلّ' => (string) $this->get(route('m.show', ['approvals', $ap->id]))->getContent(), 'إشعار' => $this->get(route('notifications.index'))->assertOk()->getContent(),
                'أثر' => $say(Audit::scopedQuery($u)->orderBy('audits.id')->pluck('audits.name')->all()), 'صندوق' => $say($this->get(route('dashboard'))->getContent())];
            $this->phone($u);
            $out['جوال'] = $say($this->getJson('/api/mobile/v1/approvals')->json());
            $this->flushHeaders();

            return array_keys(array_filter($out, fn (string $x) => str_contains($x, 'مذكرةُ المكتب')));
        };
        foreach ([$plain, $holds] as $u) $this->assertSame([], array_diff(['قائمة', 'سجلّ', 'إشعار', 'جوال'], $told($u)));
        $this->actingAs($holds);
        Privilege::mark($holds, $d, 'مشورةُ المكتب في النزاع');
        DB::table('webhook_deliveries')->delete();
        $this->assertSame([], $told($plain));
        $this->actingAs($plain)->get(route('m.show', ['approvals', $ap->id]))->assertNotFound();
        $this->assertStringNotContainsString('مذكرةُ', $this->say(fn () => $this->postJson(route('approvals.approve', $ap->id))->assertForbidden()->json()));
        $this->assertSame([], array_diff(['قائمة', 'سجلّ', 'إشعار', 'جوال'], $told($holds)), 'وحاملُ إذنها يقرؤه ويحسمه');
        $this->confirmed($holds)->post(route('approvals.approve', $ap->id))->assertSessionHasNoErrors();
        $this->assertSame(['معتمد', 'ملاحظةٌ جديدة'], [$ap->fresh()->status, $d->fresh()->description]);
        $this->assertSame(0, DB::table('webhook_deliveries')->count(), 'ولا حدثَ يحمل عنوانَ الطلب');
    }

    public function test_an_employee_does_not_find_it_among_their_own_papers(): void
    {
        $me = $this->person(self::READ);
        $e = Employee::create(['name' => 'موظف', 'company_id' => $this->co->id, 'user_id' => $me->id]);
        $a = $this->paper('hr', $e->id, 'رأيٌ في إنهاء خدمته.txt');
        $this->actingAs($me);
        $this->assertCount(1, EmployeeDocuments::forUser($me));
        $a->forceFill(['privileged_at' => now(), 'privileged_by' => $this->owner->id, 'privilege_reason' => 'مشورة'])->save();
        DocumentPolicy::forget();
        $this->assertSame([[], null], [EmployeeDocuments::forUser($me), EmployeeDocuments::find($me, $a->id)]);
    }

    public function test_where_it_was_never_turned_on_nothing_changes(): void
    {
        $clerk = $this->clerk();
        foreach ([$this->co, $this->sister] as $c) CompanyFeatures::set($this->owner, 'law.entities', (string) $c->id, false, 'تجربة');
        $a = $this->paper('contracts', $this->deal->id);
        $d = $this->signed(['name' => 'مذكرةُ المكتب']);
        foreach ([$clerk, $this->counsel()] as $u) {
            $this->actingAs($u)->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertSee(self::NAME)->assertDontSee('السرية المهنية');
            $this->get(route('m.show', ['files', $d->id]))->assertOk()->assertDontSee('السرية المهنية');
            $this->get(route('att.dl', $a->id))->assertOk();
        }
    }
}
