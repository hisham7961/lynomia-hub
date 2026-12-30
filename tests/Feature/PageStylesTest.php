<?php

namespace Tests\Feature;

use App\Http\Middleware\PageStyles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** كلُّ صفحةٍ تطلب أنماطَ عائلتها وحدها، ولا تبقى صفحةٌ بلا نمطٍ إن تعذّر التقسيم */
class PageStylesTest extends TestCase
{
    use RefreshDatabase;

    private function sheets(string $html): array
    {
        preg_match_all('~css/(pages/[a-z]+|ux-pages)\.css~', $html, $m);

        return $m[1];
    }

    public function test_each_page_asks_only_for_its_family(): void
    {
        $this->seedCore();
        $this->actingAs($this->owner);
        $this->assertSame([], $this->sheets($this->get('/m/tasks')->assertOk()->getContent()));
        $this->assertSame(['pages/access'], $this->sheets($this->get('/admin/roles')->assertOk()->getContent()));
        $this->assertContains('pages/talk', $this->sheets($this->get('/notifications')->assertOk()->getContent()));
        $this->assertContains('pages/tech', $this->sheets($this->get('/admin/ops')->assertOk()->getContent()));
        $this->get('/m/tasks')->assertViewIs('modules.index'); // والأصلُ محفوظٌ بعد الاستبدال
    }

    public function test_every_family_file_exists_and_map_is_complete(): void
    {
        $map = json_decode(file_get_contents(resource_path('page-styles.json')), true);
        $have = array_map(fn ($f) => basename($f, '.css'), glob(public_path('css/pages/*.css')));
        sort($have);
        $this->assertSame($have, array_keys($map));
        foreach ($have as $f) $this->assertStringContainsString("/css/pages/{$f}.css", file_get_contents(public_path('sw.js')));
        $this->assertSame(['access', 'talk'], PageStyles::families('<i class="btn se-kp"></i><b class="cx-row"></b> wq- ', $map));
    }
}
