<?php

namespace Tests\Feature\Platform;

use App\Models\AlertRule;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\OutboxMessage;
use App\Models\OutwardDecision as Decision;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access\ByLink;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\Outward\Outward;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** E-066: لا بابَ يُخرج شيئاً بلا قرارٍ مسجَّل. وبابٌ جديدٌ لا يُذكر هنا يُسقط الحزمة */
class OutwardEveryDoorTest extends TestCase
{
    use RefreshDatabase;

    /** يُخرج محتوىً، فيُسأل عنه `Outward` في الملفّ نفسِه */
    private const SENDS = [
        'app/Console/Commands/HubOutbox.php' => 'البريدُ وتلجرام: تُسأل الدفعةُ قبل كلِّ رسالة (`OutwardBatch`)',
        'app/Support/Ops/WebhookDispatcher.php' => 'الروابطُ الصادرة: قرارُ من شغّل الرابط',
        'app/Support/Security/EdgeDefense.php' => 'حظرُ عنوانٍ على الحافّة: قرارُ من ضغط',
        'app/Http/Controllers/Web/DataRoomController.php' => 'رابطُ مشاركة: قرارُ من أنشأه',
    ];

    /** يكلّم خادماً خارجياً ولا يُخرج إليه محتوىً من النظام، أو عليه دفترُ قرارٍ آخر */
    private const OTHERS = [
        'app/Support/Access/Sso/Provider.php' => 'دخولُ صاحب الحساب نفسِه: رمزُه إلى مزوّد هويته',
        'app/Support/Ai/Gateway/AiChat.php' => 'بوّابةُ الذكاء: نداءٌ باسم صاحبه في دفتر `AiLedger`، وما يخرج إليها يقرّره إذنُ المزوّد',
        'app/Support/Ai/Gateway/LiteLlmAdmin.php' => 'إدارةُ البوّابة نفسِها، بلا محتوى',
        'app/Support/Ai/Dev/ReleaseCommits.php' => 'قراءةُ إيداعاتٍ من مستودع',
        'app/Support/Research/Way/Door.php' => 'قراءةُ صفحاتٍ عامة',
        'app/Support/Ops/Odoo.php' => 'قراءةٌ من أودو، والكتابةُ ممنوعةٌ بحارسها',
        'app/Support/Ops/ConnectionProbe.php' => 'فحصُ اتصال، بلا محتوى',
        'app/Support/Ops/Uptime.php' => 'أيعمل الموقع؟ بلا محتوى',
        'app/Support/Discovery/Engine.php' => 'قراءةُ نطاقاتنا العامة',
        'app/Support/Connect/Way/Line.php' => 'الموصلات: أسئلةُ قراءةٍ من فهرسها وحدَه',
        'app/Support/Security/Scanning/ClamAv.php' => 'فاحصُ الملفات على الخادم نفسِه',
        'app/Support/Push/FcmServiceAccount.php' => 'رمزُ خدمة الدفع',
        'app/Support/Push/FcmPushProvider.php' => 'دفعٌ إلى جهاز صاحبه بعنوانٍ عامٍّ لا نصَّ فيه (`PushService::payloadFor`)',
    ];

    /** من يضع رسالةً في الصفّ. كلُّها تمرّ بـ`Outward::stamp`، والذي يعمل وحدَه يأتي بقراره */
    private const QUEUES = [
        'app/Models/AccountActivation.php', 'app/Support/Documents/Esign/EsignFinalizer.php', 'app/Support/Collaboration/NotificationChannels.php',
        'app/Support/Access/Recovery/Recoveries.php', 'app/Support/Platform/FlowRunner.php', 'app/Support/Ops/AlertEngine.php', 'app/Http/Controllers/Web/MessagingController.php',
        'app/Http/Controllers/Web/PasswordResetController.php', 'app/Http/Controllers/Web/EsignController.php', 'app/Console/Commands/HubDigest.php', 'app/Console/Commands/HubAutomation.php',
    ];

    private const ALONE = ['app/Support/Documents/Esign/EsignFinalizer.php', 'app/Support/Platform/FlowRunner.php', 'app/Support/Ops/AlertEngine.php', 'app/Http/Controllers/Web/EsignController.php', 'app/Console/Commands/HubAutomation.php'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2027-01-12 09:00:00');
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        config(['mail.default' => 'array']);
    }

