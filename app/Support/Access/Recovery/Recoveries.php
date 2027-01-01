<?php

namespace App\Support\Access\Recovery;

use App\Models\AccountRecovery;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\WebauthnCredential;
use App\Support\Access\Sso\SsoLinks;
use App\Support\Platform\PublicUrl;
use App\Support\Platform\TwoPeople;
use App\Support\Security\Escalation;
use App\Support\Security\Sessions;
use App\Support\Security\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/Recovery/{Recoveries,RecoveryUse,RecoveryTrail,RecoveryNews}.php
 *
 * **استردادُ حسابٍ ذي صلاحيةٍ ضاع هاتفُ صاحبه: لا يكتمل بمن بدأه.**
 *
 * يفتحه مديرُ مستخدمين فيُغلق الحسابُ وتنتهي جلساتُه، ويُخبَر صاحبُه وبيده رابطٌ يوقفه. ثم يوافق شخصٌ ثانٍ
 * لا يدخل حسابَ الأوّل ولا حسابَ صاحبه (`TwoPeople`)، فيصل صاحبَه رابطٌ لا يعمل قبل ساعتين. والرابطُ لا يُدخله: يسأله
 * كلمتَه ورمزَ تطبيقٍ جديد، فتبدأ الخطوتان من جديدٍ ويدخل من الباب المعتاد. ومن نسي كلمتَه أيضاً يستعيدها من بابها.
 *
 * والرابطُ لا يراه من فتح ولا من وافق: يُرسل إلى بريد الحساب وحدَه. وكلُّ محاولةٍ رُدّت تُكتب.
 */
final class Recoveries
{
    public const OPENED = 'فتح استرداد حساب';

    public const APPROVED = 'موافقة على استرداد حساب';

    public const FINISHED = 'اكتمال استرداد حساب';

    public const ENDED = 'إنهاء استرداد حساب';

    public const TURNED_AWAY = 'محاولة استرداد مردودة';

    public const FROM_SERVER = 'استرداد حساب المالك من الخادم';

    public const REASONS = [
        'yourself' => 'هذا حسابك. يفتح لك الاستردادَ غيرُك.',
        'not_two' => 'هذا الحساب لا يلزمه شخصان: فُكّ قفله من صفحته.',
        'no_second_step' => 'التحقق بخطوتين غير مفعَّل عليه، فلا شيء يُسترد. ومن نسي كلمته يستعيدها من شاشة الدخول.',
        'account_off' => 'الحساب موقوف أو محذوف أو انتهت مدته.',
        'already_open' => 'له استردادٌ مفتوح.',
        'no_mail' => 'البريد الصادر غير مضبوط، والرابط لا يصل صاحبه إلا به.',
        'one_hand' => 'أنت تدخل هذا الحساب أو كتبت بريده، فلستما شخصين. يتولاه غيرك.',
        'same_as_opener' => 'فتحه أنت، أو من تدخل حسابه أو يدخل حسابك، أو فتح أحدُكما حسابَ الآخر أو فتحهما واحد. يوافق عليه شخصٌ ثانٍ.',
        'nobody_second' => 'لا يوجد شخصٌ ثانٍ يحق له الموافقة. ولحساب المالك طريقٌ من الخادم بلا إطفاء الإعداد: دليل التشغيل، البند 19.',
        'opener_gone' => 'من فتحه لم يعد يملك ذلك. أوقفه وافتح غيره.',
        'over' => 'انتهى هذا الاسترداد.',
        'changed' => 'تغيّر ما كان على الشاشة. اقرأه من جديد ثم قرّر.',
        'words_short' => 'اكتب السبب وكيف تأكدت أنه هو، عشرة أحرف على الأقل لكلٍّ منهما.',
    ];

    public static function live(User $of): ?AccountRecovery
    {
        return ! RecoveryTerms::ready() ? null : AccountRecovery::open('user_id', (string) $of->id);
    }

    // ── الأوّل ──

    /** لمَ لا يفتحه؟ مفتاحٌ من `REASONS` */
    public static function cannotOpen(User $by, User $of): ?string
    {
        return match (true) {
            $by->is($of) => 'yourself',
            ! RecoveryTerms::holds($of) => 'not_two',
            self::live($of) !== null => 'already_open',
            ! $of->isOpen() => 'account_off',
            ! $of->totp_enabled => 'no_second_step',
            ! self::mailWorks() => 'no_mail',
            TwoPeople::samePerson($by, [(string) $of->id]) !== null => 'one_hand',
            self::others($by, $of) === [] => 'nobody_second',
            default => null,
        };
    }

