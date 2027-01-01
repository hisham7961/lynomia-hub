<?php

namespace App\Support\Mobile;

use App\Models\MobileInstallation;
use App\Models\MobileSession;
use App\Models\MobileStepupGrant;
use App\Models\User;
use App\Support\Access\OneWrite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * **خدمةُ جلسات الجوال** — سكُّ الرمزَين وتدويرُهما وإبطالُهما — Mobile
 * Readiness · الطور B · SF-1.
 *
 * قاعدةٌ واحدة تحكم كلَّ ما هنا: الرمزان (الوصولُ والتحديث) يُخزَّنان **تجزئةَ
 * sha256 حصراً** (نمطُ `ApiToken.token_hash` — INVENTORY §3a). النصُّ الصريحُ
 * يُعاد للمُنادي مرّةً في زوجٍ طازج، ولا يُخزَّن ولا يُسجَّل ولا يُدقَّق أبداً.
 * ومُدَدُ الصلاحية من الإعدادات: الوصولُ `mobile.access_ttl_min` (١٥ دقيقة
 * افتراضاً)، والتحديثُ `mobile.refresh_ttl_days` (٣٠ يوماً افتراضاً).
 *
 * **آلةُ التدوير لمرّةٍ واحدة + كشفُ الإعادة (single-use + reuse defense):**
 * كلُّ تدويرٍ ينشئ صفّاً جديداً في **العائلة نفسِها**، يحمل `prev_refresh_hash`
 * = تجزئةَ رمزِ التحديث المُستهلَك، ويُبطِل الصفَّ القديم. فإعادةُ استعمالِ رمزِ
 * تحديثٍ مُدوَّرٍ (تُطابِق صفّاً مُبطَلاً بالتجزئة نفسِها، أو تُطابِق
 * `prev_refresh_hash`) = **إشارةُ هجوم** → تُبطَل العائلةُ كلُّها ويُعاد وسمُ
 * `reuse` كي يرصده المُنادي (SecurityRadar + تنبيه، الطور B.4).
 *
 * **حتميّةٌ لا قرعة (C13):** البحثُ بـ`refresh_hash` (فريدٌ ⇒ صفٌّ واحدٌ على
 * الأكثر)، وكلُّ استعلامٍ قد يتساوى فيه صفّان يحمل `->orderBy('id')`.
 *
 * كلُّ الطرائق ساكنة (نمطُ `Totp`/`StepUp`/`SecurityRadar`).
 */
class MobileSessionService
{
    /** مهلةُ رمز الوصول من الإعدادات (دقائق · افتراضاً ١٥) */
    public static function accessTtlAt(): Carbon
    {
        return now()->addMinutes(max(1, (int) setting('mobile.access_ttl_min', 15)));
    }

    /** مهلةُ رمز التحديث من الإعدادات (أيام · افتراضاً ٣٠) */
    public static function refreshTtlAt(): Carbon
    {
        return now()->addDays(max(1, (int) setting('mobile.refresh_ttl_days', 30)));
    }

    /** رمزُ وصولٍ صريحٌ جديد — يُعاد مرّةً ثم يُخزَّن تجزئةً فقط (نمطُ `lyn_` في ApiToken) */
    protected static function newAccessPlain(): string
    {
        return 'lyma_' . Str::random(48);
    }

    /** رمزُ تحديثٍ صريحٌ جديد — يُعاد مرّةً ثم يُخزَّن تجزئةً فقط */
    protected static function newRefreshPlain(): string
    {
        return 'lymr_' . Str::random(48);
    }

    /**
     * **سكُّ جلسةٍ جديدة** (عائلةٌ جديدة لكل تسجيل دخول).
     *
     * @return array{0:MobileSession,1:string,2:string} [الجلسة, رمزُ الوصول الصريح, رمزُ التحديث الصريح]
     */
    public static function mint(User $user, MobileInstallation $installation,
                               ?string $ip = null, ?string $appVersion = null, ?string $platform = null): array
    {
        $access  = self::newAccessPlain();
        $refresh = self::newRefreshPlain();

        $session = MobileSession::create([
            'user_id'            => $user->id,
            'installation_id'    => $installation->id,
            'family_id'          => (string) Str::uuid(),   // عائلةٌ جديدة لكل تسجيل دخول
            'access_hash'        => hash('sha256', $access),
            'refresh_hash'       => hash('sha256', $refresh),
            'prev_refresh_hash'  => null,
            'access_expires_at'  => self::accessTtlAt(),
            'refresh_expires_at' => self::refreshTtlAt(),
            'last_used_at'       => now(),
            'last_ip'            => hub_fit($ip, 60),
            'app_version'        => hub_fit($appVersion, 40),
            'platform'           => hub_fit($platform, 10),
        ]);

        return [$session, $access, $refresh];
    }

