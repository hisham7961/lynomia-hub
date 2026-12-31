<?php

namespace App\Support\Platform\Outward;

use App\Models\Flow;
use App\Models\OutboxMessage;
use App\Models\OutwardDecision as Decision;
use App\Models\SignRequest;
use App\Models\User;
use App\Models\Webhook;
use App\Support\Documents\Privilege;
use App\Support\Platform\Api;
use Illuminate\Database\Eloquent\Model;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Outward/OutwardDoor.php
 *
 * **بابٌ واحدٌ لكلِّ ما يخرج:** لا يخرج شيءٌ إلى غير أهل النظام بلا قرارِ إنسانٍ مسجَّل قبله. وهو سجلٌّ لا خطوةُ اعتمادٍ جديدة:
 *  - من ضغط «أرسل» فضغطتُه القرار، وتُسجَّل باسمه (`person`).
 *  - وما يرسله النظامُ وحدَه (مسارٌ، رابطٌ صادر، تتابعُ توقيع) قرارُه قرارُ من شغّله، على الوجهة والمحتوى اللذين شغّلهما (`standing`):
 *    تغيّرا بغير يدٍ معروفة، أو أُوقف، فلا يخرج.
 *
 * ولمن يبني بعده (إيداعٌ لدى جهة، موظفٌ رقمي): `person()` لما يضغطه إنسان، و`whyNot()` أو `standing()` قبل الإرسال مباشرةً.
 */
final class Outward
{
    /** ما يعمل وحدَه بعد أن يشغّله إنسان */
    private const RUNS = [Webhook::class => 'webhooks', Flow::class => 'flows', SignRequest::class => 'sign_requests'];

    /** ما يغيّر القرار: الوجهةُ والمحتوى والتشغيل. وعدّادُ المحاولات ليس قراراً */
    private const DECIDES = [Webhook::class => ['active', 'url', 'events'], Flow::class => ['enabled', 'module', 'event', 'status_to', 'cond_field', 'cond_op', 'cond_value', 'actions'], SignRequest::class => ['doc_hash', 'cancelled_at']];

    private const SELF_ASKED = ['password_reset'];

    public const NONE = 'لم يُرسل: لا قرارَ مسجَّلاً لإنسانٍ بإرساله.';

    public static function ready(): bool
    {
        return hub_has_col('outward_decisions', 'digest') && hub_has_col('outbox', 'outward_id') && hub_has_col('webhook_deliveries', 'outward_id');
    }

    /**
     * قرارُ من ضغط الآن. `$papers` بصماتُ ما يحمله: السريُّ مهنياً لا يخرج أبداً، ولو قرّره إنسان
     *
     * @param  list<?string>  $papers
     */
    public static function person(string $act, string $what, ?string $to = null, ?string $digest = null, ?Model $about = null, array $papers = []): ?Decision
    {
        foreach ($papers as $sum) if (Privilege::heldContent($sum)) throw new OutwardHeld('ورقةٌ سريةٌ مهنياً لا تخرج من النظام.');
        if (! self::ready()) return null;
        $u = auth()->user();
        if (! $u instanceof User) throw new OutwardHeld(self::NONE);

        return self::write(Decision::PERSON, $act, $what, $u->id, $to, $digest, $about);
    }

    /** يُنادى كلّما حُفظ ما يعمل وحدَه: إن صار يرسل، أو تغيّر ما يرسله أو إلى أين، سُجّل من فعل ذلك */
    public static function settled(Model $m, bool $made): void
    {
        if (! $made && ! $m->wasChanged(self::DECIDES[$m::class])) return;
        if (! self::ready() || ! self::runs($m) || self::said($m) !== null) return;
        $u = auth()->user();
        // زائرٌ بلا حسابٍ لا يشغّل إرسالاً، فلا يُسجَّل له قرار ويبقى الإرسالُ موقوفاً
        if (! $u instanceof User && request()->route() !== null) return;
        self::write($u instanceof User ? Decision::STANDING : Decision::SERVER, self::RUNS[$m::class], self::label($m), $u?->getAuthIdentifier(), self::destination($m), self::digest($m), $m);
    }

    /** ما كان يعمل قبل هذا السجل يبقى يعمل، ويُقال إن من شغّله غيرُ مسجَّل. تناديه الهجرةُ مرةً واحدة */
    public static function adopt(): void
    {
        foreach ([Webhook::query()->where('active', true), Flow::query()->where('enabled', true)] as $q) {
            foreach ($q->orderBy('id')->get() as $m) {
                if (self::runs($m) && self::standing($m) === null) self::write(Decision::BEFORE, self::RUNS[$m::class], self::label($m), null, self::destination($m), self::digest($m), $m);
            }
        }
        $waiting = fn () => OutboxMessage::query()->whereIn('state', ['queued', 'sending', 'failed'])->whereNull('outward_id')->where(fn ($w) => $w->whereNotNull('target')->orWhereNull('user_id'));
        if ($waiting()->exists()) $waiting()->update(['outward_id' => self::write(Decision::BEFORE, 'outbox', 'رسائلُ كانت في الصفّ قبل هذا السجل', null, null, null, null)->id]);
    }

    /** القرارُ الساري على ما يعمل وحدَه الآن، أو لا شيء: أُوقف أو تغيّر عمّا قُرّر */
    public static function standing(Model $m): ?Decision
    {
        if (! self::ready() || ! self::runs($m)) return null;
        if (($d = self::last($m)) !== null) return hash_equals((string) $d->digest, self::digest($m)) ? $d : null;
        // طلبُ توقيعٍ أُرسل قبل هذا السجل يحمل اسمَ من أرسله
        if ($m instanceof SignRequest && $m->created_by) return self::write(Decision::STANDING, 'sign_requests', self::label($m), (string) $m->created_by, self::destination($m), self::digest($m), $m, $m->sent_at ?? $m->created_at);

        return null;
    }