    public static function open(User $by, User $of, string $reason, string $checked): ?string
    {
        [$reason, $checked] = [mb_substr(trim($reason), 0, 500), mb_substr(trim($checked), 0, 500)];
        $no = min(mb_strlen($reason), mb_strlen($checked)) < RecoveryTerms::LEAST_WORDS ? 'words_short' : null;
        $stop = Str::random(48);
        $made = null;
        $no ??= DB::transaction(function () use ($by, $of, $reason, $checked, $stop, &$made): ?string {
            $held = User::query()->lockForUpdate()->findOrFail($of->id);   // فاتحان معاً يلتقيان هنا
            if ($no = self::cannotOpen($by, $held)) return $no;
            $made = AccountRecovery::create(['user_id' => $held->id, 'state' => AccountRecovery::WAITING, 'email' => $held->email, 'opened_by' => $by->id, 'reason' => $reason,
                'checked' => $checked, 'stands_until' => now()->addHours(RecoveryTerms::ANSWER_HOURS), 'stop_hash' => hash('sha256', $stop)]);
            // قبل إغلاقه: ما يُرسل إلى حسابٍ مغلقٍ لا يصل
            hub_notify($held->id, 'security', 'فُتح استردادٌ لحسابك وأُغلق حتى يكتمل. إن لم تطلبه فأوقفه من الرابط الذي وصل بريدك.');
            self::shut($held, $made);

            return null;
        });
        if ($no !== null || $made === null) return self::turnedAway($by, $of, 'فتح', $no ?? 'over');

        Sessions::closeAll($of, 'فُتح استردادٌ للحساب');
        self::mail($made, 'account_recovery', 'فُتح في «' . self::app() . '» استردادٌ لحسابك بطلب «' . $by->name . '»، وأُغلق حسابك حتى يكتمل أو يُوقف.'
            . ' إن لم تطلبه فأوقفه الآن: ' . PublicUrl::route('recover.stop', $stop));
        hub_audit(self::OPENED, 'users', $of->id, $of->name, ['after' => ['recovery' => $made->id, 'reason' => $reason, 'checked' => $checked, 'until' => $made->stands_until?->toDateTimeString()]]);
        foreach (self::others($by, $of) as $id) hub_notify($id, 'security', 'ينتظر موافقةَ شخصٍ ثانٍ: استردادُ حساب «' . $of->name . '»، فتحه «' . $by->name . '».', 'users', $of->id);

        return null;
    }

    // ── الثاني ──

    public static function cannotApprove(User $by, AccountRecovery $r): ?string
    {
        $of = $r->user;
        $opener = $r->opened_by === null ? null : User::query()->find($r->opened_by);

        return match (true) {
            ! $r->isLive() || $r->state !== AccountRecovery::WAITING || $of === null => 'over',
            $by->is($of) => 'yourself',
            $opener === null || $opener->is($by) || TwoPeople::samePerson($by, [(string) $opener->id], makers: true) !== null => 'same_as_opener',
            TwoPeople::samePerson($by, [(string) $of->id]) !== null => 'one_hand',
            ! $opener->isOpen() || ! hub_flag($opener, 'users') || Escalation::beyondAccount($opener, $of) !== null => 'opener_gone',
            $of->email !== $r->email => 'changed',
            default => null,
        };
    }

    /** @param string $seen بصمةُ ما رآه (`AccountRecovery::seen`) */
    public static function approve(User $by, AccountRecovery $r, string $seen): ?string
    {
        $link = Str::random(48);
        $no = DB::transaction(function () use ($by, $r, $seen, $link): ?string {
            User::query()->lockForUpdate()->find($r->user_id);
            $row = self::held($r);
            if ($no = self::cannotApprove($by, $row)) return $no;
            if (! hash_equals($row->seen(), $seen)) return 'changed';
            self::allow($row, $link, (string) $by->id);

            return null;
        });
        if ($no !== null) return self::turnedAway($by, $r->user, 'موافقة', $no);
        self::sendLink($r = $r->refresh(), $link);
        hub_audit(self::APPROVED, 'users', $r->user_id, $r->user?->name, ['after' => ['recovery' => $r->id, 'works_at' => $r->works_at?->toDateTimeString()]]);
        if ($r->opened_by !== null) hub_notify($r->opened_by, 'security', 'وافق «' . $by->name . '» على استرداد حساب «' . $r->user?->name . '». وصل الرابطُ بريدَ صاحبه.', 'users', $r->user_id);

        return null;
    }

