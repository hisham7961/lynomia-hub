<?php

namespace App\Support\Insights\Strategy\Entry;

use App\Models\Decision;
use App\Models\Strategy\Market;
use App\Models\Strategy\MarketFact;
use App\Models\Strategy\MarketPaper;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\Remediation;
use App\Support\Platform\TwoPeople;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Markets/{MarketBook,MarketFacts,EntryDesk}.php
 *
 * ما يكتبه الناسُ عن سوق: تعريفُه، وجوابُ كلِّ سؤالٍ بمصدره أو بأساس افتراضه، وورقةُ دخوله. والقرارُ يُسجَّل في
 * `decisions` القائم: لا يُدخِل السوقَ ولا يصرف، ويُكتب على النسخة التي قرأها من قرّر.
 */
final class EntryDesk
{
    use Refuses;

    public const AUDIT_ACTION = 'دخول الأسواق';

    /** @param array{name: string, country?: ?string, about?: ?string, buyers?: ?string} $in */
    public static function add(User $u, string $companyId, array $in): Market
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $companyId);
        try {
            return DB::transaction(function () use ($u, $companyId, $in) {
                $m = Market::query()->create(self::defined($in) + ['company_id' => $companyId, 'created_by' => $u->id]);
                self::log($m, 'إضافة سوق');

                return $m;
            });
        } catch (UniqueConstraintViolationException) {
            throw self::no('هذا السوقُ مسجَّلٌ من قبل بالاسم والبلد نفسِهما.', 'name');
        }
    }

    /** @param array{name: string, country?: ?string, about?: ?string, buyers?: ?string} $in */
    public static function edit(User $u, Market $m, array $in): void
    {
        try {
            self::locked($u, $m, function (Market $m) use ($in) {
                $m->fill(self::defined($in));
                $was = array_intersect_key($m->getOriginal(), $m->getDirty());
                if ($was === []) return;
                $m->save();
                self::log($m, 'تعديل تعريف السوق', ['before' => $was, 'after' => array_intersect_key($m->getAttributes(), $was)]);
            });
        } catch (UniqueConstraintViolationException) {
            throw self::no('للشركة سوقٌ آخرُ بهذا الاسم والبلد.', 'name');
        }
    }

    /** @param 'open'|'aside' $state */
    public static function state(User $u, Market $m, string $state, ?string $why): void
    {
        self::locked($u, $m, function (Market $m) use ($u, $state, $why) {
            if ($m->state === $state) return;
            self::refuse($state === 'aside' && blank($why), 'اكتب لماذا نتركه.', 'why');
            self::turn($u, $m, $state, $why);
        });
    }

    /** @param array<string, mixed> $in السؤالُ ونوعُ الجواب ومصدرُه ويومُه، ونصُّه أو رقمُه */
    public static function fact(User $u, Market $m, array $in): MarketFact
    {
        return self::locked($u, $m, function (Market $m) use ($u, $in) {
            self::refuse($m->state !== 'open', 'تركنا هذا السوق. أعد فتحَه ثم اكتب.', 'question');
            $of = self::answer($in) + ['market_id' => $m->id, 'company_id' => $m->company_id];
            // ضغطتان على «احفظ»: الجوابُ نفسُه من المصدر نفسِه في اليوم نفسِه جوابٌ واحد
            $q = MarketFact::query()->where('market_id', $m->id)->whereNull('withdrawn_at');
            $q->whereDate('seen_on', $of['seen_on']);
            foreach (['question', 'kind', 'body', 'value', 'value_to', 'currency', 'counts', 'about_year', 'source'] as $c) $of[$c] === null ? $q->whereNull($c) : $q->where($c, $of[$c]);
            $q->orderByDesc('id');
            $same = $q->first();
            if ($same !== null) return $same;
            $f = MarketFact::query()->create($of + ['written_by' => $u->id]);
            self::log($m, 'جوابٌ عن: ' . Questions::ALL[$f->question][0], ['after' => ['fact' => $f->id, 'kind' => Questions::KINDS[$f->kind]]]);

            return $f;
        });
    }

    public static function withdraw(User $u, Market $m, int $factId, string $why): void
    {
        self::locked($u, $m, function (Market $m) use ($u, $factId, $why) {
            $f = MarketFact::query()->where('market_id', $m->id)->findOrFail($factId);
            self::refuse($f->withdrawn_at !== null, 'سُحب هذا الجوابُ من قبل.');
            $f->update(['withdrawn_at' => now(), 'withdrawn_by' => $u->id, 'withdrawn_why' => $why]);
            self::log($m, 'سحبُ جوابٍ عن: ' . Questions::ALL[$f->question][0], ['reason' => hub_fit($why, 300), 'after' => ['fact' => $f->id]]);
        });
    }

    /**
     * نسخةٌ من ورقة الدخول. يُحفظ معها ما كنا نعرفه وما نفترضه وما لا نعرفه يومَ كُتبت
     *
     * @param  array{offer: string, asks?: array<string, mixed>, stops?: ?string, note?: ?string}  $in
     * @param  int  $on  النسخةُ التي كانت أمام من كتب، أو صفر
     */
    public static function write(User $u, Market $m, array $in, int $on): MarketPaper
    {
        return self::locked($u, $m, function (Market $m) use ($u, $in, $on) {
            self::refuse($m->state !== 'open', 'تركنا هذا السوق. أعد فتحَه ثم اكتب.', 'offer');
            $asks = [];
            foreach (Questions::ASKS as $key => $label) {
                $one = (array) ($in['asks'][$key] ?? []);
                $state = isset(Questions::ASK_STATES[$one['state'] ?? '']) ? (string) $one['state'] : 'open';
                $note = trim((string) ($one['note'] ?? '')) ?: null;
                self::refuse($state === 'done' && $note === null, "اكتب كيف حُسم «{$label}».", "asks.{$key}.note");
                $asks[] = ['key' => $key, 'state' => $state, 'note' => $note === null ? null : hub_fit($note, 200)];
            }
            $of = ['offer' => $in['offer'], 'asks' => $asks, 'stops' => trim((string) ($in['stops'] ?? '')) ?: null, 'note' => trim((string) ($in['note'] ?? '')) ?: null, 'stood' => Facts::pins($m, Facts::standing([$m->id])[$m->id])];
            $last = EntryBook::latest([$m->id])[$m->id] ?? null;
            // ضغطتان على «احفظ»: الثانيةُ تعيد ما كُتب
            if ($last !== null && $last->version === $on + 1 && $last->written_by === $u->id && $last->print === self::print($m->id, $last->version, $of)) return $last;
            self::refuse(($last->version ?? 0) !== $on, 'كتب غيرُك نسخةً من الورقة بعد أن فتحت الصفحة. اقرأها ثم اكتب فوقها.', 'offer');
            $p = MarketPaper::query()->create($of + ['market_id' => $m->id, 'company_id' => $m->company_id, 'version' => $on + 1, 'print' => self::print($m->id, $on + 1, $of), 'written_by' => $u->id]);
            self::log($m, "ورقةُ الدخول، النسخة {$p->version}");

            return $p;
        });
    }

    /** من يقرّر في الدخول: من يضيف في سجل القرارات. و«ندخل» لمن يحمل رايةَ الاعتماد ولا يدَ له ولا لحسابٍ ثانٍ له فيما كُتب، والمالكُ مستثنى @param list<string> $writers `writers()` */
    public static function decides(User $u, array $writers, string $verdict): bool
    {
        return TwoPeople::isPerson($u) && hub_can($u, 'decisions', 'a') && ! hub_needs_approval($u, 'decisions', 'a')
            && ($verdict !== 'go' || (hub_flag($u, 'approve') && (hub_is_owner($u) || (! in_array((string) $u->id, $writers, true) && TwoPeople::oneOf($u, $writers) === null))));
    }

    /** كلُّ من كتب: أجوبةَ السوق وكلَّ نسخةٍ من ورقته. من نسخها بعدهم لا يمحو أيديَهم @return list<string> */
    public static function writers(string $marketId): array
    {
        $of = fn (string $model) => $model::query()->where('market_id', $marketId)->distinct()->orderBy('written_by')->pluck('written_by')->all();

        return array_values(array_unique(array_map('strval', array_filter([...$of(MarketPaper::class), ...$of(MarketFact::class)]))));
    }

    /** الحقُّ وحدَه، قبل تأكيد الهوية: ٤٠٤ لمن لا يقرأ السوق، و٤٠٣ لمن لا يقرّر فيه. ويعيد آخرَ نسخةٍ من ورقته */
    public static function demandRight(User $u, Market $m, string $verdict): ?MarketPaper
    {
        abort_unless(SectionAccess::mayRead(SectionAccess::MARKET, $u, $m->company_id), 404);
        $p = EntryBook::latest([$m->id])[$m->id] ?? null;
        abort_unless(self::decides($u, self::writers($m->id), $verdict), 403, $verdict === 'go' ? 'قرارُ الدخول لمن يحمل رايةَ الاعتماد ولم يكتب في هذا السوق، لا بحسابه ولا بحسابٍ يدخله' : 'القرارُ لمن يضيف في سجل القرارات');

        return $p;
    }

    /** الحقُّ ثم ما يُقرَّر فيه: من لا يقرّر يأخذ ٤٠٣ ولا يُطلب منه تأكيدُ هويته */
    public static function demandDecide(User $u, Market $m, string $verdict): MarketPaper
    {
        $p = self::demandRight($u, $m, $verdict);
        if ($p === null) throw self::no('اكتب ورقةَ الدخول أولاً.', 'verdict');
        self::refuse($p->verdict !== null, 'قُرّر في هذه النسخة من قبل. اكتب نسخةً جديدة إن تغيّر شيء.', 'verdict');
        self::refuse($m->state !== 'open', 'تركنا هذا السوق. أعد فتحَه أولاً.', 'verdict');

        return $p;
    }

    private const TITLES = ['go' => 'ندخل سوق', 'wait' => 'نؤجّل دخول سوق', 'no' => 'لا ندخل سوق'];

    /** @param 'go'|'wait'|'no' $verdict @param string $seen `EntryBook::sum` كما كانت أمام من قرّر */
    public static function decide(User $u, Market $m, string $verdict, string $why, ?string $due, string $seen): Decision
    {
        self::demandDecide($u, $m, $verdict);

        $d = DB::transaction(function () use ($u, $m, $verdict, $why, $due, $seen) {
            $m = self::row($m->id);
            $p = self::demandDecide($u, $m, $verdict);
            $now = Facts::standing([$m->id])[$m->id];
            $pins = Facts::pins($m, $now);
            self::refuse(Facts::moved($p->stood, $pins) !== [], 'تغيّر ما نعرفه عن السوق بعد كتابة الورقة. اكتب نسخةً جديدة منها ثم قرّر.', 'verdict');
            self::refuse(! hash_equals(EntryBook::sum($p, $pins), $seen), 'كُتبت نسخةٌ بعد أن فتحت الصفحة. اقرأها ثم قرّر.', 'verdict');
            $blocks = $verdict === 'go' ? EntryBook::blocks($p) : [];
            self::refuse($blocks !== [], implode('. ', $blocks) . '. اكتبه في نسخةٍ جديدة، أو أجّل القرار.', 'verdict');
            // ما لا نعرفه يُكتب مع القرار: من يقرؤه بعد عامٍ يعرف على ماذا بُني
            $d = Decision::create(['title' => Str::limit(self::TITLES[$verdict] . " «{$m->name}»", 300, ''), 'reason' => $why . "\n\nيومَ القرار: " . EntryBook::known(Facts::tally($now)),
                'notes' => "ورقةُ دخول السوق، النسخة {$p->version}: " . route('markets.show', $m->id), 'owner_id' => $u->id, 'date' => today()->toDateString(), 'due' => $due, 'company_id' => $m->company_id, 'status' => $verdict === 'no' ? 'منفَّذ' : 'لم يبدأ']);
            $p->update(['verdict' => $verdict, 'decided_by' => $u->id, 'decided_at' => now(), 'decision_id' => $d->id]);
            self::log($m, 'قرار: ' . EntryBook::VERDICTS[$verdict] . "، على النسخة {$p->version}", ['reason' => hub_fit($why, 300)]);
            if ($verdict === 'go' && $p->written_by === $u->id) hub_audit(TwoPeople::AUDIT_OWNER_SELF, 'decisions', (string) $d->id, hub_fit("دخول سوق «{$m->name}»، النسخة {$p->version}", 300), ['reason' => 'كتب الورقةَ وقرّر فيها، وهذا مسموحٌ للمالك وحدَه', 'company_id' => $m->company_id]);
            if ($verdict === 'no') self::turn($u, $m, 'aside', hub_fit($why, 300));

            return $d;
        });
        EntryWatch::check($m->id);

        return $d;
    }

    /** مهمةٌ لسؤالٍ لا نعرف جوابَه. الضغطةُ الثانية تفتح المهمةَ نفسَها @return array{task: Task, created: bool} */
    public static function task(User $u, Market $m, string $question): array
    {
        abort_unless(SectionAccess::mayRead(SectionAccess::MARKET, $u, $m->company_id), 404);

        return Remediation::open(['kind' => 'market', 'module' => 'competitors', 'record' => null, 'key' => "market:ask:{$m->id}:{$question}", 'title' => 'سوق «' . $m->name . '»: ' . Questions::ALL[$question][0], 'body' => 'ابحث عن الجواب، ثم اكتبه في صفحة السوق بمصدره ويومه.',
            'company_id' => $m->company_id, 'project_id' => null, 'name' => $m->name, 'link' => self::link($m) . '#q-' . $question], [], $u);
    }

    /** رابطُ السوق داخليّاً، ومعه الشركة: به يُعرف من يقرأ إشعارَه */
    public static function link(Market $m): string
    {
        return route('markets.show', ['id' => $m->id, 'company' => $m->company_id], false);
    }

    /** بصمةُ النسخة. القيمُ مرتّبةٌ بيدنا: عمودُ JSON يعيد ترتيبَ مفاتيحه @param array<string, mixed> $of @return non-empty-string */
    private static function print(string $marketId, int $version, array $of): string
    {
        return hash('sha256', json_encode([$marketId, $version, $of['offer'], array_map(fn ($a) => [$a['key'], $a['state'], $a['note']], $of['asks']), $of['stops'], $of['note'], array_map(fn ($s) => [$s['q'], $s['state'], $s['ids']], $of['stood'])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** يقرأ الجوابَ ويردّ ما ينقصه @param array<string, mixed> $in @return array<string, mixed> */
    private static function answer(array $in): array
    {
        $q = (string) $in['question'];
        [, $type, $counts, $needsYear] = Questions::ALL[$q];
        $kind = (string) $in['kind'];
        self::refuse(! isset(Questions::kinds($q)[$kind]), 'ما لم يحدث بعد مفترضٌ دائماً، مهما كان مصدرُه.', 'kind');
        self::refuse(blank($in['source'] ?? null), 'اكتب ' . ['source' => 'مصدرَ الجواب', 'told' => 'من قاله', 'assumed' => 'على أيِّ أساسٍ نفترضه'][$kind] . '.', 'source');
        $of = ['question' => $q, 'kind' => $kind, 'body' => null, 'value' => null, 'value_to' => null, 'currency' => null, 'counts' => null, 'about_year' => null, 'source' => $in['source'], 'url' => $in['url'] ?? null, 'seen_on' => $in['seen_on']];
        if ($type === 'text') {
            self::refuse(blank($in['body'] ?? null), 'اكتب الجواب.', 'body');

            return ['body' => $in['body']] + $of;
        }
        self::refuse(blank($in['number'] ?? null), 'اكتب الرقم.', 'number');
        $whole = in_array($type, ['count', 'days'], true);
        foreach (['number', 'number_to'] as $f) self::refuse($whole && filled($in[$f] ?? null) && preg_match('/^\d{1,12}$/', (string) $in[$f]) !== 1, 'اكتب عدداً صحيحاً.', $f);
        foreach (['number', 'number_to'] as $f) self::refuse($type !== 'percent' && str_starts_with((string) ($in[$f] ?? ''), '-'), 'اكتب رقماً موجباً.', $f);
        self::refuse(filled($in['number_to'] ?? null) && BigDecimal::of($in['number_to'])->isLessThanOrEqualTo($in['number']), 'اكتب في «إلى» رقماً أكبر، أو اتركه فارغاً.', 'number_to');
        self::refuse($type === 'money' && blank($in['currency'] ?? null), 'اختر العملة.', 'currency');
        self::refuse(blank($in['counts'] ?? null), "اكتب {$counts}: رقمٌ لا يُعرف ماذا يعدّ لا يُقارن بغيره.", 'counts');
        self::refuse($needsYear && blank($in['year'] ?? null), 'اكتب العامَ الذي يتكلم عنه الرقم.', 'year');
        self::refuse($kind !== 'assumed' && (int) ($in['year'] ?? 0) > today()->year, 'رقمُ عامٍ لم يأتِ توقُّع. اكتبه مفترضاً.', 'kind');
        $six = fn ($v) => blank($v) ? null : (string) BigDecimal::of($v)->toScale(6);

        return ['value' => $six($in['number']), 'value_to' => $six($in['number_to'] ?? null), 'currency' => $type === 'money' ? $in['currency'] : null, 'counts' => $in['counts'], 'about_year' => filled($in['year'] ?? null) ? (int) $in['year'] : null] + $of;
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private static function defined(array $in): array
    {
        return ['name' => $in['name'], 'country' => $in['country'] ?? null, 'about' => $in['about'] ?? null, 'buyers' => $in['buyers'] ?? 'both'];
    }

    private static function turn(User $u, Market $m, string $state, ?string $why): void
    {
        $m->update(['state' => $state, 'state_why' => $state === 'aside' ? $why : null, 'state_by' => $u->id, 'state_on' => today()->toDateString()]);
        self::log($m, $state === 'aside' ? 'ترك السوق' : 'إعادة فتح السوق', ['reason' => $why === null ? null : hub_fit($why, 300)]);
    }

    /**
     * @template T
     *
     * @param  callable(Market): T  $do
     * @return T
     */
    private static function locked(User $u, Market $m, callable $do): mixed
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $m->company_id);
        $out = DB::transaction(fn () => $do(self::row($m->id)));
        EntryWatch::check($m->id);   // ما رُوجع مصدرُه يُغلق تنبيهَه الآن لا غداً

        return $out;
    }

    /** السوقُ يُقفل قبل قراءة أيِّ شيءٍ عنه */
    private static function row(string $id): Market
    {
        $q = Market::query()->whereKey($id);
        $q->lockForUpdate();

        return $q->firstOrFail();
    }

    /** @param array<string, mixed> $extra */
    private static function log(Market $m, string $what, array $extra = []): void
    {
        hub_audit(self::AUDIT_ACTION, 'competitors', null, hub_fit("{$what}: {$m->name}", 300), ['company_id' => $m->company_id] + $extra);
    }
}
