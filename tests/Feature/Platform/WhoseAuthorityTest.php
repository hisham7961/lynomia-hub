<?php

namespace Tests\Feature\Platform;

use App\Models\Asset;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Comment;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Flow;
use App\Models\HubNotification;
use App\Models\InboundHook;
use App\Models\OutboxMessage;
use App\Models\Project;
use App\Models\PushToken;
use App\Models\Quote;
use App\Models\Role;
use App\Models\ShareLink;
use App\Models\SignRequest;
use App\Models\StockItem;
use App\Models\StockMove;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Access\ByLink;
use App\Support\Access\CompanyAuthority;
use App\Support\Platform\FlowRunner;
use App\Support\Push\PushProvider;
use App\Support\Push\PushSendResult;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** شركاتُ الحساب تحدّ من يعمل بحسابه. والرابطُ والطابورُ والعميلُ ليسوا هو، ولو كان داخلاً في المتصفّح نفسِه */
class WhoseAuthorityTest extends TestCase
{
    /** كلُّ مسارٍ لا يسأل عن داخل: سلطتُه رابطٌ (`by.link`)، أو لماذا لا يلزمه */
    private const OPEN = [
        'sign.show' => 'sign', 'sign.otp' => 'sign', 'sign.unlock' => 'sign', 'sign.sign' => 'sign', 'sign.decline' => 'sign', 'sign.doc' => 'sign', 'sign.cert' => 'sign', 'sign.pdf' => 'sign',
        'share.show' => 'share', 'share.unlock' => 'share', 'share.file' => 'share',
        'hook.receive' => 'hook',
        'activate.show' => 'activate', 'activate.otp' => 'activate', 'activate.set' => 'activate', 'mobile.activation.show' => 'activate', 'mobile.activation.complete' => 'activate',
        'recover.show' => 'recover', 'recover.finish' => 'recover', 'recover.stop' => 'recover', 'recover.stop.do' => 'recover',
        // بلا جلسةٍ أصلاً: جهازٌ يوقّع كلَّ طلب، أو يسجَّل برمزه
        'endpoint' => '-', 'enroll.device' => '-',
        // للزائر وحدَه (`guest`)، أو يصير صاحبَها داخلاً ثم يعمل بحسابه
        'login' => '-', 'login.otp' => '-', 'login.sso' => '-', 'login.sso.back' => '-', 'passkey.login.options' => '-', 'passkey.login.verify' => '-',
        'password.request' => '-', 'password.email' => '-', 'password.reset' => '-', 'password.update' => '-',
        'mobile.auth.login' => '-', 'mobile.auth.mfa_verify' => '-', 'mobile.auth.refresh' => '-',
        // يقرأ ولا يكتب سجلّاً
        'sign.verify' => '-', 'sign.verify.doc' => '-', 'healthz' => '-', 'csp.report' => '-', 'mobile.aasa' => '-', 'mobile.assetlinks' => '-', 'mobile.app_config' => '-', 'mobile.health' => '-',
        'mobile.openapi' => '-', 'pwa' => '-', 'up' => '-',
    ];

    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    private function person(): User
    {
        $role = Role::create(['name' => 'دور', 'scope' => 'all', 'flags' => ['combine' => 1], 'matrix' => array_fill_keys(['tasks', 'tickets', 'stock', 'stockmv', 'clients', 'projects', 'contracts', 'assets', 'quotes', 'incidents'],
            ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'attach' => 1])]);

        return User::create(['name' => 'شخص', 'email' => 'p@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => [$this->a->id], 'company_reach' => 'listed']);
    }

    private function refused(\Closure $do, string $what = ''): void
    {
        try {
            $do();
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode(), $what);

            return;
        }
        $this->fail('كُتب في شركةٍ ليست له: ' . $what);
    }

    // ── أين تبدأ سلطةُ الرابط ──

