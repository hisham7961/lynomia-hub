<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * صفحاتُ التقنية بتكوينها الخاصّ: ما أُضيف إليها من بياناتٍ يبقى خلف حارس صفحته،
 * وما تعرضه عددٌ حقيقيٌّ من مصدره.
 */
class PagesTechTest extends TestCase
{
    private function seedError(): string
    {
        $id = (string) Str::uuid();
        $row = ['id' => $id, 'hash' => sha1($id), 'kind' => 'web', 'message' => 'عطلٌ مرصود', 'count' => 3, 'users' => 0,
            'status' => 'new', 'first_seen' => now()->subDay(), 'last_seen' => now()];
        DB::table('error_events')->insert($row);

        return $id;
    }

    /** خطُّ الوقوعات (١٤ يوماً) من error_occurrences — ولا يراه إلا من يرى الشاشة */
    public function test_the_error_board_draws_each_fault_from_its_occurrences(): void
    {
        $this->seedCore();
        $id = $this->seedError();
        foreach ([0, 0, 2] as $ago) {
            DB::table('error_occurrences')->insert(['error_event_id' => $id,
                'occurred_at' => now()->subDays($ago)]);
        }

        $view = $this->actingAs($this->owner)->get('/admin/errors')->assertOk();
        $spark = $view->viewData('sparks')[$id] ?? null;
        $this->assertNotNull($spark, 'العطلُ المعروضُ بلا خطِّ وقوعات');
        $this->assertSame(3, array_sum((array) $spark), 'مجموعُ الخطِّ يساوي وقوعاته لا رقماً آخر');

        $this->actingAs($this->employee)->get('/admin/errors')->assertForbidden();
    }

    /** الصفحاتُ الإداريّةُ التقنيّةُ تُفتح للمالك وتُغلق على غيره كما كانت */
    public function test_technical_admin_pages_open_for_the_owner_only(): void
    {
        $this->seedCore();
        foreach (['/admin/integrations', '/admin/integrations/messaging', '/admin/integrations/hooks', '/admin/integrations/n8n',
            '/admin/integrations/odoo', '/admin/webhooks', '/admin/flows', '/admin/ops', '/admin/mobile-platform'] as $url) {
            $this->actingAs($this->owner)->get($url)->assertOk();
            $this->actingAs($this->viewer)->get($url)->assertForbidden();
        }
    }
}
