<?php

namespace Tests\Feature\Fabric;

use App\Models\Fabric\FabricRecord;
use App\Support\Fabric\Datasets\Datasets;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * **الحقيقةُ يكتبها إدخالُها وحفظُها وحدهما.** في الأصل مشغّلاتٌ في القاعدة تمنع غيرَهما، وليست متاحةً هنا: فالمنعُ في
 * النموذج، وفي هذا الاختبار الذي يقرأ الكودَ كلَّه، وفي حارس الاستعلامات (`MirrorReadsKeepTheirCompany`) في كلِّ اختبار.
 */
class FabricWritesTest extends TestCase
{
    use FabricWorld;

    /** من يكتب جداولَ الحقائق، ولماذا */
    private const WRITERS = [
        'Support/Fabric/Intake/Tables.php' => 'الإدخال',
        'Support/Fabric/Keep/' => 'ما انتهت مدّتُه ومن نُسي',
        'Console/Commands/HubImportJson.php' => 'الاستعادةُ من نسخة، بأسماء الجداول من قائمتها',
    ];

    private const WRITING = '->\s*(insert|insertOrIgnore|insertGetId|insertUsing|update|updateOrInsert|upsert|delete|truncate|increment|decrement|incrementEach|decrementEach)\s*\(';

    public function test_a_record_is_read_through_its_model_and_never_written(): void
    {
        $this->travelTo('2026-03-10 09:00:00');
        $this->openTheFabric();
        $this->takeIn($this->shop, 'orders', $this->order());
        $record = FabricRecord::query()->where('company_id', $this->ours->id)->sole();
        $this->assertSame(['12.5', false, 1], [$record->body['total'], $record->is_gone, $record->revision]);
        $before = DB::table('fabric_records')->get()->all();
        $its = (array) $before[0];
        $new = fn (): FabricRecord => (new FabricRecord)->forceFill(['id' => 999_999, 'revision' => 9, 'live_key' => null] + $its);

        $wrong = [
            'save' => fn () => $record->forceFill(['read_by' => 'x'])->save(),
            'saveQuietly' => fn () => $record->forceFill(['read_by' => 'x'])->saveQuietly(),
            'new' => fn () => $new()->save(),
            'new quietly' => fn () => $new()->saveQuietly(),
            'delete' => fn () => $record->delete(),
            'deleteQuietly' => fn () => $record->deleteQuietly(),
            'destroy' => fn () => FabricRecord::destroy([$record->id]),
            'update' => fn () => FabricRecord::query()->whereKey($record->id)->update(['read_by' => 'x']),
            'bulk delete' => fn () => FabricRecord::query()->whereKey($record->id)->delete(),
            'upsert' => fn () => FabricRecord::query()->upsert([$its], ['id'], ['read_by']),
            'insert' => fn () => FabricRecord::query()->insert($its),
            'insertOrIgnore' => fn () => FabricRecord::query()->insertOrIgnore($its),
            'increment' => fn () => FabricRecord::query()->increment('version'),
            'truncate' => fn () => FabricRecord::query()->truncate(),
        ];
        foreach ($wrong as $how => $do) {
            try {
                $do();
                $this->fail("كُتب السجلُّ بـ{$how}");
            } catch (LogicException) {
            }
        }
        $this->assertEquals($before, DB::table('fabric_records')->get()->all());
    }

    public function test_nobody_else_in_the_code_writes_a_fact(): void
    {
        $this->assertSame([], $this->writers(app_path()), 'كاتبٌ لحقائق المصادر من غير إدخالها وحفظها');
        $this->assertSame([], $this->writers(base_path('routes')));

        // والفاحصُ يمسك ما كُتب ليمسكه
        foreach (["DB::table('fabric_orders')->where('id', 1)\n  ->update(['total' => 1]);", 'DB::table($set->table())->delete();', "FactScope::query('orders', \$u)->update(['total' => 0]);", 'DB::statement("update fabric_records set body = null");'] as $code) $this->assertTrue($this->writes("<?php\n{$code}"), $code);
        foreach (["DB::table('fabric_orders')->where('id', 1)->get(); DB::table('tasks')->update([]);", "DB::table('fabric_links')->update([]);", "// DB::table('fabric_orders')->delete();"] as $code) $this->assertFalse($this->writes("<?php\n{$code}"), $code);
    }