    public function test_every_door_without_a_sign_in_says_whose_authority_it_has(): void
    {
        $said = $links = [];
        foreach (Route::getRoutes() as $r) {
            $mw = $r->gatherMiddleware();
            $kind = collect($mw)->first(fn ($m) => is_string($m) && str_starts_with($m, 'by.link:'));
            $signedIn = collect($mw)->contains(fn ($m) => is_string($m) && ($m === 'auth' || $m === 'mobile.session' || $m === \App\Http\Middleware\ApiAuth::class));
            $name = (string) $r->getName();
            if ($kind !== null) {
                $this->assertFalse($signedIn, "{$name}: من دخل بحسابه لا يعمل بسلطة رابط");
                $this->assertContains('token', $r->parameterNames(), $name);
                $links[$name] = substr($kind, 8);
            }
            if ($signedIn) continue;
            $at = match (true) {
                in_array('endpoint.signature', $mw, true) => 'endpoint',
                str_contains($r->getActionName(), 'PwaController') => 'pwa',
                $r->uri() === 'up' => 'up',
                in_array($r->uri(), ['login', 'login/otp'], true) => str_replace('/', '.', $r->uri()),
                default => $name,
            };
            if (str_starts_with($r->uri(), 'storage/')) continue;
            $this->assertArrayHasKey($at, self::OPEN, "بابٌ بلا دخولٍ لم يُقل بسلطة من يعمل: {$r->uri()} ({$name})");
            $said[$at] = true;
        }
        $this->assertSame([], array_keys(array_diff_key(self::OPEN, $said)), 'مسارٌ لم يعد قائماً');
        $this->assertEquals(array_filter(self::OPEN, fn ($k) => $k !== '-'), $links);
        $this->assertSame(array_keys(ByLink::KINDS), array_values(array_unique(array_values(array_filter(self::OPEN, fn ($k) => $k !== '-')))));
    }

