<?php

namespace App\Support\Law\Sources;

use App\Models\LawPack;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Models\User;
use App\Support\Insights\Strategy\Market\PageLook;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\Counted;
use App\Support\Platform\WebHost;
use App\Support\Research\Rules\Manners;
use App\Support\Research\Rules\ReadingStop;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Monitoring/{SourceMonitor,SourceChanges}.php
 *
 * متابعةُ النصوص الرسمية: تُقرأ الصفحةُ في موعدها، وإن تغيّر نصُّها كُتب الفرقُ مرّةً وقيل عن القواعد التي تستند إليها إنها تحتاج
 * نظراً. **ولا تُغيَّر قاعدةٌ هنا أبداً:** تبقى كما اعتُمدت حتى يكتب إنسانٌ نسخةً بعدها أو يقول مؤهَّلٌ إنها باقية.
 * وما تعذّرت قراءتُه لا يُقال عنه «لم يتغيّر». والعنوانُ يمرّ بحارس الاتصال نفسِه (`PageLook` ← `SiteReader`).
 */
final class SourceWatch
{
    /** بعدها يُقال إن النصَّ لا يُقرأ */
    private const GIVES_UP = 3;

    /** بين نظرتين يطلبهما إنسان، بالدقائق */
    private const REST = 5;

    /** أكثرُ ما يُسأل موقعٌ واحدٌ في الدورة */
    private const A_SITE = 5;

    /** بقي من النصّ المعروف أقلُّ من هذا من مئة: صفحةٌ غيرُها أقربُ من تعديل، فينظر إنسان */
    private const SHARP = 40;

    private const DOMAIN = 'law';

    /** قُرئت صفحةٌ ولا نعرف أهي النصّ */
    private const DOUBTS = ['moved' => 'تُحوِّل إلى صفحةٍ أخرى في الموقع، فلا نعرف أهي النصّ', 'strange' => 'أكثرُ ما نعرفه من نصّها ليس فيما قُرئ، فقد تكون صفحةَ دخولٍ أو خطأ'];

    /** @return array<string, string> جوابُ المحاولة ⇒ ما يُقال */
    public static function states(): array
    {
        return self::DOUBTS + PageLook::STATES;
    }

    // ── ما يفعله الناس ──

    /** تُشغَّل بيد إنسان، وتبدأ بقراءةٍ يُقاس عليها ما بعدها */
    public static function set(User $by, LawSource $s, bool $on): LawSourceWatch
    {
        abort_unless(RuleScope::writes($by), 403, RuleScope::denied($by) ?? 'متابعةُ النصوص لمن يكتب القواعد');

        return self::inPack($s, function (LawSource $s) use ($by, $on) {
            self::refuse($on && blank($s->url), 'source', 'اكتب صفحتَه الرسميةَ أولاً.');
            $w = self::of($s) ?? new LawSourceWatch(['source_id' => $s->id, 'state' => 'off', 'url' => (string) $s->url]);
            self::refuse(! $on && $w->state === 'off', 'source', 'متابعتُه موقوفة.');
            // عنوانٌ غيرُ الذي قُرئ منه المحفوظ: يُقاس على أوّل قراءةٍ من الجديد
            if ($on && $w->url !== $s->url) $w->fill(['url' => $s->url, 'text' => null, 'read_at' => null, 'last' => null, 'skips' => null, 'doubt' => null, 'landed' => null, 'landed_ok' => null]);
            $w->fill(['state' => $on ? 'on' : 'off', 'set_by' => $by->id, 'busy_until' => null] + ($on ? ['next_at' => now(), 'misses' => 0] : ['next_at' => null]))->save();
            if (! $on) AlertEngine::settle(self::unreadKey($s), 'أُوقفت متابعتُه');
            RuleDesk::log(($on ? 'متابعةُ صفحة ' : 'إيقافُ متابعة صفحة ') . $s->title);

            return $w;
        });
    }

