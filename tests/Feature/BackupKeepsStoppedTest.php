<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Decision;
use App\Models\Policy;
use App\Models\SavedView;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * **ما أُوقف بعد النسخة يبقى موقوفاً حين تعود، ويُقال.** من أوقف رابطاً يرسل بيانات المنشأة، أو قفل جهازاً ضاع، أوقفه لسبب؛
 * ومن يستعيد نسخةَ الأمس يريد بياناتها لا إعادةَ فتح ما أُغلق اليوم. وعلى خادمٍ جديدٍ يعود كلُّ شيءٍ كما في النسخة.
 */
class BackupKeepsStoppedTest extends TestCase
{
    /** @var list<string> */
    private array $written = [];

    private string $firm = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
        $this->firm = (string) Company::create(['name_ar' => 'شركةُ الاختبار'])->id;
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $f) @unlink($f);
        parent::tearDown();
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $kept = $this->written[] = storage_path('app/backups/stopped-' . Str::random(8) . '.json');
        rename($files[0], $kept);

        return $kept;
    }

    /** @param array<string, mixed> $with */
    private function import(string $file, array $with = []): string
    {
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $file] + $with));

        return Artisan::output();
    }

    /** @param array<string, mixed> $row */
    private function row(string $table, array $row): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id, 'created_at' => now()] + $row + ($table === 'notifications_hub' ? [] : ['updated_at' => now()]));

        return $id;
    }

    /** @return array<string, array{0: string, 1: string, 2: mixed, 3: mixed, 4: string}> الجدولُ ⇒ معرّفٌ وعمودٌ وعاملٌ وموقوفٌ واسم */
    private function running(): array
    {
        $view = SavedView::create(['user_id' => $this->owner->id, 'module' => 'projects', 'name' => 'تقرير الصباح']);
        
        return [
            'inbound_hooks' => [$this->row('inbound_hooks', ['name' => 'رابط المتجر', 'token' => Str::random(40), 'enabled' => 1, 'created_by' => $this->owner->id]), 'enabled', 1, 0, 'رابط المتجر'],
            'webhooks' => [$this->row('webhooks', ['name' => 'مستودعٌ خارجي', 'url' => 'https://example.com/h', 'secret' => 's', 'events' => '*', 'active' => 1]), 'active', 1, 0, 'مستودعٌ خارجي'],
            'flows' => [$this->row('flows', ['name' => 'مسارُ الترحيب', 'module' => 'clients', 'event' => 'created', 'actions' => '[]', 'enabled' => 1]), 'enabled', 1, 0, 'مسارُ الترحيب'],
            'odoo_connections' => [$this->row('odoo_connections', ['name' => 'أودو المصنع', 'url' => 'https://example.com', 'db' => 'd', 'username' => 'u', 'active' => 1]), 'active', 1, 0, 'أودو المصنع'],
            'ai_providers' => [$this->row('ai_providers', ['catalog_key' => 'openai', 'label' => 'مزوّدُ التجربة', 'credential_name' => 'c1', 'enabled' => 1]), 'enabled', 1, 0, 'مزوّدُ التجربة'],
            'endpoint_devices' => [$this->row('endpoint_devices', ['device_uuid' => (string) Str::uuid(), 'hostname' => 'LAP-77', 'os' => 'windows', 'status' => 'active']), 'status', 'active', 'locked', 'LAP-77'],
            'report_schedules' => [$this->row('report_schedules', ['saved_view_id' => $view->id, 'owner_id' => $this->owner->id, 'frequency' => 'daily', 'hour' => 7, 'active' => 1]), 'active', 1, 0, 'تقرير الصباح'],
            'ai_deployments' => [$this->row('ai_deployments', ['name' => 'مساعدُ المبيعات', 'role_key' => 'sales', 'company_id' => $this->firm, 'state' => 'active']), 'state', 'active', 'retired', 'مساعدُ المبيعات'],
            'company_features' => [$this->row('company_features', ['company_id' => $this->firm, 'feature_key' => 'insights.compliance', 'enabled' => 1, 'reason' => 'نجرّبه']), 'enabled', 1, 0, 'insights.compliance'],
        ];
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function ways(): iterable
    {
        yield 'دمجاً' => [[]];
        yield 'بالتفريغ' => [['--truncate' => true]];
    }

    /** @param array<string, mixed> $with */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function test_ما_اوقف_بعدها_يبقى_موقوفا_ويسمى(array $with): void
    {
        $all = $this->running();
        $file = $this->backup();
        foreach ($all as $table => [$id, $column, , $off]) DB::table($table)->where('id', $id)->update([$column => $off]);

        $said = $this->import($file, $with);

        foreach ($all as $table => [$id, $column, , $off, $name]) {
            $this->assertEquals($off, DB::table($table)->where('id', $id)->value($column), $table);
            $this->assertStringContainsString($name, $said, $table);
        }
        $this->assertStringContainsString('أُوقف بعد النسخة فبقي موقوفاً', $said);
        $this->assertStringNotContainsString('حُذف بعد النسخة وعاد', $said);
    }

    /** ولم يُوقف شيء: يعود كما في النسخة ولا يُقال شيء. وما كان موقوفاً فيها وشُغّل بعدها يعود موقوفاً */
    public function test_ما_لم_يوقف_يعود_عاملا_وما_كان_موقوفا_فيها_يعود_موقوفا(): void
    {
        $all = $this->running();
        DB::table('flows')->where('id', $all['flows'][0])->update(['enabled' => 0]);
        $file = $this->backup();
        DB::table('flows')->where('id', $all['flows'][0])->update(['enabled' => 1]);

        $said = $this->import($file);

        foreach ($all as $table => [$id, $column, $on]) $this->assertEquals($table === 'flows' ? 0 : $on, DB::table($table)->where('id', $id)->value($column), $table);
        $this->assertStringNotContainsString('فبقي موقوفاً', $said);
        $this->assertStringNotContainsString('وعاد', $said);
    }

    /** ما حُذف يعود لأن استرجاعَ المحذوف سببُ أكثر الاستعادات، ويُسمّى ليُراجَع. وعلى خادمٍ جديدٍ كلُّه غائبٌ فلا يُقال إنه حُذف */
    public function test_ما_حذف_بعدها_يعود_ويسمى_وعلى_خادم_جديد_لا_يقال(): void
    {
        $all = $this->running();
        DB::table('document_access_rules')->insert(['resource_type' => 'attachment', 'resource_id' => (string) Str::uuid(), 'principal_type' => 'user', 'principal_id' => $this->employee->id, 'effect' => 'allow', 'action' => '*', 'created_at' => now()]);
        hub_audit('أثرٌ في السلسلة', null, null, 'x', []);
        DB::table('file_scans')->insert(['path' => 'a/clean.pdf', 'path_hash' => hash('sha256', 'a/clean.pdf'), 'state' => 'clean']);
        $file = $this->backup();
        foreach ($all as $table => [$id]) {
            in_array($table, ['odoo_connections', 'ai_providers', 'endpoint_devices'], true)
                ? DB::table($table)->where('id', $id)->update(['deleted_at' => now()])
                : DB::table($table)->where('id', $id)->delete();
        }
        DB::table('document_access_rules')->delete();

        $said = $this->import($file);

        foreach ($all as $table => [$id, $column, $on, , $name]) {
            $this->assertEquals($on, DB::table($table)->where('id', $id)->value($column), $table);
            $this->assertStringContainsString($name, $said, $table);
        }
        $this->assertStringContainsString('حُذف بعد النسخة وعاد', $said);
        $this->assertStringContainsString('قواعدُ وصول الوثائق', $said);
        $this->assertSame(1, DB::table('document_access_rules')->count());
        $this->assertStringNotContainsString('clean.pdf', $said);

        foreach ([...array_keys($all), 'document_access_rules', 'audits'] as $table) DB::table($table)->delete();
        $said = $this->import($file);
        $this->assertStringNotContainsString('حُذف بعد النسخة وعاد', $said);
        foreach ($all as $table => [$id, $column, $on]) $this->assertEquals($on, DB::table($table)->where('id', $id)->value($column), $table);
    }

    /** ما كان موقوفاً أو مجمَّداً يومَ النسخة وبقي كذلك لم يتغيّر فيه شيء، فلا يُقال */
    public function test_ما_كان_موقوفا_في_الاثنين_لا_يقال(): void
    {
        $all = $this->running();
        foreach ($all as $table => [$id, $column, , $off]) DB::table($table)->where('id', $id)->update([$column => $off]);
        \App\Support\Platform\Settings::put('security.freeze_exports', '1', 'test');

        $said = $this->import($this->backup());

        $this->assertStringNotContainsString('بقي موقوفاً', $said);
        $this->assertStringNotContainsString('بقي مُفعَّلاً', $said);
        foreach ($all as $table => [$id, $column, , $off]) $this->assertEquals($off, DB::table($table)->where('id', $id)->value($column), $table);
    }

    /** ما كان محذوفاً يومَ النسخة لم يعُد. ونسخةٌ بلا سجلّ تدقيقٍ لا تقول أهذا خادمُها، فلا يُتّهم أحدٌ بالحذف */
    public function test_ما_كان_محذوفا_يومها_او_لا_يعرف_خادمه_لا_يقال_انه_عاد(): void
    {
        $id = $this->running()['odoo_connections'][0];
        hub_audit('أثرٌ في السلسلة', null, null, 'x', []);
        DB::table('odoo_connections')->where('id', $id)->update(['deleted_at' => now()]);
        $file = $this->backup();

        $this->assertStringNotContainsString('وعاد', $this->import($file));
        $this->assertNotNull(DB::table('odoo_connections')->where('id', $id)->value('deleted_at'));

        $db = json_decode((string) file_get_contents($file), true);
        unset($db['_tables']['audits']);
        file_put_contents($file, json_encode($db, JSON_UNESCAPED_UNICODE));
        DB::table('flows')->delete();
        $this->assertStringNotContainsString('وعاد', $this->import($file));
        $this->assertSame(1, DB::table('flows')->count());
    }

    /** قرارُ الإيقاف يبقى بنصّه: مفتاحٌ مغلقٌ وسببُه «نجرّبه» يكذب */
    public function test_الموقوف_يبقى_بسببه(): void
    {
        $id = $this->running()['company_features'][0];
        $file = $this->backup();
        DB::table('company_features')->where('id', $id)->delete();   // وأُعيد بصفٍّ آخر للمفتاح نفسه
        $this->row('company_features', ['company_id' => $this->firm, 'feature_key' => 'insights.compliance', 'enabled' => 0, 'reason' => 'أوقفه المالك']);

        $this->import($file);

        $row = DB::table('company_features')->where('feature_key', 'insights.compliance')->get();
        $this->assertCount(1, $row);
        $this->assertSame('أوقفه المالك', $row[0]->reason);
        $this->assertEquals(0, $row[0]->enabled);
    }

    public function test_الملف_المصاب_يبقى_مصابا(): void
    {
        $scan = ['path' => 'a/x.pdf', 'path_hash' => hash('sha256', 'a/x.pdf'), 'state' => 'clean', 'scanned_at' => now()->subDay()];
        DB::table('file_scans')->insert($scan);
        $file = $this->backup();
        DB::table('file_scans')->update(['state' => 'infected', 'finding' => 'Eicar']);

        $said = $this->import($file);

        $row = DB::table('file_scans')->get();
        $this->assertCount(1, $row);
        $this->assertSame(['infected', 'Eicar'], [$row[0]->state, $row[0]->finding]);
        $this->assertStringContainsString('a/x.pdf', $said);
    }

    /** عضويّةٌ في عميلٍ أُوقفت، وشركةٌ بموعدٍ سُحبت: ما على الخادم الآن هو الصحيح */
    public function test_العضوية_والشركة_بموعد_كما_هما_الآن(): void
    {
        $m = $this->row('client_memberships', ['client_id' => (string) Str::uuid(), 'user_id' => $this->employee->id, 'role' => 'viewer', 'status' => 'active']);
        $g = $this->row('user_company_grants', ['user_id' => $this->employee->id, 'company_id' => $this->firm, 'starts_at' => now(), 'ends_at' => now()->addMonth(), 'reason' => 'تغطية', 'granted_by' => $this->owner->id]);
        $p = $this->row('user_company_permissions', ['user_id' => $this->employee->id, 'company_id' => $this->firm, 'module' => 'fin', 'ops' => '["e"]', 'starts_at' => now(), 'reason' => 'تغطية', 'granted_by' => $this->owner->id]);
        $file = $this->backup();
        DB::table('client_memberships')->where('id', $m)->update(['status' => 'suspended']);
        DB::table('user_company_permissions')->where('id', $p)->update(['revoked_at' => now()]);
        DB::table('user_company_grants')->where('id', $g)->update(['revoked_at' => now()]);

        $this->import($file);

        $this->assertSame('suspended', DB::table('client_memberships')->where('id', $m)->value('status'));
        $this->assertNotNull(DB::table('user_company_grants')->where('id', $g)->value('revoked_at'));
        $this->assertNotNull(DB::table('user_company_permissions')->where('id', $p)->value('revoked_at'));
        // وخادمٌ ليس فيه الصفُّ يأخذه من النسخة
        DB::table('user_company_permissions')->delete();
        $this->import($file);
        $this->assertSame(1, DB::table('user_company_permissions')->whereNull('revoked_at')->count());
    }

    public function test_تجميد_التصدير_والمفاتيح_لا_ترفعه_استعادة(): void
    {
        foreach (['security.freeze_exports', 'security.freeze_tokens'] as $k) \App\Support\Platform\Settings::put($k, '0', 'test');
        $file = $this->backup();
        \App\Support\Platform\Settings::put('security.freeze_exports', '1', 'test');

        $said = $this->import($file);

        $this->assertSame('1', (string) setting('security.freeze_exports'));
        $this->assertSame('0', (string) setting('security.freeze_tokens'));
        $this->assertStringContainsString('تجميدُ التصدير', $said);
        $this->assertStringNotContainsString('تجميدُ سكّ المفاتيح', $said);
        $audit = DB::table('audits')->where('action', \App\Support\Ops\BackupReturn::AUDIT_ACTION)->whereNull('module')->orderByDesc('id')->value('after');
        $this->assertStringContainsString('تجميدُ التصدير', json_encode(json_decode((string) $audit, true), JSON_UNESCAPED_UNICODE));
    }

    // ── نسخةٌ نافذةٌ واحدة ──

    public function test_نسخة_اعتمدت_بعدها_تبقى_هي_النافذة_وحدها(): void
    {
        $plan = $this->row('strategic_plans', ['company_id' => $this->firm, 'name' => 'خطة النموّ', 'state' => 'in_force', 'created_by' => $this->owner->id]);
        $policy = Policy::create(['title' => 'إجراءُ الصرف', 'body' => 'أول', 'ver' => '1.0']);
        $decision = Decision::create(['title' => 'فتحُ فرع']);
        $v = fn (int $n, string $state) => ['plan_id' => $plan, 'version' => $n, 'state' => $state, 'starts_on' => '2027-01-01', 'ends_on' => '2029-12-31'];
        $w = fn (int $n, string $state) => ['module' => 'policies', 'record_id' => $policy->id, 'number' => $n, 'state' => $state, 'body' => "نص {$n}"];
        $r = fn (int $n, string $state) => ['decision_id' => $decision->id, 'round' => $n, 'state' => $state];
        $old = [
            'strategic_plan_versions' => $this->row('strategic_plan_versions', $v(1, 'in_force')),
            'written_versions' => $this->row('written_versions', $w(1, 'in_force')),
            'decision_rounds' => $this->row('decision_rounds', $r(1, 'agreed')),
        ];
        $alone = $this->row('written_versions', ['record_id' => (string) Str::uuid()] + $w(1, 'in_force'));
        $file = $this->backup();
        $new = [
            'strategic_plan_versions' => $this->row('strategic_plan_versions', $v(2, 'in_force')),
            'written_versions' => $this->row('written_versions', $w(2, 'in_force')),
            'decision_rounds' => $this->row('decision_rounds', $r(2, 'draft')),   // أُعيد فتحُه: القديمةُ لا تبقى نافذة
        ];
        foreach ($old as $table => $id) DB::table($table)->where('id', $id)->update(['state' => 'replaced']);
        // ومسودةٌ بعدها لا تُسقط النافذة
        $kept = $this->row('strategic_plan_versions', ['plan_id' => $other = (string) Str::uuid()] + $v(1, 'in_force'));
        $this->row('strategic_plan_versions', ['plan_id' => $other] + $v(2, 'draft'));

        $said = $this->import($file);

        foreach ($old as $table => $id) $this->assertSame('replaced', DB::table($table)->where('id', $id)->value('state'), $table);
        foreach ($new as $table => $id) $this->assertSame($table === 'decision_rounds' ? 'draft' : 'in_force', DB::table($table)->where('id', $id)->value('state'), $table);
        $this->assertSame('in_force', DB::table('strategic_plan_versions')->where('id', $kept)->value('state'));
        $this->assertSame('in_force', DB::table('written_versions')->where('id', $alone)->value('state'));
        foreach (['خطة النموّ', 'إجراءُ الصرف', 'فتحُ فرع'] as $name) $this->assertStringContainsString($name, $said);
    }

    /** ما في نسخةِ الخطة وجولةِ القرار جزءٌ منهما: لا يبقى مع العائد ما كُتب فيه بعدها. و--truncate لا يمسّ خطةً ليست في الملف */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function test_مسودة_الخطة_والجولة_تعودان_بما_كان_فيهما(array $with): void
    {
        $plan = $this->row('strategic_plans', ['company_id' => $this->firm, 'name' => 'خ', 'state' => 'draft', 'created_by' => $this->owner->id]);
        $dates = ['starts_on' => '2027-01-01', 'ends_on' => '2029-12-31', 'state' => 'draft'];
        $v = $this->row('strategic_plan_versions', ['plan_id' => $plan, 'version' => 1] + $dates);
        $round = $this->row('decision_rounds', ['decision_id' => (string) Decision::create(['title' => 'ق'])->id, 'round' => 1]);
        $children = function (string $version, string $round, string $name): array {
            $in = fn (array $x) => ['version_id' => $version, 'key' => (string) Str::uuid()] + $x;

            return [
                'strategic_points' => $this->row('strategic_points', $in(['kind' => 'swot', 'place' => 's', 'text' => $name])),
                'strategic_goals' => $this->row('strategic_goals', $in(['objective_id' => (string) Str::uuid()])),
                'strategic_measures' => $this->row('strategic_measures', $in(['metric' => 'm', 'target' => 1, 'currency' => 'KWD'])),
                'strategic_initiatives' => $this->row('strategic_initiatives', $in(['name' => $name])),
                'decision_options' => $this->row('decision_options', ['round_id' => $round, 'name' => $name]),
            ];
        };
        $was = $children($v, $round, 'قديم');
        $file = $this->backup();
        $added = $children($v, $round, 'أضيف بعدها');
        $elsewhere = $children($this->row('strategic_plan_versions', ['plan_id' => (string) Str::uuid(), 'version' => 1] + $dates), (string) Str::uuid(), 'خطة أخرى');

        $this->import($file, $with);

        foreach ($was as $table => $id) $this->assertDatabaseHas($table, ['id' => $id]);
        foreach ($added as $table => $id) $this->assertDatabaseMissing($table, ['id' => $id]);
        foreach ($elsewhere as $table => $id) $this->assertDatabaseHas($table, ['id' => $id]);
    }

    // ── إشعارُ التنبيه يتبع تنبيهَه ──

    /** رقمُ التنبيه يولّده كلُّ خادمٍ لنفسه: إشعارٌ يشير إلى رقمٍ صار لغيره يُقرّ بتنبيهٍ آخر */
    public function test_اشعار_التنبيه_يتبع_تنبيهه_حين_يتغير_رقمه(): void
    {
        $alert = fn (int $id, string $key) => DB::table('alert_instances')->insert(['id' => $id, 'dedup_key' => $key, 'title' => $key, 'first_at' => now(), 'last_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $bell = fn (int $of) => $this->row('notifications_hub', ['user_id' => $this->owner->id, 'kind' => 'alert', 'text' => "ت{$of}", 'alert_id' => $of]);
        $alert(5, 'k');
        $alert(7, 'm');
        for ($i = 0; $i < 9; $i++) hub_audit('أثر', null, null, "س{$i}", []);
        $audit = (array) DB::table('audits')->orderByDesc('id')->first();
        $file = $this->backup();
        DB::table('alert_instances')->delete();
        $alert(7, 'k');   // نفسُ التنبيه برقمٍ آخر: يعود إلى ٥
        $alert(5, 'z');   // وليس في النسخة: يأخذ رقماً جديداً
        // وتنبيهٌ لم يتغيّر رقمُه، ورقمُه رقمُ قيدِ تدقيقٍ يتغيّر: لا يتبعه
        $alert((int) $audit['id'], 'n');
        DB::table('audits')->where('id', $audit['id'])->update(['created_at' => '2020-01-01 00:00:00', 'hash' => str_repeat('a', 64)]);
        [$k, $z, $n] = [$bell(7), $bell(5), $bell((int) $audit['id'])];

        $this->import($file);

        $of = fn (string $n) => DB::table('alert_instances')->where('id', DB::table('notifications_hub')->where('id', $n)->value('alert_id'))->value('dedup_key');
        $this->assertSame('k', $of($k));
        $this->assertSame('z', $of($z));
        $this->assertSame('n', $of($n));
        $this->assertSame(4, DB::table('alert_instances')->count());
    }
}
