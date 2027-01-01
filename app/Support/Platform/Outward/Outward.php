<?php

namespace App\Support\Platform\Outward;

use App\Models\AlertRule;
use App\Models\AuditEntry;
use App\Models\Flow;
use App\Models\OutboxMessage;
use App\Models\OutwardDecision as Decision;
use App\Models\SignRequest;
use App\Models\User;
use App\Models\Webhook;
use App\Support\Documents\Privilege;
use App\Support\Platform\Api;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Outward/OutwardDoor.php
 *
 * **بابٌ واحدٌ لكلِّ ما يخرج:** لا يخرج شيءٌ إلى غير أهل النظام إلا وفي السجل من قرّره، أو من أين جاء إن لم يُعرف له إنسان. وهو
 * سجلٌّ لا خطوةُ اعتمادٍ جديدة:
 *  - من ضغط «أرسل» فضغطتُه القرار، وتُسجَّل باسمه (`person`).
 *  - وما يرسله النظامُ وحدَه (مسارٌ، رابطٌ صادر، تتابعُ توقيع) قرارُه قرارُ من شغّله، على الوجهة والمحتوى اللذين شغّلهما (`standing`).
 *  - وما كان مُشغَّلاً يبقى يعمل من أيِّ بابٍ جاء (نسخةٌ عادت، بذرٌ، برنامجٌ أقدم)، ويُكتب من أين جاء.
 *  - وما يُعرض على عميلٍ في بوّابته (وثيقة، ردّ، عضوية) يُكتب من عرضه (`shown`).
 *  - ولا يوقَف إلا ما تغيّر محتواه أو وجهتُه بغير يدٍ معروفة: يُبلَّغ المالكُ ويُفرج عنه (`OutwardRelease`).
 *
 * ولمن يبني بعده (إيداعٌ لدى جهة، موظفٌ رقمي): `person()` لما يضغطه إنسان، و`whyNot()` أو `standing()` قبل الإرسال مباشرةً.
 */
final class Outward
{
    /** ما يعمل وحدَه بعد أن يشغّله إنسان */
    public const RUNS = [Webhook::class => 'webhooks', Flow::class => 'flows', SignRequest::class => 'sign_requests', AlertRule::class => 'alert_rules'];

    /** ما يغيّر القرار: الوجهةُ والمحتوى والتشغيل والاسم. وعدّادُ المحاولات ليس قراراً */
    private const DECIDES = [Webhook::class => ['active', 'url', 'events', 'name'], Flow::class => ['enabled', 'name', 'module', 'event', 'status_to', 'cond_field', 'cond_op', 'cond_value', 'actions'], SignRequest::class => ['doc_hash', 'cancelled_at'],
        AlertRule::class => ['status', 'name', ...self::RULE]];

    /** ما يقوله التنبيهُ ومن يسمعه */
    private const RULE = ['mod', 'field', 'op', 'val', 'msg', 'to_id', 'chan'];

    private const SELF_ASKED = ['password_reset'];

    /** لا يعمل عن أحدٍ من لا حسابَ له */
    public const NOBODY = 'لا يُرسَل: لا بدّ من شخصٍ يقرّر الإرسال.';

    public const HELD = 'موقوفٌ حتى ينظر فيه المالك: تغيّر ما يُرسَل أو وجهتُه ولم يُسجَّل من غيّره.';

    public const OTHER = 'موقوفةٌ حتى ينظر فيها المالك: قرارُ إرسالها كان لوجهةٍ أو لنصٍّ غيرِ ما فيها.';

    public const STOPPED = 'لم تُرسَل: أُوقف ما يرسلها بعد صفّها. تُعاد بعد تشغيله.';

    public const GONE = 'موقوفةٌ حتى ينظر فيها المالك: حُذف المسارُ الذي صفّها قبل أن تخرج.';

