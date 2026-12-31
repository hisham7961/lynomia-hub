<?php

namespace Tests\Feature\Sources;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\OdooPrivateRoute;
use App\Models\Setting;
use App\Support\Ops\Odoo;
use App\Support\Platform\Settings;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\ConnectionData;
use App\Support\Sources\Odoo\ConnectionPurge;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\KeyLife;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\PrivateRoute;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/**
 * اتصالاتُ أودو في النسخة الاحتياطية وملفّ الإعدادات: ما يعود يعود لخادمٍ واحد، ولا يبقى شيءٌ معلَّقاً بما لا وجودَ له.
 */
class OdooRestoreTest extends TestCase
{
    use FakesOdooServer;

    private const HERE = ['odoo.url' => 'https://main.example.com', 'odoo.db' => 'd', 'odoo.user' => 'r@example.test', 'odoo.key' => 'k'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->bootOdooServer();
        File::deleteDirectory(storage_path('app/backups'));
        $this->odooHost('main.example.com')->forceDelete();
        $this->settings(self::HERE);
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/backups'));
        parent::tearDown();
    }

    /** ما في الإعدادات من `odoo.*` هو هذا وحدَه، كما كُتب من قبل بلا حُكمٍ عليه @param array<string, string> $all */
    private function settings(array $all): void
    {
        DB::table('settings')->where('key', 'like', 'odoo.%')->delete();
        foreach ($all as $k => $v) Setting::query()->create(['key' => $k, 'value' => $v]);
        Cache::flush();
    }

    /** @return array<string, string> ما يقرؤه العميلُ الآن */
    private function now(): array
    {
        $o = Odoo::for(null);

        return ['odoo.url' => $o->host(), 'odoo.db' => $o->database(), 'odoo.user' => $o->account(), 'odoo.key' => (string) setting('odoo.key', '')];
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);

