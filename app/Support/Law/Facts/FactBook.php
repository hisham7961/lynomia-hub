<?php

namespace App\Support\Law\Facts;

use App\Models\Company;
use App\Models\ComplianceItem;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\EntityScope;
use App\Support\Law\LawLog;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\TwoPeople;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Profile/FactRegister.php
 *
 * **الكاتبُ الوحيد للحقائق المؤرَّخة، عن كيانٍ أو عن شركة.** لا تُعدَّل حقيقة: تتبعها أخرى تبدأ بعدها، أو تصحّحها أخرى تقول إن
 * الأولى كانت خطأً، أو تنتهي ولا شيءَ بعدها، أو تُسحب. وفي كلِّ ذلك يبقى الصفُّ القديمُ مكانَه، فيُقرأ يومٌ مضى كما كان.
 */
final class FactBook
{
    /** فعلُ التدقيق لكلِّ ما يُكتب في الحقائق. وفيه نوعُها ويومُها، لا قيمتُها */
    public const AUDIT = 'حقيقة في ملف قانوني';

    /**
     * @param  array<string, mixed>  $value
     * @param  array{from: ?string, to?: ?string, source?: ?string, note?: ?string}  $said
     * @param  ?string  $follows  الصفُّ الذي تتبعه أو تصحّحه. وما له حالٌ واحدةٌ في اليوم يُعرف سابقُه بلا تسمية
     */
    public static function record(User $by, LegalEntity|Company $of, string $key, array $value, array $said, ?string $follows = null, bool $correction = false, ?string $reason = null): LegalEntityFact
    {
        self::gate($by, $of, $key);
        $value = FactShape::read($key, $value);
        [$from, $to] = [(string) ($said['from'] ?? ''), filled($said['to'] ?? null) ? (string) $said['to'] : null];
        self::refuse(! FactShape::isDay($from), 'from', 'اكتب اليومَ الذي بدأت فيه.');
        self::refuse($to !== null && (! FactShape::isDay($to) || $to < $from), 'to', 'النهايةُ قبل البداية.');
        self::refuse($correction && blank($reason), 'reason', 'اكتب ما الخطأ الذي تصحّحه.');
        $source = FactSource::read($by, $of, $said['source'] ?? null) + ['source_note' => hub_fit(trim((string) ($said['note'] ?? '')) ?: null, 500)];
        self::refuse((FactKey::KEYS[$key]['must'] ?? false) && ! in_array($source['source_module'], FactSource::PAPERS, true), 'source', 'لا تُحفظ بلا وثيقتها. اخترها من القائمة.');
        self::references($by, $of, $value, $follows);

        return self::alone($of, function () use ($by, $of, $key, $value, $from, $to, $source, $follows, $correction, $reason) {
            $all = self::rows($of, $key);
            $stated = $all->filter(fn (LegalEntityFact $f) => $f->withdrawn_at === null && $f->provenance !== LegalEntityFact::PROPOSED);
            self::refuse($stated->contains(fn (LegalEntityFact $f) => $f->id !== $follows && $f->from() === $from && self::same($f->said(), $value)), 'from', 'هذه مكتوبةٌ من قبل بالبداية نفسِها.');
            if (in_array($key, FactKey::NONE, true)) self::refuse(self::onRecord($of, $value, $from, $to), 'value.what', 'في الملفِّ ما يخالف هذا في ذلك الوقت. أنهِه أولاً.');
            $earlier = self::follows($of, $all, $stated, $key, $value, $from, $follows, $correction);
            // ما كُتب قبل حالٍ مسجَّلة ينتهي ليلةَ بدأت، وتصحيحُ صفٍّ تلاه غيرُه ينتهي حيث انتهى
            $next = FactKey::isOneState($key) ? $stated->first(fn (LegalEntityFact $f) => $f->id !== $earlier?->id && $f->from() > $from && FactKey::sameState($key, $f->said(), $value)) : null;
            $until = $next !== null ? self::before($next->from()) : ($correction && $earlier?->superseded_by_id !== null ? $earlier->to() : null);
            self::refuse($until !== null && $to !== null && $to > $until, 'to', 'بعدها حالٌ مسجَّلة. اكتب نهايةً لا تتجاوز ' . $until . '، أو اتركها فارغة.');
            $to ??= $until;
            if ($key === 'life_stage') self::first($stated, $value, $from, $correction ? $earlier : null);
            if ($key === 'shareholder') self::whole($stated, $value, $from, $to, $earlier, $correction);
            $denied = self::saidNone($of, $key, $value, $from, $to, $correction ? $earlier?->id : null);

            $fact = self::insert($of, $key, $value, $from, $to, $source + ['provenance' => 'asserted', 'created_by' => $by->id]);
            if ($earlier !== null) self::close($of, $earlier, $fact, $from, $correction, $reason, $by);
            if ($next !== null && $to === $until) $fact->update(['superseded_by_id' => $next->id]);
            // قيل إنه ليس له، وهذا أوّلُه: ينتهي ذلك القولُ ليلةَ بدأ
            $denied?->update(['superseded_by_id' => $fact->id, 'effective_to' => self::before($from), 'closed_by' => $by->id]);
            self::log($of, $key, match (true) { $earlier === null || $earlier->provenance === LegalEntityFact::PROPOSED => 'كتابة', $correction => 'تصحيح', default => 'تغيير' }, $from, $correction ? $reason : null);

            return $fact;
        });
    }