    /** ولا يفتحها غيرُ الوسيط، والوسيطُ لا يفتحها بلا رمزٍ صحيح، وتُغلق بعده وإن سقط */
    public function test_an_ordinary_person_cannot_enter_it(): void
    {
        $callers = collect(File::allFiles(app_path()))->filter(fn ($f) => preg_match('/CompanyAuthority::through\(|ByLink::of\(/', $f->getContents()))->map(fn ($f) => $f->getFilename())->values()->all();
        $this->assertSame(['ActsByLink.php'], $callers);
        $this->assertFalse((new \ReflectionClass(ByLink::class))->isInstantiable());

        $s = SignRequest::create(['title' => 'ورقة', 'body' => 'نص', 'pass' => Hash::make('Secret1234'), 'token' => str_repeat('t', 40), 'verify_code' => 'V-1', 'status' => 'بانتظار التوقيع']);
        foreach ([['sign', ''], ['sign', str_repeat('T', 40)], ['sign', 'xx'], ['share', $s->token], ['hook', $s->token], ['activate', $s->token], ['recover', $s->token]] as [$kind, $token]) $this->assertNull(ByLink::of($kind, $token), "{$kind} {$token}");

        $theirs = Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'company_id' => $this->b->id]);
        $this->actingAs($this->person());
        $write = fn () => $theirs->fresh()->forceFill(['status' => 'منجزة'])->save();
        try {
            CompanyAuthority::through(ByLink::of('sign', $s->token), function () use ($write) {
                $this->assertFalse(CompanyAuthority::bounded());
                $write();
                throw new \RuntimeException('سقط');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame('منجزة', $theirs->fresh()->status);
        $this->refused(fn () => $theirs->fresh()->forceFill(['status' => 'جديدة'])->save(), 'بقيت مفتوحةً بعد سقوطه');
        // وطلبٌ تالٍ بحسابه يُسأل، ولو مرّ قبله رابط، ولو حمل الطلبُ رمزاً
        $this->get(route('sign.show', $s->token));
        $this->post(route('m.status', ['tasks', $theirs->id]) . '?token=' . $s->token, ['status' => 'جديدة', 'token' => $s->token])->assertNotFound();
        $this->refused(fn () => $theirs->fresh()->forceFill(['status' => 'جديدة'])->save(), 'بعد رابط');
    }

    // ── الروابطُ وفي المتصفّح داخل ──

    public function test_a_signature_is_archived_whole_whoever_is_signed_in(): void
    {
        Storage::fake('local');
        $u = $this->person();
        $c = Contract::create(['title' => 'عقد', 'type' => 'خدمات', 'status' => 'قيد التوقيع', 'company_id' => $this->b->id]);
        $q = Quote::create(['title' => 'عرض', 'doc_no' => 'Q-1', 'status' => 'مرسل', 'company_id' => $this->b->id]);
        foreach ([['contract_id' => $c->id], ['link_module' => 'quotes', 'link_id' => $q->id]] as $i => $to) {
            $s = SignRequest::create($to + ['title' => 'وثيقة', 'body' => 'نص', 'pass' => Hash::make('Secret1234'), 'token' => str_repeat((string) $i, 40), 'verify_code' => "V-{$i}", 'status' => 'بانتظار التوقيع',
                'created_by' => $this->owner->id]);
            $this->actingAs($u)->withSession(["sign.ok.{$s->token}" => true])->get(route('sign.show', $s->token))->assertOk();
            $this->post(route('sign.sign', $s->token), ['signer_name' => 'شخص', 'signature' => 'data:image/png;base64,' . str_repeat('A', 200)])->assertOk();
            $this->assertSame('وُقّع', $s->fresh()->status);
            $this->assertNotNull($s->fresh()->evidence_hash, 'لم تُحفظ بصمةُ الأدلة');
        }
        $this->assertSame(['ساري', 'مقبول'], [$c->fresh()->status, $q->fresh()->status]);
    }

    public function test_a_shared_file_and_an_incoming_message_do_not_ask_the_browser_s_person(): void
    {
        $this->actingAs($this->person());
        $l = ShareLink::create(['token' => Str::random(48), 'title' => 'ملف', 'path' => 'x', 'mime' => 'application/pdf', 'created_by' => $this->owner->id, 'created_at' => now()]);
        $this->get(route('share.show', $l->token))->assertOk();
        $this->assertSame(1, (int) $l->fresh()->views);

        $h = InboundHook::create(['name' => 'نقطة', 'token' => Str::random(48), 'secret' => 'مفتاح', 'enabled' => true, 'company_id' => $this->b->id, 'created_by' => $this->owner->id]);
        $body = '{"a":1}';
        $send = fn (string $sig) => $this->call('POST', route('hook.receive', $h->token), [], [], [], ['HTTP_X_HUB_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'], $body);
        $send('sha256=خطأ')->assertStatus(401);
        $this->assertSame(0, DB::table('inbound_hook_events')->count());
        $send('sha256=' . hash_hmac('sha256', $body, 'مفتاح'))->assertOk();
        $this->assertSame([1, 1], [DB::table('inbound_hook_events')->count(), (int) $h->fresh()->hits]);
    }

    /** بوّابةُ العميل: حدُّه عميلُه لا شركة. ومن يجيبه من الداخل يجيب ما يراه */
    public function test_a_client_and_who_answers_them(): void
    {
        $c = Client::create(['name' => 'عميل', 'stage' => 'عميل حالي']);
        Project::create(['name' => 'مشروع', 'client_id' => $c->id, 'company_id' => $this->b->id]);
        $role = Role::create(['name' => 'عميل', 'scope' => 'all', 'flags' => [], 'matrix' => []]);
        $u = User::create(['name' => 'حسابُ عميل', 'email' => 'c@client.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'account_type' => 'client', 'password_changed_at' => now()]);
        ClientMembership::create(['client_id' => $c->id, 'user_id' => $u->id, 'role' => 'viewer', 'status' => 'active', 'activated_at' => now()]);
        $theirs = Ticket::create(['subject' => 'في الثانية', 'status' => 'بانتظار العميل', 'client_id' => $c->id, 'company_id' => $this->b->id]);
        $nobodys = Ticket::create(['subject' => 'بلا شركة', 'status' => 'بانتظار العميل', 'client_id' => $c->id]);
        DB::table('tickets')->where('id', $nobodys->id)->update(['company_id' => null]);

        $this->actingAs($u);
        foreach ([$theirs, $nobodys] as $t) {
            $this->post(route('portal.ticket.reply', $t->id), ['body' => 'وهذا ردّي'])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(1, Comment::where('record_id', $t->id)->count(), $t->subject);
        }
        $this->flushSession();
        $this->actingAs($this->person());
        $this->post(route('comments.store'), ['module' => 'tickets', 'record_id' => $nobodys->id, 'body' => 'وصلنا'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('m.status', ['tickets', $nobodys->id]), ['status' => 'قيد المعالجة'])->assertSessionHasNoErrors();
        $this->assertSame('قيد المعالجة', $nobodys->fresh()->status);
        $this->post(route('comments.store'), ['module' => 'tickets', 'record_id' => $theirs->id, 'body' => 'وصلنا'])->assertNotFound();
        $this->assertSame([2, 1], [Comment::where('record_id', $nobodys->id)->count(), Comment::where('record_id', $theirs->id)->count()]);
    }

    // ── الطابورُ والمجدول ──

    /** عاملُ الطابور لا يبقى فيه من دخل قبله، وما يُنفَّذ في طلبه يُسأل كما يُسأل هو */
    public function test_a_queue_worker_acts_for_nobody_and_a_job_run_at_once_acts_for_its_person(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.after_commit' => false]);
        $t = Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'company_id' => $this->b->id]);
        $id = $t->id;
        $this->actingAs($this->person());
        $this->refused(fn () => dispatch_sync(new WriteTask($id, 'منجزة')), 'بطابورٍ يُنفَّذ في الطلب');
        $this->assertSame('جديدة', $t->fresh()->status);

        dispatch(new WriteTask($id, 'منجزة'));
        $this->assertSame(1, DB::table('jobs')->count());
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default'])->assertSuccessful();
        $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
        $this->assertSame('منجزة', $t->fresh()->status);
        $this->assertNull(auth()->user());
    }

    /** لا أمرَ مجدولاً يعمل باسم من تحدّه شركة. ومن يُعدّ هنا ويدخل باسم أحدٍ يقول لماذا */
    public function test_who_signs_in_inside_the_code_is_counted(): void
    {
        $found = [];
        foreach (File::allFiles(app_path()) as $f) {
            if (preg_match_all('/Auth::(?:setUser|login|loginUsingId|once\w*)\(|auth\(\)->(?:setUser|login)\w*\(/', $f->getContents(), $x)) $found[$f->getFilename()] = count($x[0]);
            $this->assertStringNotContainsString('implements ShouldQueue', $f->getContents(), $f->getFilename() . ': عملُ طابورٍ جديد. يعمل بلا داخل، فاكتب له اختبارَ شركته');
        }
        ksort($found);
        $this->assertSame([
            'ActivationController.php' => 1, 'ApiAuth.php' => 1, 'AuthController.php' => 1,
            'BriefSections.php' => 2,       // يقرأ ما يراه صاحبُ الموجز ثم يعيد من كان، ولا يكتب
            'HubDigest.php' => 1,           // المالكُ: لا تحدّه شركة
            'MobileAuthController.php' => 3, 'MobileSessionAuth.php' => 1, 'PasskeyController.php' => 1, 'SsoController.php' => 1,
        ], $found);
    }

    /** المجدولُ يعمل على سجلّات الشركات كلِّها، ومُرسِلُ الصادر كذلك وإن شغّله من تحدّه شركة */
    public function test_scheduled_work_reaches_every_company(): void
    {
        Http::fake();
        foreach ([$this->a, $this->b] as $c) \App\Models\ContractObligation::create(['title' => 'التزام', 'company_id' => $c->id, 'status' => 'قائم', 'due' => now()->subDays(3)->toDateString()]);
        $this->artisan('hub:automation')->assertSuccessful();
        $this->assertSame(['متأخر', 'متأخر'], DB::table('contract_obligations')->pluck('status')->all());

        $w = Webhook::create(['name' => 'و', 'url' => 'https://93.184.216.34/x', 'secret' => 'س', 'events' => '*', 'active' => true]);
        WebhookDelivery::create(['webhook_id' => $w->id, 'event' => 'tasks.created', 'event_id' => 'e1', 'payload' => '{}', 'state' => 'queued', 'created_at' => now()]);
        $this->actingAs($this->person());
        $this->artisan('hub:outbox')->assertSuccessful();
        $this->assertSame('sent', WebhookDelivery::sole()->state, (string) WebhookDelivery::sole()->error);
    }

    // ── ما حول السجلّ: تعليقٌ ومرفقٌ وقراءةٌ ومستودعٌ مشترك ──

    public function test_comments_files_and_seen_marks_follow_what_the_person_sees(): void
    {
        Storage::fake('local');
        $this->hubSetting('audit.reads', '1');
        $u = $this->person();
        $p = Project::create(['name' => 'مشروع', 'company_id' => $this->b->id]);
        $make = function (?string $c) use ($p): Task {
            $t = Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'project_id' => $p->id]);
            DB::table('tasks')->where('id', $t->id)->update(['company_id' => $c]);
            Comment::create(['module' => 'tasks', 'record_id' => $t->id, 'user_id' => $this->owner->id, 'body' => 'قبله', 'created_at' => now()]);

            return $t;
        };
        [$mine, $nobodys, $theirs] = [$make($this->a->id), $make(null), $make($this->b->id)];
        $this->actingAs($u);
        foreach ([[$mine, true], [$nobodys, true], [$theirs, false]] as $i => [$t, $sees]) {
            $first = Comment::where('record_id', $t->id)->sole();
            $page = $this->get(route('m.show', ['tasks', $t->id]));
            $say = $this->post(route('comments.store'), ['module' => 'tasks', 'record_id' => $t->id, 'body' => 'تعليق']);
            $react = $this->post(route('comments.react', $first->id), ['emoji' => '👍']);
            $file = $this->post(route('att.store'), ['module' => 'tasks', 'record_id' => $t->id, 'file' => UploadedFile::fake()->createWithContent('n.txt', 'نص')]);
            $n = [Comment::where('record_id', $t->id)->count(), DB::table('attachments')->where('record_id', $t->id)->count(), in_array($u->id, (array) $first->fresh()->read_by, true)];
            if ($sees) {
                $page->assertOk();
                foreach ([$say, $react, $file] as $r) $this->assertLessThan(400, $r->getStatusCode(), "{$i}: " . $r->exception?->getMessage());
                $this->assertSame([2, 1, true], $n, (string) $i);
            } else {
                foreach ([$page, $say, $react, $file] as $r) $this->assertContains($r->getStatusCode(), [403, 404]);
                $this->assertSame([1, 0, false], $n);
            }
        }
    }

    /** صنفٌ في مستودعٍ مشترك: ما لا شركةَ له يتحرّك من حركةٍ في شركته، وما للأخرى لا يتحرّك وإن كان في المستودع نفسِه */
    public function test_a_shared_warehouse_moves_what_is_shared_and_not_what_is_another_s(): void
    {
        $this->actingAs($this->owner);
        $of = function (?string $c): array {
            $i = StockItem::create(['name' => 'صنف', 'company_id' => $c, 'qty' => 10, 'warehouse' => 'الرئيسي']);
            DB::table('stock_items')->where('id', $i->id)->update(['company_id' => $c]);

            return [$i, StockMove::create(['item_id' => $i->id, 'company_id' => $this->a->id, 'kind' => 'استلام', 'qty' => 5, 'status' => 'مسودة', 'to_wh' => 'الرئيسي', 'date' => now()->toDateString()])];
        };
        [[$shared, $m1], [$theirs, $m2], [$mine, $m3]] = [$of(null), $of($this->b->id), $of($this->a->id)];
        $this->actingAs($this->person());
        foreach ([$m1, $m2, $m3] as $m) $this->post(route('stockmv.act', $m->id), ['do' => 'confirm']);
        $this->assertSame([15.0, 10.0, 15.0], array_map(fn ($i) => (float) $i->fresh()->qty, [$shared, $theirs, $mine]));
        $this->assertSame('مسودة', $m2->fresh()->status);
        // وصفحةُ الصنف المشترك نفسِه ليست له، كما كانت
        $this->get(route('m.show', ['stock', $shared->id]))->assertNotFound();
    }

    // ── ما رُدّ لا يُرسَل ──

    public function test_nothing_is_sent_for_a_write_that_was_turned_back(): void
    {
        Http::fake();
        $push = new class implements PushProvider
        {
            public int $sent = 0;

            public function name(): string
            {
                return 'fcm';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(string $token, string $platform, array $payload): PushSendResult
            {
                $this->sent++;

                return PushSendResult::sent('x');
            }
        };
        $this->app->instance(PushProvider::class, $push);
        PushToken::create(['installation_id' => (string) Str::uuid(), 'user_id' => $this->owner->id, 'platform' => 'ios', 'provider' => 'fcm', 'token' => 'tok', 'last_confirmed_at' => now()]);
        Webhook::create(['name' => 'و', 'url' => 'https://93.184.216.34/x', 'secret' => 'س', 'events' => '*', 'active' => true]);
        Flow::create(['name' => 'مسار', 'module' => 'tasks', 'event' => 'updated', 'enabled' => true, 'actions' => [['type' => 'mail', 'to_email' => 'x@test.local', 'text' => 'تغيّر'], ['type' => 'notify', 'to' => 'owners', 'text' => 'تغيّر']]]);
        $mine = Task::create(['title' => 'مهمتي', 'status' => 'جديدة', 'company_id' => $this->a->id]);
        $theirs = Asset::create(['name' => 'أصل', 'company_id' => $this->b->id]);
        $this->actingAs($this->person());
        $count = fn (): array => [OutboxMessage::count(), WebhookDelivery::count(), HubNotification::count(), $push->sent, DB::table('audits')->count()];
        $act = fn (bool $far) => CompanyAuthority::whole(function () use ($mine, $theirs, $far) {
            $t = $mine->fresh();
            $t->forceFill(['status' => 'قيد التنفيذ'])->save();
            FlowRunner::fire('updated', 'tasks', $t);
            if ($far) $theirs->fresh()->forceFill(['name' => 'غيره'])->save();
        });
        $before = $count();
        $this->refused(fn () => $act(true));
        $this->assertSame($before, $count(), 'بقي ما يُرسل لفعلٍ رُدّ');
        $this->assertSame('جديدة', $mine->fresh()->status);
        $this->artisan('hub:outbox')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());

        // والفعلُ نفسُه حين يتمّ يُرسل: فما سكت أعلاه سكت لأنه رُدّ
        $act(false);
        $now = $count();
        foreach ([0, 1, 2, 4] as $i) $this->assertGreaterThan($before[$i], $now[$i], (string) $i);
        $this->assertSame($now[2] - $before[2], $push->sent);
        $this->artisan('hub:outbox')->assertSuccessful();
        $this->assertCount(1, app('mailer')->getSymfonyTransport()->messages());
        Http::assertSentCount(1);
    }
}

/** عملُ طابورٍ يكتب على سجلّ */
class WriteTask implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Bus\Queueable;
    use \Illuminate\Foundation\Bus\Dispatchable;
    use \Illuminate\Queue\InteractsWithQueue;

    public function __construct(public string $id, public string $to) {}

    public function handle(): void
    {
        Task::findOrFail($this->id)->forceFill(['status' => $this->to])->save();
    }
}