    private static function allow(AccountRecovery $row, string $link, ?string $by): void
    {
        $works = now()->addMinutes(RecoveryTerms::WAIT_MINUTES);
        $row->forceFill(['state' => AccountRecovery::APPROVED, 'approved_by' => $by, 'approved_at' => now(), 'works_at' => $works,
            'stands_until' => $works->copy()->addHours(RecoveryTerms::LINK_HOURS), 'link_hash' => hash('sha256', $link)])->save();
        self::shut(User::query()->findOrFail($row->user_id), $row);
    }

    // ── إنهاؤه قبل أن يكتمل ──

    /** يرفضه الثاني، أو يسحبه من فتحه. أيُّ من يحق له فتحُه يوقفه: الإيقافُ لا يفتح شيئاً */
    public static function end(User $by, AccountRecovery $r, string $reason): ?string
    {
        if (mb_strlen($reason = mb_substr(trim($reason), 0, 500)) < 3) return self::turnedAway($by, $r->user, 'إيقاف', 'words_short');

        return self::over($r, (string) $by->id, (string) $by->id === $r->opened_by ? AccountRecovery::STOPPED : AccountRecovery::REFUSED, $reason)
            ? null : self::turnedAway($by, $r->user, 'إيقاف', 'over');
    }

    /** صاحبُ الحساب من الرابط الذي وصله */
    public static function stopFor(string $token): ?AccountRecovery
    {
        return self::byHash('stop_hash', $token);
    }

    public static function stop(AccountRecovery $r): bool
    {
        return self::over($r, (string) $r->user_id, AccountRecovery::STOPPED, 'أوقفه صاحبُ الحساب من بريده');
    }

    private static function over(AccountRecovery $r, string $by, string $state, string $why): bool
    {
        $done = DB::transaction(function () use ($r, $by, $state, $why): bool {
            User::query()->lockForUpdate()->find($r->user_id);
            $row = self::held($r);
            if (! $row->isLive()) return false;
            $row->forceFill(['state' => $state, 'ended_by' => $by, 'ended_at' => now(), 'ended_reason' => $why, 'secret' => null, 'link_hash' => null])->save();
            DB::table('users')->where('id', $row->user_id)->update(['recovering_until' => null]);

            return true;
        });
        if (! $done) return false;
        hub_audit(self::ENDED, 'users', $r->user_id, $r->user?->name, ['user_id' => $by, 'after' => ['recovery' => $r->id, 'state' => $state, 'reason' => $why]]);
        foreach (array_filter([$r->opened_by, $r->approved_by, $r->user_id]) as $id) {
            if ($id !== $by) hub_notify($id, 'security', 'انتهى استردادُ حساب «' . $r->user?->name . '» قبل أن يكتمل: ' . $why . '. الحساب يفتح كما كان.', 'users', $r->user_id);
        }

        return true;
    }

    // ── صاحبُ الحساب ──

    public static function forLink(string $token): ?AccountRecovery
    {
        return self::byHash('link_hash', $token);
    }

    /** سرُّ التطبيق الجديد لهذا الاسترداد: يُصنع مرّةً، بعد أن يعمل الرابط */
    public static function secret(AccountRecovery $r): string
    {
        return DB::transaction(function () use ($r): string {
            $row = self::held($r);
            if ($row->secret === null) $row->forceFill(['secret' => Totp::secret()])->save();

            return (string) $row->secret;
        });
    }

