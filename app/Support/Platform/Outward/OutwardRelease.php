<?php

namespace App\Support\Platform\Outward;

use App\Models\Flow;
use App\Models\OutboxMessage;
use App\Models\OutwardDecision as Decision;
use App\Models\SignRequest;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\Integrations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * **ما أُوقف حتى ينظر فيه المالك:** يُبلَّغ به، ويقرأ ما سيخرج وإلى أين، ويُفرج عنه فيصير قرارَه، ويخرج ما انتظر. ولا يُفرج عن
 * غير ما قرأه: إن تغيّر بين القراءة والضغط رُدّ إليه.
 */
final class OutwardRelease
{
    public const AUDIT = 'إفراج عن إرسال موقوف';

    private const MOST = 50;

    /** يُبلَّغ المالكون مرّةً لكلِّ ما أُوقف */
    public static function held(Model $m): void
    {
        self::raise(self::key($m), Outward::label($m), 'تغيّر ما يرسله أو وجهتُه ولم يُسجَّل من غيّره.');
    }

    /** رسالةٌ وُقفت: ما يرسلها إن كان هو المتغيّر، وإلا فهي نفسُها */
    public static function message(OutboxMessage $m, string $why): void
    {
        if ($why === Outward::HELD && ($of = self::sender($m)) !== null) self::held($of);
        elseif ($why === Outward::GONE) self::raise(self::goneKey($m), 'رسائلُ مسارٍ حُذف', 'صفّها قبل أن يُحذف ولم تخرج.');   // بلاغٌ واحدٌ للمسار مهما كثرت
        elseif ($why !== Outward::STOPPED) self::raise('outward:outbox:' . $m->id, 'رسالة', 'قرارُ إرسالها كان لوجهةٍ أو لنصٍّ غيرِ ما فيها الآن.');
    }

    /** قُرّر من جديد فزال سببُ البلاغ */
    public static function told(Model $m): void
    {
        AlertEngine::settle(self::key($m));
    }

    /**
     * ما ينتظر نظرَ المالك الآن
     *
     * @return list<array{kind: string, id: string, type: string, name: string, seen: string, lines: list<string>, waiting: int}>
     */
    public static function waiting(): array
    {
        if (! Outward::ready()) return [];
        [$out, $shown] = [[], []];
        $failed = OutboxMessage::query()->where('state', 'failed')->where('error', Outward::HELD)->whereNotNull('outward_for')->orderBy('id')->limit(1000)->pluck('outward_for')->countBy()->all();
        foreach ([Webhook::query()->where('active', true), Flow::query()->where('enabled', true), SignRequest::query()->where(fn ($q) => $q->whereIn('id', self::requests()))] as $q) {
            foreach ($q->oldest('id')->get()->chunk(200) as $some) {
                $last = Outward::lasts(Outward::RUNS[$some->first()::class], $some->modelKeys());
                foreach ($some as $m) {
                    // ما لا قرارَ له قطّ يعمل ويُكتب من أين جاء حين يرسل
                    if (! isset($last[(string) $m->getKey()]) || ! Outward::runs($m) || Outward::judged($m, $last[(string) $m->getKey()]) !== null) continue;
                    $shown[] = Outward::waits($m);
                    $out[] = ['kind' => Outward::RUNS[$m::class], 'id' => (string) $m->getKey(), 'type' => match (true) {
                        $m instanceof Webhook => 'رابط صادر', $m instanceof Flow => 'مسار آلي', default => 'طلب توقيع',
                    }, 'name' => Outward::label($m), 'seen' => Outward::digest($m), 'lines' => self::lines($m),
                        'waiting' => $m instanceof Webhook ? WebhookDelivery::query()->where('webhook_id', $m->getKey())->where('state', 'failed')->where('error', Outward::HELD)->count() : ($failed[Outward::waits($m)] ?? 0)];
                }
            }
        }
        foreach ([...self::loose($shown), ...self::orphans()->oldest('created_at')->oldest('id')->get()->take(self::MOST)] as $m) {
            $out[] = ['kind' => 'outbox', 'id' => (string) $m->id, 'type' => 'رسالة', 'name' => (string) $m->kind, 'seen' => self::print($m),
                'lines' => ['إلى: ' . ($m->target ?: 'القناة العامة'), Integrations::outboxPreview((string) $m->kind, (string) $m->text)], 'waiting' => 1];
        }

        return $out;
    }

