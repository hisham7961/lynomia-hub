<?php

namespace App\Support\Platform;

use App\Models\User;
use App\Support\Access\AuthorityMark;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * **مالكُ مفتاحِ الـIdempotency** — سكّةٌ واحدةٌ يشترك فيها سطحُ التكامل (`/api/v1`)
 * وسطحُ الجوال (`/api/mobile/v1`) — Mobile Readiness · الطور D · Critic F1.
 *
 * جدولُ `idempotency_keys` فريدٌ على `(token_id, ikey)` — فالمالكُ هو الفيصلُ الذي
 * يمنع طلبَين متزامنَين بالمفتاح نفسِه من التنفيذ مرّتين، **ويعزل** مفتاحَ مستخدمٍ
 * عن مفتاحِ آخر (لا يعيد ردَّ مستخدمٍ لغيره — IDOR إعادةِ التنفيذ).
 *
 * **العيبُ الذي تُصلحه (Critic F1):** `V1Controller::ikeyOf` كان يقرأ `api_token`
 * وحدَه، فيعيد `[null, null]` لكلِّ طلبِ جوالٍ (لا يحمل `api_token` بل `mobile_session`).
 * فـ`idempotentBegin` يمرّ بلا حجزٍ (`if (! $ikey) return null;`) — **كلُّ إعادةِ
 * محاولةِ إنشاء/إجراء/موافقة في الجوال تُنفَّذ مرّتين**. وأخطرُ: مالكٌ `NULL` كان قد
 * يطابق صفَّ مستخدمٍ آخر فيعيد ردَّه (تسريبٌ عابرٌ للمستخدمين).
 *
 * **القاعدة:** المالكُ **لا يكون NULL أبداً** لطلبٍ مُصادَق:
 *   1. `api_token->id`      — سطحُ التكامل (`/api/v1`) كما كان **حرفاً بحرف**.
 *   2. `mobile_session->family_id` — سطحُ الجوال (كلُّ دخولٍ مالكٌ مستقلٌّ مهما دُوّر رمزُه — لا إعادةَ
 *      ردٍّ عبر دخولين ولا عبر المستخدمين).
 *   3. `auth()->id()`       — شبكةُ أمانٍ أخيرة (مُصادَقٌ بلا أيٍّ ممّا سبق).
 *   4. `null`               — طلبٌ غيرُ مُصادَق (لا حجزَ — كالسابق).
 *
 * **لماذا يبقى `/api/v1` حرفاً بحرف:** في مجموعة `ApiAuth` تُرسى سمةُ `api_token`
 * دائماً — فالفرعُ الأوّلُ يفوز حتماً، ولا يُبلَغ فرعُ الجلسة/المستخدم قط. ومعرّفُ
 * `mobile_session` (uuid) ومعرّفُ `api_token` (uuid) من فضاءٍ واحدٍ عالميِّ التفرّد،
 * فلا تصادمَ في عمود `token_id` نفسِه.
 */
class Idempotency
{
    /**
     * مالكُ مفتاحِ الـIdempotency لهذا الطلب — لا NULL لطلبٍ مُصادَق (F1).
     *
     * @return string|null معرّفُ المالك (uuid/معرّف مستخدم) أو null لغير المُصادَق
     */
    public static function owner(Request $r): ?string
    {
        // ١) سطحُ التكامل — كما كان تماماً (byte-identical لـ/api/v1)
        $token = $r->attributes->get('api_token');
        if ($token) return (string) $token->id;

        // ٢) سطحُ الجوال — كلُّ دخولٍ مالكٌ مستقلٌّ. والعائلةُ لا الصفُّ: التدويرُ يصنع صفّاً جديداً، فكتابةٌ ضاع ردُّها ثم
        //    دُوّر الرمزُ كانت تُكتب مرّتين
        $session = $r->attributes->get('mobile_session');
        if ($session) return (string) ($session->family_id ?: $session->id);

        // ٣) شبكةُ أمانٍ أخيرة — مُصادَقٌ بلا رمزٍ ولا جلسةٍ في السمات
        $uid = auth()->id();

        return $uid !== null ? (string) $uid : null;
    }

    /**
     * الردُّ المحفوظُ كما قيل. وعلى الجوال، إن تغيّر دورُ الشخص أو حسابُه بعد أن حُفظ، أُعيدت معرّفاتُه وحدَها:
     * فقد يكون فيه حقلٌ حُجب عنه
     */
    public static function again(Request $r, string $kept, string $at, ?string $rights = null): string
    {
        $u = $r->attributes->get('mobile_session') ? auth()->user() : null;
        $body = $u instanceof User ? json_decode($kept) : null;
        if (! is_array($body) && ! $body instanceof \stdClass) return $kept;
        $same = $rights !== null ? hash_equals($rights, (string) self::rights($r)) : max((string) $u->updated_at, (string) $u->role?->updated_at) <= $at;

        return $same ? $kept : (string) json_encode(self::bare($body), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** بصمةُ ما يحقّ لصاحب الجلسة أن يراه، وفوقها صلاحيةُ الشركة الواحدة. و`null` لغير الجوال: يُعاد ردُّه كما قيل */
    public static function rights(Request $r): ?string
    {
        $u = $r->attributes->get('mobile_session') ? auth()->user() : null;
        if (! $u instanceof User) return null;
        $more = SchemaCache::hasTable('user_company_permissions') ? DB::table('user_company_permissions')->where('user_id', $u->id)->orderBy('id')->get()->all() : [];

        return hash('sha256', AuthorityMark::of($u) . json_encode($more));
    }

    /** المعرّفاتُ بمواضعها، بلا قيمة. و`code` في رأس الردّ يبقى: به يعرف التطبيقُ أنّ طلبَه ينتظر موافقةً ولم يُنفَّذ */
    private static function bare(array|\stdClass $x, bool $head = true): array|\stdClass
    {
        $out = [];
        foreach ((array) $x as $k => $v) {
            if (is_array($v) || $v instanceof \stdClass) $out[$k] = self::bare($v, false);
            elseif (in_array($k, ['id', 'ok', 'request_id'], true) || ($head && $k === 'code')) $out[$k] = $v;
        }

        return is_array($x) ? $out : (object) $out;
    }
}