    public static function ready(): bool
    {
        return hub_has_col('outward_decisions', 'reach') && hub_has_col('outbox', 'outward_for') && hub_has_col('webhook_deliveries', 'outward_id');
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
        if (! $u instanceof User) throw new OutwardHeld(self::NOBODY);

        return self::write(Decision::PERSON, $act, $what, $u->id, $to, $digest, $about, $to === null ? null : [self::address($act, $to)]);
    }

    /** يُنادى كلّما حُفظ ما يعمل وحدَه: من شغّله، أو غيّر ما يرسله أو إلى أين، هو صاحبُ القرار من الآن */
    public static function settled(Model $m, bool $made): void
    {
        if (! $made && ! $m->wasChanged(self::DECIDES[$m::class])) return;
        if (! self::ready() || ! self::runs($m)) return;
        $basis = self::hand(Decision::STANDING);
        if ($basis === null) return;   // زائرٌ بلا حساب: ليس قراراً. فإن غيّر ما كان مقرَّراً وُقف
        self::write($basis, self::RUNS[$m::class], self::label($m), self::actor(), self::destination($m), self::digest($m), $m, self::reach($m));
        OutwardRelease::told($m);
    }

    /**
     * ما صار عميلٌ يقرؤه في بوّابته: يُكتب من عرضه عليه، ولا يوقَف. `$what` كلامٌ عامّ: السجلُّ يقرؤه من قد لا يرى الأصل
     *
     * @param  string  $digest  بصمةُ ما عُرض
     */
    public static function shown(string $what, Model $about, string $digest, string $as = Decision::PERSON): void
    {
        if (self::ready()) self::write(self::hand($as) ?? Decision::UNSEEN, 'portal', $what, self::actor(), 'بوّابة العميل', hash('sha256', $digest), $about);
    }

    /** ما كان يعمل قبل هذا السجل يبقى يعمل، ويُقال إن من شغّله غيرُ مسجَّل. تناديه الهجرةُ مرةً واحدة */
    public static function adopt(): void
    {
        foreach ([Webhook::query()->where('active', true), Flow::query()->where('enabled', true)] as $q) {
            foreach ($q->oldest('id')->get() as $m) if (self::runs($m) && self::last($m) === null) self::from(Decision::BEFORE, $m);
        }
    }

    /**
     * بعد استعادة نسخة: ما عاد منها مُشغَّلاً على غير آخر قرارٍ هنا قرارُه أنه كان مُشغَّلاً فيها. وما كان في النسخة نفسِها
     * مغيَّراً بغير يدٍ معروفة يبقى موقوفاً: الاستعادةُ لا تجعله قراراً.
     *
     * @param  array<string, mixed>  $tables  ما في ملفّ النسخة
     */
    public static function restored(array $tables): void
    {
        if (! self::ready()) return;
        $then = [];
        $log = (array) ($tables['outward_decisions'] ?? []);
        usort($log, fn ($a, $b) => (int) ($a['seq'] ?? 0) <=> (int) ($b['seq'] ?? 0));
        foreach ($log as $d) if (($d['basis'] ?? null) !== Decision::PERSON && isset($d['subject_id'])) $then[$d['subject_type'] . ':' . $d['subject_id']] = (string) ($d['digest'] ?? '');

        foreach (self::RUNS as $class => $table) {
            foreach (array_chunk(array_column((array) ($tables[$table] ?? []), 'id'), 200) as $ids) {
                $last = self::lasts($table, $ids);
                foreach ($class::query()->where(fn ($q) => $q->whereIn('id', $ids))->oldest('id')->get() as $m) {
                    $now = self::digest($m);
                    $was = $then[$table . ':' . $m->getKey()] ?? null;
                    $d = $last[(string) $m->getKey()] ?? null;
                    if (! self::runs($m) || $d?->digest === $now || ($was !== null && $was !== $now)) continue;
                    // طلبُ توقيعٍ بلا قرارٍ يحمل اسمَ من أرسله (`standing`)
                    if ($d !== null || ! $m instanceof SignRequest) self::from(Decision::RESTORED, $m);
                }
            }
        }
    }

