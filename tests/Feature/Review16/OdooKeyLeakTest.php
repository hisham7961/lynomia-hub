<?php

namespace Tests\Feature\Review16;

use App\Support\Ops\Odoo;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\OdooFailure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** مراجعةُ «اتصالات أودو»: المفتاح. كلُّ اختبارٍ هنا عيبٌ يسقط به. */
class OdooKeyLeakTest extends TestCase
{
    use FakesOdooServer;

    /** أربعون خانةً ستّ عشريّة: شكلُ كلِّ مفتاحٍ يولّده أودو */
    private const KEY = 'bada55c0ffeeabcdefabcdefabcdefabcdefabcd';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->bootOdooServer();
    }

    /** `Redactor` في Premier يطمس كلَّ 32 خانةً ستّ عشريّة فأكثر، ولم يُنقل ذلك. و`Redactor` هنا يعرف `sk-` و`Bearer` وحدَهما */
    #[DataProvider('protocols')]
    public function test_خادمٌ_يردّد_المفتاحَ_في_رسالة_رفضه_يُكتب_المفتاحُ_في_سجلّ_الاستيراد_ويظهر_في_الشاشة(?string $protocol): void
    {
        $c = $this->odooHost('a.example.com');
        $c->forceFill(['key_cipher' => self::KEY, 'protocol' => $protocol])->save();
        $this->odooKey = self::KEY;
        $this->openOdoo($c);
        $this->odooDeny['a.example.com|sale.order'] = "Invalid apikey '" . self::KEY . "'";
        MirrorSync::run($c->fresh(), 10);

        $kept = json_encode([DB::table('odoo_sync_runs')->get(), DB::table('odoo_sync_cursors')->get(), DB::table('odoo_connections')->get()], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::KEY, $kept);
        $this->assertStringNotContainsString(self::KEY, $this->actingAs($this->owner)->get(route('integrations.odoo'))->assertOk()->getContent());
    }

    public static function protocols(): array
    {
        return ['JSON-RPC' => [null], 'JSON-2' => [Odoo::JSON2]];
    }

    /** `$` في النمط يقبل سطراً جديداً في الآخر (بابُه `hub:set` وحدَه، فالشاشاتُ تقصّ الفراغ): يُقال «خطأٌ داخليّ» بدل السبب، والمفتاحُ في نصّ الاستثناء. و`error_events` يطمسه (`Bearer`) */
    public function test_مفتاحٌ_آخرُه_سطرٌ_جديد_يصل_رسالةَ_الخطأ_كاملاً(): void
    {
        $c = $this->odooHost('a.example.com');
        $c->forceFill(['key_cipher' => self::KEY . "\n", 'protocol' => Odoo::JSON2])->save();
        Http::swap(new \Illuminate\Http\Client\Factory());
        try {
            Odoo::for($c->fresh())->login();
            $this->fail('عُدّ دخولاً');
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $this->assertInstanceOf(OdooFailure::class, $e);
        }
    }

    /** أقدمُ من الفرع. ومفتاحُ أودو لا يعمل على خادمٍ آخر، فلا نفعَ في إرساله إليه. والإذنُ والمسحُ يلزمهما تأكيدُ الهوية، وهذا لا يلزمه */
    public function test_تبديلُ_الخادم_بمفتاحٍ_فارغٍ_يرسل_مفتاحَ_القديم_إلى_الخادم_الجديد(): void
    {
        $c = $this->odooHost('a.example.com');
        $c->forceFill(['key_cipher' => self::KEY])->save();
        $this->actingAs($this->owner);
        $this->put(route('integrations.odoo.update', $c->id), ['name' => $c->name, 'url' => 'https://elsewhere.example.net', 'db' => $c->db, 'username' => $c->username, 'key' => '']);
        $this->post(route('integrations.odoo.test', $c->id));

        $sent = Http::recorded(fn ($q) => str_contains($q->url(), 'elsewhere.example.net') && str_contains($q->body() . json_encode($q->headers()), self::KEY));
        $this->assertCount(0, $sent, 'وصل المفتاحُ المخزون إلى خادمٍ لم يُكتب له');
    }
}