    /** انتهت ولا شيءَ بعدها: غادر المدير، أو أُغلق الفرع */
    public static function end(User $by, LegalEntity|Company $of, string $id, string $lastDay, ?string $note = null): LegalEntityFact
    {
        return self::closing($by, $of, $id, function (LegalEntityFact $f) use ($by, $of, $lastDay, $note) {
            self::refuse(! FactShape::isDay($lastDay) || $lastDay < $f->from(), 'last_day', 'آخرُ يومٍ لا يسبق بدايتَها (' . $f->from() . ').');
            self::refuse($f->superseded_by_id !== null || ($f->to() !== null && $f->to() <= $lastDay), 'last_day', 'انتهت من قبل.');
            $f->update(['effective_to' => $lastDay, 'closed_by' => $by->id, 'closing_note' => hub_fit($note, 500)]);
            self::log($of, $f->fact_key, 'إنهاء', $lastDay);

            return $f;
        });
    }

    /** كُتبت خطأً ولم تكن صحيحةً قطّ، فيقوم ما كانت قد حلّت محلّه */
    public static function withdraw(User $by, LegalEntity|Company $of, string $id, string $reason): LegalEntityFact
    {
        return self::closing($by, $of, $id, function (LegalEntityFact $f) use ($by, $of, $reason) {
            self::refuse(blank($reason), 'reason', 'اكتب لماذا تُسحب.');
            $eve = self::before($f->from());
            // ما أنهته هذه يمتدّ إلى حيث امتدّت، وما انتهى قبلها انتهى لسببٍ آخر
            $again = self::replacedBy($of, (string) $f->id);
            $back = $again->filter(fn (LegalEntityFact $x) => $x->to() === $eve);
            if ($f->fact_key === 'shareholder' && $back->isNotEmpty()) {
                $stated = self::rows($of, 'shareholder')->filter(fn (LegalEntityFact $x) => $x->withdrawn_at === null && $x->provenance !== LegalEntityFact::PROPOSED);
                $value = ['percentage' => FactShape::plain(Ownership::sum($back))] + (Arr::first($back->all())?->said() ?? []);
                self::refuse(Ownership::over($stated, $value, $f->from(), $f->to(), [$f->id, ...$back->pluck('id')->all()]) !== null, 'reason', 'لو سُحبت لعاد ما قبلها فتجاوز المجموعُ المئة. اسحب الطرفَ الآخر من النقل معها.');
            }
            foreach ($again as $x) $x->update(['superseded_by_id' => $f->superseded_by_id] + ($x->to() === $eve ? ['effective_to' => $f->to()] : []));
            $f->update(['withdrawn_at' => now(), 'closed_by' => $by->id, 'closing_note' => hub_fit(trim($reason), 500)]);
            self::log($of, $f->fact_key, 'سحب', $f->from(), $reason);

            return $f;
        });
    }