    /** القرارُ الساري على ما يعمل وحدَه الآن، أو لا شيء: أُوقف، أو تغيّر ولم يُسجَّل من غيّره */
    public static function standing(Model $m): ?Decision
    {
        if (! self::ready() || ! self::runs($m)) return null;

        return self::judged($m, self::last($m));
    }

    // ── الرسائل ──

    /** ما كان لحساب صاحبه في النظام ليس خروجاً: وجهتُه كتبها هو لنفسه. وما سُمّيت له وجهةٌ أو ذهب إلى القناة العامة يلزمه قرار */
    public static function needed(OutboxMessage $m): bool
    {
        return in_array($m->channel, ['mail', 'tg'], true) && (filled($m->target) || blank($m->user_id));
    }

    /**
     * ما تحمله رسالةٌ يرسلها ما يعمل وحدَه: قرارُه الساري، أو ما تنتظر قراراً عليه
     *
     * @return array{outward_id: ?string, outward_for: ?string}
     */
    public static function of(Model $m): array
    {
        $d = self::standing($m);

        return ['outward_id' => $d?->id, 'outward_for' => $d !== null || ! self::ready() ? null : self::waits($m)];
    }

    /** يُنادى عند صفّ الرسالة: ما لم يُعطَ قرارَه يأخذ قرارَ من يعمل الآن، أو يُكتب من أين جاء */
    public static function stamp(OutboxMessage $m): void
    {
        if ($m->outward_id !== null || $m->outward_for !== null || ! self::ready() || (! self::needed($m) && ! self::toClient($m))) return;
        $kind = (string) $m->kind;
        $u = auth()->user();
        // ما يعمل وحدَه يأتي بقراره، ولا يُنسب إلى من صادف أنه يعمل ساعتَها
        $alone = $kind === 'flow' || str_starts_with($kind, 'sign_');
        [$basis, $who] = match (true) {
            $alone => [Decision::UNSEEN, null],
            $u instanceof User => [Decision::PERSON, $u->id],
            in_array($kind, self::SELF_ASKED, true) => [Decision::SELF, User::where('email', $m->target)->orderBy('id')->value('id')],
            request()->attributes->has('api_token') => [Decision::API, null],
            request()->route() === null => [Decision::SERVER, null],
            default => [Decision::UNSEEN, null],
        };
        $m->outward_id = self::letter($basis, $m, $who)->id;
        // زائرٌ بلا حسابٍ جعل النظامَ يكتب إلى غريب، ولا شيءَ يعمل وحدَه وراءه: يُسجَّل ولا يخرج
        if (! $alone && $basis === Decision::UNSEEN) [$m->state, $m->error] = ['failed', self::NOBODY];
    }

    /** حسابُ العميل في النظام وصاحبُه خارجَه: ما يصل بريدَه خرج */
    private static function toClient(OutboxMessage $m): bool
    {
        return in_array($m->channel, ['mail', 'tg'], true) && filled($m->user_id) && User::query()->whereKey($m->user_id)->where('account_type', 'client')->exists();
    }

    /** لماذا لا تخرج الآن؟ `null` تخرج. تُسأل قبل الإرسال مباشرةً لا عند الصفّ. ولدفعةٍ كاملة: `OutwardBatch` */
    public static function whyNot(OutboxMessage $m): ?string
    {
        return (new OutwardBatch([$m]))->whyNot($m);
    }

    // ── لما في هذا المجلّد ──

    /** قرارٌ على رسالةٍ بعينها: وجهتُها ونصُّها @internal */
    public static function letter(string $basis, OutboxMessage $m, ?string $who): Decision
    {
        return self::write($basis, (string) $m->channel, (string) $m->kind, $who, $m->target, self::said((string) $m->channel, (string) $m->target, (string) $m->text), null, [self::address((string) $m->channel, (string) $m->target)]);
    }

    /** قرارٌ على ما يعمل وحدَه كما هو الآن @internal */
    public static function from(string $basis, Model $m, ?string $who = null, ?\DateTimeInterface $at = null): Decision
    {
        return self::write($basis, self::RUNS[$m::class], self::label($m), $who, self::destination($m), self::digest($m), $m, self::reach($m), $at);
    }