    /** تغيّر عنوانُ مصدرٍ لم يُوقَّع عليه: تقف متابعتُه حتى تُطلب للعنوان الجديد */
    public static function moved(LawSource $s): void
    {
        $w = self::of($s);
        if ($w !== null && $w->url !== $s->url) $w->update(['state' => 'off', 'next_at' => null, 'busy_until' => null]);
    }

    /** نُظر في التغيُّر. والقواعدُ التي تحتاج نظراً تبقى كذلك: لكلِّ واحدةٍ قولُها */
    public static function done(User $by, LawSourceChange $c, string $note): LawSourceChange
    {
        $pack = LawPack::findOrFail($c->pack_id);
        abort_unless(RuleScope::writes($by) || RuleScope::qualification($by, $pack->country) !== null, 403, RuleScope::denied($by) ?? 'ينظر فيه من يكتب القواعدَ أو مؤهَّلٌ مسجَّلٌ لهذه الدولة');
        self::refuse(mb_strlen(trim($note)) < 5, 'note', 'اكتب ما وجدتَه في التغيُّر.');

        return RuleDesk::locked($pack, function () use ($by, $c, $note) {
            $c = LawSourceChange::findOrFail($c->id);
            self::refuse($c->done_at !== null, 'note', 'نُظر فيه من قبل.');
            $c->update(['done_at' => now(), 'done_by' => $by->id, 'done_note' => hub_fit(trim($note), 500)]);
            AlertEngine::settle(self::key($c), 'نُظر فيه');
            RuleDesk::log('نُظر في تغيُّر نصّ ' . LawSource::whereKey($c->source_id)->value('title'), $note);

            return $c;
        });
    }

    // ── ما يُسأل عند التوقيع والاعتماد ──

    /** نصٌّ تستند إليه تغيّر ولم يُنظر فيه بعد، أو غيرُ ما وُقّعت عليه. و`$confirmed` بصمةُ أسطرٍ مُعلَّمةٍ قرأها من يعتمد (`SourceMarks::confirms`) */
    public static function standsInTheWay(LawRuleVersion $v, string $confirmed = ''): ?string
    {
        $ids = array_column((array) $v->cites, 'source');
        if ($ids === [] || ! hub_has_col('law_source_changes', 'seen_at')) return null;
        // قُرئ من الصفحة نصٌّ لم يُعرف أهو القانونُ وقد أُعيدت كتابتُه أم صفحةٌ أخرى: لا يُوقَّع ولا يُعتمد حتى يقول إنسان.
        // ومن أوقف المتابعةَ أو صحّح العنوانَ قال إنه ليس هو، فيُقال ذلك لمن يعتمد (`stopped`) ولا يُمنع
        $doubt = LawSourceWatch::query()->where(fn ($q) => $q->whereIn('source_id', $ids))->where('state', 'on')->whereNotNull('doubt')->oldest('id')->value('source_id');
        if ($doubt !== null) return 'آخرُ ما قُرئ من صفحة «' . LawSource::whereKey($doubt)->value('title') . '» لا يشبه ما نعرفه. افتح المصدرَ وقل أهو النصُّ أم لا، ثم عُد.';
        $c = LawSourceChange::query()->where(fn ($q) => $q->whereIn('source_id', $ids))->where(fn ($q) => $q->whereNull('done_at')->when($v->signed_at !== null, fn ($w) => $w->orWhere('seen_at', '>=', $v->signed_at)))->oldest('seen_at')->oldest('id')->first();
        if ($c === null) {
            ['other' => $other, 'marked' => $marked] = SourceMarks::since($v);
            if ($other !== null) return "نصُّ «{$other}» الآن غيرُ ما كان ساعةَ توقيعها. تُعاد، ويوقّعها المؤهَّلُ على النصّ كما صار.";

            return hash_equals(SourceMarks::confirms($marked), $confirmed) || $marked === [] ? null : 'تبدّلت بعد توقيعها أسطرٌ عُلّم أنها تتغيّر كلَّ مرّة، ولم يتغيّر غيرُها. اقرأها وأكّد أنها لا تمسّ القاعدة.';
        }
        $title = LawSource::whereKey($c->source_id)->value('title');

        return $c->done_at === null ? "تغيّر نصُّ «{$title}» ولم يُنظر فيه. اقرأ التغيُّر أولاً." : "تغيّر نصُّ «{$title}» بعد توقيعها. تُعاد، ويوقّعها المؤهَّلُ على النصّ كما صار.";
    }

