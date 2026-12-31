<?php

namespace Tests\Feature\Platform;

use App\Models\HubNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** ما يُقال لصاحبه مرّةً: القاعدةُ تمنع الثاني ولو جاءا معاً (D-041) */
class NotifyOnceTest extends TestCase
{
    private function told(string $uid): int
    {
        return HubNotification::where('user_id', $uid)->where('repeat_key', 'k:1')->count();
    }

    public function test_المفتاحُ_نفسُه_لصاحبه_مرّةٌ_ولغيره_مرّة(): void
    {
        $this->seedCore();
        $say = fn ($u, array $more = ['repeat_key' => 'k:1']) => hub_notify($u->id, 'info', 'خبر', null, null, $more);
        $this->assertTrue($say($this->owner)->exists);
        $this->assertFalse($say($this->owner)->exists);
        $this->assertTrue($say($this->employee)->exists);
        $this->assertSame([1, 1], [$this->told($this->owner->id), $this->told($this->employee->id)]);

        // وبلا مفتاحٍ يبقى كما كان: كلُّ نداءٍ إشعار
        $say($this->owner, []);
        $say($this->owner, []);
        $this->assertSame(2, HubNotification::where('user_id', $this->owner->id)->whereNull('repeat_key')->where('kind', 'info')->count());
        // وقراءتُه وحفظُه ثانيةً لا يُمنعان
        $n = HubNotification::where('user_id', $this->owner->id)->where('repeat_key', 'k:1')->firstOrFail();
        $n->read = true;
        $this->assertTrue($n->save());
    }

    public function test_عمليّتان_معاً_واحدٌ_ولا_تفسد_المعاملةُ_المحيطة(): void
    {
        $this->seedCore();
        // تسبقها الأخرى بعد أن سألت «أقيل له؟» وقبل أن تكتب
        $done = false;
        DB::listen(function ($q) use (&$done) {
            if ($done || ! str_starts_with($q->sql, 'select') || ! str_contains($q->sql, 'repeat_key')) return;
            $done = true;
            DB::table('notifications_hub')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->owner->id, 'kind' => 'info', 'text' => 'سبقت', 'read' => false, 'repeat_key' => 'k:1', 'created_at' => now()]);
        });
        DB::transaction(function () {
            DB::table('settings')->insert(['key' => 'zz.before', 'value' => '1']);
            $this->assertFalse(hub_notify($this->owner->id, 'info', 'خبر', null, null, ['repeat_key' => 'k:1'])->exists);
            DB::table('settings')->insert(['key' => 'zz.after', 'value' => '1']);
        });
        $this->assertTrue($done);
        $this->assertSame(1, $this->told($this->owner->id));
        $this->assertSame(2, DB::table('settings')->whereIn('key', ['zz.before', 'zz.after'])->count());
    }
}