    /**
     * يفرج عنه بقرار من ضغط. `false` تغيّر منذ قرأه، أو لم يعد موقوفاً
     *
     * @param  string  $seen  بصمةُ ما عُرض عليه
     */
    public static function release(User $by, string $kind, string $id, string $seen): bool
    {
        $name = DB::transaction(function () use ($by, $kind, $id, $seen): ?string {
            if ($kind === 'outbox') {
                $m = OutboxMessage::query()->whereKey($id)->where('state', 'failed')->where(fn ($q) => $q->whereIn('error', [Outward::HELD, Outward::OTHER, Outward::GONE, Outward::STOPPED]))->lockForUpdate()->first();
                if (! $m instanceof OutboxMessage || ($m->error === Outward::STOPPED && self::orphans()->whereKey($m->id)->doesntExist()) || ! hash_equals(self::print($m), $seen)) return null;
                $gone = in_array($m->error, [Outward::GONE, Outward::STOPPED], true) ? self::goneKey($m) : null;
                $m->forceFill(['outward_id' => Outward::letter(Decision::PERSON, $m, (string) $by->id)->id, 'outward_for' => null, 'state' => 'queued', 'error' => null, 'attempts' => 0, 'next_at' => null])->save();
                AlertEngine::settle('outward:outbox:' . $m->id);
                if ($gone !== null && self::orphans()->where(fn ($q) => $q->whereIn('outward_id', self::same($gone)))->doesntExist()) AlertEngine::settle($gone);

                return (string) $m->kind;
            }
            $class = array_search($kind, Outward::RUNS, true);
            $m = $class === false ? null : $class::query()->whereKey($id)->lockForUpdate()->first();
            if (! $m instanceof Model || ! Outward::runs($m) || ! hash_equals(Outward::digest($m), $seen)) return null;
            Outward::from(Decision::STANDING, $m, (string) $by->id);
            // ما صُفّ وهو على ما قرأه المالكُ وحدَه: ما صُفّ وهو على غيره يُنظر فيه رسالةً رسالة
            OutboxMessage::query()->where('state', 'failed')->where('error', Outward::HELD)->where('outward_for', Outward::waits($m))->update(['state' => 'queued', 'error' => null, 'attempts' => 0, 'next_at' => null]);
            if ($m instanceof SignRequest) OutboxMessage::query()->where('state', 'failed')->where('error', Outward::HELD)->where(fn ($q) => $q->whereIn('outward_id', Decision::query()->where('subject_type', $kind)->where('subject_id', $id)->select('id')))->update(['state' => 'queued', 'error' => null, 'attempts' => 0, 'next_at' => null]);
            if ($m instanceof Webhook) WebhookDelivery::query()->where('webhook_id', $id)->where('state', 'failed')->where('error', Outward::HELD)->update(['state' => 'queued', 'error' => null, 'tries' => 0, 'next_at' => null]);
            self::told($m);

            return Outward::label($m);
        });
        if ($name === null) return false;
        hub_audit(self::AUDIT, 'integrations', $id, $name);

        return true;
    }

    // ── الداخل ──

    /**
     * رسائلُ لا يُفرج عنها مع ما أرسلها: تغيّرت هي، أو صُفّت وهو على ما لم يعد عليه
     *
     * @param  list<string>  $shown
     * @return iterable<OutboxMessage>
     */
    private static function loose(array $shown): iterable
    {
        $q = OutboxMessage::query()->where('state', 'failed')->where(fn ($w) => $w->where('error', Outward::OTHER)
            ->orWhere(fn ($q) => $q->where('error', Outward::HELD)->where('kind', 'flow')->whereNotIn('outward_for', $shown)))->latest('created_at')->oldest('id');
        $q->limit(self::MOST);

        return $q->get();
    }