    /** مصادرُ أُوقفت متابعتُها وآخرُ ما قُرئ منها لا يشبه المعروف: من يوقّع أو يعتمد يفتحها بنفسه @param list<string> $ids @return list<string> عناوينُها */
    public static function stopped(array $ids): array
    {
        if ($ids === [] || ! hub_has_col('law_source_watches', 'doubt')) return [];
        $off = LawSourceWatch::query()->where(fn ($q) => $q->whereIn('source_id', $ids))->where('state', 'off')->whereNotNull('doubt')->oldest('id')->pluck('source_id')->all();

        return $off === [] ? [] : LawSource::query()->where(fn ($q) => $q->whereIn('id', $off))->oldest('id')->pluck('title')->all();
    }

    // ── الدورة ──

    /** @return array{looked: int, changed: int, missed: int, broken: int} */
    public static function run(int $most = 40, int $seconds = 240): array
    {
        $told = ['looked' => 0, 'changed' => 0, 'missed' => 0, 'broken' => 0];
        if (self::shut()) return $told;
        $until = microtime(true) + $seconds;
        $sites = [];
        foreach (LawSourceWatch::query()->where('state', 'on')->where('next_at', '<=', now())->orderBy('next_at')->orderBy('id')->limit(1000)->pluck('url', 'source_id') as $id => $url) {
            if ($told['looked'] >= $most || microtime(true) > $until) break;
            $site = (string) WebHost::of($url);
            if (($sites[$site] ?? 0) >= self::A_SITE) continue;
            try {
                $came = self::look((string) $id);
            } catch (\Throwable $e) {
                // صفحةٌ لا تُحفظ لا توقف غيرَها، وتنتظر الغد
                LawSourceWatch::query()->where('source_id', $id)->update(['next_at' => now()->addDay(), 'busy_until' => null]);
                $told['broken']++;
                report($e);
                continue;
            }
            if (! in_array($came, ['first', 'same', 'marked', 'changed', 'missed'], true)) continue;
            $sites[$site] = ($sites[$site] ?? 0) + 1;
            $told['looked']++;
            if ($came === 'changed' || $came === 'missed') $told[$came]++;
        }

        return $told;
    }

    /**
     * نظرةٌ واحدة: تُحجز، ثم تُقرأ خارج المعاملة، ثم يُكتب ما كان
     *
     * @return string 'first' · 'same' · 'marked' · 'changed' · 'missed' · 'busy' · 'early' · 'off' · 'shut'، أو سببٌ من `Manners::OURS`
     */
    public static function look(string $sourceId, bool $asked = false): string
    {
        if (self::shut()) return 'shut';
        $s = LawSource::findOrFail($sourceId);
        $w = self::inPack($s, function (LawSource $s) use ($asked): LawSourceWatch|string {
            $w = self::of($s);
            if ($w === null || $w->state !== 'on' || $w->url !== $s->url) return 'off';
            if ($w->busy_until?->isFuture()) return 'busy';
            if ($asked ? $w->tried_at?->gt(now()->subMinutes(self::REST)) : $w->next_at === null || $w->next_at->isFuture()) return 'early';
            $w->update(['busy_until' => now()->addMinutes(3), 'tried_at' => now()]);

            return $w;
        });
        if (is_string($w)) return $w;
        $page = PageLook::at($w->url, null);

        return self::inPack($s, function (LawSource $s) use ($w, $page) {
            $now = self::of($s);
            // أُوقفت أو تبدّل عنوانُها وهي تُقرأ
            if ($now === null || $now->state !== 'on' || $now->url !== $w->url || $s->url !== $w->url) {
                $now?->update(['busy_until' => null]);

                return 'off';
            }

            // لم نطلبها لسببٍ من عندنا (أُوقفت القراءةُ أو مُنع الموقع): لا إخفاقَ على النصّ، ونعود بعد حين
            if ($page->state === 'held') {
                $now->update(['busy_until' => null, 'next_at' => $page->why === Manners::CLOSED ? now()->addDay() : now()->addHour()]);

                return (string) $page->why;
            }
            if ($page->state !== 'read') return self::missed($s, $now, $page->state);
            $text = LawText::clean((string) $page->text);
            $away = $page->landed !== null && $page->landed !== $now->landed_ok;
            if ($away || ($now->text !== null && LawText::left($now->text, $text) < self::SHARP)) return self::missed($s, $now, $away ? 'moved' : 'strange', $text, $page->landed);

            return self::read($s, $now, $text);
        });
    }

