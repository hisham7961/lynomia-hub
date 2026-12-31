<?php

namespace Tests\Feature;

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

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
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
        return [
            'inbound_hooks' => [$this->row('inbound_hooks', ['name' => 'رابط المتجر', 'token' => Str::random(40), 'enabled' => 1, 'created_by' => $this->owner->id]), 'enabled', 1, 0, 'رابط المتجر'],
            'webhooks' => [$this->row('webhooks', ['name' => 'مستودعٌ خارجي', 'url' => 'https://example.com/h', 'secret' => 's', 'events' => '*', 'active' => 1]), 'active', 1, 0, 'مستودعٌ خارجي'],
            'flows' => [$this->row('flows', ['name' => 'مسارُ الترحيب', 'module' => 'clients', 'event' => 'created', 'actions' => '[]', 'enabled' => 1]), 'enabled', 1, 0, 'مسارُ الترحيب'],
            'odoo_connections' => [$this->row('odoo_connections', ['name' => 'أودو المصنع', 'url' => 'https://example.com', 'db' => 'd', 'username' => 'u', 'active' => 1]), 'active', 1, 0, 'أودو المصنع'],
            'ai_providers' => [$this->row('ai_providers', ['catalog_key' => 'openai', 'label' => 'مزوّدُ التجربة', 'credential_name' => 'c1', 'enabled' => 1]), 'enabled', 1, 0, 'مزوّدُ التجربة'],
            'endpoint_devices' => [$this->row('endpoint_devices', ['device_uuid' => (string) Str::uuid(), 'hostname' => 'LAP-77', 'os' => 'windows', 'status' => 'active']), 'status', 'active', 'locked', 'LAP-77'],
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

    /** عضويّةٌ في عميلٍ أُوقفت: ما على الخادم الآن هو الصحيح */
    public function test_العضوية_كما_هي_الآن(): void
    {
        $m = $this->row('client_memberships', ['client_id' => (string) Str::uuid(), 'user_id' => $this->employee->id, 'role' => 'viewer', 'status' => 'active']);
        $file = $this->backup();
        DB::table('client_memberships')->where('id', $m)->update(['status' => 'suspended']);

        $this->import($file);

        $this->assertSame('suspended', DB::table('client_memberships')->where('id', $m)->value('status'));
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
}