    /** @return array<string, string> الملفُّ ⇒ شيفرتُه بلا تعليقاتها */
    private static function code(): array
    {
        $out = [];
        foreach ([app_path(), base_path('routes')] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if (! $f instanceof \SplFileInfo || $f->getExtension() !== 'php') continue;
                $said = '';
                foreach (token_get_all((string) file_get_contents($f->getPathname())) as $t) $said .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[1]) : $t;
                $out[str_replace(base_path() . '/', '', $f->getPathname())] = $said;
            }
        }
        ksort($out);

        return $out;
    }

    /** @param list<string> $known */
    private function same(array $known, string $pattern, string $why): void
    {
        $found = array_keys(array_filter(self::code(), fn (string $s) => preg_match($pattern, $s) === 1));
        sort($known);
        $this->assertSame($known, $found, $why);
    }

    public function test_a_file_that_talks_to_the_outside_is_known_and_what_sends_asks_for_the_decision(): void
    {
        $this->same([...array_keys(self::SENDS), ...array_keys(self::OTHERS)],
            '/\b(Http|Mail)::|ShareLink::(query\(\)->)?(create|insert)|new\s+ShareLink\b|\bcurl_(exec|init)\s*\(|\b(fsockopen|pfsockopen|stream_socket_client|socket_connect)\s*\(|(?<![>:$\w])(?<!function )mail\s*\(|GuzzleHttp\\\\Client|\bSoapClient\b|Notification::(send|route)|->notify\(\s*new\b|Symfony\\\\Component\\\\(Mailer|HttpClient)/',
            'بابٌ يكلّم الخارج ولا يُعرف. إن أخرج محتوىً فليُسأل عنه `Outward` ويُكتب في SENDS، وإلا فسببُه في OTHERS.');
        $code = self::code();
        foreach (array_keys(self::SENDS) as $file) $this->assertMatchesRegularExpression('/\bOutward(Batch)?\b.*(whyNot|standing|person|of)\(/s', $code[$file], $file);
    }

    public function test_every_writer_of_the_queue_is_known_and_what_runs_alone_brings_its_decision(): void
    {
        $this->same(self::QUEUES, '/OutboxMessage::(query\(\)->)?(create|insert|forceCreate|firstOrCreate|updateOrCreate)\b|new\s+\\\\?(App\\\\Models\\\\)?OutboxMessage\b|table\(.outbox.\)->insert/', 'من يضع رسالةً في الصفّ ولا يُعرف: أيعمل وحدَه؟ فليأتِ بقرار من شغّله.');
        $code = self::code();
        foreach (self::ALONE as $file) $this->assertMatchesRegularExpression('/Outward::(of|standing)\(/', $code[$file], $file);
    }

    public function test_every_page_open_by_a_link_is_known(): void
    {
        $this->assertSame(['sign', 'share', 'hook', 'activate', 'recover'], array_keys(ByLink::KINDS), 'رابطٌ عامٌّ جديد: من قرّر إخراجَه؟');
        $open = [];
        foreach (Route::getRoutes() as $r) foreach ($r->gatherMiddleware() as $m) if (is_string($m) && str_starts_with($m, 'by.link:')) $open[substr($m, 8)] = true;
        $this->assertEqualsCanonicalizing(array_keys(ByLink::KINDS), array_keys($open));
    }

    private function client(): Client
    {
        return Client::create(['name' => 'عميلٌ خارجي', 'stage' => 'عميل نشط']);
    }

    private function last(string $table): ?Decision
    {
        return Decision::query()->where('subject_type', $table)->orderByDesc('seq')->first();
    }

    public function test_a_document_shown_to_a_client_records_who_showed_it_and_what(): void
    {
        $this->actingAs($this->owner);
        $c = $this->client();
        $d = Document::create(['name' => 'عرضٌ سرّيُّ الاسم', 'audience' => 'internal', 'client_id' => $c->id]);
        $this->assertNull($this->last('documents'), 'الداخليّةُ لم تخرج');
        $this->actingAs($this->employee);
        $d->update(['audience' => 'client']);
        $said = $this->last('documents');
        $this->assertNotNull($said);
        $this->assertSame([Decision::PERSON, 'portal', $this->employee->id, $d->id], [$said->basis, $said->act, $said->actor_id, $said->subject_id]);
        $this->assertStringNotContainsString('سرّيُّ الاسم', $said->what . $said->destination, 'السجلُّ يقرؤه من قد لا يرى الوثيقة');
        $n = Decision::count();
        $d->update(['description' => 'ملاحظة']);
        $this->assertSame($n, Decision::count(), 'ما لا يغيّر ما خرج ليس قراراً');
        $d->update(['link' => 'https://example.test/new']);
        $this->assertSame($n + 1, Decision::count());
        \App\Models\Attachment::create(['module' => 'files', 'record_id' => $d->id, 'original_name' => 'x.pdf', 'path' => 'x/x.pdf', 'mime' => 'application/pdf', 'size' => 5, 'checksum' => str_repeat('b', 64)]);
        $this->assertSame([$n + 2, $d->id], [Decision::count(), $this->last('documents')?->subject_id], 'وملفٌّ يوضع عليها يخرج معها');
        $d->update(['audience' => 'internal']);
        $n = Decision::count();
        $d->update(['client_id' => $this->client()->id]);
        $this->assertSame($n, Decision::count(), 'عميلٌ على وثيقةٍ داخليّةٍ لا يُخرجها');
    }

    public function test_a_reply_a_client_reads_records_its_writer_and_an_internal_note_does_not(): void
    {
        $this->actingAs($u = $this->owner);
        $t = Ticket::create(['subject' => 'بلاغ', 'client_id' => $this->client()->id, 'status' => 'جديدة']);
        $own = Ticket::create(['subject' => 'داخليّة', 'status' => 'جديدة']);
        $say = fn (array $with) => Comment::create($with + ['module' => 'tickets', 'record_id' => $t->id, 'user_id' => $u->id, 'body' => 'نصّ', 'internal' => false, 'created_at' => now()]);
        $say(['internal' => true]);
        $say(['record_id' => $own->id]);
        $say(['module' => 'projects', 'record_id' => Project::create(['name' => 'مشروع'])->id]);
        $this->assertNull($this->last('comments'));
        $c = $say([]);
        $this->assertSame([$c->id, $u->id], [$this->last('comments')?->subject_id, $this->last('comments')?->actor_id]);

        $talk = Conversation::create(['kind' => 'group', 'title' => 'حديثٌ مع عميل', 'audience' => 'client', 'created_by' => $u->id]);
        $team = Conversation::create(['kind' => 'channel', 'title' => 'فريق', 'audience' => 'internal', 'created_by' => $u->id]);
        $n = Decision::count();
        $say(['module' => 'feed', 'record_id' => null, 'conversation_id' => $team->id]);
        $this->assertSame($n, Decision::count());
        $m = $say(['module' => 'feed', 'record_id' => null, 'conversation_id' => $talk->id]);
        $this->assertSame($m->id, $this->last('comments')?->subject_id);
        $m->update(['body' => 'نصٌّ آخر']);
        $this->assertSame($n + 2, Decision::count(), 'تحريرُ ما يقرؤه العميلُ يُخرج نصّاً جديداً');
    }

    public function test_what_the_client_writes_himself_is_not_ours_to_decide(): void
    {
        $c = $this->client();
        $u = User::factory()->create(['role_id' => $this->employee->role_id]);
        $u->forceFill(['account_type' => 'client'])->save();
        $this->actingAs($u);
        $t = Ticket::create(['subject' => 'بلاغ', 'client_id' => $c->id, 'status' => 'جديدة']);
        Comment::create(['module' => 'tickets', 'record_id' => $t->id, 'user_id' => $u->id, 'body' => 'من العميل', 'internal' => false, 'created_at' => now()]);
        $this->assertNull($this->last('comments'));
    }

    public function test_opening_the_portal_to_a_person_is_the_standing_decision_of_who_invited_him(): void
    {
        $this->actingAs($this->owner);
        $m = ClientMembership::create(['client_id' => $this->client()->id, 'user_id' => $this->employee->id, 'role' => 'viewer', 'status' => 'active']);
        $this->assertSame([Decision::STANDING, $this->owner->id, $m->id], [$this->last('client_memberships')?->basis, $this->last('client_memberships')?->actor_id, $this->last('client_memberships')?->subject_id]);
        $n = Decision::count();
        $m->update(['status' => 'suspended']);
        $this->assertSame($n, Decision::count(), 'الإغلاقُ لا يُخرج شيئاً');
        $m->update(['status' => 'active']);
        $this->assertSame($n + 1, Decision::count());
        ClientMembership::where('id', $m->id)->toBase()->update(['status' => 'invited']);
        auth()->logout();
        $m->refresh()->update(['status' => 'active']);
        $this->assertSame($n + 1, Decision::count(), 'قبولُ الدعوة ليس قراراً جديداً');
    }

    private function rule(): AlertRule
    {
        return AlertRule::create(['name' => 'قاعدةُ بريد', 'mod' => 'companies', 'field' => 'status', 'op' => 'يساوي', 'val' => 'نشطة', 'chan' => 'بريد', 'every' => 1, 'status' => 'مفعّلة', 'to_id' => $this->owner->id]);
    }

    public function test_a_rule_sends_on_the_decision_of_whoever_switched_it_on_and_never_stops_for_it(): void
    {
        \App\Models\Company::create(['name_ar' => 'شركة', 'status' => 'نشطة']);
        $this->actingAs($this->owner);
        $rule = $this->rule();
        auth()->logout();
        (new AlertEngine)->daily();
        $m = OutboxMessage::where('kind', 'rule:' . $rule->id)->orderBy('id')->firstOrFail();
        $d = Decision::findOrFail($m->outward_id);
        $this->assertSame([Decision::STANDING, $this->owner->id, (string) $rule->id], [$d->basis, $d->actor_id, $d->subject_id]);
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $m->refresh()->state);

        // ومن غيّرها بغير يدٍ معروفة: تصل أهلَها كما كانت، ولا تُنسب إلى من لم يقرّرها
        DB::table('alert_rules')->where('id', $rule->id)->update(['chan' => 'الكل']);
        $this->travel(3)->days();
        (new AlertEngine)->daily();
        $late = OutboxMessage::where('kind', 'rule:' . $rule->id)->where('channel', 'mail')->where('id', '!=', $m->id)->orderBy('id')->firstOrFail();
        $this->assertNull($late->outward_id);
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $late->refresh()->state);
    }

    public function test_a_notice_to_a_client_account_leaves_and_is_recorded(): void
    {
        $u = User::factory()->create(['role_id' => $this->employee->role_id, 'email' => 'guest@outside.test']);
        $u->forceFill(['account_type' => 'client'])->save();
        $this->actingAs($this->owner);
        $m = OutboxMessage::create(['user_id' => $u->id, 'kind' => 'ticket', 'channel' => 'mail', 'text' => 'تذكرتك حُلّت', 'state' => 'queued', 'created_at' => now()]);
        $this->assertSame($this->owner->id, Decision::findOrFail($m->outward_id)->actor_id);
        auth()->logout();
        $this->artisan('hub:outbox');
        $this->assertSame('sent', $m->refresh()->state);
    }

    public function test_a_visitor_cannot_make_the_system_write_to_a_stranger_with_nobody_behind_it(): void
    {
        Route::middleware('web')->get('/_outward-probe/{kind}', function (string $kind) {
            return OutboxMessage::create(['kind' => $kind, 'channel' => 'mail', 'target' => 'stranger@outside.test', 'text' => 'نصّ', 'state' => 'queued', 'created_at' => now()])->id;
        });
        $id = $this->get('/_outward-probe/letter')->assertOk()->getContent();
        $m = OutboxMessage::findOrFail($id);
        $this->assertSame(['failed', Outward::NOBODY], [$m->state, $m->error]);
        $this->artisan('hub:outbox');
        $this->assertSame('failed', $m->refresh()->state);
        $asked = OutboxMessage::findOrFail($this->get('/_outward-probe/password_reset')->assertOk()->getContent());
        $this->assertSame('queued', $asked->state, 'من نسي كلمتَه يطلبها لنفسه');
    }

    public function test_push_carries_no_text_of_the_notice(): void
    {
        $n = \App\Models\HubNotification::create(['user_id' => $this->owner->id, 'kind' => 'ticket', 'text' => 'نصٌّ يحمل اسمَ عميل', 'read' => false, 'created_at' => now()]);
        $this->assertStringNotContainsString('اسمَ عميل', (string) json_encode(\App\Support\Mobile\PushService::payloadFor($n), JSON_UNESCAPED_UNICODE));
    }
}
