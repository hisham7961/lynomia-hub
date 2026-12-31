<?php

namespace Tests\Feature\Platform;

use App\Models\Attachment;
use App\Models\ChangeOrder;
use App\Models\Contract;
use App\Models\ContractApprovalStep;
use App\Models\Employee;
use App\Models\EmployeeCustodyMove;
use App\Models\FinDocument;
use App\Models\Idea;
use App\Models\LeaveRequest;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\Quote;
use App\Models\SignRequest;
use App\Support\Platform\Approvals\ApprovingWrite;
use App\Support\Platform\ApprovalService;
use App\Support\Security\IdentityNeeded;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\AsksWhoIsThere;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/**
 * **كلُّ كتابةٍ تعتمد سجلاً تسأل من هو، من أيِّ بابٍ جاءت** حين يُشغَّل `approval.stepup`: بعد فحص الحق وقبل الحفظ،
 * من جدولٍ واحد (`ApprovingWrite::TABLE`). وما لا يعتمد لا يسأل.
 */
class ApprovingWriteTest extends TestCase
{
    use AsksWhoIsThere, InteractsWithMobileAuth, MakesApprovals;

    /** ما يُقرأ «معتمد» في السجل وليس اعتماداً يُكتب من نموذجه، ولماذا */
    private const NOT_OURS = [
        'apps.appleRev' => 'مراجعةُ المتجر لا مراجعتُنا',
        'apps.googleRev' => 'مراجعةُ المتجر لا مراجعتُنا',
        'acts.status' => 'مقفولٌ في النموذج، ويُكتب من صفحة المحضر وحدَها: `ActDesk::decide` يسأل دائماً',
        'letters.kind' => 'نوعُ كتابٍ من جهةٍ أو إليها، لا اعتمادٌ عندنا',
        'approvals.status' => 'مقفولٌ في النموذج، ويُكتب بالحسم وحدَه: `ApprovalService::judge` يسأل',
        'autos.trigger' => 'اسمُ حدثٍ يبدأ منه المسارُ الآليّ',
        'autos.act1' => 'اسمُ فعلٍ في المسار الآليّ',
        'autos.act2' => 'اسمُ فعلٍ في المسار الآليّ',
        'quotes.status:مقبول' => 'قبولُ العميل لا اعتمادُنا',
        'suppliers.rating' => 'تقييمُ مورّد',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->hubSetting('approval.stepup', '1');
        $this->forgetIdentity();
    }

    private function order(array $more = []): Purchase
    {
        $p = Purchase::create($more + ['doc_no' => 'PO-' . uniqid(), 'status' => 'بانتظار الاعتماد', 'amount' => 100, 'date' => now()->toDateString()]);
        $p->forceFill(['created_by' => $this->employee->id])->saveQuietly();

        return $p->refresh();
    }

    // ── الجدولُ كاملٌ، وموصولٌ بالحفظ ──

    public function test_every_approved_value_in_the_registry_asks_or_says_why_not(): void
    {
        [$open, $used] = [[], []];
        foreach (config('hub.modules') as $module => $def) {
            foreach ($def['fields'] ?? [] as $f) {
                foreach ((array) ($f['options'] ?? []) as $o) {
                    if (! is_string($o) || ! preg_match('/معتمد|موافق|مقبول|مصادق/u', $o)) continue;
                    if (in_array($o, ApprovingWrite::TABLE['App\\Models\\' . $def['model']][$f['col']][0] ?? [], true)) continue;
                    $why = array_values(array_filter(["{$module}.{$f['key']}", "{$module}.{$f['key']}:{$o}"], fn ($k) => isset(self::NOT_OURS[$k])));
                    $why === [] ? $open[] = "{$module}.{$f['key']} «{$o}»" : $used[] = $why[0];
                }
            }
        }
        $this->assertSame([], $open, 'قيمةٌ معتمِدة لا تسأل ولا يُقال لماذا');
        $this->assertSame([], array_values(array_diff(array_keys(self::NOT_OURS), $used)), 'استثناءٌ لم يعد في السجل');
    }

