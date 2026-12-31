<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\MobileEndpoint;
use App\Http\Controllers\Controller;
use App\Support\Ops\AppFault;
use App\Support\Ops\ErrorLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * عطلٌ وقع في تطبيق الجوال يصل مركزَ الأخطاء: كتابةٌ بلا قراءة، لأيّ جلسة.
 *
 * ما يُحفظ يبنيه `AppFault` من شكل الرسالة لا من نصّها. والسقفُ يوميٌّ لكلِّ مستخدم: عطلٌ في شاشةٍ تُرسم كلَّ لحظةٍ يعيد
 * نفسَه آلافَ المرّات. وبعد السقف يقول الردُّ `stop` فيسكت التطبيق بقيّةَ اليوم.
 */
class MobileFaultController extends Controller
{
    use MobileEndpoint;

    public function store(Request $r): JsonResponse
    {
        $this->tagMobile($r);
        $in = $r->validate([
            'kind' => ['required', 'string', 'max:200'],
            'message' => ['nullable', 'string', 'max:4000'],
            'trace' => ['nullable', 'array', 'max:200'],
            'trace.*' => ['nullable', 'string', 'max:1000'],
            'screen' => ['nullable', 'string', 'max:400'],
            'release' => ['nullable', 'string', 'max:40'],
            'platform' => ['nullable', 'string', 'max:20'],
            'os' => ['nullable', 'string', 'max:40'],
        ]);

        $key = 'appfault:' . auth()->id() . ':' . now()->toDateString();
        Cache::add($key, 0, now()->endOfDay());
        $cap = max(0, (int) setting('ops.jslog_daily_cap', 50));
        $n = (int) Cache::increment($key);
        if ($n > $cap) return $this->okData(['kept' => false, 'stop' => true]);

        $f = AppFault::from($in);
        ErrorLog::capture('app', $f['message'], $f['file'], $f['line'], $f['trace'],
            ['far' => ['screen' => $f['screen'], 'release' => $f['release'], 'device' => $f['device']]]);

        return $this->okData(['kept' => true, 'stop' => $n >= $cap]);
    }
}