    /**
     * **تدويرُ رمزِ التحديث** — لمرّةٍ واحدة، مع دفاعٍ عن الإعادة.
     *
     * النتائجُ الثلاث (المُنادي يترجمها لأكواد Api):
     *  • `['result'=>'rotated','session'=>MobileSession,'access'=>string,'refresh'=>string]`
     *    — زوجٌ جديدٌ في العائلة نفسِها؛ الصفُّ القديمُ أُبطِل.
     *  • `['result'=>'reuse','family_id'=>string]` — رمزٌ مُدوَّرٌ أُعيد استعمالُه:
     *    **العائلةُ أُبطِلت هنا**؛ على المُنادي رصدُه (SecurityRadar + REFRESH_TOKEN_INVALID).
     *  • `['result'=>'invalid']` — رمزٌ لا يُعرَف أو انتهى (لا هجومَ ⇒ لا إبطالَ عائلة).
     *  • `['result'=>'ended','user_id'=>string]` — جلسةٌ أنهاها أحدٌ ولم يستهلكها تدوير: هاتفٌ يحاول بعد إخراجه، لا هجوم.
     *
     * `$attempt` سرٌّ يولّده الهاتفُ قبل أن يرسل ويحفظه حتى يصله الردّ: رمزٌ مُستهلَكٌ يعود به هو ردٌّ ضاع، فيُصدر زوجٌ
     * جديدٌ ويموت الذي لم يصل. وبلا السرِّ نفسِه فهو إعادةٌ كما كانت: من سرق الرمزَ وحدَه لا يعرفه.
     *
     * @return array{result:string,session?:MobileSession,access?:string,refresh?:string,family_id?:string,user_id?:string}
     */
    public static function rotate(string $refreshPlain,
                                  ?string $ip = null, ?string $appVersion = null, ?string $platform = null, string $attempt = ''): array
    {
        $h = hash('sha256', $refreshPlain);
        $try = strlen($attempt) >= 32 && strlen($attempt) <= 128 && hub_has_col('mobile_sessions', 'attempt_hash') ? hash('sha256', $attempt) : null;
        $whose = MobileSession::where('refresh_hash', $h)->orWhere('prev_refresh_hash', $h)->orderBy('id')->value('user_id');

        return $whose === null ? ['result' => 'invalid'] : self::alone((string) $whose, fn () => self::turn($h, $try, $ip, $appVersion, $platform));
    }

    /** بعد يومٍ لا يُعدّ ردّاً ضاع ولو عاد بسرِّه */
    private const LOST_HOURS = 24;

    /** جلساتُ الشخص تتبدّل واحداً بعد واحد: تدويرٌ وخروجٌ معاً لا يُبقيان زوجاً حيّاً ولا يتعاطلان */
    private static function alone(string|array $users, \Closure $do): mixed
    {
        return DB::transaction(function () use ($users, $do) {
            User::withTrashed()->whereKey($users)->orderBy('id')->lockForUpdate()->pluck('id');

            return $do();
        }, 3);
    }

