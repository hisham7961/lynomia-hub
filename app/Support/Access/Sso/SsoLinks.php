<?php

namespace App\Support\Access\Sso;

use App\Models\SsoIdentity;
use App\Models\User;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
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

    /** @return Collection<int, SsoIdentity> */
    public static function of(User $u): Collection
    {
        if (! SchemaCache::hasTable('sso_identities')) return new Collection;
        $q = SsoIdentity::query()->where('user_id', $u->id);
        $q->orderBy('created_at')->orderBy('id');

        return $q->get();
    }

    /** صاحبُ هذه الهويّة هنا، أو null @param array{subject: string, email: ?string} $who */
    public static function owner(array $who): ?User
    {
        $row = self::row($who['subject']);
        $u = $row === null ? null : User::query()->find($row->user_id);
        if ($row === null || ! $u instanceof User) return null;
        $row->forceFill(['last_used_at' => now()])->save();

        return $u;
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
        if ($u->password_set_by !== null && (string) $u->password_set_by !== (string) $u->id) return 'كلمة مرورك وضعها غيرك. غيّرها أولاً من ملفك، ثم اربط الحساب.';

        return self::of($u)->contains('issuer', Provider::issuer()) ? 'حسابك مربوط بحسابٍ هناك. فكّه أولاً لتربط غيره.' : null;
    }

    /** @param array{subject: string, email: ?string} $who */
    public static function link(User $u, array $who): ?string
    {
        if (($no = self::cannotLink($u)) !== null) return $no;
        if (self::row($who['subject']) !== null) return 'ذلك الحساب مربوط بمستخدمٍ آخر هنا.';
        try {
            $row = SsoIdentity::create(['user_id' => $u->id, 'issuer' => mb_substr(Provider::issuer(), 0, 190), 'subject_hash' => SsoIdentity::mark(Provider::issuer(), $who['subject']), 'hint' => self::hint($who['email'])]);
        } catch (UniqueConstraintViolationException) {
            return 'ذلك الحساب مربوط بمستخدمٍ آخر هنا.';
        }
        hub_audit(self::LINKED, 'users', $u->id, $u->name, ['after' => ['link' => $row->id, 'at' => $row->issuer, 'as' => $row->hint]]);
        hub_notify($u->id, 'security', 'رُبط حسابك هنا بحسابٍ عند «' . Provider::name() . '»' . ($row->hint ? ' (' . $row->hint . ')' : '') . '، ويُدخَل به من الآن. إن لم تكن أنت ففكّه من «جلساتي وأجهزتي» وغيّر كلمتك.');

        return null;
    }

    public static function unlink(User $u, string $id): bool
    {
        $row = self::of($u)->firstWhere('id', $id);
        if ($row === null) return false;
        $row->delete();
        hub_audit(self::UNLINKED, 'users', $u->id, $u->name, ['before' => ['link' => $row->id, 'at' => $row->issuer, 'as' => $row->hint]]);

        return true;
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