    /** @internal ينادى تحت قفل الدولة: من النظرة، وممّن قال إن المشكوكَ فيه هو النصّ @return 'first'|'same'|'marked'|'changed' */
    public static function read(LawSource $s, LawSourceWatch $w, string $text): string
    {
        $was = $w->text;
        $since = $w->read_at;
        $back = self::lastKind($s) === 'gone';
        $w->update(['text' => $text, 'read_at' => now(), 'last' => 'read', 'misses' => 0, 'doubt' => null, 'landed' => null, 'busy_until' => null, 'next_at' => now()->addDay()]);
        AlertEngine::settle(self::unreadKey($s));
        if ($was === null) return 'first';
        $marked = SourceMarks::moved($s, $w, $was, $text);
        $d = LawText::diff($was, $text, array_column((array) $w->skips, 'shape'));
        if ($d['added_count'] + $d['removed_count'] === 0 && ! $back) return $marked ? 'marked' : 'same';
        self::tell($s, $back ? 'back' : 'text', $since, $d);

        return 'changed';
    }

    /** @return 'changed'|'missed' */
    private static function missed(LawSource $s, LawSourceWatch $w, string $state, ?string $doubt = null, ?string $landed = null): string
    {
        // قالها الموقعُ مرتين متتاليتين لنصٍّ قرأناه من قبل. ومرةٌ واحدة قد تكون عطلاً عندهم
        $gone = $state === 'gone' && $w->last === 'gone' && $w->read_at !== null && self::lastKind($s) !== 'gone';
        $misses = min(60000, $w->misses + 1);
        // ما شككنا فيه يبقى حتى يُنظر فيه أو يُقرأ النصّ: عطلٌ بعده لا يُسقطه
        $w->update(($doubt === null ? [] : ['doubt' => $doubt, 'landed' => $landed]) + ['last' => $state, 'misses' => $misses, 'busy_until' => null, 'next_at' => now()->addDays($misses > self::GIVES_UP ? 3 : 1)]);
        if ($gone) {
            AlertEngine::settle(self::unreadKey($s));
            self::tell($s, 'gone', $w->read_at, ['added' => [], 'removed' => [], 'added_count' => 0, 'removed_count' => 0]);

            return 'changed';
        }
        if ($doubt !== null) {
            AlertEngine::raise(self::unreadKey($s), ['title' => "صفحةُ «{$s->title}» تحتاج من ينظر", 'body' => self::DOUBTS[$state] . '. ' . ($w->text === null ? 'لم يُحفظ لها نصّ.' : 'بقي النصُّ المحفوظُ كما كان، ولا نعرف إن تغيّر بعده.'), 'severity' => 'medium'] + self::about($s));

            return 'missed';
        }
        if ($misses >= self::GIVES_UP && self::lastKind($s) !== 'gone') {
            AlertEngine::raise(self::unreadKey($s), ['title' => "لا نقدر على قراءة نصّ «{$s->title}»", 'body' => self::states()[$state] . '. حاولنا ' . Counted::of($misses, 'time') . '. ' . ($w->read_at === null ? 'لم تُقرأ قطّ' : 'آخرُ قراءةٍ في ' . $w->read_at->toDateString()) . '، ولا نعرف إن تغيّر بعدها.', 'severity' => 'medium'] + self::about($s));
        }

        return 'missed';
    }