    /** @return array{result:string,session?:MobileSession,access?:string,refresh?:string,family_id?:string,user_id?:string} */
    private static function turn(string $h, ?string $try, ?string $ip, ?string $appVersion, ?string $platform): array
    {
        // البحثُ بـrefresh_hash فريدٌ ⇒ صفٌّ واحدٌ على الأكثر (orderBy دفاعيّ · C13)
        $row = MobileSession::where('refresh_hash', $h)->orderBy('id')->first();

        if (! $row) {
            // لم يُعرَف كـrefresh_hash حيّ — فهل هو رمزٌ مُدوَّرٌ صار prev لصفٍّ لاحق؟ ⇒ إعادةٌ
            $chained = MobileSession::where('prev_refresh_hash', $h)->orderBy('id')->first();
            if ($chained) {
                self::revokeFamily($chained->family_id, 'إعادةُ استخدامِ رمزِ تحديثٍ مُدوَّر');

                return ['result' => 'reuse', 'family_id' => $chained->family_id];
            }

            return ['result' => 'invalid'];
        }

        // صفٌّ بالتجزئة نفسِها لكنه مُبطَل ⇒ رمزٌ استُهلك بالتدوير ثم أُعيد ⇒ إعادةٌ. ودليلُ الاستهلاك صفٌّ خلَفه:
        // فمن أنهى المالكُ جلستَه أو غيّر كلمتَه لا يُنذَر بهجومٍ حين يفتح هاتفَه.
        if ($row->revoked_at) {
            if (! MobileSession::where('prev_refresh_hash', $h)->exists()) return ['result' => 'ended', 'user_id' => (string) $row->user_id];
            $unheard = $try === null || $row->revoked_at->lt(now()->subHours(self::LOST_HOURS)) ? null
                : MobileSession::where('family_id', $row->family_id)->where('attempt_hash', $try)->orderByRaw('revoked_at is not null')->orderBy('id')->first();
            // سمع الهاتفُ ردَّه واستعمله أو دوّره: هذه نسخةٌ تأخّرت في الطريق ولا أحدَ ينتظرها، فلا يُدوَّر من تحته ولا يُخرج
            if ($unheard !== null && ($unheard->revoked_at !== null || $unheard->last_used_at !== null)) return ['result' => 'invalid'];
            if ($unheard === null) {
                self::revokeFamily($row->family_id, 'إعادةُ استخدامِ رمزِ تحديثٍ مُبطَل');

                return ['result' => 'reuse', 'family_id' => $row->family_id];
            }
            [$row, $h] = [$unheard, (string) $unheard->refresh_hash];
        }

        // رمزٌ حيٌّ لكنه انتهى ⇒ غيرُ صالحٍ (انتهاءٌ لا هجوم — فلا تُبطَل العائلة)
        if (! $row->refresh_expires_at || now()->gt($row->refresh_expires_at)) {
            return ['result' => 'invalid'];
        }

        // تدويرٌ صالح: زوجٌ جديدٌ في العائلة نفسِها، والقديمُ يُبطَل (وصولاً وتحديثاً)
        $access  = self::newAccessPlain();
        $refresh = self::newRefreshPlain();

        $next = MobileSession::create([
            'user_id'            => $row->user_id,
            'installation_id'    => $row->installation_id,
            'family_id'          => $row->family_id,           // العائلةُ نفسُها
            'access_hash'        => hash('sha256', $access),
            'refresh_hash'       => hash('sha256', $refresh),
            'prev_refresh_hash'  => $h,                        // رمزُ التحديث المُستهلَك (سلسلةُ التدوير)
            'access_expires_at'  => self::accessTtlAt(),
            'refresh_expires_at' => self::refreshTtlAt(),
            'last_used_at'       => $try === null ? now() : null,   // حتى يُستعمل أوّلَ مرّة: به يُعرف أنّ الردَّ وصل
            'last_ip'            => hub_fit($ip, 60),
            'app_version'        => hub_fit($appVersion ?? $row->app_version, 40),
            'platform'           => hub_fit($platform ?? $row->platform, 10),
        ] + ($try === null ? [] : ['attempt_hash' => $try]));

        $row->forceFill([
            'revoked_at'     => now(),
            'revoked_reason' => hub_fit('دُوِّرت — أُصدر رمزُ تحديثٍ جديد', 160),
        ])->save();

        return ['result' => 'rotated', 'session' => $next, 'access' => $access, 'refresh' => $refresh];
    }

    /**
     * إبطالُ جلسةٍ واحدة (خروج / إلغاءٌ من «جلساتي») — ناعمٌ يُبقي الشاهد. وإشعاراتُ هاتفها تسكت معها: تُرسَل إلى
     * عنوانه بلا سؤاله، فتبقى تصل من بيده الهاتف. إلا هاتفاً دخل من جديدٍ بعدها، فإشعاراتُه لجلسته الأحدث.
     * و`false`: لم يبقَ فيها ما يُنهى.
     */
    public static function revokeSession(MobileSession $session, string $reason): bool
    {
        return self::alone((string) $session->user_id, function () use ($session, $reason): bool {
            // دُوّر رمزُها قبل الضغط أو معه: يُنهى ما خلَفها، وإلا بقي من أُخرج داخلاً
            $live = MobileSession::whereKey($session->id)->whereNull('revoked_at')->exists() ? $session
                : MobileSession::where('family_id', $session->family_id)->whereNull('revoked_at')->orderByDesc('created_at')->orderBy('id')->first();
            if ($live !== null) self::end($live, $reason);
            if ($live !== $session) $session->refresh();

            return $live !== null;
        });
    }