    // ── الرسائل ──

    /** ما كان لحساب صاحبه في النظام ليس خروجاً: وجهتُه كتبها هو لنفسه. وما سُمّيت له وجهةٌ أو ذهب إلى القناة العامة يلزمه قرار */
    public static function needed(OutboxMessage $m): bool
    {
        return in_array($m->channel, ['mail', 'tg'], true) && (filled($m->target) || blank($m->user_id));
    }

    /** يُنادى عند صفّ الرسالة: ما لم يُعطَ قرارَه يأخذ قرارَ من يعمل الآن */
    public static function stamp(OutboxMessage $m): void
    {
        if ($m->outward_id !== null || ! self::ready() || ! self::needed($m)) return;
        $kind = (string) $m->kind;
        // ما يعمل وحدَه يأتي بقراره، ولا يُنسب إلى من صادف أنه يعمل ساعتَها
        if ($kind === 'flow' || str_starts_with($kind, 'sign_')) return;
        $u = auth()->user();
        if ($u instanceof User) $m->outward_id = self::write(Decision::PERSON, (string) $m->channel, $kind, $u->id, $m->target, null, null)->id;
        elseif (in_array($kind, self::SELF_ASKED, true)) $m->outward_id = self::write(Decision::SELF, (string) $m->channel, $kind, User::where('email', $m->target)->orderBy('id')->value('id'), $m->target, null, null)->id;
    }

    /** لماذا لا تخرج الآن؟ `null` تخرج. تُسأل قبل الإرسال مباشرةً لا عند الصفّ */
    public static function whyNot(OutboxMessage $m): ?string
    {
        if (! self::ready() || ! self::needed($m)) return null;
        $d = $m->outward_id === null ? null : Decision::find($m->outward_id);
        if ($d === null) return self::NONE;
        $class = array_search($d->subject_type, self::RUNS, true);
        if ($class === false) return null;
        $of = $class::query()->find($d->subject_id);

        return $of !== null && self::standing($of) !== null ? null : 'لم يُرسل: أُوقف ما يرسله أو تغيّر بعد صفّه.';
    }

    // ── الداخل ──

    private static function last(Model $m): ?Decision
    {
        return Decision::query()->where('subject_type', self::RUNS[$m::class])->where('subject_id', $m->getKey())->where('basis', '!=', Decision::PERSON)->orderByDesc('id')->limit(1)->get()->get(0);
    }

    private static function said(Model $m): ?Decision
    {
        $d = self::last($m);

        return $d !== null && hash_equals((string) $d->digest, self::digest($m)) ? $d : null;
    }

    private static function runs(Model $m): bool
    {
        return match (true) {
            $m instanceof Webhook => (bool) $m->active,
            $m instanceof Flow => $m->enabled && self::outside($m) !== [],
            $m instanceof SignRequest => $m->cancelled_at === null,
            default => false,
        };
    }

    /** @return list<array<string, mixed>> إجراءاتُ المسار التي تُخرج شيئاً */
    private static function outside(Flow $f): array
    {
        return array_values(array_filter((array) $f->actions, fn ($a) => is_array($a) && in_array($a['type'] ?? null, ['tg', 'mail'], true)));
    }

    /** ما قُرّر: إلى أين، وماذا. بترتيبٍ ثابتٍ لأن مفاتيحَ JSON تعود بغير ترتيبها */
    private static function digest(Model $m): string
    {
        $said = match (true) {
            $m instanceof Webhook => [(string) $m->url, (string) $m->events],
            $m instanceof Flow => [(string) $m->module, (string) $m->event, (string) $m->status_to, (string) $m->cond_field, (string) $m->cond_op, (string) $m->cond_value,
                array_map(fn (array $a) => [(string) $a['type'], (string) ($a['to_email'] ?? ''), (string) ($a['text'] ?? '')], self::outside($m))],
            default => [(string) $m->getAttribute('doc_hash')],
        };

        return hash('sha256', (string) json_encode($said, JSON_UNESCAPED_UNICODE));
    }

    private static function label(Model $m): string
    {
        return (string) ($m->getAttribute('name') ?? $m->getAttribute('title'));
    }

    private static function destination(Model $m): ?string
    {
        if ($m instanceof Webhook) return (string) parse_url((string) $m->url, PHP_URL_HOST);
        if (! $m instanceof Flow) return null;

        return implode('، ', array_unique(array_map(fn (array $a) => $a['type'] === 'tg' ? 'قناة تلجرام' : self::mask((string) ($a['to_email'] ?? '')), self::outside($m))));
    }

    /** الوجهةُ تُعرف ولا تُكتب كاملة */
    private static function mask(string $to): string
    {
        [$name, $host] = explode('@', $to, 2) + [1 => ''];

        return $host === '' ? mb_substr($to, 0, 2) . '…' : mb_substr($name, 0, 2) . '…@' . $host;
    }

    private static function write(string $basis, string $act, string $what, ?string $actor, ?string $to, ?string $digest, ?Model $about, ?\DateTimeInterface $at = null): Decision
    {
        return Decision::create([
            'basis' => $basis, 'act' => hub_fit($act, 32), 'what' => hub_fit($what, 190), 'actor_id' => $actor,
            'destination' => $to === null ? null : hub_fit(str_contains($to, '@') && ! str_contains($to, '…') ? self::mask($to) : $to, 190),
            'digest' => $digest, 'subject_type' => $about === null ? null : (self::RUNS[$about::class] ?? $about->getTable()), 'subject_id' => $about?->getKey(),
            'request_id' => Api::requestId(), 'decided_at' => $at ?? now(),
        ]);
    }
}
