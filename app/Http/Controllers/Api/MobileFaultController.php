<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Ops\AppCrash;
use App\Support\Ops\AppFault;
use App\Support\Ops\ErrorLog;
use App\Support\Platform\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * عطلٌ وقع في تطبيق الجوال يصل مركزَ الأخطاء: كتابةٌ بلا قراءة، لأيّ جلسة.
 *
 * ما يُحفظ يبنيه `AppFault` من شكل الرسالة لا من نصّها. والسقفُ يوميٌّ لكلِّ مستخدم: عطلٌ في شاشةٍ تُرسم كلَّ لحظةٍ يعيد
 * نفسَه آلافَ المرّات. وبعد السقف يقول الردُّ `stop` فيسكت التطبيق بقيّةَ اليوم.
 */
class MobileFaultController extends Controller
{
    public function store(Request $r): JsonResponse
    {
        $r->attributes->set('request_source', 'mobile');
        if ($r->has('native')) return $this->native($r);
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

        [$n, $cap] = self::count((string) auth()->id());
        if ($n > $cap) return self::answer(false, true);

        $f = AppFault::from($in);
        ErrorLog::capture('app', $f['message'], $f['file'], $f['line'], $f['trace'],
            ['far' => ['screen' => $f['screen'], 'release' => $f['release'], 'device' => $f['device']]]);

        return self::answer(true, $n >= $cap);
    }

    /**
     * عطلٌ أغلق التطبيق، يصل بعد إعادة الفتح (`AppCrash`). `kept` صحيحٌ لما وصل من قبل أيضاً: فلا يعيده التطبيق.
     * والسقفُ للجهاز لا لصاحب الجلسة.
     */
    private function native(Request $r): JsonResponse
    {
        abort_if(strlen((string) $r->getContent()) > AppCrash::BYTES, 413, 'البلاغُ أكبرُ ممّا يُقبل');
        $c = AppCrash::from($r->validate(['native' => ['required', 'array']])['native']);
        if ($c === null) throw ValidationException::withMessages(['native.reason' => 'سببٌ غيرُ معروف']);

        $device = $r->attributes->get('mobile_session')?->installation_id;
        $who = 'native:' . ($device ?? auth()->id());
        $key = is_string($k = $r->header('Idempotency-Key')) && strlen($k) <= 200 ? $k : null;
        // ما أُعيد إرسالُه محفوظٌ عندنا: لا يأخذ من حصّة اليوم ولو نفدت
        if (AppCrash::came($c, $device, $key)) return self::answer(true, self::used($who) >= self::cap());
        [$n, $cap] = self::count($who);
        if ($n > $cap) return self::answer(false, true);
        if (! AppCrash::keep($c, $device, $key)) $n = (int) Cache::decrement(self::day($who));   // سبقه توأمُه في اللحظة نفسِها

        return self::answer(true, $n >= $cap);
    }

    /** @return array{0: int, 1: int} كم أرسل اليومَ وكم يُقبل */
    private static function count(string $who): array
    {
        Cache::add($key = self::day($who), 0, now()->endOfDay());

        return [(int) Cache::increment($key), self::cap()];
    }

    private static function used(string $who): int
    {
        return (int) Cache::get(self::day($who), 0);
    }

    private static function cap(): int
    {
        return max(0, (int) setting('ops.jslog_daily_cap', 50));
    }

    private static function day(string $who): string
    {
        return 'appfault:' . $who . ':' . now()->toDateString();
    }

    private static function answer(bool $kept, bool $stop): JsonResponse
    {
        return response()->json(['data' => ['kept' => $kept, 'stop' => $stop], 'request_id' => Api::requestId()]);
    }
}