    /** يفتح الخطوتين من جديدٍ ولا يُدخله. يعيد ما يُقال له إن لم يتمّ */
    public static function finish(AccountRecovery $r, string $password, string $code): ?string
    {
        $said = DB::transaction(function () use ($r, $password, $code): ?string {
            $q = User::query();
            $q->lockForUpdate();
            $u = $q->find($r->user_id);
            $row = self::held($r);
            if ($u === null || ! $row->isLive() || $row->state !== AccountRecovery::APPROVED || $u->email !== $row->email || $u->status !== User::STATUS_ACTIVE) return 'انتهى هذا الرابط.';
            if ($row->works_at?->isFuture()) return 'لا يعمل هذا الرابط قبل ' . $row->works_at->format('Y-m-d H:i') . '.';
            if (! Hash::check($password, (string) $u->password) || $row->secret === null || ! Totp::verifyOnce((string) $row->secret, $code, 'recover:' . $row->id)) {
                $row->forceFill(['tries' => $row->tries + 1])->save();

                return $row->tries >= RecoveryTerms::TRIES ? '' : 'كلمة المرور أو الرمز غير صحيح.';
            }
            $u->forceFill(['totp_secret_cipher' => $row->secret, 'totp_enabled' => true, 'recovery_codes' => null, 'failed_attempts' => 0, 'locked_until' => null, 'recovering_until' => null])->saveQuietly();
            $row->forceFill(['state' => AccountRecovery::USED, 'ended_by' => $u->id, 'ended_at' => now(), 'secret' => null, 'link_hash' => null])->save();

            return null;
        });
        if ($said === '') {
            self::over($r, (string) $r->user_id, AccountRecovery::STOPPED, 'محاولاتٌ خاطئة على الرابط');

            return 'توقّف هذا الاسترداد بعد محاولاتٍ خاطئة. اطلب غيره.';
        }
        if ($said !== null) {
            hub_audit(self::TURNED_AWAY, 'users', $r->user_id, $r->user?->name, ['user_id' => $r->user_id, 'after' => ['do' => 'رابط', 'why' => $said]]);

            return $said;
        }
        $u = User::query()->findOrFail($r->user_id);
        Sessions::closeAll($u, 'اكتمل استردادُ الحساب');
        // وما كان يُدخله بغير الكلمة يسقط: مفتاحُ مرورٍ على الهاتف الضائع، وحسابٌ خارجيٌّ مفتوحٌ فيه
        WebauthnCredential::query()->where('user_id', $u->id)->delete();
        SsoLinks::endAll($u);
        hub_audit(self::FINISHED, 'users', $u->id, $u->name, ['user_id' => $u->id, 'after' => ['recovery' => $r->id, 'totp_enabled' => true]]);
        hub_notify($u->id, 'security', 'اكتمل استردادُ حسابك: التحقق بخطوتين الآن على تطبيقك الجديد. اصنع رموز استردادٍ جديدة من ملفك، وأعد إضافة مفاتيح المرور والحساب الخارجي إن كنت تستعملهما. إن لم تكن أنت فأبلغ مسؤول النظام فوراً.');
        foreach (array_filter([$r->opened_by, $r->approved_by]) as $id) hub_notify($id, 'security', 'اكتمل استردادُ حساب «' . $u->name . '».', 'users', $u->id);

        return null;
    }

    // ── حين لا يكتمل شخصان، من الخادم: مالكٌ وحيد، أو مالكان ضاع أحدُهما ──

    /** @return array{0: ?string, 1: ?string} سببُ الردّ، أو الرابط */
    public static function fromServer(User $of, string $reason): array
    {
        if (! RecoveryTerms::ready()) return ['الترحيلات غير مكتملة: شغّل php artisan migrate', null];
        if (! hub_is_owner($of) || $of->status !== User::STATUS_ACTIVE || ! $of->totp_enabled) return ['هذا الأمر لحساب مالكٍ نشط فعّل التحقق بخطوتين.', null];
        if (($by = self::whoCanInstead($of)) !== null) return ['لا يلزم الخادم: يستردّه «' . $by->name . '» من صفحة الحساب.', null];
        if (mb_strlen($reason = mb_substr(trim($reason), 0, 500)) < RecoveryTerms::LEAST_WORDS) return ['اكتب السبب بعشرة أحرفٍ على الأقل: --reason="..."', null];

        [$link, $stop] = [Str::random(48), Str::random(48)];
        $row = DB::transaction(function () use ($of, $reason, $link, $stop): AccountRecovery {
            User::query()->lockForUpdate()->findOrFail($of->id);
            AccountRecovery::live('user_id', (string) $of->id)->reorder()->update(['state' => AccountRecovery::STOPPED, 'ended_at' => now(), 'ended_reason' => 'حلّ محلَّه استردادٌ من الخادم', 'link_hash' => null]);
            $row = AccountRecovery::create(['user_id' => $of->id, 'state' => AccountRecovery::WAITING, 'email' => $of->email, 'reason' => $reason, 'checked' => 'من يملك الخادم، من سطر الأوامر',
                'stands_until' => now()->addHour(), 'stop_hash' => hash('sha256', $stop)]);
            hub_notify($of->id, 'security', 'فُتح استردادٌ لحسابك من الخادم. إن لم تطلبه فأوقفه من الرابط الذي وصل بريدك، وافحص من يدخل الخادم.');
            self::allow($row, $link, null);

            return $row;
        });
        Sessions::closeAll($of, 'استردادٌ من الخادم');
        self::sendLink($row, $link, ' إن لم تطلبه فأوقفه: ' . PublicUrl::route('recover.stop', $stop));
        hub_audit(self::FROM_SERVER, 'users', $of->id, $of->name, ['after' => ['recovery' => $row->id, 'reason' => $reason, 'works_at' => $row->works_at?->toDateTimeString()]]);
        foreach (hub_user_admins() as $id) if ($id !== $of->id) hub_notify($id, 'security', 'فُتح من الخادم استردادٌ لحساب المالك «' . $of->name . '»: ' . $reason, 'users', $of->id);

        return [null, PublicUrl::route('recover.show', $link)];
    }