    /** هاتفٌ دخل به شخصٌ آخر: يُنسب إليه وتُنهى جلساتُ من قبله، ولا يفلت منها تدويرٌ يجري الآن */
    public static function handOver(MobileInstallation $phone, User $to, array $as): void
    {
        $were = MobileSession::where('installation_id', $phone->id)->whereNull('revoked_at')->distinct()->pluck('user_id')->push((string) $phone->user_id, (string) $to->id)->unique()->values()->all();
        self::alone($were, function () use ($phone, $to, $as): void {
            $phone->forceFill($as)->save();
            MobileSession::where('installation_id', $phone->id)->where('user_id', '!=', $to->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoked_reason' => hub_fit('انتقلَ التنصيبُ لمستخدمٍ آخر', 160), 'updated_at' => now()]);
        });
    }

    private static function end(MobileSession $session, string $reason): void
    {
        $session->forceFill([
            'revoked_at'     => now(),
            'revoked_reason' => hub_fit($reason, 160),
        ])->save();
        $again = MobileSession::where('user_id', $session->user_id)->where('installation_id', $session->installation_id)
            ->whereKeyNot($session->id)->whereNull('revoked_at')->where('refresh_expires_at', '>', now())
            ->where('created_at', '>=', $session->created_at)->exists();
        if (! $again) PushService::silence((string) $session->user_id, (string) $session->installation_id);
    }

    /** إبطالُ كلِّ جلسات المستخدم (logout-all / حدثٌ أمنيّ) وإسكاتُ هواتفه. يعيد عددَ ما أُنهي */
    public static function revokeAllForUser(User $user, string $reason): int
    {
        return self::alone((string) $user->id, function () use ($user, $reason): int {
            PushService::silence((string) $user->id);

            return MobileSession::where('user_id', $user->id)->whereNull('revoked_at')
                ->update([
                    'revoked_at'     => now(),
                    'revoked_reason' => hub_fit($reason, 160),
                    'updated_at'     => now(),   // التحديثُ الجماعيّ يتجاوز طوابعَ Eloquent
                ]);
        });
    }

    /** إبطالُ عائلةٍ كاملة (كشفُ إعادةِ رمزِ التحديث) */
    public static function revokeFamily(string $familyId, string $reason): void
    {
        $phone = MobileSession::where('family_id', $familyId)->whereNull('revoked_at')->orderBy('id')->first(['user_id', 'installation_id']);
        if ($phone) PushService::silence((string) $phone->user_id, (string) $phone->installation_id);
        MobileSession::where('family_id', $familyId)->whereNull('revoked_at')
            ->update([
                'revoked_at'     => now(),
                'revoked_reason' => hub_fit($reason, 160),
                'updated_at'     => now(),   // التحديثُ الجماعيّ يتجاوز طوابعَ Eloquent
            ]);
    }

    /**
     * **هل لهذه الجلسةِ مِنحةُ تصعيدٍ ساريةٌ لهذا الغرض؟** — النقطةُ الواحدة التي
     * تستهلكها الأطوارُ اللاحقة (D/E/F) قبل أيّ فعلٍ حسّاس: تُعيد `STEP_UP_REQUIRED`
     * (٤٢٨) حين تُعيد هذه `false`. المِنحةُ مربوطةٌ بـ(الجلسة+الغرض) لا بـ`session()`
     * (Critic F11): غيرُ مُستهلَكةٍ ولم تنتهِ بعد. حتميّةٌ بـ`orderBy('id')` (C13).
     */
    public static function mobileStepUpFresh(MobileSession $session, string $purpose): bool
    {
        return MobileStepupGrant::where('mobile_session_id', $session->id)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', OneWrite::began())
            ->orderBy('id')
            ->exists();
    }
}
