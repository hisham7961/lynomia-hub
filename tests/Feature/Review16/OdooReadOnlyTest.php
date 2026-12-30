<?php

namespace Tests\Feature\Review16;

use App\Models\OdooConnection;
use App\Support\Ops\Odoo;
use App\Support\Sources\Odoo\MethodAllowlist;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** مراجعةُ «اتصالات أودو»: القراءةُ فقط. كلُّ اختبارٍ هنا عيبٌ يسقط به. */
class OdooReadOnlyTest extends TestCase
{
    /** @var list<string> مساراتُ ما خرج بالمفتاح */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        Http::fake(function ($req) {
            // أودو يقرأ المسارَ وحدَه: ما بعد `?` ليس منه، وما بعد `#` لا يُرسل أصلاً
            if ($req->hasHeader('Authorization')) $this->paths[] = (string) parse_url($req->url(), PHP_URL_PATH);

            return Http::response('{"uid":7}', 200, ['Content-Type' => 'application/json']);
        });
    }

    /** والتعديلُ بابٌ ثانٍ: `OdooAddress::same()` لا ترى ما بعد `?` تبديلاً، فلا يُسأل الحارسُ عنه */
    #[DataProvider('doors')]
    public function test_رابطٌ_فيه_علامةُ_استفهامٍ_يجعل_كلَّ_نداءٍ_بالمفتاح_ينفّذ_طريقةً_كاتبة(bool $byEditing): void
    {
        $this->actingAs($this->owner);
        foreach (['?x=', '#'] as $i => $tail) {
            $clean = 'https://odoo.example.com/json/2/mail.mail/process_email_queue';
            $form = ['name' => 'أودو ' . $i, 'url' => $clean . $tail, 'db' => 'd', 'username' => 'r@example.test', 'key' => 'k', 'protocol' => Odoo::JSON2];
            $this->post(route('integrations.odoo.store'), $byEditing ? ['url' => $clean] + $form : $form);
            $c = OdooConnection::query()->where('name', 'أودو ' . $i)->first();
            if ($c !== null && $byEditing) $this->put(route('integrations.odoo.update', $c->id), $form);
            if ($c !== null) $this->post(route('integrations.odoo.test', $c->id));
        }
        // أيُّ إصلاحٍ يكفي: أن يُرفض الرابطُ عند حفظه، أو أن يُسقط ما بعد `?` و`#` قبل النداء
        $writing = array_values(array_unique(array_filter($this->paths, fn (string $p) => ! in_array(basename($p), MethodAllowlist::READ_ONLY, true))));
        $this->assertSame([], $writing, 'خرج نداءٌ بالمفتاح إلى طريقةٍ ليست في قائمة القراءة');
    }

    public static function doors(): array
    {
        return ['عند الإضافة' => [false], 'عند التعديل' => [true]];
    }
}