    /** شخصٌ قابلها بمصدرها. الصفُّ نفسُه، واسمُ من تحقَّق بجانب اسم من كتب. وكاتبُها لا يتحقّق منها، والمالكُ باستثناءٍ مسجَّل */
    public static function verify(User $by, LegalEntity|Company $of, string $id): LegalEntityFact
    {
        return self::closing($by, $of, $id, function (LegalEntityFact $f) use ($by, $of) {
            self::refuse(($why = self::unverifiable($by, $f)) !== null, 'fact', (string) $why);
            $f->update(['provenance' => 'verified', 'verified_by' => $by->id, 'verified_at' => now()]);
            self::log($of, $f->fact_key, 'تحقُّق', $f->from());
            LawLog::ownerDecidedOwn($by, $f, $of, 'تحقُّق من: ' . FactKey::label($f->fact_key));

            return $f;
        });
    }

    /** لماذا لا يتحقّق هذا الشخصُ من هذا الصفّ؟ null = يتحقّق */
    public static function unverifiable(User $by, LegalEntityFact $f): ?string
    {
        return match (true) {
            $f->provenance === LegalEntityFact::PROPOSED => 'مقترحُ الذكاء يُكتب باسم شخصٍ قرأ مصدرَه، ولا يُتحقَّق منه مكانَه.',
            $f->provenance === 'verified' => 'تُحقِّق منها من قبل.',
            $f->source_module === null && blank($f->source_note) => 'لا مصدرَ مكتوباً لها ليُقابَل بها. صحّحها بمصدرها أولاً.',
            // من لا يفتح المصدرَ لم يقابل به شيئاً
            FactSource::said($by, [$f])[(string) $f->id]['hidden'] => 'مصدرُها سجلٌّ لا يظهر لحسابك، فلا تتحقّق منها.',
            ! TwoPeople::isPerson($by) || TwoPeople::blocks($by, $f) => 'كتبتَها أنت، فيتحقّق منها غيرُك.',
            default => ($one = TwoPeople::oneOf($by, $f)) === null ? null : ApprovalWords::of($one),
        };
    }

    // ── القراءة ──

    /**
     * ما كان قائماً في ذلك اليوم، بترتيب المفاتيح ثم الأقدم. والخاصُّ لمن يقرؤه، فلا يُحمَّل لغيره أصلاً.
     *
     * @return Collection<int, LegalEntityFact>
     */
    public static function on(LegalEntity|Company $of, string $day, bool $private): Collection
    {
        return self::sorted(self::readable(self::about($of), $private)->stated()->onDay($day)->get());
    }

    /**
     * `on` لكياناتٍ كثيرةٍ باستعلامٍ واحد. والخاصُّ لا يُحمَّل إلا لما يُرى خاصُّه.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $private
     * @return Collection<string, Collection<int, LegalEntityFact>>
     */
    public static function onMany(array $ids, string $day, array $private): Collection
    {
        $q = LegalEntityFact::whereIn('legal_entity_id', $ids)->where('fact_key', '!=', FactKey::WAS)->where(fn ($w) => $w->whereIn('fact_key', FactKey::open())->orWhereIn('legal_entity_id', $private));

        return self::sorted($q->stated()->onDay($day)->get())->groupBy('legal_entity_id');
    }

    /** ما يبدأ بعد ذلك اليوم @return Collection<int, LegalEntityFact> */
    public static function after(LegalEntity|Company $of, string $day, bool $private): Collection
    {
        return self::sorted(self::readable(self::about($of), $private)->stated()->whereDate('effective_from', '>', $day)->get());
    }

    /** ما تعاقب حتى ذلك اليوم، ما انتهى منه وما بقي، بترتيب المفاتيح ثم الأقدم @return Collection<int, LegalEntityFact> */
    public static function course(LegalEntity $of, string $day, bool $private): Collection
    {
        return self::sorted(self::readable(self::about($of), $private)->stated()->whereIn('fact_key', FactKey::COURSE)->whereDate('effective_from', '<=', $day)->get());
    }

    /** @return Collection<int, LegalEntityFact> */
    public static function proposed(LegalEntity|Company $of, bool $private): Collection
    {
        return self::sorted(self::readable(self::about($of), $private)->whereNull('withdrawn_at')->whereNull('superseded_by_id')->where('provenance', LegalEntityFact::PROPOSED)->get());
    }

    /** الصفوفُ كلُّها، ما انتهى وما سُحب، والأحدثُ كتابةً أولاً @return Collection<int, LegalEntityFact> */
    public static function history(LegalEntity|Company $of, bool $private, int $limit = 60): Collection
    {
        $q = self::readable(self::about($of), $private, true);

        return $q->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()->toBase();
    }