    /** وما رُبط وما قُرّر فيه يكتبه الربطُ وحدَه: بدوره وبسجلّ قراره */
    public function test_nobody_else_in_the_code_writes_a_link(): void
    {
        $found = [];
        foreach (['app' => app_path(), 'routes' => base_path('routes')] as $in => $path) foreach ($this->files($path) as $file => $code) {
            $file = $in . substr($file, strlen($path));
            if (str_starts_with($file, 'app/Support/Fabric/Identity/') || $file === 'app/Console/Commands/HubImportJson.php') continue;
            if ($this->writes($code, 'fabric_entit(ies|y_links|y_changes)\b', '\bFabricEntity(Link|Change)?::')) $found[] = $file;
        }
        $this->assertSame([], $found);
        $this->assertTrue($this->writes('<?php FabricEntityLink::query()->whereKey(1)->update(["state" => "linked"]);', 'fabric_entit(ies|y_links|y_changes)\b', '\bFabricEntity(Link|Change)?::'));
    }

    /** وفي كلِّ اختبارٍ: استعلامٌ على الحقائق بلا شركةٍ في شرطه يُسقطه، وكتابةٌ من غير بابها */
    public function test_a_question_without_a_company_and_a_write_beside_the_intake_are_caught_as_they_run(): void
    {
        $this->openTheFabric();
        if (! class_exists('App\\Support\\Fabric\\Trial\\Careless')) {
            eval('namespace App\\Support\\Fabric\\Trial; use Illuminate\\Support\\Facades\\DB; final class Careless {
                static function all() { DB::table("fabric_orders")->get(["company_id", "total"]); }
                static function put($c) { DB::table("fabric_orders")->where("company_id", $c)->update(["total" => 0]); }
                static function good($c) { DB::table("fabric_orders")->where("company_id", $c)->get(); DB::table("fabric_turns")->get(); }
            }');
        }
        $caught = Closure::bind(function (): array {
            $was = $this->mirrorReads;
            $this->mirrorReads = [];

            return $was;
        }, $this, TestCase::class);
        $careless = 'App\\Support\\Fabric\\Trial\\Careless';
        $careless::good((string) $this->ours->id);
        $this->assertSame([], $caught());
        $careless::all();
        $this->assertCount(1, $caught());
        $careless::put((string) $this->ours->id);
        $this->assertCount(1, $caught());
    }

    /** الحقائقُ لا تتصل بأحد: المخرجُ الوحيدُ بابُ الموصلات */
    public function test_the_facts_call_nobody(): void
    {
        foreach ($this->files(app_path('Support/Fabric')) as $path => $code) $this->assertDoesNotMatchRegularExpression('/\bHttp::|\bcurl_|\bGuzzleHttp\b|\bfsockopen\b|\bstream_socket_client\b/', $code, $path);
    }

    /** @return list<string> */
    private function writers(string $in): array
    {
        $found = [];
        foreach ($this->files($in) as $path => $code) {
            $path = substr($path, strlen($in) + 1);
            foreach (array_keys(self::WRITERS) as $may) if (str_starts_with($path, $may)) continue 2;
            if ($this->writes($code)) $found[] = $path;
        }

        return $found;
    }

    /** أمرٌ واحدٌ يسمّي جدولَ حقائقَ ويكتب */
    private function writes(string $code, ?string $names = null, ?string $doors = null): bool
    {
        $names ??= 'fabric_(records|' . implode('|', array_merge(...array_values(array_map(static fn ($set): array => [$set->key, ...array_keys($set->children)], Datasets::all())))) . ')\b';
        $doors ??= '->table\(\)|\bFactScope::(query|forCompany)|\bFabricRecord::';
        $code = implode('', array_map(static fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t, token_get_all($code)));
        foreach (explode(';', $code) as $statement) {
            if (preg_match("/\\b(insert\\s+into|update|delete\\s+from|truncate)\\s+[`\"]?{$names}/i", $statement)) return true;
            if (preg_match('/' . self::WRITING . '/', $statement) && preg_match("/['\"]{$names}|{$doors}/", $statement)) return true;
        }

        return false;
    }

    /** @return array<string, string> */
    private function files(string $in): array
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($in, \FilesystemIterator::SKIP_DOTS)) as $file) if ($file->getExtension() === 'php') $found[(string) $file] = (string) file_get_contents((string) $file);
        ksort($found);

        return $found;
    }
}
