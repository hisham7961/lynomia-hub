<?php

namespace App\Support\Collaboration;

use App\Models\HubNotification;
use App\Models\OutboxMessage;
use App\Models\PushToken;
use App\Models\User;
use App\Support\Mobile\PushService;
use App\Support\Platform\PublicUrl;
use Illuminate\Support\Carbon;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Notifications/Channels/ChannelRegistry.php وRuleResolver.php
 *
 * **أيُّ قناةٍ لأيِّ نوع؟** اختيارُ الشخص نفسِه فوق الجرس الذي يصله دائماً، ويُحفظ في `prefs.channels`.
 *
 * من لم يختر فعلى حاله: الدفعُ لكلِّ نوع، وتلجرام والبريد كما تحدّدهما القاعدةُ أو الموجز. وما يصل
 * باختياره على الجوال أو تلجرام أو البريد لا يحمل نصَّ الإشعار: عنوانُ نوعه ورابطُه، فيُقرأ في النظام
 * بحقِّ قارئه. والحرجُ (`NotificationUrgency`) لا يُطفئه اختيار.
 */
final class NotificationChannels
{
    public const CHANNELS = ['push' => 'الجوال', 'tg' => 'تلجرام', 'mail' => 'البريد'];

    /** النوع ← [اسمه، ما يصل عليه من لم يختر] */
    public const TYPES = [
        'work' => ['إسنادُ العمل ومواعيدُه', ['push']],
        'approval' => ['الموافقات والتواقيع والإقرارات', ['push']],
        'dm' => ['الرسائل المباشرة', ['push']],
        'mention' => ['الإشارات والردود والتفاعلات', ['push']],
        'alert' => ['تنبيهات الأعمال والأعطال', ['push']],
        'rule' => ['قواعد التنبيه، على القنوات التي تحددها القاعدة', ['push', 'tg', 'mail']],
        'digest' => ['التقرير التنفيذي الدوري', ['push', 'tg']],
        'brief' => ['موجز الأسبوع', ['push']],
        'security' => ['الأمن', ['push']],
    ];

    /** نوعٌ لا يُطفأ دفعُه إلى الجوال */
    private const LOCKED = ['security' => ['push']];

    /** ما لا يصل إلا المالكين */
    private const OWNERS = ['digest', 'brief'];

    /** جذرُ النوع ← نوعُه في الشاشة. وما لم يُذكر فمن العمل */
    private const OF = [
        'approval' => 'approval', 'approval_due' => 'approval', 'approval_turn' => 'approval', 'sign' => 'approval', 'policy' => 'approval', 'ack' => 'approval',
        'dm' => 'dm', 'mention' => 'mention', 'reply' => 'mention', 'react' => 'mention',
        'alert' => 'alert', 'budget' => 'alert', 'flow' => 'alert', 'error' => 'alert', 'auditor-off' => 'alert',
        'rule' => 'rule', 'digest' => 'digest', 'exec_brief' => 'brief', 'sec' => 'security', 'security' => 'security',
    ];

    /** ما يصفّ مُرسلُه رسالتَه في الصادر بنفسه، فلا تُصفّ ثانيةً من هنا */
    public const OWN_SENDER = ['rule', 'digest'];

    private const KEEP = 60;

    /** @var array<string, array{?User, int}> */
    private array $people = [];

    public static function typeOf(?string $kind): string
    {
        return self::OF[self::root($kind)] ?? 'work';
    }

    public static function root(?string $kind): string
    {
        return explode(':', (string) $kind, 2)[0];
    }

    /** صاحبُ الإشعار بتفضيلاته: يُقرأ مرّةً في الطلب، ويُنسى حين يُحفظ وبعد دقيقةٍ في عمليّةٍ طويلة */
    public static function person(mixed $id): ?User
    {
        $id = (string) $id;
        if ($id === '') return null;
        $memo = app(self::class);
        $t = now()->getTimestamp();
        $had = $memo->people[$id] ?? null;
        if ($had === null || $t < $had[1] || $t - $had[1] >= self::KEEP) {
            $memo->people[$id] = $had = [User::select('id', 'prefs', 'notify_prefs', 'status', 'expires_at', 'deleted_at', ...(hub_has_col('users', 'account_type') ? ['account_type'] : []))->find($id), $t];
        }

        return $had[0];
    }

    public static function forget(): void
    {
        app()->forgetInstance(self::class);
    }

    /** أيصل هذا النوعُ صاحبَه على هذه القناة؟ */
    public static function wants(?User $u, ?string $kind, string $channel): bool
    {
        return self::has($u, self::typeOf($kind), $channel);
    }

    /**
     * أيُرسل الدفعُ الآن؟ يُطفئه اختيارُ صاحبه، ويؤجّله الهدوء إلى نهايته (صفٌّ في الصادر يُفرَج عنه مرّة).
     * والحرجُ لا يُطفأ ولا يؤجَّل.
     */
    public static function pushNow(HubNotification $n): bool
    {
        if ($n->urgent) return true;
        if (! self::wants(self::person($n->user_id), $n->kind, 'push')) return false;
        if (($until = QuietHours::until()) === null || ! hub_has_col('outbox', 'held_until')) return true;

        self::enqueue($n, 'push', PushService::titleFor($n->kind), $until);

        return false;
    }

