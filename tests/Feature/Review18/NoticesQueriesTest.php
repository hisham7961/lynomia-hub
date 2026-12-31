<?php

namespace Tests\Feature\Review18;

use App\Models\HubNotification;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Workforce\DigitalCase;

class NoticesQueriesTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    public function test_قائمةُ_الإشعارات_تسأل_القاعدةَ_مرّةً_لكلِّ_إشعارٍ_عن_موظفٍ_رقمي(): void
    {
        $d = $this->hired();
        HubNotification::query()->delete();
        $h = $this->withHeaders($this->bearer($this->mobileLogin($this->lead)['access_token']));
        $count = function (int $add) use ($h, $d): int {
            foreach (range(1, $add) as $i) HubNotification::create(['user_id' => $this->lead->id, 'kind' => 'workforce', 'text' => 'شروطٌ تنتظر ' . $i, 'link' => route('ai.workforce.show', $d->id), 'created_at' => now()]);
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $h->getJson('/api/mobile/v1/notifications')->assertOk();

            return $n;
        };
        $count(1);
        $two = $count(1);
        // عشرةٌ عن الموظف نفسِه: سؤالٌ واحدٌ عن شركته يكفيها كلَّها
        $this->assertLessThanOrEqual($two + 1, $count(10));
    }
}