    /**
     * من يستردّ حسابَ هذا المالك من الموقع؟ بلا الإعداد مالكٌ آخر وحدَه، ومعه مالكٌ يجد ثانياً يوافقه. و`null` تفتح طريقَ
     * الخادم: فلا يُطفأ الإعدادُ لأجل حسابٍ واحد.
     */
    private static function whoCanInstead(User $of): ?User
    {
        $q = User::query()->with('role')->where('status', User::STATUS_ACTIVE)->where('id', '!=', $of->id)->whereHas('role', fn ($q) => $q->where('is_owner', true));

        $q->orderBy('id');

        return $q->get()->first(fn (User $u) => ! RecoveryTerms::holds($of)
            || ($u->isOpen() && self::mailWorks() && TwoPeople::samePerson($u, [(string) $of->id]) === null && self::others($u, $of) !== []));
    }

    // ── داخليّ ──

    private static function held(AccountRecovery $r): AccountRecovery
    {
        $q = AccountRecovery::query();
        $q->lockForUpdate();

        return $q->findOrFail($r->id);
    }

    /** من يحق له أن يكون الثاني @return list<string> */
    private static function others(User $by, User $of): array
    {
        $q = User::query()->with('role')->where('status', User::STATUS_ACTIVE);
        $q->whereNotIn('id', [$by->id, $of->id])->orderBy('id');

        return $q->get()->filter(fn (User $u) => $u->isOpen() && hub_flag($u, 'users') && Escalation::beyondAccount($u, $of) === null && Escalation::shares($u, $of)
                && TwoPeople::samePerson($u, [(string) $by->id], makers: true) === null && TwoPeople::samePerson($u, [(string) $of->id]) === null)->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
    }

    private static function shut(User $of, AccountRecovery $r): void
    {
        DB::table('users')->where('id', $of->id)->update(['recovering_until' => $r->stands_until]);
    }

    private static function byHash(string $column, string $token): ?AccountRecovery
    {
        return ! RecoveryTerms::ready() || strlen($token) !== 48 ? null : AccountRecovery::open($column, hash('sha256', $token));
    }

    private static function sendLink(AccountRecovery $r, string $link, string $and = ''): void
    {
        self::mail($r, 'account_recovery', 'رابطُ استرداد حسابك في «' . self::app() . '»: ' . PublicUrl::route('recover.show', $link)
            . ' يعمل من ' . $r->works_at?->format('Y-m-d H:i') . ' حتى ' . $r->stands_until?->format('Y-m-d H:i') . '، ويسألك كلمةَ مرورك ورمزَ تطبيقٍ جديد. لا تعطه أحداً.' . $and);
    }

    private static function mail(AccountRecovery $r, string $kind, string $text): void
    {
        OutboxMessage::create(['kind' => $kind, 'channel' => 'mail', 'target' => $r->email, 'text' => $text, 'state' => 'queued', 'created_at' => now()]);
    }

    private static function mailWorks(): bool
    {
        return ! in_array((string) config('mail.default'), ['', 'log', 'array'], true);
    }

    private static function app(): string
    {
        return Str::limit((string) setting('app.name', config('app.name')), 60);
    }

    private static function turnedAway(User $by, ?User $of, string $do, string $why): string
    {
        hub_audit(self::TURNED_AWAY, 'users', $of?->id, $of?->name, ['user_id' => $by->id, 'after' => ['do' => $do, 'why' => self::REASONS[$why] ?? $why]]);

        return $why;
    }
}
