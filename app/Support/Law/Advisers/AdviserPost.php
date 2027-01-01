<?php

namespace App\Support\Law\Advisers;

use App\Models\AdviserEngagement;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Support\Platform\PublicUrl;

/** ما يصل المستشارَ خارج صفحته: رسالةٌ تقول إنّ شيئاً ينتظره، ولا تقول عمَّ هو. وما يصل الفريقَ منه إشعارٌ كذلك */
final class AdviserPost
{
    public const KIND = 'adviser';

    public static function shared(User $to): void
    {
        self::send($to, 'سُلِّمت إليك أوراقٌ جديدة');
    }

    public static function asked(User $to): void
    {
        self::send($to, 'وُجِّه إليك سؤال');
    }

    /** بلا اسم الموضوع ولا ما كُتب: الإشعارُ يقرؤه من فقد إذنَه بعده */
    public static function told(AdviserEngagement $e, ?string $who, string $what): void
    {
        $u = $who === null ? null : User::with('role')->find($who);
        if ($u === null || ! AdviserScope::manages($u, (string) $e->company_id)) return;
        [$module, $record] = AdviserScope::folder($e);
        hub_notify($u->id, self::KIND, $e->name . ': ' . $what . '. تجده في «المستشارون».', $module, $record);
    }

    private static function send(User $to, string $what): void
    {
        OutboxMessage::create(['kind' => self::KIND, 'channel' => 'mail', 'target' => $to->email, 'state' => 'queued', 'created_at' => now(),
            'text' => $what . ' في «' . hub_fit((string) setting('app.name', config('app.name')), 60) . '». ادخل إلى حسابك لتفتحه: ' . PublicUrl::route('adviser.home')]);
    }
}