    /** ما لا يُسأل الخارجُ منه يَسأل هو نفسُه، وإلا صار طريقاً حول السؤال. والمدفوعُ وحدَه تشتقّه الدفعات */
    public function test_no_value_is_a_way_around_the_question(): void
    {
        foreach (ApprovingWrite::TABLE as $class => $cols) foreach ($cols as $col => [$asks, $past]) {
            $this->assertSame($class === FinDocument::class ? ['مدفوعة', 'مدفوعة جزئياً'] : [], array_values(array_diff($past, $asks)), "{$class}.{$col}");
        }
        $doc = FinDocument::create(['kind' => 'فاتورة مبيعات', 'doc_no' => 'INV-1', 'total' => 100, 'state' => 'مسودة']);
        $doc->update(['state' => 'مدفوعة']);
        $this->assertSame('مسودة', $doc->refresh()->state, '«مدفوعة» لا تُكتب بيدٍ بلا دفعة، فلا يُخرج منها إلى «معتمدة» بلا سؤال');
    }

    public function test_every_row_of_the_table_is_wired_to_the_save(): void
    {
        $this->actingAs($this->owner);
        $r = Request::create('/');
        $r->setLaravelSession(app('session.store'));
        $this->app->instance('request', $r);
        foreach (ApprovingWrite::TABLE as $class => $cols) foreach ($cols as $col => [$asks]) foreach ($asks as $v) {
            /** @var \Illuminate\Database\Eloquent\Model $m */
            foreach (['creating' => new $class, 'updating' => (new $class)->newFromBuilder([(new $class)->getKeyName() => (string) Str::uuid(), $col => 'غيرها'])] as $event => $m) {
                $m->forceFill([$col => $v]);
                try {
                    app('events')->until("eloquent.{$event}: {$class}", $m);
                    $this->fail("{$class}.{$col} «{$v}» ({$event}) لا تسأل");
                } catch (IdentityNeeded $e) {
                    $this->assertStringContainsString('/stepup', (string) $e->render()->headers->get('Location'));
                }
            }
        }
    }

    // ── الأبواب ──

    public function test_the_doors_of_other_modules_ask_too(): void
    {
        $this->actingAs($this->owner);
        $project = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        $order = ChangeOrder::create(['title' => 'جدارٌ إضافيّ', 'project_id' => $project->id, 'status' => 'قيد الاعتماد', 'value_delta' => 10]);
        $url = $this->from('/m/changeorders?view=board')->postJson(route('m.status', ['changeorders', $order->id]), ['status' => 'معتمد'])
            ->assertStatus(428)->assertJsonPath('code', 'STEP_UP_REQUIRED')->json('url');
        $this->assertStringContainsString(urlencode('/m/changeorders?view=board'), $url, 'يعود إلى اللوحة التي سحب منها');
        $this->assertSame('قيد الاعتماد', $order->refresh()->status);

        $quote = Quote::create(['title' => 'عرض', 'status' => 'مسودة', 'total' => 10]);
        $idea = Idea::create(['title' => 'فكرة', 'status' => 'جديدة']);
        $this->from('/')->post(route('m.bulk', 'quotes'), ['do' => 'status', 'ids' => [$quote->id], 'status' => 'معتمد'])->assertRedirectContains('/stepup');
        $this->from('/')->post(route('m.status', ['ideas', $idea->id]), ['status' => 'معتمدة'])->assertRedirectContains('/stepup');
        $this->assertSame(['مسودة', 'جديدة'], [$quote->refresh()->status, $idea->refresh()->status]);

        // وما ليس اعتماداً يمضي
        $this->post(route('m.status', ['ideas', $idea->id]), ['status' => 'قيد التقييم'])->assertOk();
        $this->assertSame('قيد التقييم', $idea->refresh()->status);
        $this->identityConfirmed()->postJson(route('m.status', ['changeorders', $order->id]), ['status' => 'معتمد'])->assertOk();
        $this->assertSame('معتمد', $order->refresh()->status);
    }