    public static function find(LegalEntity|Company $of, string $id, bool $private): LegalEntityFact
    {
        return self::readable(self::about($of), $private)->findOr($id, fn () => abort(404, EntityScope::GONE));
    }

    /** صفوفُه كلُّها */
    public static function about(LegalEntity|Company $of)
    {
        return LegalEntityFact::where($of instanceof LegalEntity ? 'legal_entity_id' : 'company_id', $of->getKey());
    }

    /** ما يقرؤه من لا يحمل الخاصَّ: المفتوحُ من المفاتيح وحدَه */
    private static function readable($q, bool $private, bool $was = false)
    {
        $q->when(! $was, fn ($w) => $w->where('fact_key', '!=', FactKey::WAS));
        if (! $private) $q->whereIn('fact_key', [...FactKey::open(), ...($was ? [FactKey::WAS] : [])]);

        return $q;
    }

    /** @param iterable<int, LegalEntityFact> $rows @return Collection<int, LegalEntityFact> */
    private static function sorted(iterable $rows): Collection
    {
        $order = array_flip(array_keys(FactKey::KEYS));

        return collect($rows)->sortBy([fn ($a, $b) => ($order[$a->fact_key] ?? 99) <=> ($order[$b->fact_key] ?? 99), fn ($a, $b) => $a->from() <=> $b->from(), fn ($a, $b) => (string) $a->created_at <=> (string) $b->created_at, fn ($a, $b) => $a->id <=> $b->id])->values();
    }

    // ── ما يُحكم به قبل الكتابة ──

