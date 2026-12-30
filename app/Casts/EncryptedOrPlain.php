<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Support\Facades\Crypt;

/**
 * تشفير عند الحفظ مع تسامح مع البيانات القديمة:
 * - القراءة: يفك التشفير؛ وإن كانت القيمة نصاً قديماً غير مشفّر يعيدها كما هي.
 * - الكتابة: لا يعيد تشفير قيمة مشفّرة أصلاً (استرجاع الإصدارات آمن)،
 *   ويُشفّر النص الصريح — فالسجلات القديمة تترقّى تلقائياً عند أول حفظ.
 *   وما عُمّي بمفتاحٍ ليس هنا مشفّرٌ كذلك: يبقى كما هو، فلو عُمّي ثانيةً لقُرئت طبقتُه الخارجية وضاع ما في داخلها.
 */
class EncryptedOrPlain implements CastsAttributes
{
    /**
     * هل ما خرج من القراءة نصٌّ مشفّرٌ لم يُفكّ (تبدّل `APP_KEY`)؟ عندها ليس هو السرّ ولا يُرسل لأحد.
     *
     * والقراءةُ لا ترمي ولا تعيد فراغاً عمداً: فراغُ `totp_secret_cipher` أو سرِّ الخطّاف الوارد يفتح
     * ما كان مغلقاً، والرميُ يُسقط كلَّ شاشةٍ تعدّد الصفوف. فمن يُرسل السرَّ خارجاً يسأل هنا أولاً.
     */
    public static function locked(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) < 60) return false;
        $p = json_decode((string) base64_decode($value, true), true);
        if (! is_array($p) || ! isset($p['iv'], $p['value'], $p['mac'])) return false;
        try {
            Crypt::decryptString($value);

            return false;
        } catch (\Throwable) {
            return true;
        }
    }

    /** أهو نصٌّ صريحٌ من قبل التشفير؟ وما عُمّي بمفتاحٍ ليس هنا ليس كذلك */
    public static function plain(string $value): bool
    {
        if (self::locked($value)) return false;
        try {
            Crypt::decryptString($value);

            return false;
        } catch (\Throwable) {
            return true;
        }
    }

    public function get($model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || $value === '') return $value;
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return $value;                       // قيمة قديمة غير مشفّرة
        }
    }

    public function set($model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || $value === '') return $value;

        return self::plain((string) $value) ? Crypt::encryptString($value) : $value;
    }
}