    /**
     * رسائلُ حُذف مسارُها قبل أن تخرج. ومنها ما وُقف يومَ كان المسارُ مطفأً ثم حُذف: لا تشغيلَ يعيدها
     *
     * @return Builder<OutboxMessage>
     */
    private static function orphans(): Builder
    {
        return OutboxMessage::query()->where('state', 'failed')->where(fn ($q) => $q->whereIn('error', [Outward::GONE, Outward::STOPPED]))
            ->where(fn ($q) => $q->whereIn('outward_id', Decision::query()->where('subject_type', 'flows')->where(fn ($w) => $w->whereNotIn('subject_id', Flow::query()->select('id')))->select('id')));
    }

    private static function goneKey(OutboxMessage $m): string
    {
        return 'outward:gone:' . Decision::query()->whereKey((string) $m->outward_id)->value('subject_id');
    }

    /** قراراتُ المسار الذي في مفتاح بلاغه @return list<string> */
    private static function same(string $key): array
    {
        return Decision::query()->where('subject_type', 'flows')->where('subject_id', substr($key, strlen('outward:gone:')))->oldest('seq')->pluck('id')->all();
    }

    /** @return list<string> */
    private static function requests(): array
    {
        $of = OutboxMessage::query()->where('state', 'failed')->where('error', Outward::HELD)->where('kind', 'like', 'sign%')->orderByDesc('created_at')->orderBy('id')->limit(self::MOST)->get(['outward_id', 'outward_for']);
        $ids = $of->pluck('outward_for')->filter()->map(fn ($w) => explode(':', (string) $w)[1] ?? '');

        return $ids->merge(Decision::query()->where('subject_type', 'sign_requests')->where(fn ($q) => $q->whereIn('id', $of->pluck('outward_id')->filter()->all()))->orderBy('seq')->pluck('subject_id'))->unique()->values()->all();
    }

    private static function print(OutboxMessage $m): string
    {
        return Outward::said((string) $m->channel, (string) $m->target, (string) $m->text);
    }

    private static function sender(OutboxMessage $m): ?Model
    {
        [$table, $id] = explode(':', (string) $m->outward_for) + [1 => ''];
        if ($m->outward_id !== null && ($d = Decision::query()->whereKey($m->outward_id)->first()) !== null) [$table, $id] = [(string) $d->subject_type, (string) $d->subject_id];
        $class = array_search($table, Outward::RUNS, true);

        return $class === false ? null : $class::query()->whereKey($id)->first();
    }

    /** @return list<string> ما سيخرج، كما يقرؤه المالكُ قبل أن يفرج */
    private static function lines(Model $m): array
    {
        if ($m instanceof Webhook) return ['إلى: ' . $m->url, 'الأحداث: ' . $m->events];
        if (! $m instanceof Flow) return ['نصُّ الوثيقة تغيّر بعد إرسالها. راجِعها قبل أن يصل رابطُها إلى موقّعيها.'];

        return array_map(fn (array $a) => ($a['type'] === 'tg' ? 'تلجرام، القناة العامة: ' : 'بريدٌ إلى ' . ($a['to_email'] ?? '') . ': ') . ($a['text'] ?? ''), Outward::outside($m));
    }

    private static function key(Model $m): string
    {
        return 'outward:' . Outward::RUNS[$m::class] . ':' . $m->getKey();
    }

    private static function raise(string $key, string $name, string $why): void
    {
        try {
            $owners = User::query()->where('status', User::STATUS_ACTIVE)->whereHas('role', fn ($q) => $q->where('is_owner', true))->orderBy('id')->pluck('id')->all();
            AlertEngine::raise($key, ['title' => "إرسالٌ موقوفٌ ينتظر نظرك: «{$name}»", 'body' => $why . ' اقرأ ما سيخرج وإلى أين ثم أفرج عنه، أو أوقف ما يرسله.', 'severity' => 'high', 'domain' => 'ops', 'module' => null,
                'link' => route('integrations.messaging', [], false) . '#held', 'recipients' => $owners]);
        } catch (\Throwable $e) {
            report($e);   // البلاغُ لا يوقف بقيّةَ الدفعة
        }
    }
}