    /** ما طلب صاحبُه صراحةً أن يصله على تلجرامه أو بريده، من غير القواعد والموجزات التي ترسل بنفسها */
    public static function also(HubNotification $n): void
    {
        if (! $n->user_id || in_array(self::root($n->kind), self::OWN_SENDER, true) || ! hub_has_col('outbox', 'notification_id')) return;
        $u = self::person($n->user_id);
        if ($u === null || ! $u->isOpen()) return;
        foreach (array_intersect(['tg', 'mail'], self::chosen($u)[self::typeOf($n->kind)] ?? []) as $ch) {
            if (self::closed($u, $ch) !== null) continue;
            self::enqueue($n, $ch, PushService::titleFor($n->kind) . "\n" . PublicUrl::route('notifications.go', ['id' => $n->id]));
        }
    }

    /** لماذا لا تعمل هذه القناةُ لهذا الشخص؟ null إن كانت تعمل */
    public static function closed(User $u, string $channel): ?string
    {
        return match ($channel) {
            'push' => PushToken::active()->where('user_id', $u->id)->exists() ? null : 'لا جهازَ مسجَّلاً لك بعد. يبدأ الدفعُ حين تدخل من التطبيق.',
            'tg' => (string) setting('notify.tg_token', '') === '' ? 'لم يُضبط بوتُ تلجرام في النظام.'
                : (filled(((array) $u->notify_prefs)['tg'] ?? null) ? null : 'اكتب معرّفَ محادثتك في «وجهات التنبيه» من ملفك.'),
            default => in_array((string) config('mail.default'), ['log', 'array'], true) ? 'لم يُضبط بريدُ النظام.' : null,
        };
    }

    /**
     * ما تعرضه الشاشتان: كلُّ نوعٍ يصل هذا الشخصَ وقنواتُه الآن.
     *
     * @return array{channels: list<array{key: string, label: string, closed: ?string}>, types: list<array{key: string, label: string, on: list<string>, locked: list<string>}>, quiet: array{on: bool, from: int, to: int}}
     */
    public static function sheet(User $u): array
    {
        $types = [];
        foreach (self::typesOf($u) as $key) {
            $locked = self::LOCKED[$key] ?? [];
            $types[] = ['key' => $key, 'label' => self::TYPES[$key][0], 'locked' => $locked,
                'on' => array_values(array_filter(array_keys(self::CHANNELS), fn ($c) => in_array($c, $locked, true) || self::has($u, $key, $c)))];
        }
        $channels = [];
        foreach (self::CHANNELS as $c => $label) $channels[] = ['key' => $c, 'label' => $label, 'closed' => self::closed($u, $c)];

        return ['channels' => $channels, 'types' => $types, 'quiet' => QuietHours::window()];
    }

    /**
     * ما يُحفظ بعد اختيارٍ جديد: النوعُ المذكورُ وحدَه يتغيّر، وما طابق حالَ من لم يختر لا يُكتب.
     * وقناةٌ لا تعمل اليوم لصاحبها لا تُعرض عليه، فيبقى اختيارُه فيها كما كان.
     *
     * @param  array<array-key, mixed>  $sent
     * @return array<string, list<string>>
     */
    public static function choose(User $u, array $sent): array
    {
        $shut = array_filter(['tg', 'mail'], fn ($c) => self::closed($u, $c) !== null);
        $out = self::chosen($u);
        foreach (self::typesOf($u) as $key) {
            if (! array_key_exists($key, $sent)) continue;
            $asked = array_map('strval', array_filter((array) $sent[$key], 'is_scalar'));
            $on = array_values(array_filter(array_keys(self::CHANNELS), fn ($c) => in_array($c, self::LOCKED[$key] ?? [], true)
                || (in_array($c, $shut, true) ? self::has($u, $key, $c) : in_array($c, $asked, true))));
            if ($on === self::TYPES[$key][1]) unset($out[$key]);
            else $out[$key] = $on;
        }

        return $out;
    }

    private static function has(?User $u, string $type, string $channel): bool
    {
        return in_array($channel, ($u === null ? null : self::chosen($u)[$type] ?? null) ?? self::TYPES[$type][1], true);
    }

    /** @return array<string, list<string>> */
    private static function chosen(User $u): array
    {
        $out = [];
        foreach ((array) (((array) $u->prefs)['channels'] ?? []) as $type => $on) {
            if (isset(self::TYPES[$type]) && is_array($on)) $out[(string) $type] = array_values(array_intersect(array_keys(self::CHANNELS), $on));
        }

        return $out;
    }

    /** @return list<string> */
    private static function typesOf(User $u): array
    {
        return array_values(array_filter(array_keys(self::TYPES), fn ($k) => ! in_array($k, self::OWNERS, true) || hub_is_owner($u)));
    }

    private static function enqueue(HubNotification $n, string $channel, string $text, ?Carbon $until = null): void
    {
        OutboxMessage::create(['user_id' => $n->user_id, 'kind' => $n->kind, 'channel' => $channel, 'notification_id' => $n->id,
            'text' => $text, 'state' => 'queued', 'urgent' => $n->urgent, 'held_until' => $until, 'created_at' => now()]);
    }
}
