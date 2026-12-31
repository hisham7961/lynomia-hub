<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Asset;
use App\Models\BankAccount;
use App\Models\Carrier;
use App\Models\Client;
use App\Models\Company;
use App\Models\Document;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\LeaveRequest;
use App\Models\PhoneNumber;
use App\Models\Project;
use App\Models\Quote;
use App\Models\RecordVersion;
use App\Models\Role;
use App\Models\StockItem;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VaultSecret;
use App\Models\WorkUpdate;
use App\Support\Platform\Modules\VersionRestore;
use App\Support\Workforce\ReportReview;
use App\Traits\HasVersions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * **استعادةُ نسخةٍ سابقة لا تُتلف شيئاً.**
 *
 * كانت تكتب بصمةَ السرّ مكانَ السرّ، وتقصّ كلَّ نصٍّ فوق ٣٠٠ حرف ولو لم يتغيّر، وتُرمّز القوائمَ مرّتين فلا
 * تعود تُقرأ، وتعيد مدفوعَ الفاتورة ورصيدَ البنك إلى ما قبل الدفع. وهي تعديلٌ: تكتب ما يكتبه نموذجُ التعديل
 * لصاحبها ولا تزيد، وتقول ما لم تُعِده.
 */
class VersionRestoreTest extends TestCase
{
    use InteractsWithMobileAuth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
    }

    private function restore(Model $m, int $version, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->owner)->from('/')->post('/m/' . $m::MODULE . "/{$m->id}/versions/{$version}")->assertRedirect('/');
    }

    private function project(array $a = []): Project
    {
        return Project::create($a + ['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
    }

    /** لقطةٌ كما كانت تُكتب قبل الإصلاح: كلُّ نصٍّ طويلٍ مقصوص */
    private function cutSnapshot(Model $m, int $version): void
    {
        $v = RecordVersion::where('module', $m::MODULE)->where('record_id', $m->id)->where('version', $version)->orderBy('id')->firstOrFail();
        $cut = array_map(fn ($x) => is_string($x) && mb_strlen($x) > 300 ? mb_substr($x, 0, 300) . '…' : $x, (array) $v->snapshot);
        DB::table('record_versions')->where('id', $v->id)->update(['snapshot' => json_encode(array_diff_key($cut, ['custom' => 1]), JSON_UNESCAPED_UNICODE)]);
    }

    /* ═══════════ الأسرار ═══════════ */

    public function test_restoring_never_replaces_a_secret_with_its_fingerprint(): void
    {
        $v = VaultSecret::create(['title' => 'خزنة', 'secret_cipher' => 'السر الأول']);
        $v->update(['title' => 'خزنة أخرى']);
        $p = PhoneNumber::create(['number' => '50000000', 'pin' => '1234', 'puk' => '99887766']);
        $p->update(['number' => '50000001']);
        $c = Carrier::create(['name' => 'مزود', 'portal_password' => 'كلمة البوابة']);
        $c->update(['name' => 'مزود آخر']);

        foreach ([$v, $p, $c] as $m) $this->restore($m, 1)->assertSessionHas('ok');

        $this->assertSame(['خزنة', 'السر الأول'], [$v->fresh()->title, $v->fresh()->secret_cipher], 'السرُّ الذي لم يتغيّر بين النسختين تلف بالاستعادة');
        $this->assertSame(['50000000', '1234', '99887766'], [$p->fresh()->number, $p->fresh()->pin, $p->fresh()->puk]);
        $this->assertSame(['مزود', 'كلمة البوابة'], [$c->fresh()->name, $c->fresh()->portal_password]);
        $this->assertStringNotContainsString('السر', (string) session('ok'), 'سرٌّ لم يتغيّر لا يُقال إنه بقي');
    }

    public function test_a_changed_secret_stays_and_is_named(): void
    {
        $v = VaultSecret::create(['title' => 'خزنة', 'secret_cipher' => 'السر الأول', 'notes' => 'قديمة']);
        $v->update(['secret_cipher' => 'السر الثاني', 'notes' => 'جديدة']);

        $this->restore($v, 1)->assertSessionHas('ok', fn ($s) => str_contains($s, 'المعلومة السرية (لا تحفظ النسخ إلا بصمة السر)')
            && ! str_contains($s, 'sha256'));

        $this->assertSame(['السر الثاني', 'قديمة'], [$v->fresh()->secret_cipher, $v->fresh()->notes]);
    }

    /** لقطةٌ من قبل البصمات تحمل السرَّ مشفّراً: يعود كما كان يعود */
    public function test_a_snapshot_that_still_holds_the_encrypted_secret_restores_it(): void
    {
        $v = VaultSecret::create(['title' => 'خزنة', 'secret_cipher' => 'السر الأول']);
        $v->update(['secret_cipher' => 'السر الثاني']);
        $row = RecordVersion::where('module', 'vault')->where('record_id', $v->id)->where('version', 1)->orderBy('id')->first();
        DB::table('record_versions')->where('id', $row->id)
            ->update(['snapshot' => json_encode(['secret_cipher' => Crypt::encryptString('السر الأول')] + (array) $row->snapshot, JSON_UNESCAPED_UNICODE)]);

        $this->restore($v, 1);

        $this->assertSame('السر الأول', $v->fresh()->secret_cipher);
    }

    /* ═══════════ النصوص الطويلة والقوائم ═══════════ */

    public function test_a_long_text_comes_back_whole(): void
    {
        [$first, $second] = [str_repeat('النص الأول كاملاً. ', 120), str_repeat('نص آخر طويل. ', 150)];
        $t = Task::create(['title' => 'مهمة', 'project_id' => $this->project()->id, 'description' => $first]);
        $t->update(['description' => $second]);

        $this->restore($t, 1);
        $this->assertSame($first, $t->fresh()->description);

        $t->fresh()->update(['title' => 'مهمة أخرى']);
        $this->restore($t, 1);
        $this->assertSame(['مهمة', $first], [$t->fresh()->title, $t->fresh()->description], 'نصٌّ لم يتغيّر قُصّ');
    }

    /** ما كُتب قبل الإصلاح مقصوصٌ في لقطته: لا يُكتب المقصوصُ فوق الكامل، ويُقال */
    public function test_a_text_cut_in_an_old_snapshot_is_never_written_over_the_whole_one(): void
    {
        $long = str_repeat('شرح طويل للمهمة. ', 100);
        $t = Task::create(['title' => 'قديمة', 'project_id' => $this->project()->id, 'description' => $long]);
        $t->update(['title' => 'جديدة']);
        $this->cutSnapshot($t, 1);

        $this->restore($t, 1)->assertSessionHas('ok', fn ($s) => str_contains($s, 'الوصف (حُفظت تلك النسخة بأول 300 حرف منه فقط)'));

        $this->assertSame(['قديمة', $long], [$t->fresh()->title, $t->fresh()->description]);
    }

    /** النصُّ القائم يومَ الإصلاح لقطتُه مقصوصة: تُكمَل قبل أن يُكتب فوقه، فيعود كاملاً */
    public function test_the_current_text_is_kept_whole_before_it_is_overwritten(): void
    {
        $long = str_repeat('شرح طويل للمهمة. ', 100);
        $t = Task::create(['title' => 'مهمة', 'project_id' => $this->project()->id, 'description' => $long]);
        $this->cutSnapshot($t, 1);

        $t->update(['description' => 'مُسح خطأً']);
        $this->restore($t, 1);

        $this->assertSame($long, $t->fresh()->description);
    }

    public function test_completing_a_snapshot_never_writes_a_secret_into_it(): void
    {
        $v = VaultSecret::create(['title' => 'خزنة', 'secret_cipher' => str_repeat('سر طويل ', 80), 'notes' => str_repeat('ملاحظة ', 100)]);
        $this->cutSnapshot($v, 1);

        $v->update(['secret_cipher' => 'سر آخر', 'notes' => 'قصيرة']);

        $snap = (array) RecordVersion::where('module', 'vault')->where('record_id', $v->id)->where('version', 1)->orderBy('id')->first()->snapshot;
        $this->assertStringStartsWith('sha256:', $snap['secret_cipher']);
        $this->assertSame(str_repeat('ملاحظة ', 100), $snap['notes']);
    }

    public function test_lists_come_back_as_lists(): void
    {
        $t = Task::create(['title' => 'مهمة', 'project_id' => $this->project()->id, 'tags' => ['عاجل', 'مالي'], 'parts' => [$this->owner->id, $this->viewer->id]]);
        $t->update(['tags' => ['آخر'], 'parts' => null]);
        $a = Asset::create(['name' => 'حاسوب', 'type' => 'لابتوب', 'specs' => ['ram' => '16', 'cpu' => 'i7']]);
        $a->update(['specs' => ['ram' => '8']]);

        $this->restore($t, 1);
        $this->restore($a, 1);

        $this->assertSame(['عاجل', 'مالي'], $t->fresh()->tags);
        $this->assertSame([$this->owner->id, $this->viewer->id], $t->fresh()->parts);
        $this->assertSame(['16', 'i7'], [$a->fresh()->specs['ram'] ?? null, $a->fresh()->specs['cpu'] ?? null]);
    }

    public function test_custom_fields_come_back_with_their_version(): void
    {
        $this->hubSetting('custom.fields', json_encode(['tasks' => [['key' => 'ref_no', 'label' => 'مرجع خارجي', 'type' => 'text']]], JSON_UNESCAPED_UNICODE));
        $t = Task::create(['title' => 'مهمة', 'project_id' => $this->project()->id, 'custom' => ['ref_no' => 'A-1', 'other' => 'قديم']]);
        $t->update(['custom' => ['ref_no' => 'A-2', 'other' => 'يبقى']]);

        $this->restore($t, 1);

        $this->assertSame(['A-1', 'يبقى'], [$t->fresh()->custom['ref_no'], $t->fresh()->custom['other']], 'ما لا يعرفه باني الحقول لا يُمسّ');
    }

    /** كلُّ وحدةٍ لها نسخ: ما في نموذجها يعود كما كان في القاعدة حرفاً، ولا يُذكر أنه بقي إلا ما لا يُكتب */
    public function test_every_module_restores_what_its_form_writes(): void
    {
        $seen = 0;
        foreach (config('hub.modules') as $module => $def) {
            $class = '\\App\\Models\\' . $def['model'];
            if (! in_array(HasVersions::class, class_uses_recursive($class), true)) continue;
            $cols = Schema::getColumnListing($def['table']);
            [$was, $is] = [array_fill_keys($cols, null), array_fill_keys($cols, null)];
            $fields = [];
            foreach ($def['fields'] as $f) {
                if (! empty($f['locked']) || $f['type'] === 'sec' || ($f['type'] === 'ref' && empty($f['multi'])) || in_array($f['type'], ['file', 'img'], true)) continue;
                [$a, $b] = match ($f['type']) {
                    'ta' => [str_repeat('سطر من نص طويل. ', 200), 'قصير'],
                    'num', 'big' => ['7', '9'],
                    'bool' => [1, 0],
                    'date' => ['2026-02-03', '2026-05-06'],
                    'dt' => ['2026-02-03 10:20:30', '2026-05-06 11:00:00'],
                    'tags', 'ref' => ['["أ","ب"]', '["ج"]'],
                    'sel' => [($f['options'] ?? ['أ'])[0], last($f['options'] ?? ['أ', 'ب'])],
                    'url' => ['https://a.test/1', 'https://b.test/2'],
                    default => ($f['format'] ?? '') === 'time' ? ['08:00:00', '09:00:00'] : ['قديم', 'جديد'],
                };
                [$was[$f['col']], $is[$f['col']], $fields[$f['col']]] = [$a, $b, $f['label']];
            }
            /** @var Model $m */
            $m = (new $class)->setRawAttributes($was, true);
            $snap = json_decode((string) json_encode(VersionRestore::snapshot($m), JSON_UNESCAPED_UNICODE), true);
            $m->setRawAttributes($is, true);
            $plan = VersionRestore::plan($m, $snap);
            VersionRestore::apply($m, $plan['set']);

            foreach ($fields as $col => $label) {
                if (isset($plan['keep'][$label])) {
                    $this->assertSame($is[$col], $m->getAttributes()[$col], "{$module}.{$col} قيل إنه بقي وكُتب");
                    $this->assertDoesNotMatchRegularExpression('/300|لم تعد مقبولة/u', $plan['keep'][$label], "{$module}.{$col}");
                    continue;
                }
                $this->assertSame($was[$col], $m->getAttributes()[$col], "{$module}.{$col} لم يعد كما كان");
                $seen++;
            }
        }
        $this->assertGreaterThan(500, $seen, 'الاختبارُ لم يمرّ على الوحدات');
    }

    /* ═══════════ ما حرّكته العمليّات بعد النسخة ═══════════ */

    public function test_a_payment_survives_restoring_the_invoice_and_the_bank(): void
    {
        $bank = BankAccount::create(['name' => 'الرئيسي', 'balance' => 100, 'currency' => 'د.ك', 'status' => 'نشط']);
        $d = FinDocument::create(['doc_no' => 'F-1', 'kind' => 'فاتورة مبيعات', 'state' => 'معتمدة', 'total' => 40, 'currency' => 'د.ك', 'partner' => 'الأول']);
        $d->update(['partner' => 'الثاني']);
        $this->post("/fin/{$d->id}/act", ['do' => 'pay', 'amount' => 40, 'bankId' => $bank->id])->assertSessionHasNoErrors();
        $this->assertSame([40.0, 'مدفوعة', 140.0], [(float) $d->fresh()->paid, $d->fresh()->state, (float) $bank->fresh()->balance], 'لم تُسجَّل الدفعة');
        $bank->fresh()->update(['name' => 'الحساب الرئيسي']);

        $this->restore($d, 1)->assertSessionHas('ok', fn ($s) => str_contains($s, 'الحالة (تغيّرها الدفعات)'));
        $this->restore($bank, 1)->assertSessionHas('ok', fn ($s) => str_contains($s, 'الرصيد') && str_contains($s, 'تغيّره الدفعات'));

        $this->assertSame(['الأول', 40.0, 'مدفوعة'], [$d->fresh()->partner, (float) $d->fresh()->paid, $d->fresh()->state]);
        $this->assertSame(['الرئيسي', 140.0], [$bank->fresh()->name, (float) $bank->fresh()->balance]);
    }

    public function test_balances_moved_by_operations_stay(): void
    {
        $item = StockItem::create(['name' => 'صنف', 'qty' => 100]);
        $item->update(['name' => 'صنف آخر', 'qty' => 60]);
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط', 'leave_bal' => 30]);
        $emp->update(['name' => 'موظف آخر', 'leave_bal' => 21]);
        $t = Task::create(['title' => 'مهمة', 'project_id' => $this->project()->id]);
        WorkUpdate::create(['task_id' => $t->id, 'project_id' => $t->project_id, 'done' => 'عمل', 'hours' => 5, 'work_date' => now()->toDateString()]);
        $t->fresh()->update(['title' => 'مهمة أخرى']);

        foreach ([$item, $emp, $t] as $m) $this->restore($m, 1);

        $this->assertSame(['صنف', 60.0], [$item->fresh()->name, (float) $item->fresh()->qty]);
        $this->assertSame(['موظف', 21.0], [$emp->fresh()->name, (float) $emp->fresh()->leave_bal]);
        $this->assertSame(['مهمة', 5.0], [$t->fresh()->title, (float) $t->fresh()->act_h]);
    }

    /** الحالةُ بلا دفعةٍ حقلٌ كسائر الحقول: فاتورةٌ أُلغيت خطأً تعود */
    public function test_an_unpaid_invoice_gets_its_state_back(): void
    {
        $d = FinDocument::create(['doc_no' => 'F-2', 'kind' => 'فاتورة مبيعات', 'state' => 'معتمدة', 'total' => 40, 'currency' => 'د.ك']);
        $d->update(['state' => 'ملغاة']);

        $this->restore($d, 1)->assertSessionHas('ok');

        $this->assertSame('معتمدة', $d->fresh()->state);
    }

    /** أمرُ تغييرٍ مطبَّقٌ يكتب في المشروع بلا نسخة: استعادةُ وصفٍ لا تُسقط أثرَه من الميزانية */
    public function test_what_an_operation_wrote_without_a_version_stays(): void
    {
        $p = $this->project(['budget' => 300, 'rev_exp' => 900, 'description' => 'أول']);
        $p->update(['description' => 'ثانٍ']);
        $co = \App\Models\ChangeOrder::create(['doc_no' => 'CO-1', 'title' => 'توسعة', 'project_id' => $p->id, 'value_delta' => 200, 'cost_delta' => 50, 'status' => 'معتمد']);
        $this->post("/changeorder/{$co->id}/apply")->assertSessionHasNoErrors();
        $this->assertSame([350.0, 1100.0], [(float) $p->fresh()->budget, (float) $p->fresh()->rev_exp], 'لم يُطبَّق أمرُ التغيير');

        $this->restore($p, 1);
        $this->assertSame(['أول', 350.0, 1100.0], [$p->fresh()->description, (float) $p->fresh()->budget, (float) $p->fresh()->rev_exp]);

        $p->fresh()->update(['description' => 'ثالث']);                 // صار الأثرُ في لقطةٍ أحدث
        $this->restore($p, 2);
        $this->assertSame(['ثانٍ', 350.0, 1100.0], [$p->fresh()->description, (float) $p->fresh()->budget, (float) $p->fresh()->rev_exp]);

        $i = \App\Models\Issue::create(['title' => 'مشكلة', 'status' => 'مفتوحة', 'project_id' => null]);
        $i->update(['title' => 'مشكلة أخرى']);
        DB::table('issues')->where('id', $i->id)->update(['project_id' => $p->id]);
        $this->restore($i, 1)->assertSessionHas('ok', fn ($s) => str_contains($s, 'كتبته عمليّةٌ بعد آخر نسخة'));
        $this->assertSame(['مشكلة', $p->id], [$i->fresh()->title, $i->fresh()->project_id]);
    }

    /** عرضٌ ببنود: إجماليُّه من بنوده، فلا يعود إجماليُّ نسخةٍ بلا بنودها */
    public function test_a_quote_total_follows_its_lines_and_is_said(): void
    {
        $c = Client::create(['name' => 'عميل', 'stage' => 'عميل حالي']);
        $q = Quote::create(['title' => 'الأول', 'client_id' => $c->id, 'items' => 'بند | 1 | 100']);
        $q->fresh()->recalc();
        \App\Models\QuoteLine::create(['quote_id' => $q->id, 'title' => 'إضافي', 'qty' => 1, 'unit_price' => 50, 'sort' => 9]);
        $q->fresh()->recalc();
        $q->fresh()->update(['title' => 'الثاني']);
        $total = (float) $q->fresh()->total;
        $this->assertGreaterThan(0, $total);

        $this->restore($q, 1);

        $this->assertSame(['الأول', $total], [$q->fresh()->title, (float) $q->fresh()->total]);
    }

    public function test_a_decided_leave_keeps_its_decision(): void
    {
        $emp = Employee::create(['name' => 'موظفة', 'status' => 'نشط', 'user_id' => $this->employee->id, 'leave_bal' => 30]);
        $l = LeaveRequest::create(['emp_id' => $emp->id, 'type' => LeaveRequest::deductTypes()[0], 'date_from' => '2026-06-01', 'date_to' => '2026-06-02', 'days' => 2, 'status' => 'مقدّم', 'note' => 'أولى']);
        $l->update(['status' => 'معتمد', 'note' => 'ثانية']);

        $this->restore($l, 1)->assertSessionHas('ok', fn ($s) => str_contains($s, 'قرارٌ يُتخذ من أزراره'));

        $this->assertSame(['معتمد', 'أولى', 28.0], [$l->fresh()->status, $l->fresh()->note, (float) $emp->fresh()->leave_bal]);
    }

    public function test_an_accepted_report_is_not_rewritten_by_its_author(): void
    {
        $role = Role::create(['name' => 'كاتب', 'scope' => 'all', 'flags' => [], 'matrix' => ['updates' => ['v' => 1, 'a' => 1, 'e' => 1], 'projects' => ['v' => 1]]]);
        $author = User::create(['name' => 'كاتب', 'email' => 'author@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->actingAs($author);
        $w = WorkUpdate::create(['project_id' => $this->project()->id, 'done' => 'الأول', 'work_date' => now()->toDateString()]);
        $w->forceFill(['created_by' => $author->id])->saveQuietly();
        $w->update(['done' => 'الثاني']);
        ReportReview::accept($w->fresh(), $this->owner);

        $this->restore($w, 1, $author)->assertSessionHas('err', fn ($s) => str_contains($s, 'اعتمده المدير'));
        $this->get("/m/updates/{$w->id}")->assertOk()->assertDontSee("/m/updates/{$w->id}/versions/", false);
        $this->assertSame('الثاني', $w->fresh()->done);

        $this->restore($w, 1, $this->owner)->assertSessionHas('ok');
        $this->assertSame('الأول', $w->fresh()->done, 'المالكُ يعدّل المعتمد من نموذجه، فيستعيده');
    }

    /** كانت الاستعادةُ تعيد المحسومَ «معلّقاً» فيُعتمد وتُنفَّذ عمليتُه مرّتين */
    public function test_a_decided_approval_is_not_reopened_by_a_version(): void
    {
        $a = Approval::create(['title' => 'شراء', 'type' => 'صرف', 'amount' => 100, 'status' => 'معلّق', 'approver_id' => $this->owner->id]);
        $a->update(['amount' => 200]);
        $this->restore($a, 1)->assertSessionHas('ok');
        $this->assertSame(100.0, (float) $a->fresh()->amount, 'المعلّقُ يُستعاد كغيره');

        $a->fresh()->forceFill(['status' => 'معتمد', 'decided_at' => now(), 'decided_by' => $this->owner->id])->save();
        $this->restore($a, 2)->assertSessionHas('err', fn ($s) => str_contains($s, 'حُسم'));
        $this->assertSame(['معتمد', 100.0], [$a->fresh()->status, (float) $a->fresh()->amount]);
    }

    public function test_a_task_brought_back_to_open_loses_its_completion_stamp(): void
    {
        $t = Task::create(['title' => 'مهمة', 'project_id' => $this->project()->id, 'status' => 'قيد التنفيذ']);
        $this->post("/m/tasks/{$t->id}/status", ['status' => 'منجزة']);
        $this->assertNotNull($t->fresh()->completed_at);

        $this->restore($t, 1);

        $this->assertSame('قيد التنفيذ', $t->fresh()->status);
        $this->assertNull($t->fresh()->completed_at, 'مهمّةٌ مفتوحةٌ بختم إنجاز');
    }

    /* ═══════════ الصلاحية والتحقّق ═══════════ */

    public function test_a_hidden_field_is_neither_restored_nor_named_and_a_read_only_one_is_named(): void
    {
        $e = Employee::create(['name' => 'الأول', 'status' => 'نشط', 'salary' => 1500, 'title' => 'محاسب']);
        $e->update(['name' => 'الثاني', 'salary' => 9000, 'title' => 'مدير']);
        $role = Role::create(['name' => 'كاتب', 'scope' => 'all', 'flags' => [], 'matrix' => ['hr' => ['v' => 1, 'e' => 1]],
            'field_rules' => ['hr' => ['salary' => 'hide', 'title' => 'ro']]]);
        $clerk = User::create(['name' => 'كاتب', 'email' => 'clerk@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);

        $this->restore($e, 1, $clerk)->assertSessionHas('ok', fn ($s) => str_contains($s, 'للقراءة فقط في حسابك') && ! str_contains($s, 'الراتب'));

        $this->assertSame(['الأول', 9000.0, 'مدير'], [$e->fresh()->name, (float) $e->fresh()->salary, $e->fresh()->title]);
    }

    public function test_what_the_edit_form_would_refuse_is_kept(): void
    {
        $gone = Client::create(['name' => 'عميل', 'stage' => 'عميل حالي']);
        $p = $this->project(['client_id' => $gone->id, 'priority' => 'عالية']);
        $p->update(['client_id' => null, 'name' => 'مشروع آخر', 'priority' => 'متوسطة']);
        $row = RecordVersion::where('module', 'projects')->where('record_id', $p->id)->where('version', 1)->orderBy('id')->first();
        DB::table('record_versions')->where('id', $row->id)->update(['snapshot' => json_encode(['priority' => 'خيار أُزيل'] + (array) $row->snapshot, JSON_UNESCAPED_UNICODE)]);
        $gone->forceDelete();

        $this->restore($p, 1)->assertSessionHas('ok', fn ($s) => str_contains($s, 'قيمته في تلك النسخة لم تعد مقبولة'));

        $this->assertSame(['مشروع', null, 'متوسطة'], [$p->fresh()->name, $p->fresh()->client_id, $p->fresh()->priority]);
    }

    public function test_a_number_taken_by_another_record_is_not_taken_back(): void
    {
        $c = Client::create(['name' => 'عميل', 'stage' => 'عميل حالي']);
        $q = Quote::create(['doc_no' => 'Q-1', 'title' => 'الأول', 'client_id' => $c->id, 'total' => 1]);
        $q->update(['doc_no' => 'Q-2', 'title' => 'الثاني']);
        Quote::create(['doc_no' => 'Q-1', 'title' => 'عرض آخر', 'client_id' => $c->id, 'total' => 1]);

        $this->restore($q, 1);

        $this->assertSame(['الأول', 'Q-2'], [$q->fresh()->title, $q->fresh()->doc_no]);
    }

    public function test_a_file_that_is_gone_is_not_linked_again(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('hub/old.pdf', 'x');
        Storage::disk('local')->put('hub/new.pdf', 'y');
        $d = Document::create(['name' => 'وثيقة', 'att_id' => 'hub/old.pdf', 'meta' => ['files' => ['att_id' => ['name' => 'الأول.pdf']]]]);
        $d->update(['att_id' => 'hub/new.pdf', 'meta' => ['files' => ['att_id' => ['name' => 'الثاني.pdf']], 'k' => 'v']]);
        $col = collect(config('hub.modules.files.fields'))->firstWhere('type', 'file')['col'];
        $this->assertSame('att_id', $col);

        $this->restore($d, 1);
        $this->assertSame('hub/old.pdf', $d->fresh()->att_id);
        $meta = (array) $d->fresh()->meta;
        $this->assertSame([], $meta['files'], 'اسمُ الملفّ الجديد لا يبقى على القديم');
        $this->assertSame('v', $meta['k']);

        Storage::disk('local')->delete('hub/new.pdf');
        $this->restore($d, 2)->assertSessionHas('warn', fn ($s) => str_contains($s, 'ملفه لم يعد موجوداً'));
        $this->assertSame('hub/old.pdf', $d->fresh()->att_id);
    }

    public function test_a_limited_account_cannot_drop_the_project_through_a_version(): void
    {
        $role = Role::create(['name' => 'محدود', 'scope' => 'proj', 'flags' => [], 'matrix' => ['issues' => ['v' => 1, 'e' => 1], 'projects' => ['v' => 1]]]);
        $u = User::create(['name' => 'محدود', 'email' => 'lim@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $p = $this->project(['members' => [$u->id]]);
        $i = \App\Models\Issue::create(['title' => 'الأول', 'status' => 'مفتوحة', 'project_id' => null]);
        $i->update(['title' => 'الثاني', 'project_id' => $p->id]);

        $this->restore($i, 1, $u)->assertSessionHas('err', fn ($s) => str_contains($s, 'مشروعٍ خارج نطاقك'));

        // ومن الجوال، ولو طُلب تأكيدُ الهوية لاستعادة النسخ: يُقال له ذلك قبل أن تُطلب كلمةُ مروره
        config(['hub.mobile.stepup_actions' => ['issues:restore-version']]);
        $this->app['auth']->forgetGuards();
        $h = $this->bearer($this->mobileLogin($u)['access_token']);
        $this->withHeaders($h)->postJson("/api/mobile/v1/issues/{$i->id}/actions/restore-version", ['version' => 1])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->withHeaders($h)->postJson("/api/mobile/v1/issues/{$i->id}/actions/restore-version", ['version' => 2])->assertStatus(428);

        $this->assertSame(['الثاني', $p->id], [$i->fresh()->title, $i->fresh()->project_id]);
    }

    /** بطاقةُ الدعم شركتُها ليست في نموذجها: تعود مع النسخة، وما لم تحفظه النسخةُ أو زالت شركتُه يبقى على حاله */
    public function test_the_company_outside_the_form_comes_back_only_when_that_version_had_one(): void
    {
        [$a, $b, $gone] = array_map(fn ($n) => Company::create(['name_ar' => $n]), ['ألف', 'باء', 'جيم']);
        $t = Ticket::create(['subject' => 'بلا شركة']);
        foreach ([[$gone, 'في جيم'], [$b, 'في باء'], [$a, 'في ألف']] as [$c, $subject]) $t->forceFill(['company_id' => $c->id, 'subject' => $subject])->save();
        $gone->delete();
        $restore = fn (int $v) => $this->actingAs($this->owner)->post("/m/tickets/{$t->id}/versions/{$v}");

        $restore(3)->assertSessionHas('ok');
        $this->assertSame(['في باء', (string) $b->id], [$t->fresh()->subject, (string) $t->fresh()->company_id]);
        $restore(1)->assertSessionHas('ok', fn ($m) => str_contains($m, 'الشركة (لم تحفظه تلك النسخة)'));
        $this->assertSame(['بلا شركة', (string) $b->id], [$t->fresh()->subject, (string) $t->fresh()->company_id]);
        $restore(2)->assertSessionHas('ok', fn ($m) => str_contains($m, 'الشركة (قيمته في تلك النسخة لم تعد مقبولة)'));
        $this->assertSame(['في جيم', (string) $b->id], [$t->fresh()->subject, (string) $t->fresh()->company_id]);
    }

    /** MySQL تقرّب ما يُكتب إلى منازل عموده، فلا يساوي المحفوظُ ما في اللقطة: كان الموقعُ لا يعود ويُنسب إلى «عمليّة» */
    public function test_a_number_finer_than_its_column_comes_back(): void
    {
        $f = \App\Models\Facility::create(['name' => 'منشأة', 'lat' => 29.37591234567, 'lng' => 47.97741234567]);
        $f->update(['lat' => 29.11111234567]);

        $this->restore($f, 1)->assertSessionHas('ok', fn ($s) => ! str_contains($s, 'وبقي كما هو'));
        $this->assertEqualsWithDelta(29.3759123, (float) DB::table('facilities')->where('id', $f->id)->value('lat'), 0.0000001);

        // وما كتبته عمليّةٌ بلا نسخةٍ يبقى، ولو اختلف في آخر منازله
        DB::table('facilities')->where('id', $f->id)->update(['lng' => 47.9774199]);
        $this->restore($f, 2)->assertSessionHas('ok', fn ($s) => str_contains($s, 'خط الطول') && ! str_contains($s, 'خط العرض'));
        $this->assertEqualsWithDelta(47.9774199, (float) DB::table('facilities')->where('id', $f->id)->value('lng'), 0.00000001);
    }

    public function test_restoring_what_already_is_makes_no_version(): void
    {
        $t = Task::create(['title' => 'مهمة', 'project_id' => $this->project()->id]);
        $t->update(['title' => 'أخرى']);
        $t->update(['title' => 'مهمة']);

        $this->restore($t, 1)->assertSessionHas('warn', fn ($s) => str_contains($s, 'لم يتغيّر شيء'));

        $this->assertSame(3, (int) $t->fresh()->version);
        $this->from('/')->post("/m/tasks/{$t->id}/versions/99")->assertStatus(422);
    }

    /* ═══════════ الجوال ومقارنة العروض ═══════════ */

    public function test_the_phone_restores_the_same_way_and_is_told_what_stayed(): void
    {
        $v = VaultSecret::create(['title' => 'خزنة', 'secret_cipher' => 'السر الأول']);
        $v->update(['title' => 'خزنة أخرى', 'secret_cipher' => 'السر الثاني']);
        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);

        $this->withHeaders($h)->getJson("/api/mobile/v1/vault/{$v->id}/versions")->assertOk()->assertJsonPath('data.versions.1.restorable', true);
        $this->withHeaders($h)->postJson("/api/mobile/v1/vault/{$v->id}/actions/restore-version", ['version' => 1])->assertOk()->assertJsonPath('data.changed', true)
            ->assertJsonPath('data.kept.0.label', 'المعلومة السرية')->assertJsonPath('data.kept.0.why', 'لا تحفظ النسخ إلا بصمة السر');
        $this->assertSame(['خزنة', 'السر الثاني'], [$v->fresh()->title, $v->fresh()->secret_cipher]);
    }

    public function test_an_old_cut_snapshot_is_not_read_as_a_change(): void
    {
        $c = Client::create(['name' => 'عميل', 'stage' => 'عميل حالي']);
        $q = Quote::create(['title' => 'عرض', 'client_id' => $c->id, 'total' => 5, 'scope' => str_repeat('نطاق العمل. ', 90)]);
        $q->update(['title' => 'عرض معدل']);
        $this->cutSnapshot($q, 1);
        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);

        $rows = $this->withHeaders($h)->getJson("/api/mobile/v1/quotes/{$q->id}/versions")->assertOk()->json('data.versions');
        $this->assertSame(['title'], $rows[0]['changed']);

        $html = $this->actingAs($this->owner)->get("/quote/{$q->id}/diff?v=1")->assertOk()->getContent();
        $this->assertStringContainsString('عرض معدل', $html);
        $this->assertStringNotContainsString('<b>النطاق</b>', $html);
        $this->assertSame(0, substr_count($html, 'نطاق العمل. نطاق العمل.'), 'نطاقٌ لم يتغيّر عُرض تغييراً');
    }
}
