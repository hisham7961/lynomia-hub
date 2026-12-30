<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Hooks\Door;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\Messages;
use App\Support\Connect\Said;
use App\Support\Platform\SchemaCache;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * **حياةُ عنوانِ رسائل**: ينشئه شخص، يرى عنوانَه وسرَّه مرّةً ويُدخلهما بيده عند المزوّد. لا يُسأل مزوّدٌ هنا، ولا يستطيع
 * Hub أن يشغّل الرسائلَ عنده.
 *
 * العنوانُ لمصدرٍ واحد، ومنه لشركةٍ واحدة. وينتهي بانتهاء إسناده: ما يصل بعدها ليس لمن أُسند إليه بعده.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/HookDesk.php
 */
final readonly class HookDesk
{
    public const AUDIT = 'عنوان رسائل مصدر';

    /** السرُّ السابقُ يبقى صالحاً هذه المدّةَ بجانب الجديد: رسائلُ وقّعها في الطريق، والمزوّدُ يُخبَر باليد */
    public const OVERLAP_HOURS = 48;

    private const SHORTEST_SECRET = 12;

    public function __construct(private Manifests $manifests) {}

    /** ما يقوله موصلُ هذا المصدر عن الرسائل، أو null حيث لا يرسل شيئاً */
    public function messagesOf(ConnectSource $source): ?Messages
    {
        $account = ConnectAccount::query()->find($source->connect_account_id);
        if ($account === null || $account->origin === ConnectAccount::FILE) return null;

        try {
            return Messages::of($this->manifests->of($account));
        } catch (Refused) {
            return null;
        }
    }

    /** @throws NotSo */
    public function make(ConnectSource $source, User $by): ShownOnce
    {
        $messages = $this->messagesOf($source) ?? throw NotSo::because('no_messages_from_there');
        $name = Door::newName();
        $secret = $messages->secret === Messages::OURS ? Str::random(48) : null;

        $hook = DB::transaction(function () use ($source, $by, $name, $secret): ConnectHook {
            // الحسابُ ثمّ المصدر، كما يقفلهما من يُنهيهما. فللمصدر عنوانٌ واحدٌ مهما ضُغط الزرّ
            $account = ConnectAccount::whereKey($source->connect_account_id)->lockForUpdate()->first();
            $now = ConnectSource::whereKey($source->id)->lockForUpdate()->first();
            if ($account === null || $now === null || $now->state !== ConnectSource::GIVEN || $account->isOver()) throw NotSo::because('source_is_over');
            if (ConnectHook::where('live_source', $now->id)->exists()) throw NotSo::because('has_a_door');

            $hook = ConnectHook::query()->create([
                'company_id' => (string) $now->company_id, 'connect_source_id' => (string) $now->id, 'door' => Door::digest($name), 'ends_with' => substr($name, -4), 'sealed' => $secret,
                'secret_at' => $secret === null ? null : now(), 'state' => $secret === null ? ConnectHook::WAITS : ConnectHook::OPEN, 'opened_at' => $secret === null ? null : now(), 'made_by' => (string) $by->id,
            ]);
            $this->written($hook, 'door_made', $by);

            return $hook;
        }, 3);

        return new ShownOnce($hook, route('hook.receive', ['token' => $name]), $secret);
    }

    /**
     * سرٌّ آخر. وما وُقّع بالسابق يدخل حيناً، إلا حيث قد يعرفه غيرُنا.
     *
     * @param  ?string  $given  الذي يعطيه المزوّد، حيث هو من يصنعه
     *
     * @throws NotSo
     */
    public function changeSecret(ConnectHook $hook, #[SensitiveParameter] ?string $given, bool $isKnownToOthers, int $seen, User $by): ShownOnce
    {
        $messages = $this->messagesOf(ConnectSource::query()->findOrFail($hook->connect_source_id)) ?? throw NotSo::because('no_messages_from_there');
        $isOurs = $messages->secret === Messages::OURS;
        $given = $given === null ? null : trim($given);
        if ($isOurs && $given !== null) throw NotSo::because('secret_is_made_here');
        if (! $isOurs && ($given === null || ! WhatWasTyped::isASecret($given) || strlen($given) < self::SHORTEST_SECRET)) throw NotSo::because('door_secret_unfit');

        $secret = $given ?? Str::random(48);
        $now = $this->move($hook, $seen, function (ConnectHook $now) use ($secret, $isKnownToOthers, $by): void {
            if ($now->state === ConnectHook::CLOSED) throw NotSo::because('door_is_closed');
            $hadOne = $now->sealed !== null && $now->sealed !== $secret && ! $isKnownToOthers;
            $now->fill([
                'sealed_before' => $hadOne ? $now->sealed : null, 'before_until' => $hadOne ? now()->addHours(self::OVERLAP_HOURS) : null, 'sealed' => $secret, 'secret_at' => now(),
                'state' => $now->state === ConnectHook::WAITS ? ConnectHook::OPEN : $now->state, 'opened_at' => $now->opened_at ?? now(),
            ]);
            $this->written($now, 'door_secret_changed', $by, ['ends_at_once' => ! $hadOne]);
        });

        return new ShownOnce($now, null, $isOurs ? $secret : null);
    }

    /** من يطرق يُقال له ما يقوله عنوانٌ غيرُ موجود. والقراءةُ في مواعيدها تستمرّ */
    public function pause(ConnectHook $hook, int $seen, User $by): ConnectHook
    {
        return $this->move($hook, $seen, function (ConnectHook $now) use ($by): void {
            if ($now->state !== ConnectHook::OPEN) throw NotSo::because('door_is_not_open');
            $now->state = ConnectHook::PAUSED;
            $this->written($now, 'door_paused', $by);
        });
    }

    public function open(ConnectHook $hook, int $seen, User $by): ConnectHook
    {
        return $this->move($hook, $seen, function (ConnectHook $now) use ($by): void {
            if ($now->state !== ConnectHook::PAUSED) throw NotSo::because('door_is_not_paused');
            // لم يكن يصل شيءٌ وهو موقوف، فيُعدّ السكوتُ من الآن
            $now->fill(['state' => ConnectHook::OPEN, 'opened_at' => now()]);
            $this->written($now, 'door_opened', $by);
        });
    }

    /** نهائيّاً: العنوانُ لا يقود إلى شيء، والسرّان ذهبا، وما كان ينتظر يُترك بلا قراءة */
    public function close(ConnectHook $hook, int $seen, User $by): ConnectHook
    {
        return $this->move($hook, $seen, function (ConnectHook $now) use ($by): void {
            if ($now->state === ConnectHook::CLOSED) throw NotSo::because('door_is_closed');
            $this->shut($now, 'door_is_closed', $by);
        });
    }

    /**
     * انتهى إسنادُ هذه المصادر أو حسابُها. في معاملة من يُنهيها.
     *
     * @param  list<string>  $sources
     */
    public function endWith(array $sources, User $by): void
    {
        // نسخةٌ لم تُرحَّل قاعدتُها بعد
        if (! SchemaCache::hasTable('connect_hooks')) return;
        foreach (ConnectHook::whereIn('live_source', $sources)->orderBy('id')->lockForUpdate()->get() as $hook) {
            $this->shut($hook, 'source_taken_away', $by);
            $hook->lock_version++;
            $hook->save();
        }
    }

    private function shut(ConnectHook $now, string $why, User $by): void
    {
        $now->fill(['state' => ConnectHook::CLOSED, 'sealed' => null, 'sealed_before' => null, 'before_until' => null, 'closed_at' => now(), 'closed_by' => (string) $by->id]);
        ConnectDelivery::where('connect_hook_id', $now->id)->whereIn('state', [...ConnectDelivery::LIVE, ConnectDelivery::SET_ASIDE])
            ->update(['state' => ConnectDelivery::DROPPED, 'why' => $why, 'detail' => null, 'sealed' => null, 'lease' => null, 'lease_until' => null, 'worked_at' => now()]);
        $this->written($now, 'door_closed', $by);
    }

    /** @param  Closure(ConnectHook): void  $change */
    private function move(ConnectHook $hook, int $seen, Closure $change): ConnectHook
    {
        return DB::transaction(static function () use ($hook, $seen, $change): ConnectHook {
            $now = ConnectHook::whereKey($hook->id)->lockForUpdate()->firstOrFail();
            if ($seen !== $now->lock_version) throw NotSo::because('changed_meanwhile');
            $change($now);
            $now->lock_version++;
            $now->save();

            return $now;
        }, 3);
    }

    /**
     * قيدٌ لشركة المصدر، وسطرٌ بجانب ما تغيّر غيرُه من الحساب عند من يملكه.
     *
     * @param  array<string, scalar>  $facts
     */
    private function written(ConnectHook $hook, string $what, User $by, array $facts = []): void
    {
        $source = ConnectSource::query()->findOrFail($hook->connect_source_id);
        hub_audit(self::AUDIT, Keepers::MODULE, null, $source->name, [
            'user_id' => (string) $by->id, 'company_id' => $hook->company_id,
            'after' => ['what' => Said::of('changes', $what), 'source' => (string) $source->id, 'ends_with' => $hook->ends_with] + $facts,
        ]);
        $state = (string) ConnectAccount::query()->whereKey($source->connect_account_id)->value('state');
        ConnectChange::query()->create([
            'company_id' => (string) $source->held_by, 'connect_account_id' => (string) $source->connect_account_id, 'what' => $what, 'state_before' => $state, 'state_after' => $state,
            'facts' => ['source' => (string) $source->id] + array_filter($facts), 'by' => (string) $by->id, 'at' => now(),
        ]);
    }
}
