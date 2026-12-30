<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;

/**
 * تشفير عند الحفظ مع تسامح مع البيانات القديمة:
 * - القراءة: يفك التشفير؛ وإن كانت القيمة نصاً قديماً غير مشفّر يعيدها كما هي.
 * - الكتابة: يُشفّر كلَّ ما يُكتب، فالسجلات القديمة تترقّى تلقائياً عند أول حفظ. ولا يعيد تشفير القيمة المحفوظة
 *   نفسِها حين تعود كما هي. وما عداها يُشفّر ولو أشبه المشفَّر: كان يُحفظ كما هو، فمن نسخ نصّاً معمّى من نسخةٍ
 *   مسرّبةٍ من القاعدة ولصقه في سرٍّ يملك كتابتَه قرأه مفكوكاً.
 */
class EncryptedOrPlain implements CastsAttributes
{
    /** أمام نصٍّ يشبه المشفَّر كتبه أحدُهم: ليس طبقةً ثانيةً من سرٍّ عُمّي مرّتين، فلا يُفكّ عند تبديل المفتاح */
    private const AS_TYPED = "\0";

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
            $read = Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return $value;                       // قيمة قديمة غير مشفّرة
        }

        return str_starts_with($read, self::AS_TYPED) ? substr($read, 1) : $read;
    }

    public function set($model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || $value === '') return $value;
        $value = (string) $value;
        if ($value === ($attributes[$key] ?? null) && ! self::plain($value)) return $value;

        return Crypt::encryptString((Encrypter::appearsEncrypted($value) || str_starts_with($value, self::AS_TYPED) ? self::AS_TYPED : '') . $value);
    }
}