    public function test_an_older_version_that_was_approved_is_not_brought_back_unasked(): void
    {
        $this->actingAs($this->owner);
        [$i, $q] = [Idea::create(['title' => 'فكرة', 'status' => 'معتمدة']), Quote::create(['title' => 'عرض', 'status' => 'معتمد', 'total' => 10])];
        $i->update(['status' => 'قيد التقييم']);
        $q->update(['status' => 'مراجعة داخلية', 'title' => 'عرضٌ آخر']);
        $was = fn ($m, string $s) => (int) $m->versions()->get()->first(fn ($v) => ($v->snapshot['status'] ?? null) === $s)->version;
        [$iv, $qv] = [$was($i, 'معتمدة'), $was($q, 'معتمد')];

        $this->from('/')->post(route('m.version.restore', ['ideas', $i->id, $iv]))->assertRedirectContains('/stepup');
        $this->assertSame('قيد التقييم', $i->refresh()->status);
        // والعرضُ لا تعود حالتُه من نسخة (`VersionRestore::MOVED`)، فلا يُسأل من يعيد عنوانَه
        $this->post(route('m.version.restore', ['quotes', $q->id, $qv]))->assertRedirect('/');
        $this->assertSame(['عرض', 'مراجعة داخلية'], [$q->refresh()->title, $q->status]);
        $this->identityConfirmed()->post(route('m.version.restore', ['ideas', $i->id, $iv]))->assertRedirect('/');
        $this->assertSame('معتمدة', $i->refresh()->status);
    }

    public function test_a_file_with_an_approved_row_waits_and_is_not_uploaded_twice(): void
    {
        $this->actingAs($this->owner)->from('/')->post(route('m.import', 'ideas'), ['file' => UploadedFile::fake()->createWithContent('i.csv', "العنوان,الحالة\nالأولى,جديدة\nالثانية,معتمدة\n")])->assertOk();
        $map = ['map' => ['0' => 'title', '1' => 'status']];

        $to = $this->from(route('m.import', 'ideas'))->post(route('m.import.run', 'ideas'), $map)->assertRedirectContains('/stepup')->headers->get('Location');
        $this->assertSame(0, Idea::count(), 'لا صفَّ قبل أن يُعرف من هو');
        $back = $this->confirmAt((string) $to);
        $this->assertSame('/m/ideas/import', parse_url($back, PHP_URL_PATH));
        $this->get($back)->assertOk()->assertSee('مطابقة أعمدة الملف')->assertSeeInOrder(['name="map[1]"', 'value="status" selected'], false);

        $this->post(route('m.import.run', 'ideas'), $map)->assertOk()->assertSee('2');
        $this->assertSame(['جديدة', 'معتمدة'], Idea::orderByDesc('status')->pluck('status')->sort()->values()->all());
        $this->assertNull(session('import'), 'ولا يبقى ملفُّه بعد التنفيذ');
        $this->get(route('m.import', 'ideas'))->assertOk()->assertDontSee('مطابقة أعمدة الملف');
    }

    public function test_a_contract_stage_a_leave_and_a_custody_expense(): void
    {
        $this->hubSetting('contracts.approval_steps', json_encode([['kind' => 'مالية', 'min_value' => 1, 'approver_id' => $this->employee->id]], JSON_UNESCAPED_UNICODE));
        $c = Contract::create(['title' => 'عقد', 'type' => 'عقد عميل', 'status' => 'مسودة', 'value' => 5000]);
        $this->actingAs($this->owner)->post('/esign', ['title' => 'توقيع', 'free_body' => 'نص', 'contract_id' => $c->id, 'signers' => json_encode([['name' => 'موقّع', 'email' => 'x@example.com', 'role' => 'موقّع']], JSON_UNESCAPED_UNICODE)]);
        $req = SignRequest::firstOrFail();
        $stage = fn () => ContractApprovalStep::where('request_id', $req->id)->sole()->status;
        $this->asksWho($this->employee, $this->viewer, "/esign/{$req->id}/approve", [], $stage, 'بانتظار', 'موافق');

        $emp = Employee::create(['name' => 'ليلى', 'status' => 'نشط', 'user_id' => $this->viewer->id, 'manager_id' => $this->employee->id]);
        $leave = LeaveRequest::create(['emp_id' => $emp->id, 'type' => 'سنوية', 'date_from' => '2027-02-01', 'date_to' => '2027-02-02', 'status' => 'مقدّم']);
        // صاحبُ الطلب يُقال له «لا يُقرَّر في طلب النفس» ولا يُسأل من هو
        $this->asksWho($this->employee, $this->viewer, route('leaves.decide', $leave->id), ['decision' => 'approve'], fn () => $leave->refresh()->status, 'مقدّم', 'معتمد');

        $paper = Attachment::create(['module' => 'hr', 'record_id' => $emp->id, 'original_name' => 'إيصال.pdf', 'path' => 'x.pdf', 'disk' => 'local', 'mime' => 'application/pdf', 'size' => 1, 'uploaded_by' => $this->owner->id]);
        $this->asksWho($this->owner, $this->employee, route('custody.wallet.expense'), ['employee_id' => $emp->id, 'amount' => 5, 'receipt_id' => $paper->id], fn () => EmployeeCustodyMove::where('kind', 'expense')->count(), 0, 1);
    }