    /** @param array{added: list<array{0: int, 1: string}>, removed: list<array{0: int, 1: string}>, added_count: int, removed_count: int} $d */
    private static function tell(LawSource $s, string $kind, ?Carbon $since, array $d): void
    {
        $said = "نصُّ «{$s->title}» " . ['text' => 'تغيّر', 'gone' => 'لم يعد في صفحته', 'back' => 'عاد إلى صفحته'][$kind] . ' في ' . today()->toDateString() . '.';
        $hit = RuleDesk::citing($s)->filter(fn (LawRuleVersion $v) => $v->state === 'active')->values();
        foreach ($hit as $v) RuleDesk::flag($v, $said);
        $c = LawSourceChange::create(['source_id' => $s->id, 'pack_id' => $s->pack_id, 'kind' => $kind, 'since' => $since, 'seen_at' => now(), 'rules' => $hit->pluck('id')->all()] + $d);
        // ما كتبه غيرُنا لا يدخل الإشعار: العددُ وحدَه
        $parts = array_filter([$c->added_count ? 'جدّ ' . Counted::of($c->added_count, 'line') : null, $c->removed_count ? 'ذهب ' . Counted::of($c->removed_count, 'line') : null]);
        AlertEngine::raise(self::key($c), ['title' => $said, 'body' => ($parts === [] ? '' : implode('، و', $parts) . '. ') . ($hit->isEmpty() ? 'لا قاعدةَ معتمدةً تستند إليه.' : 'تستند إليه ' . Counted::of($hit->count(), 'rule') . ' معتمدة، وبقيت كما هي حتى يُنظر فيها.'), 'severity' => $hit->isEmpty() ? 'medium' : 'high'] + self::about($s));
    }

    /** @return array<string, mixed> */
    private static function about(LawSource $s): array
    {
        $country = (string) LawPack::whereKey($s->pack_id)->value('country');
        $who = User::query()->with('role')->where('status', User::STATUS_ACTIVE)->oldest('id')->get()->filter(fn (User $u) => RuleScope::writes($u) || RuleScope::approves($u) || RuleScope::qualification($u, $country) !== null);

        return ['domain' => self::DOMAIN, 'subject' => $s->id, 'module' => 'companies', 'link' => route('law.rules.pack', $s->pack_id, false) . '#s-' . $s->id, 'recipients' => $who->pluck('id')->values()->all()];
    }

    /** ما يُقال لمن طلب النظرة */
    public static function answer(string $came, LawSource $s): string
    {
        if (Manners::ours($came)) return 'لم نطلب الصفحة: ' . Manners::OURS[$came] . '.';

        return match ($came) {
            // لا نعرف من أوّل قراءةٍ أهو النصّ أم صفحةُ دخول: يُقال أوّلُه لمن يعرف
            'first' => 'قُرئت الصفحةُ وحُفظت، ويُقاس عليها ما بعدها. أوّلُها: «' . Str::limit(Str::before((string) self::of($s)?->text, "\n"), 160) . '». إن لم يكن هذا هو النصَّ فأوقف المتابعةَ واكتب عنواناً غيرَه.',
            'same' => 'النصُّ كما قُرئ آخرَ مرّة.',
            'marked' => 'تغيّر سطرٌ عُلّم أنه يتغيّر كلَّ مرّة، ولم يتغيّر غيرُه. تجد ما كان وما صار عند المصدر.',
            'changed' => 'تغيّر النصّ. تجد الفرقَ عند المصدر.',
            'busy' => 'يُقرأ الآن. أعد فتح الصفحة بعد دقيقة.',
            'early' => 'نظرنا إليه قبل قليل. انتظر ' . Counted::of(self::REST, 'minute') . '.',
            'off' => 'متابعتُه موقوفة.',
            'shut' => 'الاتصالُ بالخارج مطفأٌ في هذه البيئة، أو القواعدُ غيرُ مفعَّلة. لم يُقرأ شيء.',
            default => 'لم يُقرأ: ' . (self::states()[(string) self::of($s)?->last] ?? 'سببٌ غير معروف') . '. ولا نعرف إن تغيّر.',
        };
    }