    private static function gate(User $by, LegalEntity|Company $of, string $key): void
    {
        $kind = $of instanceof LegalEntity ? 'entity' : 'company';
        abort_unless((FactKey::KEYS[$key]['of'] ?? null) === $kind, 404);
        abort_unless(EntityScope::readsOf($by, $of), 404);
        abort_unless(EntityScope::writesOf($by, $of), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');
        abort_if(FactKey::isPrivate($key) && ! EntityScope::seesPrivateOf($by, $of), 403, 'هذا من الخاصّ، ويكتبه من يقرؤه');
    }

    /** عملٌ واحدٌ على هذا الملفِّ في الوقت الواحد: القفلُ قبل القراءة */
    private static function alone(LegalEntity|Company $of, callable $work): mixed
    {
        return DB::transaction(function () use ($of, $work) {
            $of->newQuery()->whereKey($of->getKey())->lockForUpdate()->value('id');

            return $work();
        });
    }

    /** @return Collection<int, LegalEntityFact> كلُّ صفوف المفتاح، والأقدمُ أولاً */
    private static function rows(LegalEntity|Company $of, string $key): Collection
    {
        return self::about($of)->where('fact_key', $key)->orderBy('effective_from')->orderBy('created_at')->orderBy('id')->get()->toBase();
    }

    /** @param callable(LegalEntityFact): LegalEntityFact $work */
    private static function closing(User $by, LegalEntity|Company $of, string $id, callable $work): LegalEntityFact
    {
        self::gate($by, $of, (string) self::find($of, $id, EntityScope::seesPrivateOf($by, $of))->fact_key);

        return self::alone($of, function () use ($of, $id, $work) {
            $f = self::about($of)->findOrFail($id);
            self::refuse($f->withdrawn_at !== null, 'fact', 'سُحبت من قبل.');

            return $work($f);
        });
    }

    /**
     * الصفُّ الذي تتبعه الجديدةُ أو تصحّحه، ولماذا لا.
     *
     * @param  Collection<int, LegalEntityFact>  $all
     * @param  Collection<int, LegalEntityFact>  $stated
     * @param  array<string, string>  $value
     */
    private static function follows(LegalEntity|Company $of, Collection $all, Collection $stated, string $key, array $value, string $from, ?string $follows, bool $correction): ?LegalEntityFact
    {
        $e = $follows !== null ? $all->first(fn (LegalEntityFact $f) => $f->id === $follows)
            : (FactKey::isOneState($key) ? $stated->last(fn (LegalEntityFact $f) => $f->from() <= $from && ($f->to() === null || $f->to() >= $from) && FactKey::sameState($key, $f->said(), $value)) : null);
        self::refuse($follows !== null && $e === null, 'fact', 'لم يعد هذا الصفُّ في الملفّ.');
        self::refuse($correction && $e === null, 'fact', 'لا صفَّ ليُصحَّح.');
        if ($e === null || $e->provenance === LegalEntityFact::PROPOSED) return $e;
        self::refuse($e->withdrawn_at !== null || ($follows !== null && $e->superseded_by_id !== null && ! $correction), 'fact', 'تغيّر هذا الصفُّ منذ فتحتَه. افتح الملفَّ من جديد.');
        if (! $correction) {
            self::refuse($from <= $e->from(), 'from', 'ما قبلها بدأ في ' . $e->from() . '. اكتب يوماً بعده، أو صحّح القديمة إن كانت خطأً.');

            return $e;
        }
        self::refuse($e->superseded_by_id !== null && $from > (string) $e->to(), 'from', 'بعدها حالٌ مسجَّلة. اكتب بدايةً لا تتجاوز ' . $e->to() . '.');
        $began = self::replacedBy($of, (string) $e->id)->max(fn (LegalEntityFact $f) => $f->from());
        self::refuse($began !== null && $from <= $began, 'from', 'ما قبلها بدأ في ' . $began . '. اكتب يوماً بعده.');

        return $e;
    }

    private static function close(LegalEntity|Company $of, LegalEntityFact $e, LegalEntityFact $by, string $from, bool $correction, ?string $reason, User $person): void
    {
        if ($e->provenance === LegalEntityFact::PROPOSED) {
            $e->update(['superseded_by_id' => $by->id]);

            return;
        }
        $eve = self::before($from);
        if (! $correction) {
            $e->update(['superseded_by_id' => $by->id, 'effective_to' => $e->to() === null ? $eve : min($e->to(), $eve), 'closed_by' => $person->id]);

            return;
        }
        if ($e->superseded_by_id !== null) $by->update(['superseded_by_id' => $e->superseded_by_id]);
        foreach (self::replacedBy($of, (string) $e->id) as $was) $was->update(['superseded_by_id' => $by->id, 'effective_to' => $eve]);
        $e->update(['superseded_by_id' => $by->id, 'withdrawn_at' => now(), 'closed_by' => $person->id, 'closing_note' => hub_fit($reason, 500)]);
    }

    /** ما حلّت هذه محلَّه، من أيِّ مفتاح @return Collection<int, LegalEntityFact> */
    private static function replacedBy(LegalEntity|Company $of, string $id): Collection
    {
        return self::about($of)->stated()->where('superseded_by_id', $id)->orderBy('effective_from')->orderBy('id')->get()->toBase();
    }

    /** التأسيسُ أوّلُ المراحل: لا شيءَ قبله، ولا يقع بعد غيره @param Collection<int, LegalEntityFact> $stated @param array<string, string> $value */
    private static function first(Collection $stated, array $value, string $from, ?LegalEntityFact $corrected): void
    {
        foreach ($stated as $f) {
            if ($f->id === $corrected?->id) continue;
            self::refuse($value['stage'] === 'formed' && $f->from() < $from, 'value.stage', 'قبل هذا اليوم مرحلةٌ مسجَّلة (' . $f->from() . ')، والتأسيسُ أوّلُها.');
            self::refuse(($f->said()['stage'] ?? '') === 'formed' && $from <= $f->from(), 'value.stage', 'تأسَّس في ' . $f->from() . '، فلا مرحلةَ قبله.');
        }
    }
    /** لا يتجاوز مجموعُ فئةٍ المئةَ في يوم @param Collection<int, LegalEntityFact> $stated @param array<string, string> $value */
    private static function whole(Collection $stated, array $value, string $from, ?string $to, ?LegalEntityFact $earlier, bool $correction): void
    {
        $real = $earlier !== null && $earlier->provenance !== LegalEntityFact::PROPOSED ? $earlier : null;
        $ending = $real === null ? collect() : ($correction ? $stated->filter(fn (LegalEntityFact $f) => $f->superseded_by_id === $real->id) : collect([$real]));
        $over = Ownership::over($stated, $value, $from, $to, $real !== null && $correction ? [$real->id] : [], $ending->mapWithKeys(fn (LegalEntityFact $f) => [$f->id => self::before($from)])->all());
        self::refuse($over !== null, 'value.percentage', 'يصير مجموعُ الفئة ' . ($over['total'] ?? '') . '٪ في ' . ($over['day'] ?? '') . '. صحّح حصّةَ غيره أو أنهِها أولاً.');
    }

    /** ما تشير إليه القيمةُ يصله كاتبُها، أو كان في الصفِّ الذي تتبعه. ولا يملك الكيانُ نفسَه @param array<string, string> $value */
    private static function references(User $by, LegalEntity|Company $of, array $value, ?string $follows): void
    {
        $id = $value['holder_entity_id'] ?? null;
        if ($id === null || ($follows !== null && $id === (self::about($of)->whereKey($follows)->orderBy('id')->get()->get(0)?->said()['holder_entity_id'] ?? null))) return;
        self::refuse($id === (string) $of->getKey() || ! EntityScope::reaches($by, $id), 'value.holder_entity_id', 'اختر كياناً آخر ممّا تصل إليه.');
    }

    /** أفي الملفّ في ذلك الوقت ما يقول الشخصُ إنه ليس له؟ وما خُصَّ بمكانٍ لا يُقارن @param array<string, string> $value */
    private static function onRecord(LegalEntity|Company $of, array $value, string $from, ?string $to): bool
    {
        if (isset($value['where'])) return false;
        if ($value['what'] !== 'licence') return self::rows($of, $value['what'])->contains(fn (LegalEntityFact $f) => $f->withdrawn_at === null && $f->provenance !== LegalEntityFact::PROPOSED && self::meet($f, $from, $to) && ($f->said()['count'] ?? '') !== '0');

        return $of instanceof LegalEntity && ComplianceItem::whereIn('company_id', $of->verified()->select('company_id'))->where('kind', 'ترخيص تجاري')->where(fn ($q) => $q->whereNull('due')->orWhereDate('due', '>=', $from))->exists();
    }

    /** ما قيل فيه إن هذا ليس له، وينتهي الآن. وما قيل عن اليوم نفسِه أو بعده يُصحَّح أولاً @param array<string, string> $value */
    private static function saidNone(LegalEntity|Company $of, string $key, array $value, string $from, ?string $to, ?string $corrected): ?LegalEntityFact
    {
        $none = FactKey::noneOf($key);
        if ($none === null || ($value['count'] ?? '') === '0') return null;
        $f = self::rows($of, $none)->first(fn (LegalEntityFact $f) => $f->withdrawn_at === null && $f->provenance !== LegalEntityFact::PROPOSED && ($corrected === null || $f->superseded_by_id !== $corrected)
            && ($f->said()['what'] ?? '') === $key && ! isset($f->said()['where']) && self::meet($f, $from, $to));
        self::refuse($f !== null && $f->from() >= $from, 'from', 'مكتوبٌ أنه «' . FactShape::headline($none, $f?->said() ?? []) . '» من ' . $f?->from() . '. صحّح ذلك أو اسحبه أولاً.');

        return $f;
    }

    private static function meet(LegalEntityFact $f, string $from, ?string $to): bool
    {
        return ($to === null || $f->from() <= $to) && ($f->to() === null || $f->to() >= $from);
    }

    /**
     * الصفُّ نفسُه. الشروطُ على من يستدعيه، وهو يمسك القفل.
     *
     * @param  array<string, string>  $value
     * @param  array<string, mixed>  $more
     */
    public static function insert(LegalEntity|Company $of, string $key, array $value, string $from, ?string $to, array $more): LegalEntityFact
    {
        return LegalEntityFact::create([$of instanceof LegalEntity ? 'legal_entity_id' : 'company_id' => $of->getKey(), 'fact_key' => $key,
            'value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'effective_from' => $from, 'effective_to' => $to] + $more);
    }

    /** @param array<string, string> $a @param array<string, string> $b */
    private static function same(array $a, array $b): bool
    {
        ksort($a);
        ksort($b);

        return $a === $b;
    }

    public static function before(string $day): string
    {
        return CarbonImmutable::parse($day)->subDay()->toDateString();
    }

    private static function log(LegalEntity|Company $of, string $key, string $did, string $day, ?string $reason = null): void
    {
        LawLog::write(self::AUDIT, $of, $did . ' «' . FactKey::label($key) . '» من ' . $day, $reason === null || FactKey::isPrivate($key) ? [] : ['reason' => hub_fit($reason, 300)]);
    }

    /** @phpstan-assert false $when */
    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
