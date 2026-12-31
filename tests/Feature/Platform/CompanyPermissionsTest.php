<?php

namespace Tests\Feature\Platform;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Company;
use App\Models\FinDocument;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\Task;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Support\Access\CompanyAuthority;
use App\Support\Access\CompanyGrants;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Platform\ApprovalService;
use App\Support\Platform\RecordCompany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** D-017: فعلٌ في شركةٍ دون أخرى. المنحةُ تزيد فعلاً، ولا تفتح شركةً ولا وحدة، ولا تقع كتابتُها على شركةٍ أخرى من أيِّ باب. */
class CompanyPermissionsTest extends TestCase
{
    use InteractsWithMobileAuth;

    private Company $a;

    private Company $b;

    private Company $far;

    private FinDocument $inA;

    private FinDocument $inB;

    private User $kid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
        $this->far = Company::create(['name_ar' => 'شركة بعيدة', 'status' => 'نشطة']);
        $this->inA = $this->doc('INV-A', $this->a);
        $this->inB = $this->doc('INV-B', $this->b);
        // محاسبُ شركتين: دورُه يقرأ الماليّة، ومنحتُه تعدّل في واحدة
        $this->kid = $this->person('kid@test.local', ['fin' => ['v' => 1]], [$this->a, $this->b]);
        $this->allow($this->kid, $this->a, 'fin', ['e']);
    }

    private function doc(string $no, ?Company $c): FinDocument
    {
        return FinDocument::create(['doc_no' => $no, 'kind' => 'فاتورة مبيعات', 'partner' => 'طرف', 'date' => '2026-05-01', 'total' => 100, 'amount' => 100, 'paid' => 0,
            'state' => 'مرسلة', 'currency' => 'KWD', 'company_id' => $c?->id]);
    }

    /** @param array<string, array<string, int>> $matrix @param list<Company> $companies @param array<string, int> $flags */
    private function person(string $mail, array $matrix, array $companies = [], array $flags = []): User
    {
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);

        return User::create(['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies ? array_map(fn ($c) => $c->id, $companies) : null]);
    }

    /** @param list<string> $ops */
    private function allow(User $u, Company $c, string $module, array $ops, mixed $until = null): UserCompanyPermission
    {
        return UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $c->id, 'module' => $module, 'ops' => $ops,
            'starts_at' => now(), 'ends_at' => $until, 'reason' => 'محاسب الشركة الأولى', 'granted_by' => $this->owner->id]);
    }

    /** @return array<string, mixed> */
    private function form(FinDocument $d, array $with = []): array
    {
        return $with + ['no' => $d->doc_no, 'kind' => $d->kind, 'partner' => 'طرف', 'date' => '2026-05-01', 'amount' => 100, 'total' => 100, 'state' => 'مرسلة',
            'currency' => 'KWD', 'companyId' => $d->company_id];
    }

    /** بابٌ مؤقّت: مساراتُ التطبيق تسبقه فلا يصطدم باسمٍ فيها */
    private function door(string $name, \Closure $do, ?array $as): string
    {
        Route::middleware(['web', 'auth'])->post('_door/' . $name . '/{id}', $do)->name('test.' . $name);
        Route::getRoutes()->refreshNameLookups();
        if ($as !== null) config(['hub_company_rights.doors' => ['test.' . $name => $as] + config('hub_company_rights.doors')]);

        return '/_door/' . $name . '/';
    }

    // ── القبول ──

    public function test_an_accountant_of_two_companies_edits_one_and_reads_the_other(): void
    {
        $this->actingAs($this->kid);

        // الأولى: يفتح نموذجها ويحفظ
        $this->get(route('m.edit', ['fin', $this->inA->id]))->assertOk();
        $this->put(route('m.update', ['fin', $this->inA->id]), $this->form($this->inA, ['partner' => 'مورد جديد']))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('مورد جديد', $this->inA->fresh()->partner);

        // والأخرى: يقرؤها، ولا يعدّلها من أيِّ باب
        $this->get(route('m.show', ['fin', $this->inB->id]))->assertOk()->assertSee('INV-B');
        $this->get(route('m.edit', ['fin', $this->inB->id]))->assertForbidden()->assertSee('شركة النخيل')->assertSee('شركة الصفصاف');
        $this->put(route('m.update', ['fin', $this->inB->id]), $this->form($this->inB, ['partner' => 'اختراق']))->assertForbidden();
        $this->assertSame('طرف', $this->inB->fresh()->partner);
    }

    public function test_the_list_and_the_board_offer_the_edit_only_where_it_will_be_accepted(): void
    {
        $edit = fn (FinDocument $d) => route('m.edit', ['fin', $d->id]);
        $this->actingAs($this->kid)->get(route('m.index', 'fin'))->assertOk()->assertSee($edit($this->inA))->assertDontSee($edit($this->inB))->assertDontSee(route('m.create', 'fin'));
        $this->get(route('m.show', ['fin', $this->inA->id]))->assertOk()->assertSee($edit($this->inA));
        $this->get(route('m.show', ['fin', $this->inB->id]))->assertOk()->assertDontSee($edit($this->inB));

        $board = (string) $this->get(route('m.board', 'fin'))->assertOk()->getContent();
        preg_match_all('~data-id="([^"]+)"[^>]*data-mine="(\d)"~', $board, $m);
        $mine = array_combine($m[1], $m[2]);
        $this->assertSame('1', $mine[$this->inA->id] ?? null);
        $this->assertSame('0', $mine[$this->inB->id] ?? null);
    }

    // ── ما لا تفتحه المنحة ──

    public function test_a_right_opens_neither_a_company_nor_a_module(): void
    {
        $away = $this->doc('INV-FAR', $this->far);
        $this->allow($this->kid, $this->far, 'fin', ['e', 'd']);
        BankAccount::create(['name' => 'بنك النخيل', 'company_id' => $this->a->id, 'currency' => 'KWD', 'status' => 'نشط', 'balance' => 5]);
        $this->allow($this->kid, $this->a, 'banks', ['e']);

        $this->actingAs($this->kid);
        $this->assertSame([$this->a->id], CompanyAuthority::companies($this->kid, 'fin', 'e'));
        $this->assertSame([], CompanyAuthority::companies($this->kid, 'fin', 'd'));
        $this->get(route('m.show', ['fin', $away->id]))->assertNotFound();
        $this->put(route('m.update', ['fin', $away->id]), $this->form($away))->assertForbidden();
        $this->assertSame([], CompanyAuthority::companies($this->kid, 'banks', 'e'));
        $this->get(route('m.index', 'banks'))->assertForbidden();

        // وما لا يراه وما لا وجود له: جوابٌ واحد بحروفه
        $of = fn (string $id) => trim(strip_tags((string) preg_replace('~<(style|script)\b.*?</\1>|request_id: [0-9a-f-]+~s', '', (string) $this->get(route('m.edit', ['fin', $id]))->assertForbidden()->getContent())));
        $none = '00000000-0000-4000-8000-000000000000';
        $this->assertSame(str_replace($none, 'X', $of($none)), str_replace($away->id, 'X', $of($away->id)));
    }

    public function test_an_unknown_company_is_refused(): void
    {
        $loose = $this->doc('INV-NONE', null);
        $free = $this->person('free@test.local', ['fin' => ['v' => 1]]);
        $this->allow($free, $this->a, 'fin', ['e', 'd']);
        $this->actingAs($free)->get(route('m.show', ['fin', $loose->id]))->assertOk();
        $this->put(route('m.update', ['fin', $loose->id]), $this->form($loose, ['companyId' => $this->a->id]))->assertForbidden();
        $this->delete(route('m.destroy', ['fin', $loose->id]))->assertForbidden();
        $this->assertNotNull(FinDocument::find($loose->id));

        // ولا يُنزع سجلٌّ من شركته إلى لا شركة
        $this->put(route('m.update', ['fin', $this->inA->id]), $this->form($this->inA, ['companyId' => '']));
        $this->assertSame($this->a->id, $this->inA->fresh()->company_id);
    }

    public function test_a_record_does_not_move_into_or_out_of_the_other_company(): void
    {
        $this->actingAs($this->kid)->from(route('m.edit', ['fin', $this->inA->id]))
            ->put(route('m.update', ['fin', $this->inA->id]), $this->form($this->inA, ['companyId' => $this->b->id]))->assertSessionHasErrors('companyId');
        $this->put(route('m.update', ['fin', $this->inB->id]), $this->form($this->inB, ['companyId' => $this->a->id]))->assertForbidden();
        $this->assertSame([$this->a->id, $this->b->id], [$this->inA->fresh()->company_id, $this->inB->fresh()->company_id]);

        // ومن له الشركتان ينقل
        $this->allow($this->kid, $this->b, 'fin', ['e']);
        $this->put(route('m.update', ['fin', $this->inA->id]), $this->form($this->inA, ['companyId' => $this->b->id]))->assertSessionHasNoErrors();
        $this->assertSame($this->b->id, $this->inA->fresh()->company_id);
    }

    // ── الإضافة ──

    /** الشركةُ تُؤخذ من المشروع أيضاً: مهمّةٌ تُنقل إلى مشروعِ الأخرى لا تنتقل */
    public function test_a_task_does_not_follow_a_project_into_the_other_company(): void
    {
        $in = fn (Company $c) => Project::create(['name' => 'مشروع ' . $c->name_ar, 'status' => 'نشط', 'company_id' => $c->id]);
        [$pa, $pb] = [$in($this->a), $in($this->b)];
        $u = $this->person('t@test.local', ['tasks' => ['v' => 1], 'projects' => ['v' => 1]], [$this->a, $this->b]);
        $this->allow($u, $this->a, 'tasks', ['a', 'e']);
        $t = Task::create(['title' => 'مهمّة', 'project_id' => $pa->id, 'company_id' => $this->a->id, 'status' => 'جديدة']);
        $form = ['title' => 'عُدّلت', 'projectId' => $pb->id, 'status' => 'جديدة'];

        $this->actingAs($u)->put(route('m.update', ['tasks', $t->id]), $form);
        $this->assertSame([$pa->id, $this->a->id], [$t->fresh()->project_id, $t->fresh()->company_id]);
        $this->put(route('m.update', ['tasks', $t->id]), ['companyId' => $this->a->id] + $form);
        $this->assertSame($pa->id, $t->fresh()->project_id);
        $this->post(route('m.store', 'tasks'), ['title' => 'جديدةٌ هناك'] + $form);
        $this->assertSame(0, Task::where('project_id', $pb->id)->count());
        $this->put(route('m.update', ['tasks', $t->id]), ['projectId' => $pa->id] + $form)->assertSessionHasNoErrors();
        $this->assertSame('عُدّلت', $t->fresh()->title);
    }

    /** نسخةٌ قديمةٌ كانت لشركته لا تعيد إليها سجلاً صار لغيرها، والمحذوفُ في الأخرى لا يُستعاد */
    public function test_an_old_version_and_the_bin_ask_the_company_too(): void
    {
        $this->allow($this->kid, $this->a, 'fin', ['e', 'd']);
        $this->actingAs($this->owner)->put(route('m.update', ['fin', $this->inA->id]), $this->form($this->inA, ['companyId' => $this->b->id, 'partner' => 'بعد النقل']))->assertSessionHasNoErrors();
        $v = (int) DB::table('record_versions')->where('record_id', $this->inA->id)->min('version');
        $this->actingAs($this->kid)->post(route('m.version.restore', ['fin', $this->inA->id, $v]))->assertForbidden();
        $this->assertSame([$this->b->id, 'بعد النقل'], [$this->inA->fresh()->company_id, $this->inA->fresh()->partner]);
        $this->actingAs($this->owner)->post(route('m.version.restore', ['fin', $this->inA->id, $v]))->assertRedirect();
        $this->assertSame($this->a->id, $this->inA->fresh()->company_id);   // والنسخةُ نفسُها يعيدها من له الشركتان
        $this->actingAs($this->kid);
        $this->inB->delete();
        $this->post(route('m.restore', ['fin', $this->inB->id]))->assertForbidden();
        $this->assertSoftDeleted($this->inB);
    }

    public function test_a_new_record_goes_to_the_granted_company_only(): void
    {
        $this->allow($this->kid, $this->a, 'fin', ['a']);
        $new = fn (?string $co, string $no) => ['no' => $no, 'kind' => 'فاتورة مبيعات', 'date' => '2026-05-01', 'amount' => 10, 'total' => 10, 'currency' => 'KWD', 'companyId' => $co];

        $page = $this->actingAs($this->kid)->get(route('m.create', 'fin'))->assertOk();
        $page->assertSee('value="' . $this->a->id . '"', false)->assertDontSee('value="' . $this->b->id . '"', false);
        $this->post(route('m.store', 'fin'), $new($this->b->id, 'N-B'))->assertSessionHasErrors('companyId');
        $this->post(route('m.store', 'fin'), $new($this->a->id, 'N-A'))->assertSessionHasNoErrors();
        $this->assertSame([$this->a->id], FinDocument::whereIn('doc_no', ['N-A', 'N-B'])->pluck('company_id')->all());

        // والشركةُ المختارة في الشريط ليست بابَ خلفٍ للأخرى
        $this->withSession(['hub.company' => $this->b->id])->get(route('m.create', 'fin'))->assertForbidden()->assertSee('شركة الصفصاف');
    }

    public function test_an_imported_sheet_keeps_only_the_rows_of_the_granted_company(): void
    {
        $this->allow($this->kid, $this->a, 'fin', ['a']);
        $csv = "الرقم,النوع,الشركة,الإجمالي\nS-1,فاتورة مبيعات,شركة النخيل,5\nS-2,فاتورة مبيعات,شركة الصفصاف,6\n";
        $this->actingAs($this->kid)->post(route('m.import.map', 'fin'), ['file' => UploadedFile::fake()->createWithContent('f.csv', $csv)])->assertSessionHasNoErrors();
        $this->post(route('m.import.run', 'fin'), ['map' => [0 => 'no', 1 => 'kind', 2 => 'companyId', 3 => 'total']]);
        $this->assertSame(['S-1' => $this->a->id], FinDocument::whereIn('doc_no', ['S-1', 'S-2'])->pluck('company_id', 'doc_no')->all());
    }

    // ── الأبوابُ الأخرى ──

    public function test_a_bulk_change_takes_the_granted_company_and_names_the_rest(): void
    {
        $this->allow($this->kid, $this->a, 'fin', ['e', 'd']);
        $both = [$this->inA->id, $this->inB->id];
        $this->actingAs($this->kid)->from(route('m.index', 'fin'))->post(route('m.bulk', 'fin'), ['do' => 'status', 'status' => 'مسودة', 'ids' => $both])->assertRedirect();
        $this->assertSame(['مسودة', 'مرسلة'], [$this->inA->fresh()->state, $this->inB->fresh()->state]);
        $this->post(route('m.bulk', 'fin'), ['do' => 'delete', 'ids' => $both]);
        $this->assertNull(FinDocument::find($this->inA->id));
        $this->assertNotNull(FinDocument::find($this->inB->id));
    }

    public function test_the_api_and_the_phone_answer_as_the_web_does(): void
    {
        $H = ['Authorization' => 'Bearer ' . $this->apiToken($this->kid)];
        $this->withHeaders($H)->patchJson('/api/v1/fin/' . $this->inA->id, ['partner' => 'من التكامل'])->assertOk();
        $this->withHeaders($H)->patchJson('/api/v1/fin/' . $this->inB->id, ['partner' => 'من التكامل'])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->withHeaders($H)->patchJson('/api/v1/fin/' . $this->inA->id, ['companyId' => $this->b->id])->assertStatus(422);
        $this->assertSame(['من التكامل', 'طرف'], [$this->inA->fresh()->partner, $this->inB->fresh()->partner]);
        $this->assertSame($this->a->id, $this->inA->fresh()->company_id);

        $M = $this->bearer($this->mobileLogin($this->kid)['access_token']);
        $this->withHeaders($M)->patchJson('/api/mobile/v1/fin/' . $this->inA->id, ['partner' => 'من الجوال'])->assertOk();
        $this->withHeaders($M)->patchJson('/api/mobile/v1/fin/' . $this->inB->id, ['partner' => 'من الجوال'])->assertForbidden();
        $this->assertSame(['من الجوال', 'طرف'], [$this->inA->fresh()->partner, $this->inB->fresh()->partner]);

        $acts = fn (FinDocument $d) => array_column($this->withHeaders($M)->getJson('/api/mobile/v1/fin/' . $d->id . '/actions')->assertOk()->json('data.actions') ?? [], 'action');
        $this->assertContains('status', $acts($this->inA));
        $this->assertNotContains('status', $acts($this->inB));

        // ويعرف الجوالُ أين له الفعل، ومن لا منحةَ له لا يصله مفتاحٌ جديد
        $fin = fn (array $h) => collect($this->withHeaders($h)->getJson('/api/mobile/v1/schema')->assertOk()->json('data.modules') ?? [])->firstWhere('key', 'fin');
        $mine = $fin($M);
        $this->assertFalse($mine['can']['e']);
        $this->assertSame(['e' => [$this->a->id]], $mine['can_in']);
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $this->assertArrayNotHasKey('can_in', $fin($this->bearer($this->mobileLogin($this->viewer)['access_token'])));
    }

    public function test_the_bank_of_the_other_company_is_not_moved(): void
    {
        $bank = fn (string $n, Company $c) => BankAccount::create(['name' => $n, 'company_id' => $c->id, 'currency' => 'KWD', 'status' => 'نشط', 'balance' => 0]);
        [$mine, $other] = [$bank('بنك النخيل', $this->a), $bank('بنك الصفصاف', $this->b)];
        $this->kid->role->update(['matrix' => ['fin' => ['v' => 1], 'banks' => ['v' => 1]]]);
        $this->allow($this->kid, $this->a, 'banks', ['bankPost']);

        $pay = fn (BankAccount $to) => $this->actingAs($this->kid->fresh())->post(route('fin.act', $this->inA->id), ['do' => 'pay', 'amount' => 10, 'bankId' => $to->id]);
        $pay($other)->assertStatus(422);
        $this->assertSame([0.0, 0.0], [(float) $other->fresh()->balance, (float) $this->inA->fresh()->paid]);
        $pay($mine)->assertRedirect();
        $this->assertSame([10.0, 10.0], [(float) $mine->fresh()->balance, (float) $this->inA->fresh()->paid]);
        $this->actingAs($this->kid->fresh())->post(route('fin.act', $this->inB->id), ['do' => 'pay', 'amount' => 10])->assertForbidden();
    }

    public function test_files_follow_the_company_of_their_record(): void
    {
        Storage::fake('local');
        $put = fn (FinDocument $d) => $this->actingAs($this->kid)->post(route('att.store'), ['module' => 'fin', 'record_id' => $d->id, 'file' => UploadedFile::fake()->create('a.pdf', 4, 'application/pdf')]);
        $put($this->inB)->assertForbidden();
        $this->assertSame(0, Attachment::count());
        $put($this->inA);
        $this->assertSame([$this->inA->id], Attachment::pluck('record_id')->all());
        $of = Attachment::create(['module' => 'fin', 'record_id' => $this->inB->id, 'original_name' => 'b.pdf', 'name' => 'b.pdf', 'path' => 'x/b.pdf', 'kind' => 'مستند', 'uploaded_by' => $this->owner->id]);
        $this->delete(route('att.destroy', $of->id))->assertForbidden();
        $this->assertNotNull(Attachment::find($of->id));
    }

    public function test_the_budget_of_a_company_is_written_by_who_writes_it_there(): void
    {
        $this->kid->role->update(['matrix' => ['budgets' => ['v' => 1], 'fin' => ['v' => 1]]]);
        $this->allow($this->kid, $this->a, 'budgets', ['a', 'e']);
        $u = $this->kid->fresh();
        $this->actingAs($u);
        $this->assertTrue(BudgetPlan::mayWrite($u, $this->a->id));
        $this->assertFalse(BudgetPlan::mayWrite($u, $this->b->id));
    }

    // ── مغلقٌ ما لم يُراجَع ──

    public function test_a_door_nobody_reviewed_stays_shut(): void
    {
        $new = $this->door('new', function (string $id) {
            abort_unless(hub_can(auth()->user(), 'fin', 'e'), 403);
            FinDocument::findOrFail($id)->update(['partner' => 'من بابٍ جديد']);

            return 'ok';
        }, null);
        $this->actingAs($this->kid)->post($new . $this->inA->id)->assertForbidden();
        $this->assertSame('طرف', $this->inA->fresh()->partner);
    }

    public function test_a_reviewed_door_that_writes_another_record_is_stopped_at_the_write(): void
    {
        $quiet = [];
        foreach (['quiet' => fn (FinDocument $d) => $d->forceFill(['partner' => 'خفية'])->saveQuietly(), 'delete' => fn (FinDocument $d) => $d->delete(),
            'more' => fn (FinDocument $d) => $d->increment('paid', 5), 'new' => fn (FinDocument $d) => $d->replicate()->save()] as $name => $do) {
            $quiet[$name] = $this->door($name, function (string $id) use ($do) {
                abort_unless(hub_can(auth()->user(), 'fin', 'e') || hub_can(auth()->user(), 'fin', 'd'), 403);
                $do(FinDocument::findOrFail(request('other')));

                return 'ok';
            }, ['fin', 'id']);
        }
        $this->allow($this->kid, $this->a, 'fin', ['a', 'e', 'd']);
        $this->actingAs($this->kid);
        foreach ($quiet as $name => $url) {
            $this->post($url . $this->inA->id, ['other' => $this->inB->id])->assertForbidden();
        }
        $this->assertSame(['طرف', 0.0, 2], [$this->inB->fresh()->partner, (float) $this->inB->fresh()->paid, FinDocument::count()]);
        $this->post($quiet['quiet'] . $this->inA->id, ['other' => $this->inA->id])->assertOk();
        $this->assertSame('خفية', $this->inA->fresh()->partner);
    }

    public function test_what_was_said_in_one_request_does_not_open_the_next(): void
    {
        $this->actingAs($this->kid)->get(route('m.edit', ['fin', $this->inA->id]))->assertOk();
        $this->assertFalse(hub_can($this->kid, 'banks', 'e'));
        $this->get(route('m.edit', ['fin', $this->inB->id]))->assertForbidden();
        // ومن ليس صاحبَ الجلسة لا يُجاب بسجلِّ هذا الطلب
        $mate = $this->person('mate@test.local', ['fin' => ['v' => 1]], [$this->a]);
        $this->allow($mate, $this->a, 'fin', ['e']);
        $seen = null;
        $ask = $this->door('ask', function () use ($mate, &$seen) {
            $seen = hub_can($mate, 'fin', 'e');

            return 'ok';
        }, ['fin', 'id']);
        $this->actingAs($this->kid)->post($ask . $this->inA->id)->assertOk();
        $this->assertFalse($seen);
    }

    // ── المدة ──

    public function test_it_ends_on_its_day_and_when_it_is_taken_back(): void
    {
        $two = $this->person('two@test.local', ['fin' => ['v' => 1]], [$this->a]);
        $short = $this->allow($two, $this->a, 'fin', ['e'], now()->addDay());
        $edit = fn () => $this->actingAs($two)->get(route('m.edit', ['fin', $this->inA->id]));
        $edit()->assertOk();
        $this->travel(3)->days();
        $edit()->assertForbidden();

        $this->actingAs($this->kid)->get(route('m.edit', ['fin', $this->inA->id]))->assertOk();
        UserCompanyPermission::where('user_id', $this->kid->id)->first()->update(['revoked_at' => now(), 'revoked_by' => $this->owner->id]);
        $this->get(route('m.edit', ['fin', $this->inA->id]))->assertForbidden();
        $this->assertFalse($short->fresh()->stands());
    }

    // ── الاعتماد ──

    /** @return array{User, User, Purchase, Purchase} */
    private function buying(): array
    {
        $this->hubSetting('approval.rules', 'purchases:e');
        $s = Supplier::create(['name' => 'مورد']);
        $order = fn (Company $c, string $no) => Purchase::create(['doc_no' => $no, 'supplier_id' => $s->id, 'company_id' => $c->id, 'amount' => 50, 'currency' => 'KWD', 'status' => 'مسودة', 'date' => '2026-05-01']);
        $asks = $this->person('asks@test.local', ['purchases' => ['v' => 1, 'e' => 1], 'approvals' => ['v' => 1], 'suppliers' => ['v' => 1]], [$this->a, $this->b]);
        $judge = $this->person('judge@test.local', ['purchases' => ['v' => 1], 'approvals' => ['v' => 1]], [$this->a, $this->b]);
        $this->allow($judge, $this->a, 'purchases', ['e', 'approve']);

        return [$asks, $judge, $order($this->a, 'PO-A'), $order($this->b, 'PO-B')];
    }

    private function ask(User $by, Purchase $p): Approval
    {
        $this->actingAs($by)->put(route('m.update', ['purchases', $p->id]), ['no' => $p->doc_no, 'supplierId' => $p->supplier_id, 'companyId' => $p->company_id, 'amount' => 75, 'currency' => 'KWD', 'date' => '2026-05-01'])
            ->assertSessionHasNoErrors();

        return Approval::where('record_id', $p->id)->orderByDesc('created_at')->firstOrFail();
    }

    public function test_who_approves_in_one_company_decides_its_requests_and_no_other(): void
    {
        [$asks, $judge, $inA, $inB] = $this->buying();
        [$first, $other] = [$this->ask($asks, $inA), $this->ask($asks, $inB)];

        // يُسند إليه ويُشعَر بما في شركته وحدَها
        $this->assertSame($judge->id, $first->approver_id);
        $this->assertNotSame($judge->id, $other->approver_id);
        $this->assertSame([$first->id], DB::table('notifications_hub')->where('user_id', $judge->id)->where('kind', 'approval')->pluck('record_id')->all());
        $this->assertSame([$this->a->id, null], [$first->company_id, $other->company_id]);
        $this->assertSame([$first->id], CompanyAuthority::awaiting($judge));

        $this->actingAs($judge)->get(route('m.show', ['approvals', $first->id]))->assertOk()->assertSee(route('approvals.approve', $first->id));
        $this->get(route('morning'))->assertOk()->assertSee('قرارات تنتظر حسمك');
        $H = $this->bearer($this->mobileLogin($judge)['access_token']);
        $this->assertSame([$first->id], array_column($this->withHeaders($H)->getJson('/api/mobile/v1/approvals')->assertOk()->json('data'), 'id'));

        // وما في الأخرى لا يُحسم ولو عُرف رقمُه
        $res = ApprovalService::decide((string) $other->id, 'approve', $judge, []);
        $this->assertSame([403, 'not_approver'], [$res->status, $res->reason]);
        $this->assertSame(['معلّق', 50.0], [$other->fresh()->status, (float) $inB->fresh()->amount]);

        $this->app['auth']->forgetGuards();
        $this->actingAs($judge)->post(route('approvals.approve', $first->id))->assertRedirect();
        $this->assertSame(['معتمد', $judge->id, 75.0], [$first->fresh()->status, $first->fresh()->decided_by, (float) $inA->fresh()->amount]);
    }

    /** ما نُقل إلى الأخرى بعد الطلب لا يحسمه من يعتمد في الأولى */
    public function test_a_record_that_moved_after_it_was_asked_is_decided_by_its_new_company(): void
    {
        [$asks, $judge, $inA] = $this->buying();
        $ap = $this->ask($asks, $inA);
        DB::table('purchases')->where('id', $inA->id)->update(['company_id' => $this->b->id]);
        $this->actingAs($judge)->post(route('approvals.approve', $ap->id));
        $this->assertSame(['معلّق', 50.0], [$ap->fresh()->status, (float) $inA->fresh()->amount]);
    }

    public function test_approving_in_a_company_asks_for_identity_and_a_second_person(): void
    {
        [$asks, $judge, $inA] = $this->buying();
        $this->hubSetting('approval.stepup', '1');
        $one = $this->ask($asks, $inA);
        $this->actingAs($judge)->post(route('approvals.approve', $one->id))->assertRedirectContains(route('stepup.show', [], false));
        $this->assertSame('معلّق', $one->fresh()->status);
        $this->actingAs($judge)->identityConfirmed()->post(route('approvals.approve', $one->id))->assertRedirect();
        $this->assertSame('معتمد', $one->fresh()->status);

        // وما طلبه بنفسه لا يعتمده
        $this->ask($judge->fresh(), $inA->fresh());
        $own = Approval::where('record_id', $inA->id)->where('requested_by', $judge->id)->sole();
        $res = ApprovalService::decide((string) $own->id, 'approve', $judge, []);
        $this->assertGreaterThanOrEqual(400, $res->status);
        $this->assertSame('معلّق', $own->fresh()->status);
    }

    public function test_without_a_company_approver_a_request_is_what_it_was(): void
    {
        [$asks, $judge, $inA] = $this->buying();
        UserCompanyPermission::query()->where('user_id', $judge->id)->update(['revoked_at' => now()]);
        CompanyAuthority::reread();
        $ap = $this->ask($asks, $inA);
        $this->assertNull($ap->company_id);
        $this->assertSame($this->owner->id, $ap->approver_id);
        $this->assertSame([$this->owner->id], hub_approvers_for('purchases', $inA->id));
    }

    public function test_before_its_table_exists_everything_answers_by_the_role(): void
    {
        [$asks, , $inA] = $this->buying();
        \Illuminate\Support\Facades\Schema::drop('user_company_permissions');
        CompanyGrants::forget();
        $this->assertSame([$this->owner->id], hub_approvers_for('purchases', $inA->id));
        $this->assertSame('معلّق', $this->ask($asks, $inA)->status);
        $this->actingAs($this->kid)->get(route('m.edit', ['fin', $this->inA->id]))->assertForbidden();
        $this->actingAs($this->owner)->get(route('users.edit', $this->kid))->assertOk()->assertDontSee('id="acts"', false);
        $this->get(route('access.index', ['user' => $this->kid->id]))->assertOk();
        $this->post(route('users.grants.allow', $this->kid), ['co' => $this->a->id])->assertNotFound();
    }

    // ── الكلفة وصدقُ الجمع ──

    public function test_companies_of_many_rows_are_the_companies_of_each(): void
    {
        $client = Client::create(['name' => 'عميل', 'company_id' => $this->a->id]);
        $bare = Client::create(['name' => 'عميلٌ بلا شركة']);
        $twice = Client::create(['name' => 'عميلُ شركتين']);
        $p = Project::create(['name' => 'مشروع النخيل', 'company_id' => $this->a->id, 'client_id' => $bare->id, 'status' => 'نشط']);
        $q = Project::create(['name' => 'مشروع بلا شركة', 'client_id' => $client->id, 'status' => 'نشط']);
        Project::create(['name' => 'ثالث', 'company_id' => $this->a->id, 'client_id' => $twice->id, 'status' => 'نشط']);
        Project::create(['name' => 'رابع', 'company_id' => $this->b->id, 'client_id' => $twice->id, 'status' => 'نشط']);
        foreach ([$p, $q] as $i => $of) Task::create(['title' => 'مهمة ' . $i, 'project_id' => $of->id, 'status' => 'جديدة']);

        $answers = [];
        foreach (array_keys(hub_modules()) as $module) {
            $rows = DB::table(hub_mod($module)['table'])->orderBy('id')->limit(30)->get();
            $many = RecordCompany::many($module, $rows);
            foreach ($rows as $r) {
                $this->assertSame(RecordCompany::of($module, $r), $many[(string) $r->id], $module . ' ' . $r->id);
                $answers[$module][] = $many[(string) $r->id];
            }
        }
        $this->assertContains($this->a->id, $answers['tasks']);
        $this->assertCount(2, array_filter($answers['clients']));
        $this->assertContains(null, $answers['clients']);
    }

    public function test_nobody_without_a_grant_pays_for_it_and_who_has_one_pays_once(): void
    {
        CompanyGrants::holdsActs($this->viewer);      // شكلُ الجداول محفوظٌ بين الطلبات
        $asked = function (User $u): array {
            $u->load('role');
            $this->app->forgetScopedInstances();
            $n = ['rights' => 0, 'all' => 0];
            DB::listen(function ($q) use (&$n) {
                $n['all']++;
                if (str_contains($q->sql, 'user_company_permissions')) $n['rights']++;
            });
            $this->actingAs($u);
            for ($i = 0; $i < 40; $i++) {
                hub_can($u, 'fin', 'e');
                CompanyAuthority::companies($u, 'fin', 'e');
            }

            return $n;
        };
        // قراءةُ المنح الواحدة القائمة من قبل (`CompanyGrants`) وفيها عددُ الأفعال
        $this->assertSame(['rights' => 1, 'all' => 1], $asked($this->viewer));
        $this->assertSame(['rights' => 2, 'all' => 2], $asked($this->kid));
    }

    public function test_a_list_asks_once_whatever_its_rows(): void
    {
        $count = function (): int {
            $n = 0;
            $this->app->forgetScopedInstances();
            $q = DB::listen(function ($q) use (&$n) {
                $n++;
            });
            $this->actingAs($this->kid)->get(route('m.index', 'fin'))->assertOk();

            return $n;
        };
        $few = $count();
        for ($i = 0; $i < 12; $i++) $this->doc('INV-' . $i, $i % 2 ? $this->a : $this->b);
        $few2 = $count();
        $this->assertLessThanOrEqual($few + 2, $few2 - $few, 'استعلامٌ لكلِّ صفّ');
        $this->assertSame('', CompanyGrants::stamp($this->viewer));
    }

    /** كلُّ بابٍ في القائمة مسارٌ قائم، وما يسمّي سجلّاً يسمّي معاملاً فيه */
    public function test_every_reviewed_door_exists(): void
    {
        $routes = [];
        foreach (Route::getRoutes() as $r) {
            foreach ($r->methods() as $m) $routes[$m . ' ' . $r->uri()] = $r;
            if ($r->getName()) $routes[$r->getName()] = $r;
        }
        foreach (config('hub_company_rights.doors') as $name => $says) {
            $this->assertArrayHasKey($name, $routes, $name . ' ليس مساراً');
            if (is_string($says)) {
                $this->assertContains($says, ['list', 'each'], $name);

                continue;
            }
            [$module, $param] = $says;
            $this->assertContains($param, $routes[$name]->parameterNames(), $name . ' لا معاملَ فيه باسم ' . $param);
            $module === null ? $this->assertContains('module', $routes[$name]->parameterNames(), $name) : $this->assertNotNull(hub_mod($module), $name);
        }
    }
}