    // ── ما يُقرأ ──

    /** @param list<string> $ids @return Collection<string, LawSourceWatch> بلا النصّ المحفوظ. وما ينتظر من ينظر معه */
    public static function all(array $ids): Collection
    {
        return LawSourceWatch::query()->where(fn ($q) => $q->whereIn('source_id', $ids))->oldest('id')->get(['id', 'source_id', 'state', 'url', 'read_at', 'last', 'misses', 'tried_at', 'next_at', 'skips', 'doubt', 'landed'])->keyBy('source_id')->toBase();
    }

    /** ما لم يُنظر فيه أولاً، ثم الأحدث @return Collection<int, LawSourceChange> */
    public static function changes(string $packId, int $most = 20): Collection
    {
        $q = LawSourceChange::query()->where('pack_id', $packId);
        $q->orderByRaw('CASE WHEN done_at IS NULL THEN 0 ELSE 1 END')->orderByDesc('seen_at')->orderByDesc('id')->limit($most);

        return $q->get()->toBase();
    }

    /** أوقف المالكُ القراءةَ كلَّها، ومنذ متى. وفارغٌ إن لم يوقفها. واسمُه وسببُه في شاشته وحدَها */
    public static function held(): string
    {
        $stop = ReadingStop::standing();

        return $stop === null ? '' : 'أوقف المالكُ القراءةَ من الإنترنت' . ($stop->placed_at === null ? '' : ' في ' . Carbon::parse($stop->placed_at)->toDateString()) . '.';
    }

    /** حالُ المتابعة في جملة. ما لم يُقرأ لا يُقال إنه كما هو. و`$held` من `held` لمن يعرض مصادرَ كثيرة، فلا يُسأل عنها لكلِّ مصدر */
    public static function say(?LawSourceWatch $w, ?string $held = null): string
    {
        $held ??= self::held();

        return match (true) {
            $w === null || $w->state !== 'on' => 'لا تُتابَع صفحتُه، فلا نعرف إن تغيّر نصُّه.' . ($w?->read_at === null ? '' : ' آخرُ قراءةٍ في ' . $w->read_at->toDateString() . '.'),
            $held !== '' => $held . ' ' . ($w->read_at === null ? 'ولم تُقرأ صفحتُه قطّ.' : 'آخرُ قراءةٍ في ' . $w->read_at->toDateString() . '، ولا نعرف إن تغيّر بعدها.'),
            $w->last === null => 'تُقرأ صفحتُه أوّلَ مرّةٍ قريباً.',
            $w->last !== 'read' => 'تعذّرت آخرُ قراءة: ' . (self::states()[$w->last] ?? 'سببٌ غير معروف') . '. ' . ($w->read_at === null ? 'لم تُقرأ قطّ.' : 'ولا نعرف ما بعد ' . $w->read_at->toDateString() . '.'),
            default => 'قُرئت صفحتُه في ' . $w->read_at?->toDateString() . '.',
        };
    }

    // ── الداخل ──

    private static function shut(): bool
    {
        return (string) config('hub.outbound', 'on') === 'off' || ! RuleScope::isOn();
    }

    private static function of(LawSource $s): ?LawSourceWatch
    {
        return LawSourceWatch::query()->where('source_id', $s->id)->oldest('id')->first();
    }

    private static function lastKind(LawSource $s): ?string
    {
        return LawSourceChange::query()->where('source_id', $s->id)->orderByDesc('seen_at')->orderByDesc('created_at')->value('kind');
    }

    /**
     * @template T
     *
     * @param  callable(LawSource): T  $do
     * @return T
     */
    private static function inPack(LawSource $s, callable $do): mixed
    {
        return RuleDesk::locked(LawPack::findOrFail($s->pack_id), fn () => $do(LawSource::findOrFail($s->id)));
    }

    private static function key(LawSourceChange $c): string
    {
        return self::DOMAIN . ":source:{$c->id}";
    }

    private static function unreadKey(LawSource $s): string
    {
        return self::DOMAIN . ":unread:{$s->id}";
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