    /** بصمةُ رسالة: قرارُها لا يحمل غيرَها */
    public static function said(string $channel, string $to, string $text): string
    {
        return hash('sha256', (string) json_encode([$channel, $to, $text], JSON_UNESCAPED_UNICODE));
    }

    public static function address(string $channel, string $to): string
    {
        return hash('sha256', $channel . '|' . mb_strtolower(trim($to)));
    }

    /** @internal */
    public static function waits(Model $m): string
    {
        return self::RUNS[$m::class] . ':' . $m->getKey() . ':' . substr(self::digest($m), 0, 32);
    }

    /** أيسري هذا القرارُ على ما هو الآن؟ وما لا قرارَ له قطّ يُكتب من أين جاء ويعمل @internal */
    public static function judged(Model $m, ?Decision $d): ?Decision
    {
        if ($d !== null) return hash_equals((string) $d->digest, self::digest($m)) ? $d : self::knownHand($m, $d);

        // طلبُ توقيعٍ أُرسل قبل هذا السجل يحمل اسمَ من أرسله
        return $m instanceof SignRequest && $m->created_by
            ? self::from(Decision::STANDING, $m, (string) $m->created_by, $m->sent_at ?? $m->created_at)
            : self::from(Decision::UNSEEN, $m);
    }

    /**
     * آخرُ قرارٍ لكلٍّ منها، باستعلامٍ واحد. الأخيرُ آخرُ ما كُتب لا أحدثُه ساعةً: ساعةُ الخادم قد تُردّ، وساعةُ خادمِ النسخة قد تسبق
     *
     * @param  list<string>  $ids
     * @return array<string, Decision>
     */
    public static function lasts(string $table, array $ids): array
    {
        $out = [];
        if ($ids !== []) foreach (Decision::query()->where('subject_type', $table)->where(fn ($q) => $q->whereIn('subject_id', $ids))->where('basis', '!=', Decision::PERSON)->oldest('seq')->get() as $d) $out[(string) $d->subject_id] = $d;

        return $out;
    }

    /** @internal */
    public static function runs(Model $m): bool
    {
        return match (true) {
            $m instanceof Webhook => (bool) $m->active,
            $m instanceof Flow => $m->enabled && self::outside($m) !== [],
            $m instanceof SignRequest => $m->cancelled_at === null,
            $m instanceof AlertRule => $m->status === AlertRule::ON,
            default => false,
        };
    }

    /** @return list<array<string, mixed>> إجراءاتُ المسار التي تُخرج شيئاً */
    public static function outside(Flow $f): array
    {
        return array_values(array_filter((array) $f->actions, fn ($a) => is_array($a) && in_array($a['type'] ?? null, ['tg', 'mail'], true)));
    }

    /** ما قُرّر: إلى أين، وماذا. بترتيبٍ ثابتٍ لأن مفاتيحَ JSON تعود بغير ترتيبها */
    public static function digest(Model $m): string
    {
        $said = match (true) {
            $m instanceof Webhook => [(string) $m->url, (string) $m->events],
            $m instanceof Flow => [(string) $m->module, (string) $m->event, (string) $m->status_to, (string) $m->cond_field, (string) $m->cond_op, (string) $m->cond_value,
                array_map(fn (array $a) => [(string) $a['type'], (string) ($a['to_email'] ?? ''), (string) ($a['text'] ?? '')], self::outside($m))],
            $m instanceof AlertRule => array_map(fn (string $c) => (string) $m->getAttribute($c), self::RULE),
            default => [(string) $m->getAttribute('doc_hash')],
        };

        return hash('sha256', (string) json_encode($said, JSON_UNESCAPED_UNICODE));
    }

    public static function label(Model $m): string
    {
        return (string) ($m->getAttribute('name') ?? $m->getAttribute('title'));
    }

    // ── الداخل ──