        return (glob(storage_path('app/backups') . '/hub-*.json') ?: [''])[0];
    }

    /* ───────────── ملفُّ الإعدادات ───────────── */

    /** @param array<string, string> $settings @return array<string, string> ما رُدّ، بسببه */
    private function read(array $settings): array
    {
        $this->post(route('settings.import'), ['file' => UploadedFile::fake()->createWithContent('s.json', json_encode(['settings' => $settings]))])->assertRedirect();

        return array_column(session('hub.settings.import')['bad'], 'why', 'key');
    }

    /** رابطٌ رُدّ وقاعدةٌ كُتبت يصيران خادمَ اليوم بقاعدةِ خادمٍ آخر: تُكتب معاً أو لا يُكتب منها شيء، ويُقال السبب */
    public function test_ملفُّ_الإعدادات_يكتب_بياناتِ_أودو_معاً_أو_لا_يكتب_منها_شيئاً(): void
    {
        $other = ['odoo.url' => 'https://main.example.com', 'odoo.db' => 'db2', 'odoo.user' => 'r2@example.test'];
        foreach ([
            'رابطٌ مرفوض' => [['odoo.url' => 'http://old.example.com'] + $other, 'ورُدّ منها odoo.url'],
            'بلا القاعدة' => [array_diff_key($other, ['odoo.db' => 1]), 'وليس في الملفّ odoo.db'],
            'القاعدةُ وحدَها' => [['odoo.db' => 'db2'], 'وليس في الملفّ odoo.url، odoo.user'],
            'ومعها مفتاحٌ لا يُستورد' => [$other + ['odoo.key' => 'k2'], 'ورُدّ منها odoo.key'],
        ] as $name => [$file, $why]) {
            $bad = $this->read($file + ['app.name' => $name]);
            $this->assertEqualsCanonicalizing(array_keys(array_diff_assoc($file, self::HERE)), array_keys($bad), $name);
            $this->assertStringContainsString('تُكتب معاً أو لا يُكتب منها شيء، ' . $why, implode(' | ', $bad), $name);
            $this->get(route('settings.edit'))->assertOk()->assertSee('تُكتب معاً أو لا يُكتب منها شيء');
            $this->post(route('settings.import.apply'))->assertSessionHas('ok');
            $this->assertSame([self::HERE, $name], [$this->now(), setting('app.name')], $name);
        }

        // وكاملةً تُكتب. وعلى خادمٍ بلا اتصالٍ لا شيءَ تختلط به
        $this->assertSame([], $this->read($other));
        $this->post(route('settings.import.apply'))->assertSessionHas('ok');
        $this->assertSame($other + self::HERE, $this->now());
        $this->settings([]);
        $this->assertSame([], $this->read(['odoo.db' => 'db3']));
        $this->post(route('settings.import.apply'))->assertSessionHas('ok');
        $this->assertSame('db3', $this->now()['odoo.db']);
    }

    /** بين قراءة الملفّ وتأكيده تبدّل الخادمُ هنا، أو تبدّل جوابُ DNS ساعةَ الكتابة: لا يُكتب شيءٌ منها، ويُكتب ما سواها */
    public function test_ما_تبدّل_بين_قراءة_الملف_وتطبيقه_لا_يخلط_خادمين(): void
    {
        $file = ['odoo.url' => 'https://main.example.com', 'odoo.db' => 'db2', 'odoo.user' => 'r@example.test'];
        $this->assertSame([], $this->read($file + ['app.name' => 'منشأة ١']));
        $this->settings($there = ['odoo.url' => 'https://b.example.com', 'odoo.db' => 'b', 'odoo.user' => 'b@example.test', 'odoo.key' => 'kb']);
        $this->app->instance('hub.dns', fn (string $h) => $h === 'main.example.com' ? [] : ['93.184.216.34']);
        $this->post(route('settings.import.apply'))->assertSessionHas('warn', fn (string $v) => str_contains($v, 'odoo.db — ') && str_contains($v, 'تعذّر تحليل'));
        $this->assertSame([$there, 'منشأة ١'], [$this->now(), setting('app.name')]);

        // حُكم عليه فقُبل، ثم رُدّ وهو يُكتب
        $this->settings([]);
        [$asked, $most] = [0, PHP_INT_MAX];
        $this->app->instance('hub.dns', function () use (&$asked, &$most) { return ++$asked > $most ? [] : ['93.184.216.34']; });
        $this->assertSame([], $this->read($file + ['app.name' => 'منشأة ٢']));
        $most = 2 * $asked;
        $this->post(route('settings.import.apply'))->assertSessionHas('warn', fn (string $v) => str_contains($v, 'odoo.user — رُدّ رابطُ أودو'));
        $this->assertSame([['', '', '', ''], 'منشأة ٢'], [array_values($this->now()), setting('app.name')]);

        // ومن شاشة الإعدادات كذلك
        $this->settings($there);
        [$asked, $most] = [0, PHP_INT_MAX];
        $form = ['odoo_url' => 'https://main.example.com', 'odoo_db' => 'db2', 'odoo_user' => 'r@example.test', 'odoo_key' => 'k2', 'app_name' => 'منشأة ٣'];
        $this->post(route('settings.preview'), $form)->assertSessionMissing('warn');
        $most = 2 * $asked;
        $this->post(route('settings.update'), $form)->assertSessionHasErrors(['odoo_url', 'odoo_db', 'odoo_user', 'odoo_key']);
        $this->assertSame([$there, 'منشأة ٣'], [$this->now(), setting('app.name')]);
    }

    /* ───────────── النسخةُ وإعداداتُها ───────────── */

    /** نسخةٌ من خادمٍ لا مفتاحَ فيه: رابطُها لا يُكمَل بمفتاح هذا الخادم، فلا يُرسل إليه */
    public function test_نسخةٌ_غاب_عنها_بعضُ_بيانات_أودو_لا_تُكمَل_ببيانات_خادمٍ_آخر(): void
    {
        $this->settings($old = ['odoo.url' => 'https://old.example.com', 'odoo.db' => 'old', 'odoo.user' => 'old@example.test']);
        $file = $this->backup();
        $this->settings(self::HERE);
        $this->artisan('hub:import', ['file' => $file])->assertSuccessful();
        $this->assertSame($old + ['odoo.key' => ''], $this->now());
        $this->assertFalse(Odoo::configured());

        // ونسخةٌ لا تذكر أودو أصلاً لا تمسّ ما هنا
        $this->settings([]);
        File::deleteDirectory(storage_path('app/backups'));
        $file = $this->backup();
        $this->settings(self::HERE);
        $this->artisan('hub:import', ['file' => $file])->assertSuccessful();
        $this->assertSame(self::HERE, $this->now());
    }

    /** وما خالف منها صيغةَ الكتالوج يُسقط أربعتَها ويُقال، ويُستعاد ما سواها */
    public function test_قيمةٌ_مردودةٌ_من_بيانات_أودو_في_النسخة_تردّها_كلَّها(): void
    {
        $this->settings(['odoo.url' => 'https://old.example.com', 'odoo.db' => 'old db', 'odoo.user' => 'old@example.test', 'odoo.key' => 'old']);
        $this->hubSetting('app.name', 'من النسخة');
        $file = $this->backup();
        $this->settings(self::HERE);
        $this->hubSetting('app.name', 'بعد النسخة');
        $groups = Settings::catalog();
        foreach ($groups as $g => $items) if (isset($items['odoo.db'])) $groups[$g]['odoo.db']['validation'] = ['re' => '/^\S+$/D', 'msg' => 'بلا مسافات'];
        config(['hub_settings.groups' => $groups]);
        $this->artisan('hub:import', ['file' => $file])->expectsOutputToContain('لم يُكتب شيءٌ من بيانات الاتصال الافتراضي بأودو: اسم قاعدة بيانات أودو — بلا مسافات')->assertSuccessful();
        $this->assertSame([self::HERE, 'من النسخة'], [$this->now(), setting('app.name')]);
    }

    /* ───────────── النسخةُ وصفوفُ الاتصالات ───────────── */

    private function restore(string $file, bool $truncate = false): PendingCommand
    {
        return $this->artisan('hub:import', ['file' => $file] + ($truncate ? ['--truncate' => true] : []));
    }

    /** بعد أيِّ استعادة: لا صفَّ مستوردٌ لاتصالٍ أو شركةٍ لا وجودَ لهما، ولا ربطَ بشركةٍ لا وجودَ لها */
    private function assertNothingHangs(): void
    {
        foreach (array_keys(ConnectionData::TABLES) as $t) {
            $this->assertSame(0, DB::table($t)->whereNotIn('connection_id', DB::table('odoo_connections')->select('id'))->count(), "{$t}: اتصالٌ لا وجودَ له");
            if (Schema::hasColumn($t, 'odoo_company_id')) $this->assertSame(0, DB::table($t)->whereNotNull('odoo_company_id')->whereNotIn('odoo_company_id', DB::table('odoo_companies')->select('id'))->count(), "{$t}: شركةٌ لا وجودَ لها");
        }
        $this->assertSame(0, DB::table('odoo_companies')->whereNotNull('company_id')->whereNotIn('company_id', DB::table('companies')->select('id'))->count(), 'ربطٌ بشركةٍ لا وجودَ لها');
    }

    /** الافتراضيُّ مُتبنّى ومربوطٌ وفيه أمران */
    private function imported(): Company
    {
        $hub = $this->openOdoo(DefaultConnection::adopt());
        $this->odooOrder('main.example.com', 1, '2026-03-01 10:00:00', '10.125');
        $this->odooOrder('main.example.com', 2, '2026-03-02 10:00:00', '20.250');
        $this->assertSame('done', MirrorSync::run(OdooConnection::adopted(), 60)['status']);

        return $hub;
    }

    /** ما يُقرأ لشركةٍ من أوامر مصدرها القائمة */
    private function orders(Company $hub): int
    {
        return DB::table('odoo_sales_orders')->whereIn('odoo_company_id', MirrorScope::linkedIds((string) $hub->id))->whereNull('removed_at')->count();
    }

    /** بين النسخة واستعادتها مُسح ما استُورد، ثم اكتُشف من جديد ورُبطت شركةٌ أخرى */
    public function test_صفُّ_الافتراضي_يتنحّى_لصفّ_النسخة_وينتقل_إليه_ما_رُبط_بعدها(): void
    {
        foreach ([false, true] as $truncate) {
            DB::table('odoo_companies')->delete();
            DB::table('odoo_connections')->delete();
            foreach (array_keys(ConnectionData::TABLES) as $t) DB::table($t)->delete();
            File::deleteDirectory(storage_path('app/backups'));
            unset($this->odoo['main.example.com']['res.company'][2]);
            $hub = $this->imported();
            $its = OdooConnection::adopted()->id;
            $row = OdooCompany::query()->where('company_id', $hub->id)->sole()->id;
            $file = $this->backup();

            $this->assertSame('done', ConnectionPurge::order(OdooConnection::adopted()));
            $mine = OdooConnection::adopted()->id;
            $this->odooPut('main.example.com', 'res.company', 2, ['name' => 'فرعُ دبي', 'currency_id' => [9, 'AED']]);
            $late = $this->openOdoo(OdooConnection::adopted(), 2);
            $this->openOdoo(OdooConnection::adopted(), 1, $late);
            $this->assertSame('done', MirrorSync::run(OdooConnection::adopted(), 60)['status']);
            $this->assertNotSame($its, $mine);

            $this->restore($file, $truncate)->expectsOutputToContain('يُعاد استيرادُ «الاتصال الافتراضي» من أوّله')->assertSuccessful();
            $this->assertNothingHangs();
            $back = OdooConnection::adopted();
            $this->assertSame([$its, null, null, null, true], [$back->id, $back->purge_at, $back->purged_at, $back->purged_companies, $back->active]);
            $this->assertNull(OdooConnection::withTrashed()->find($mine));
            $this->assertSame([$row], MirrorScope::linkedIds((string) $hub->id), 'لم يعد ربطُ النسخة');
            // شركةٌ رُبطت بعد النسخة: انتقلت بربطها، إلا أن تُفرَّغ شركتُها هنا
            $dubai = OdooCompany::query()->where('odoo_id', 2)->sole();
            $this->assertSame([$its, $truncate ? null : $late->id], [$dubai->connection_id, $dubai->company_id]);

            $this->assertSame('done', MirrorSync::run($back, 60)['status']);
            $this->assertSame(2, $this->orders($hub));
        }
    }

    /** والاتصالُ نفسُه بخادمٍ آخر الآن، أو قُطع مسحُه: ما هنا منه ليس ما يعود إليه */
    public function test_ما_استُورد_من_خادمٍ_آخر_أو_قُطع_مسحُه_يُستورد_من_أوّله(): void
    {
        $hub = $this->imported();
        $x = $this->odooHost('x.example.com');
        $there = $this->openOdoo($x);
        foreach ([1, 2, 3] as $i) $this->odooOrder('x.example.com', $i, '2026-03-0' . $i . ' 10:00:00', '5');
        $this->assertSame('done', MirrorSync::run($x, 60)['status']);
        $file = $this->backup();

        // خادمٌ أضافه المالك: مُسح نصفُه
        $this->assertSame('partial', ConnectionPurge::order($x, 0));
        DB::table('odoo_sales_orders')->where('connection_id', $x->id)->where('odoo_id', 1)->delete();
        // واتصالُ الإعدادات: صار إلى غيره
        $this->odooHost('two.example.com', [1 => ['أخرى', 'KWD'], 9 => ['تاسعة', 'KWD']])->forceDelete();
        foreach (range(1, 5) as $i) $this->odooOrder('two.example.com', $i, '2026-03-0' . $i . ' 10:00:00', '7');
        Settings::batch('test', function () {
            foreach (['odoo.url' => 'https://two.example.com', 'odoo.key' => 'k'] as $k => $v) Settings::put($k, $v, 'test');
        }, ['writes' => ['odoo.key']]);
        $this->openOdoo(OdooConnection::adopted(), 9, $hub);
        $this->openOdoo(OdooConnection::adopted(), 1, $hub);
        $this->assertSame('done', MirrorSync::run(OdooConnection::adopted(), 60)['status']);
        $this->assertSame(5, $this->orders($hub));

        $this->restore($file)->expectsOutputToContain('يُعاد استيرادُ «حساب x.example.com» من أوّله')->assertSuccessful();
        $this->assertNothingHangs();
        $this->assertSame([0, 0], [$this->orders($hub), $this->orders($there)], 'بقيت أرقامُ خادمٍ على اتصالٍ عاد إلى غيره، أو نصفُ أرقامٍ تبدو كاملة');
        $this->assertSame(0, DB::table('odoo_companies')->where('odoo_id', 9)->count(), 'بقيت شركةُ الخادم الآخر');
        foreach ([OdooConnection::adopted(), $x->fresh()] as $c) $this->assertSame('done', MirrorSync::run($c, 60)['status']);
        $this->assertSame([2, 3], [$this->orders($hub), $this->orders($there)]);
    }

    /** ولم يتبدّل شيءٌ سوى الربط: يعود الربطُ، ولا يُمحى رقمٌ ولا يُسأل عنه أودو من جديد */
    public function test_استعادةٌ_على_الخادم_نفسِه_تُبقي_ما_استُورد(): void
    {
        $hub = $this->imported();
        $file = $this->backup();
        $rows = DB::table('odoo_sales_orders')->orderBy('id')->pluck('id')->all();
        $cursors = DB::table('odoo_sync_cursors')->count();
        // الشركةُ نفسُها بمعرّفٍ آخر هنا، كما تكون بعد استعادتين
        $was = OdooCompany::query()->where('company_id', $hub->id)->sole();
        foreach (array_keys(ConnectionData::TABLES) as $t) if (Schema::hasColumn($t, 'odoo_company_id')) DB::table($t)->where('odoo_company_id', $was->id)->update(['odoo_company_id' => '00000000-0000-7000-8000-000000000001']);
        DB::table('odoo_companies')->where('id', $was->id)->update(['id' => '00000000-0000-7000-8000-000000000001', 'company_id' => null]);

        $this->restore($file)->doesntExpectOutputToContain('من أوّله')->assertSuccessful();
        $this->assertNothingHangs();
        $this->assertSame([$was->id], MirrorScope::linkedIds((string) $hub->id));
        $this->assertSame([$rows, $cursors, 2], [DB::table('odoo_sales_orders')->orderBy('id')->pluck('id')->all(), DB::table('odoo_sync_cursors')->count(), $this->orders($hub)]);
    }

    /** نسخةٌ من بعد المسح على خادمٍ عاد إلى ما قبله: صفّان يتبادلان الوسمَ في دفعةٍ واحدة */
    public function test_نسخةٌ_بعد_المسح_على_خادمٍ_عاد_إلى_ما_قبله(): void
    {
        $hub = $this->imported();
        $before = $this->backup();
        $first = OdooConnection::adopted()->id;
        $this->assertSame('done', ConnectionPurge::order(OdooConnection::adopted()));
        $this->openOdoo(OdooConnection::adopted(), 1, $hub);
        $second = OdooConnection::adopted()->id;
        rename($before, $before = storage_path('app/before.json'));
        $after = $this->backup();

        try {
            foreach ([[$before, $first], [$after, $second], [$before, $first]] as [$file, $id]) {
                $this->restore($file)->assertSuccessful();
                $this->assertNothingHangs();
                $this->assertSame([$id, $first === $id], [OdooConnection::adopted()->id, OdooConnection::withTrashed()->find($first)->purged_at === null]);
                $this->assertCount(1, MirrorScope::linkedIds((string) $hub->id));
                $this->assertSame('done', MirrorSync::run(OdooConnection::adopted(), 60)['status']);
                $this->assertSame(2, $this->orders($hub));
            }
        } finally {
            File::delete($before);
        }
    }

    /** نسخةٌ أُخذت قبل هذه الأعمدة لا تذكرها: ما مُسح بعدها يعود حيّاً لا نصفَ ممسوح، وما لم يتبدّل تبقى تفاصيلُه */
    public function test_نسخةٌ_أقدمُ_من_تفاصيل_الاتصال_لا_تُبقي_أثرَ_المسح(): void
    {
        $x = $this->odooHost('x.example.com');
        $this->openOdoo($x);
        $y = $this->odooHost('y.example.com');
        $db = json_decode((string) file_get_contents($this->backup()), true);
        foreach ($db['_tables']['odoo_connections'] as &$r) {
            $r = array_diff_key($r, array_flip(['protocol', 'page_size', 'timeout_seconds', 'key_ends_on', 'health', 'failed_at', 'failed_kind', 'failed_why', 'rights', 'rights_found', 'rights_at', 'purge_at', 'purged_at', 'purged_companies', 'adopted_from']));
        }
        unset($r);
        file_put_contents($file = storage_path('app/backups/old.json'), json_encode($db));
        $y->update(['page_size' => 500, 'key_ends_on' => '2027-05-01']);
        $this->assertSame('done', ConnectionPurge::order($x));

        $this->restore($file)->assertSuccessful();
        $x = OdooConnection::query()->findOrFail($x->id);
        $this->assertSame([null, null, null, true, 'k'], [$x->purge_at, $x->purged_at, $x->purged_companies, $x->active, $x->key_cipher]);
        $this->assertSame([500, '2027-05-01'], [$y->fresh()->page_size, $y->fresh()->key_ends_on->toDateString()]);

        // ومفتاحٌ آخر على الخادم نفسه: تاريخُه ليس تاريخَ العائد
        $y->update(['key_cipher' => 'k2', 'key_ends_on' => '2028-01-01']);
        $this->restore($file)->assertSuccessful();
        $this->assertSame(['k', null], [$y->fresh()->key_cipher, $y->fresh()->key_ends_on]);
    }

    /** ولا صفَّ للافتراضي في النسخة: مفتاحُه العائدُ غيرُ الذي كُتب تاريخُه هنا */
    public function test_تاريخُ_مفتاح_الافتراضي_لا_يبقى_لمفتاحٍ_عاد_من_النسخة(): void
    {
        $file = $this->backup();
        $row = DefaultConnection::adopt();
        $row->update(['key_ends_on' => now()->addDays(5)->toDateString()]);
        $this->assertSame(1, KeyLife::remind());
        $open = fn () => DB::table('alert_instances')->where('dedup_key', 'like', 'odoo.key_ends:%')->where('status', '!=', 'resolved')->count();

        $this->restore($file)->assertSuccessful();
        $this->assertSame([false, 1], [$row->fresh()->key_ends_on === null, $open()], 'المفتاحُ هو نفسُه، وضاع تاريخُه');
        Settings::put('odoo.key', 'k-new', 'test');
        $row->fresh()->update(['key_ends_on' => now()->addDays(5)->toDateString()]);
        $this->restore($file)->assertSuccessful();
        $this->assertSame([null, 0, 'k'], [$row->fresh()->key_ends_on, $open(), setting('odoo.key')]);
    }

    /** استيرادٌ جارٍ قرأ الاتصالَ كما كان: تُنتظر نهايتُه، وإن لم ينتهِ لم يُكتب شيء */
    public function test_الاستعادةُ_لا_تُكتب_مع_استيرادٍ_جارٍ(): void
    {
        $hub = $this->imported();
        $file = $this->backup();
        $hub->update(['name_ar' => 'بعد النسخة']);
        $lock = MirrorSync::lock(OdooConnection::adopted()->id, 5000);
        $this->assertTrue($lock->get());
        Sleep::fake(syncWithCarbon: true);
        $this->restore($file)->expectsOutputToContain('يُنتظر انتهاؤه')->expectsOutputToContain('لم يُكتب شيء')->assertFailed();
        $this->assertSame('بعد النسخة', $hub->fresh()->name_ar);

        // وانتهى أثناء الانتظار. وأثناءها لا يبدأ استيراد، وبعدها يعود
        $busy = null;
        Sleep::whenFakingSleep(fn () => $lock->release());
        DB::listen(function ($q) use (&$busy) {
            if ($busy === null && str_contains($q->sql, 'odoo_companies') && str_contains($q->sql, 'insert')) $busy = MirrorSync::running(OdooConnection::adopted()->id);
        });
        $this->restore($file)->assertSuccessful();
        $this->assertNotSame('بعد النسخة', $hub->fresh()->name_ar);
        $this->assertTrue($busy, 'بدأ استيرادٌ أثناء الاستعادة');
        $this->assertFalse(MirrorSync::running(OdooConnection::adopted()->id));
    }

    /* ───────────── الوجهةُ الخاصة ───────────── */

    private function inside(string $id, string $url, bool $open = true, string $ip = '10.20.30.40'): OdooPrivateRoute
    {
        $this->app->instance('hub.dns', fn (string $h) => [$ip]);
        $r = PrivateRoute::ask($id, $url);
        if ($open) $this->assertNull(PrivateRoute::allow($r, PrivateRoute::seen($r), 'شبكةُ المكتب ' . $ip, null, $this->owner));

        return $r->fresh();
    }

    public function test_إذنُ_الوجهة_الخاصة_لا_تفتحه_نسخة(): void
    {
        $url = 'https://main.example.com';
        $said = 'وجهةُ «الاتصال الافتراضي» الخاصة مغلقةٌ الآن';
        $this->inside('default', $url);
        $file = $this->backup();

        // أغلقه المالكُ بعد النسخة، أو طلبه من جديد، أو هو خادمٌ آخر: يعود مغلقاً بسببه، ولا يُنادى
        foreach ([fn () => PrivateRoute::drop('default'), fn () => $this->inside('default', $url, false), fn () => DB::table('odoo_private_routes')->delete(),
            fn () => $this->inside('default', 'https://main.example.com:8443')] as $change) {
            $change();
            $this->restore($file)->expectsOutputToContain($said)->assertSuccessful();
            $r = OdooPrivateRoute::query()->sole();
            $this->assertSame([null, null, 443, 'default'], [$r->allowed_at, $r->allowed_by, $r->port, $r->connection_id]);
            $this->assertStringContainsString('كان مأذوناً به في نسخةٍ استُعيدت', (string) $r->reason);
            $this->assertSame(PrivateRoute::WAITING, \App\Support\Sources\Odoo\OdooAddress::way('default', $url)['why']);
            $this->get(route('integrations.odoo'))->assertOk()->assertSee('لم يكن مفتوحاً على هذا الخادم قبلها')->assertSee('راجع الوجهة');
        }

        // ومفتوحٌ هنا للوجهة نفسِها: يبقى كما أُذن به هنا، بعناوينه لا بعناوين النسخة
        $mine = $this->inside('default', $url, ip: '10.99.0.7');
        $this->restore($file)->doesntExpectOutputToContain($said)->assertSuccessful();
        $r = OdooPrivateRoute::query()->sole();
        $this->assertSame([$mine->id, ['10.99.0.7'], 'شبكةُ المكتب 10.99.0.7', $this->owner->id], [$r->id, $r->addressList(), $r->reason, $r->allowed_by]);
        $this->assertTrue(\App\Support\Sources\Odoo\OdooAddress::way('default', $url)['ok']);
    }

    /** وما لا تحمله النسخة يبقى ما بقي عنوانُه: اتصالٌ عاد إلى رابطٍ آخر لا يحمل إذناً لغيره */
    public function test_إذنٌ_هنا_يسقط_إن_عاد_اتصالُه_إلى_عنوانٍ_آخر(): void
    {
        $x = $this->odooHost('x.example.com');
        $y = $this->odooHost('y.example.com');
        $file = $this->backup();
        $x->update(['url' => 'https://inside.example.com']);
        $this->inside($x->id, 'https://inside.example.com');
        $this->inside($y->id, 'https://y.example.com');
        $this->restore($file)->expectsOutputToContain('وجهةُ «حساب x.example.com» الخاصة مغلقةٌ الآن')->assertSuccessful();
        $this->assertSame([$y->id], PrivateRoute::all()->whereNotNull('allowed_at')->keys()->all());
        $this->assertNull(PrivateRoute::of($x->id));
    }

    /** وشهادتُه تُلصق من جديد، ويُقال ذلك. وطلبٌ لم يُؤذن به يعود طلباً كما كان */
    public function test_شهادةُ_وجهةٍ_عادت_مغلقة_لا_تبقى_عليها(): void
    {
        $this->inside('default', 'https://main.example.com')->forceFill(['certificate' => 'PEM', 'fingerprint' => str_repeat('a', 64)])->save();
        $file = $this->backup();
        PrivateRoute::drop('default');
        $this->restore($file)->assertSuccessful();
        $r = OdooPrivateRoute::query()->sole();
        $this->assertSame([null, null], [$r->certificate, $r->fingerprint]);
        $this->assertStringContainsString('الصقها من جديد', (string) $r->reason);

        $this->inside('default', 'https://main.example.com', false);
        File::deleteDirectory(storage_path('app/backups'));
        $file = $this->backup();
        $this->restore($file)->doesntExpectOutputToContain('الخاصة مغلقةٌ الآن')->assertSuccessful();
        $this->assertSame([null, null], [OdooPrivateRoute::query()->sole()->allowed_at, OdooPrivateRoute::query()->sole()->reason]);
    }
}
