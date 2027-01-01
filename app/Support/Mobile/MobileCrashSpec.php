<?php

namespace App\Support\Mobile;

use App\Support\Ops\AppCrash;

/** ما يُقبل في `native` من `client-errors`: كلُّ حقلٍ إلا السبب قد يغيب، وما ليس هنا يسقط */
final class MobileCrashSpec
{
    /** @return array<string, mixed> */
    public static function native(): array
    {
        $s = fn (int $most, string $says) => ['type' => 'string', 'nullable' => true, 'maxLength' => $most, 'description' => $says];
        $n = fn (string $says) => ['type' => 'integer', 'nullable' => true, 'minimum' => 0, 'description' => $says];
        $at = fn (string $says) => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => $says];

        return ['type' => 'object', 'required' => ['reason'], 'description' => 'عطلٌ أغلق التطبيق، بدل `kind` وما معه. يُحفظ على الجهاز لا على صاحب الجلسة. وترويسةُ `Idempotency-Key` اختياريّةٌ وثابتةٌ للعطل الواحد: ما وصل من قبل يُجاب عنه `kept: true` ولا يُعدّ ثانيةً. وأكبرُ جسمٍ ' . AppCrash::BYTES . ' بايت، والسقفُ اليوميُّ للجهاز',
            'properties' => ['reason' => ['type' => 'string', 'enum' => array_keys(AppCrash::REASONS)],
                'at' => $at('متى وقع، بمنطقته'), 'at_from' => $at('أوّلُ المدّة إن لم يُعرف وقتُه'), 'at_to' => $at('آخرُها'),
                'release' => $s(20, 'نسخةُ التطبيق يومَ وقع، لا يومَ أُرسل'), 'os' => $s(24, 'مثل `android 14` أو `17.4`'), 'device_model' => $s(40, 'طرازُ الجهاز لا الاسمُ الذي سمّاه به صاحبُه'),
                'signal' => $s(16, 'SIGSEGV أو رقمُها'), 'exception_type' => $s(120, 'صنفُ الاستثناء أو رقمُه'), 'exception_code' => $s(24, 'رقمٌ أو 0x'),
                'hang_ms' => $n('كم تجمّد'), 'foreground' => ['type' => 'boolean', 'nullable' => true], 'rss_kb' => $n('الذاكرةُ عند الإغلاق'),
                'frames' => ['type' => 'array', 'nullable' => true, 'description' => 'يُحفظ أوّلُ ' . AppCrash::FRAMES, 'items' => ['type' => 'object', 'properties' => [
                    'module' => $s(80, 'اسمُ الملفّ بلا مسار'), 'build_id' => $s(64, 'ستّ عشريّ'), 'offset' => $s(20, 'رقمٌ أو 0x'), 'symbol' => $s(160, 'اسمُ الدالّة إن عُرف')]]]]];
    }
}