    /** بأيِّ يدٍ يجري هذا الطلب؟ `null` زائرٌ بلا حساب */
    private static function hand(string $person): ?string
    {
        return match (true) {
            auth()->user() instanceof User => $person,
            request()->attributes->has('api_token') => Decision::API,
            request()->route() === null => Decision::SERVER,
            default => null,
        };
    }

    private static function actor(): ?string
    {
        $u = auth()->user();

        return $u instanceof User ? (string) $u->id : null;
    }

    private static function last(Model $m): ?Decision
    {
        return self::lasts(self::RUNS[$m::class], [(string) $m->getKey()])[(string) $m->getKey()] ?? null;
    }

    /**
     * مسارٌ عُدّل من شاشته والبرنامجُ على نسخةٍ أقدمَ من هذا السجل (نشرٌ أو رجوعٌ عنه): في التدقيق من عدّله. ولا يُؤخذ به إلا إن
     * كان آخرَ ما مسّ المسار، وبعد القرار المسجَّل.
     */
    private static function knownHand(Model $m, Decision $d): ?Decision
    {
        if (! $m instanceof Flow || $m->updated_at === null) return null;
        $at = $m->updated_at;
        if ($at->lte($d->decided_at->copy()->addSeconds(2))) return null;
        $e = AuditEntry::query()->where('module', 'autos')->where('record_id', $m->id)->where('action', 'تعديل مسار')->whereNotNull('user_id')->latest('id')->first();
        if ($e === null || $e->created_at === null || abs(Carbon::parse($e->created_at)->diffInSeconds($at)) > 2) return null;

        return self::from(Decision::STANDING, $m, (string) $e->user_id, Carbon::parse($e->created_at));
    }

    /** @return ?list<string> وجهاتُ ما يعمل وحدَه. موقّعو الطلب يُسألون ساعةَ الإرسال: قد يُضاف منهم بعد القرار */
    private static function reach(Model $m): ?array
    {
        return $m instanceof Flow ? array_values(array_unique(array_map(fn (array $a) => self::address((string) $a['type'], $a['type'] === 'mail' ? hub_fit((string) ($a['to_email'] ?? ''), hub_col_max('outbox', 'target') ?? 290) : ''), self::outside($m)))) : null;
    }

    private static function destination(Model $m): ?string
    {
        if ($m instanceof Webhook) return (string) parse_url((string) $m->url, PHP_URL_HOST);
        if ($m instanceof AlertRule) return 'أهلُ القاعدة: ' . ($m->chan ?: 'الجرس');
        if (! $m instanceof Flow) return null;

        return implode('، ', array_unique(array_map(fn (array $a) => $a['type'] === 'tg' ? 'قناة تلجرام' : self::mask((string) ($a['to_email'] ?? '')), self::outside($m))));
    }

    /** الوجهةُ تُعرف ولا تُكتب كاملة */
    private static function mask(string $to): string
    {
        [$name, $host] = explode('@', $to, 2) + [1 => ''];

        return $host === '' ? mb_substr($to, 0, 2) . '…' : mb_substr($name, 0, 2) . '…@' . $host;
    }

    /** @param ?list<string> $reach */
    private static function write(string $basis, string $act, string $what, ?string $actor, ?string $to, ?string $digest, ?Model $about, ?array $reach = null, ?\DateTimeInterface $at = null): Decision
    {
        return Decision::create([
            'basis' => $basis, 'act' => hub_fit($act, 32), 'what' => hub_fit($what, 190), 'actor_id' => $actor,
            'destination' => $to === null || $to === '' ? null : hub_fit(str_contains($to, '@') && ! str_contains($to, '…') ? self::mask($to) : $to, 190),
            'digest' => $digest, 'reach' => $reach, 'subject_type' => $about === null ? null : (self::RUNS[$about::class] ?? $about->getTable()), 'subject_id' => $about?->getKey(),
            'request_id' => Api::requestId(), 'decided_at' => $at ?? now(),
        ]);
    }
}
