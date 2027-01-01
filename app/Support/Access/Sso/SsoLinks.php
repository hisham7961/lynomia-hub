<?php

namespace App\Support\Access\Sso;

use App\Models\SsoIdentity;
use App\Models\User;
use App\Support\Access\AccountHands;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * من يدخل بحساب المزوّد: حسابٌ ربطه صاحبُه من داخله بعد تأكيد هويّته، ولا غيرُه. **لا يُطابَق بالبريد أبداً ولا يُنشأ حساب**:
 * بريدٌ عند المزوّد يكتبه من يشاء. والموقوفُ والمقفلُ ومن يُستردّ حسابُه يُردّون كما تردّهم كلمةُ المرور.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/FederatedSignIn.php
 */
final class SsoLinks
{
    public const LINKED = 'ربط حساب دخول خارجي';

    public const UNLINKED = 'فكّ حساب دخول خارجي';

    public const REFUSED = 'رُدّ دخول خارجي';

    private const TAKEN = 'ذلك الحساب مربوط بمستخدمٍ آخر هنا.';

    private const HAS_ONE = 'حسابك مربوط بحسابٍ هناك. فكّه أولاً لتربط غيره.';

    /** @return Collection<int, SsoIdentity> */
    public static function of(User $u): Collection
    {
        if (! SchemaCache::hasTable('sso_identities')) return new Collection;
        $q = SsoIdentity::query()->where('user_id', $u->id)->whereNotNull('subject_hash');
        $q->orderBy('created_at')->orderBy('id');

        return $q->get();
    }

    /** صاحبُ هذه الهويّة هنا، أو null @param array{subject: string, email: ?string} $who */
    public static function owner(array $who): ?User
    {
        $row = self::row($who['subject']);
        $u = $row === null ? null : User::query()->find($row->user_id);

        return $u instanceof User ? $u : null;
    }

    /** دخل بها، لا طرق ورُدّ @param array{subject: string, email: ?string} $who */
    public static function used(array $who): void
    {
        self::row($who['subject'])?->forceFill(['last_used_at' => now()])->save();
    }

    /** لمَ لا يدخل من أثبت المزوّدُ هويّته؟ أسبابُ باب كلمة المرور نفسُها */
    public static function refusal(User $u, string $ip): ?string
    {
        return match (true) {
            $u->isRecovering() => 'حسابك مغلق حتى يكتمل استرداده. افتح الرابط الذي وصل بريدك.',
            $u->isSuspended() => 'الحساب موقوف. راجع مالك النظام.',
            ! $u->isOpen() => 'انتهت صلاحية الحساب. راجع مالك النظام.',
            $u->locked_until !== null && now()->lt($u->locked_until) => 'الحساب مقفل مؤقتاً بعد محاولات فاشلة. أعد المحاولة بعد حين.',
            $u->allowed_ips && ! ip_allowed($ip, (string) $u->allowed_ips) => 'الدخول غير مسموح من عنوان الشبكة الحالي.',
            setting('security.lockdown') && ! hub_is_owner($u) => 'النظام في قفل طوارئ مؤقت، والدخول للمالكين فقط.',
            default => null,
        };
    }

    /** أيربط الآن؟ من يعرف كلمتَه غيرُه قد يكون هو الجالس: يبدّلها أوّلاً، وإلا بقي بابُه بعد تبديلها */
    public static function cannotLink(User $u): ?string
    {
        if (count(AccountHands::of((string) $u->id, AccountHands::people([(string) $u->id]))) > 1) return 'كلمة مرورك أو بريدك كتبه غيرك. غيّر كلمتك أولاً من ملفك، ثم اربط الحساب.';

        return self::of($u)->contains('issuer', Provider::issuer()) ? self::HAS_ONE : null;
    }

    /** @param array{subject: string, email: ?string} $who */
    public static function link(User $u, array $who): ?string
    {
        $row = DB::transaction(function () use ($u, $who): SsoIdentity|string {
            User::query()->lockForUpdate()->find($u->id);   // ربطان في لحظةٍ واحدة يلتقيان هنا، والثاني يقرأ ما كتبه الأوّل
            if (($no = self::cannotLink($u)) !== null) return $no;
            if (self::row($who['subject']) !== null) return self::TAKEN;
            try {
                $row = SsoIdentity::create(['user_id' => $u->id, 'issuer' => mb_substr(Provider::issuer(), 0, 190), 'subject_hash' => SsoIdentity::mark(Provider::issuer(), $who['subject']), 'hint' => self::hint($who['email'])]);
            } catch (UniqueConstraintViolationException) {
                return self::TAKEN;
            }
            // وما كُتب بين السؤال والكتابة من الاتصال نفسه لا يوقفه القفل: يبقى الأسبق
            if (self::of($u)->where('issuer', $row->issuer)->count() > 1) {
                DB::table('sso_identities')->where('id', $row->id)->delete();

                return self::HAS_ONE;
            }

            return $row;
        });
        if (is_string($row)) return $row;
        hub_audit(self::LINKED, 'users', $u->id, $u->name, ['after' => ['link' => $row->id, 'at' => $row->issuer, 'as' => $row->hint]]);
        hub_notify($u->id, 'security', 'رُبط حسابك هنا بحسابٍ عند «' . Provider::name() . '»' . ($row->hint ? ' (' . $row->hint . ')' : '') . '، ويُدخَل به من الآن. إن لم تكن أنت ففكّه من «جلساتي وأجهزتي» وغيّر كلمتك.');

        return null;
    }

    public static function unlink(User $u, string $id): bool
    {
        $row = self::of($u)->firstWhere('id', $id);
        if ($row === null) return false;
        // لا يُحذف: صفٌّ غائبٌ تعيده نسخةٌ احتياطيةٌ أُخذت قبل فكّه (`BackupReturn::AS_HERE`)، فيُفتح ما أُغلق
        $row->forceFill(['subject_hash' => null, 'ended_at' => now()])->save();
        hub_audit(self::UNLINKED, 'users', $u->id, $u->name, ['before' => ['link' => $row->id, 'at' => $row->issuer, 'as' => $row->hint]]);

        return true;
    }

    /** تبدّلت كلمتُه من خارجه أو استُردّ حسابُه: ما رُبط به قبلها ينتهي */
    public static function endAll(User $u): void
    {
        $n = 0;
        foreach (self::of($u) as $row) $n += (int) self::unlink($u, $row->id);
        if ($n > 0) hub_notify($u->id, 'security', 'فُكّ الحساب الخارجي الذي كان يُدخَل به حسابك. أعد ربطه من «جلساتي وأجهزتي» إن كنت تستعمله.');
    }

    private static function row(string $subject): ?SsoIdentity
    {
        $q = SsoIdentity::query();
        $q->where('subject_hash', SsoIdentity::mark(Provider::issuer(), $subject))->orderBy('id');

        return $q->first();
    }

    /** ما يعرف به صاحبُه أيَّ حسابٍ هو، ولا يكفي غيرَه */
    private static function hint(?string $mail): ?string
    {
        if ($mail === null || ! str_contains($mail, '@')) return null;

        return Str::limit(mb_substr($mail, 0, 2) . '…@' . Str::afterLast($mail, '@'), 100, '');
    }
}