    public function test_sending_a_quote_over_the_limit_is_its_approval(): void
    {
        $this->hubSetting('quotes.approve_amount', '1000');
        $quote = fn (int $total) => tap(Quote::create(['title' => 'عرض', 'status' => 'مسودة']), fn ($q) => $q->forceFill(['total' => $total])->saveQuietly());
        [$small, $big, $other] = [$quote(10), $quote(5000), $quote(5000)];
        $send = fn (Quote $q) => $this->from('/')->post(route('quotes.act', $q->id), ['do' => 'send']);

        $this->actingAs($this->owner);
        $send($small)->assertRedirect('/');
        $send($big)->assertRedirectContains('/stepup');
        $this->assertSame(['مُرسل', 'مسودة', null], [$small->refresh()->status, $big->refresh()->status, $big->sent_at]);
        // من لا يعتمد يُحال عرضُه إلى المراجعة كما كان، ولا يُسأل
        $this->actingAs($this->employee);
        $send($other)->assertRedirect('/');
        $this->assertSame('مراجعة داخلية', $other->refresh()->status);
        $this->identityConfirmed()->actingAs($this->owner);
        $send($big)->assertRedirect('/');
        $this->assertSame('مُرسل', $big->refresh()->status);
    }

    /** البطاقةُ المسحوبةُ وشريطُ المراحل يحفظان بلا تحديث الصفحة: على ٤٢٨ يذهبان إلى شاشة التأكيد ولا يقولان «تعذّر» */
    public function test_both_boards_go_to_the_question(): void
    {
        foreach (['app.js' => 'JSON.stringify({ status: st })', 'lds.js' => 'dataset.stage'] as $file => $door) {
            $js = (string) file_get_contents(public_path("js/{$file}"));
            $this->assertStringContainsString($door, $js);
            $this->assertMatchesRegularExpression('/r\.status === 428 && (d && )?d\.url\) return void \(location\.href = d\.url\)/', $js, $file);
        }
    }

    // ── ما كُتب لا يضيع، ولا يُسأل المرءُ مرّتين ──

    public function test_what_was_typed_comes_back_after_the_question(): void
    {
        $this->actingAs($this->owner)->get(route('m.create', 'purchases'))->assertOk();
        $in = ['no' => 'PO-77', 'date' => now()->toDateString(), 'amount' => '321', 'status' => 'معتمد', 'notes' => 'ملاحظةٌ كتبتها للتوّ', 'password' => 'سرٌّ-لا-يُحفظ'];
        $to = $this->from(route('m.create', 'purchases'))->post(route('m.store', 'purchases'), $in)->assertRedirectContains('/stepup')->headers->get('Location');
        $this->assertSame(0, Purchase::count());
        $this->assertArrayNotHasKey('password', (array) session('_old_input'), 'كلمةُ المرور لا تُحفظ في الجلسة');

        // أخطأ مرّةً ثم أصاب
        parse_str((string) parse_url((string) $to, PHP_URL_QUERY), $q);
        $this->from((string) $to)->post(route('stepup.verify'), ['answer' => 'خطأ'] + $q)->assertRedirect((string) $to);
        $this->get($this->confirmAt((string) $to))->assertOk()->assertSee('ملاحظةٌ كتبتها للتوّ')->assertSee('value="PO-77"', false);
        $this->post(route('m.store', 'purchases'), $in)->assertRedirect();
        $this->assertSame('معتمد', Purchase::sole()->status);
    }

    /** يؤكّد بمفتاح مروره أو يتراجع: يعود إلى نموذجه وفيه ما كتب. ولا يملأ ما كُتب قبلُ نموذجاً عاد إليه من سؤالٍ آخر */
    public function test_what_was_typed_comes_back_from_every_way_out_and_only_there(): void
    {
        $this->actingAs($this->owner);
        $form = route('m.create', 'purchases');
        $typed = function (string $url): string {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

            return $q['typed'];
        };
        $ask = fn (string $note) => (string) $this->from($form)->post(route('m.store', 'purchases'), ['no' => 'PO-1', 'status' => 'معتمد', 'notes' => $note])->headers->get('Location');

        $to = $ask('كتبتُها ثم تراجعت');
        $page = (string) $this->get($to)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<a class="btn ghost" href="([^"]+)">إلغاء/u', $page, $m));
        $this->get((string) $this->get(html_entity_decode($m[1]))->assertRedirect()->headers->get('Location'))->assertOk()->assertSee('كتبتُها ثم تراجعت');

        $to = $ask('كتبتُها ثم أكّدت بمفتاح المرور');
        $this->get($to)->assertOk()->assertSee('href="' . e(route('stepup.show', ['next' => parse_url($form, PHP_URL_PATH), 'typed' => $typed($to), 'cancel' => 1])) . '"', false);
        \App\Support\Security\StepUp::stamp();
        $this->get((string) $this->get($to)->assertRedirect()->headers->get('Location'))->assertOk()->assertSee('كتبتُها ثم أكّدت بمفتاح المرور');

        // تركها وذهب، ثم سُئل عن شيءٍ آخر من الصفحة نفسِها
        $this->forgetIdentity();
        $ask('كتبتُها ثم ذهبت');
        $this->get($this->confirmAt(route('stepup.show', ['next' => parse_url($form, PHP_URL_PATH)])))->assertOk()->assertDontSee('كتبتُها ثم ذهبت');
    }

    public function test_the_phone_asks_once_for_an_approval_that_carries_another(): void
    {
        $boss = $this->approver('boss@test.local');
        $p = $this->order();
        $this->actingAs($this->owner);
        $ap = ApprovalService::submit(hub_mod('purchases'), 'purchases', 'e', $p, Request::create('/', 'POST', ['status' => 'معتمد']), ['status']);
        $q = $this->order();
        $this->flushSession();
        app('auth')->forgetGuards();
        $h = $this->bearer($this->mobileLogin($boss, 'inst-approving-01')['access_token']);

        foreach ([['post', "purchases/{$q->id}/actions/status", ['to' => 'معتمد']], ['patch', "purchases/{$q->id}", ['status' => 'معتمد']], ['post', "approvals/{$ap->id}/approve", []]] as [$verb, $to, $in]) {
            $this->withHeaders($h)->json($verb, '/api/mobile/v1/' . $to, $in, ['Idempotency-Key' => 'k-' . md5($to . $verb)])->assertStatus(428)
                ->assertJsonPath('code', 'STEP_UP_REQUIRED')->assertJsonPath('details.purpose', ApprovingWrite::PURPOSE)->assertJsonPath('details.method', 'password');
        }
        $this->assertSame(['بانتظار الاعتماد', 'بانتظار الاعتماد', 'معلّق'], [$p->refresh()->status, $q->refresh()->status, $ap->refresh()->status]);
        $this->assertSame(0, \App\Models\ApprovalEvent::where('approval_id', $ap->id)->where('action', \App\Support\Platform\Approvals\ApprovalEvents::REFUSED)->count(), 'السؤالُ ليس رفضاً، فلا يُكتب في سيرة الطلب');

        $this->withHeaders($h)->postJson('/api/mobile/v1/auth/step-up', ['purpose' => ApprovingWrite::PURPOSE, 'credential' => 'Secret!2026x'])->assertOk();
        $this->withHeaders($h)->postJson("/api/mobile/v1/purchases/{$q->id}/actions/status", ['to' => 'معتمد'], ['Idempotency-Key' => 'k-' . md5("purchases/{$q->id}/actions/statuspost")])->assertOk();
        $this->withHeaders($h)->postJson("/api/mobile/v1/approvals/{$ap->id}/approve")->assertOk();
        $this->assertSame(['معتمد', 'معتمد', 'معتمد'], [$p->refresh()->status, $q->refresh()->status, $ap->refresh()->status]);
    }

    // ── الحقُّ قبل السؤال ──

    public function test_whoever_may_not_approve_is_told_so_and_not_asked(): void
    {
        $boss = $this->approver('boss@test.local');
        $p = $this->order();
        $mine = $this->order(['created_by' => $boss->id]);
        $mine->forceFill(['created_by' => $boss->id])->saveQuietly();
        $run = PayrollRun::create(['name' => 'مسيّر', 'month' => '2026-07', 'status' => 'مسودة', 'total' => 10]);
        $run->forceFill(['created_by' => $boss->id])->saveQuietly();

        $this->actingAs($this->employee)->postJson(route('m.status', ['purchases', $p->id]), ['status' => 'معتمد'])->assertForbidden();
        $this->actingAs($boss)->postJson(route('m.status', ['purchases', $mine->id]), ['status' => 'معتمد'])->assertForbidden();
        $this->post(route('purchases.act', $mine->id), ['do' => 'approve'])->assertForbidden();
        $this->post(route('payroll.act', $run->id), ['do' => 'approve'])->assertForbidden();
        // والجملةُ تقول لكلِّ سجلٍّ لماذا، ولا تسأل عمّا لن يُكتب
        $this->from('/')->post(route('m.bulk', 'purchases'), ['do' => 'status', 'ids' => [$mine->id], 'status' => 'معتمد'])->assertRedirect('/');
        // ومن غيّر حقلاً آخر من النموذج يُحفظ ما يملكه ولا يُسأل عمّا رُدّ
        $this->from('/')->put(route('m.update', ['purchases', $mine->id]), ['no' => $mine->doc_no, 'date' => $mine->date->toDateString(), 'amount' => '100', 'status' => 'معتمد', 'notes' => 'ملاحظة'])->assertRedirectContains('/m/purchases');
        $this->assertSame(['بانتظار الاعتماد', 'ملاحظة'], [$mine->refresh()->status, $mine->notes]);
        $this->assertSame(['بانتظار الاعتماد', 'مسودة'], [$p->refresh()->status, $run->refresh()->status]);
    }

    // ── وما لا يُسأل ──

    public function test_what_is_not_an_approval_does_not_ask(): void
    {
        // من «معتمد» إلى ما بعده
        $p = $this->order(['status' => 'معتمد']);
        $this->actingAs($this->owner)->from('/')->post(route('purchases.act', $p->id), ['do' => 'send'])->assertRedirect('/');
        $this->assertSame('أُرسل للمورد', $p->refresh()->status);

        // وعكسُ الدفعة يعيد المستند «معتمدة» من نفسه
        $doc = FinDocument::create(['kind' => 'فاتورة مبيعات', 'doc_no' => 'INV-9', 'total' => 100, 'state' => 'مرسلة']);
        \App\Support\Finance\FinPayment::pay($this->owner, $doc, ['amount' => 100]);
        $this->assertSame('مدفوعة', $doc->refresh()->state);
        \App\Support\Finance\FinPayment::reverse($this->owner, $doc, ['amount' => 100, 'reason' => 'خطأ']);
        $this->assertSame('معتمدة', $doc->refresh()->state);
    }

    /** مفتاحُ `/api/v1` لا إنسانَ خلفه يجيب: يكتب كما كان، وتبقى عليه قاعدةُ الشخص الثاني */
    public function test_an_integration_key_is_not_asked_and_still_needs_the_right(): void
    {
        $boss = $this->approver('boss@test.local');
        [$p, $mine] = [$this->order(), $this->order()];
        $mine->forceFill(['created_by' => $boss->id])->saveQuietly();
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($boss)];

        $this->withHeaders($h)->patchJson("/api/v1/purchases/{$p->id}", ['status' => 'معتمد'])->assertOk();
        $this->withHeaders($h)->patchJson("/api/v1/purchases/{$mine->id}", ['status' => 'معتمد']);
        $this->assertSame(['معتمد', 'بانتظار الاعتماد'], [$p->refresh()->status, $mine->refresh()->status]);
    }

    public function test_nothing_asks_while_the_setting_is_off(): void
    {
        $this->hubSetting('approval.stepup', '0');
        $this->actingAs($this->owner);
        [$p, $idea] = [$this->order(), Idea::create(['title' => 'فكرة', 'status' => 'جديدة'])];
        $this->postJson(route('m.status', ['purchases', $p->id]), ['status' => 'معتمد'])->assertOk();
        $this->postJson(route('m.status', ['ideas', $idea->id]), ['status' => 'معتمدة'])->assertOk();
        $this->assertSame(['معتمد', 'معتمدة'], [$p->refresh()->status, $idea->refresh()->status]);
    }

    public function test_a_job_without_a_person_is_not_asked(): void
    {
        app('auth')->forgetGuards();
        $this->assertSame('معتمد', $this->order(['status' => 'معتمد'])->status);
        $this->actingAs($this->owner);
        $this->app->instance('request', Request::create('/'));      // أمرُ طرفيّةٍ بهويّةٍ صريحة: لا جلسةَ تجيب
        $this->assertSame('معتمد', $this->order(['status' => 'معتمد'])->status);
    }
}
