<?php

namespace App\Support\Insights\Strategy\Entry;

use App\Models\Strategy\Market;
use App\Models\Strategy\MarketFact;
use App\Models\Strategy\MarketPaper;
use App\Models\User;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\Counted;
use App\Support\Research\Statistics\OfficialNumbers;

/**
 * الأسواقُ وأوراقُ دخولها كما يراها هذا القارئ. تبدأ الورقةُ بما لا نعرفه، ثم ما نفترضه موسوماً، ثم ما نعرفه بمصدره.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Markets/{MarketBook,EntryDesk}.php
 */
final class EntryBook
{
    public const VERDICTS = ['go' => 'ندخل', 'wait' => 'نؤجّل', 'no' => 'لا ندخل'];

    /** أسواقٌ تُعرض في القائمة، وما بعدها يُقال عددُه */
    private const MOST = 200;

    /** السوقُ لمن يقرأ القسمَ في شركته، أو ٤٠٤ */
    public static function market(User $u, string $id): Market
    {
        $m = Market::query()->find($id);
        if ($m === null || ! SectionAccess::mayRead(SectionAccess::MARKET, $u, $m->company_id)) abort(404);

        return $m;
    }

    /** @return array{rows: list<array<string, mixed>>, more: int} ما ندرسه أولاً، ثم ما تركناه */
    public static function markets(User $u, string $companyId): array
    {
        if (! SectionAccess::mayRead(SectionAccess::MARKET, $u, $companyId)) return ['rows' => [], 'more' => 0];
        $q = Market::query()->where('company_id', $companyId);
        $total = $q->count();
        $q->orderByRaw("case when state = 'open' then 0 else 1 end")->orderBy('name')->orderBy('id')->limit(self::MOST);
        $all = $q->get();
        $standing = Facts::standing($all->pluck('id')->map('strval')->all());
        $papers = self::latest($all->pluck('id')->all());
        $rows = [];
        foreach ($all as $m) {
            $p = $papers[$m->id] ?? null;
            $rows[] = self::head($m) + ['tally' => $n = Facts::tally($standing[$m->id]), 'said' => self::known($n), 'paper' => $p === null ? null : self::brief($p, Facts::moved($p->stood, Facts::pins($m, $standing[$m->id])))];
        }

        return ['rows' => $rows, 'more' => $total - count($rows)];
    }

    /**
     * صفحةُ السوق كاملة
     *
     * @return array{market: array<string, mixed>, tally: array{known: int, assumed: int, unknown: int}, said: string, parts: array<'unknown'|'assumed'|'known', list<array<string, mixed>>>, paper: ?array<string, mixed>, seen: ?string, older: list<array<string, mixed>>, withdrawn: list<array<string, mixed>>, rivals: list<array<string, mixed>>, official: array{country: ?string, why_not: ?string, asked: bool, source: string, rows: list<array{key: string, label: string, said: ?string, year: ?int, read_on: ?string, published_on: ?string, url: string, note: ?string}>}|null}
     */
    public static function page(User $u, Market $m): array
    {
        $now = Facts::standing([$m->id])[$m->id];
        $q = MarketPaper::query()->where('market_id', $m->id);
        $q->orderByDesc('version');
        $papers = $q->get();
        $q = MarketFact::query()->where('market_id', $m->id);
        $q->orderByDesc('id');
        $all = $q->get();
        $people = User::withTrashed()->whereIn('id', [...$all->pluck('written_by'), ...$all->pluck('withdrawn_by')->filter(), ...$papers->pluck('written_by'), ...$papers->pluck('decided_by')->filter(), $m->state_by])->pluck('name', 'id')->all();
        $parts = ['unknown' => [], 'assumed' => [], 'known' => []];
        $shown = [];
        foreach ($now as $k => $s) {
            $lines = [];
            foreach ($s['lines'] as $l) {
                $lines[] = ['state' => $l['state'], 'state_label' => Facts::STATES[$l['state']], 'facts' => array_map(fn (MarketFact $f) => self::fact($f, $people), $l['facts'])];
                foreach ($l['facts'] as $f) $shown[$f->id] = true;
            }
            $parts[Facts::part($s['state'])][] = ['key' => $k, 'ask' => Questions::ALL[$k][0], 'type' => Questions::ALL[$k][1], 'state' => $s['state'], 'state_label' => Facts::STATES[$s['state']], 'lines' => $lines, 'before' => []];
        }
        // ما كُتب وسبقه غيرُه يبقى عند سؤاله. والمسحوبُ يُعرض بسببه
        $before = [];
        foreach ($all as $f) if ($f->withdrawn_at === null && ! isset($shown[$f->id])) $before[$f->question][] = self::fact($f, $people);
        foreach ($parts as $k => $qs) foreach ($qs as $i => $one) $parts[$k][$i]['before'] = $before[$one['key']] ?? [];
        $last = $papers[0] ?? null;
        $pins = Facts::pins($m, $now);
        $n = Facts::tally($now);

        return ['market' => self::head($m) + ['state_by' => $m->state_by === null ? null : ($people[$m->state_by] ?? 'حسابٌ حُذف')], 'tally' => $n, 'said' => self::known($n), 'parts' => $parts, 'seen' => $last === null ? null : self::sum($last, $pins),
            'paper' => $last === null ? null : self::brief($last, Facts::moved($last->stood, $pins)) + self::written($u, $last, $people), 'older' => $papers->slice(1)->map(fn (MarketPaper $p) => self::brief($p, []) + self::written($u, $p, $people))->values()->all(),
            'withdrawn' => $all->filter(fn (MarketFact $f) => $f->withdrawn_at !== null)->map(fn (MarketFact $f) => self::fact($f, $people) + ['ask' => Questions::ALL[$f->question][0], 'why' => $f->withdrawn_why, 'withdrawn_on' => $f->withdrawn_at?->toDateString(), 'withdrawn_by' => $people[$f->withdrawn_by] ?? 'حسابٌ حُذف'])->values()->all(),
            'rivals' => self::rivals($u, $m), 'official' => OfficialNumbers::of($m)];
    }

    /** بصمةُ ما يراه من يقرّر: الورقةُ وما هو قائمٌ الآن @param list<array{q: string, state: string, ids: list<int>}> $pins @return non-empty-string */
    public static function sum(MarketPaper $p, array $pins): string
    {
        return hash('sha256', $p->print . json_encode(array_map(fn ($x) => [$x['q'], $x['state'], $x['ids']], $pins), JSON_THROW_ON_ERROR));
    }

    /** «لا نعرف 7، ونفترض 2، ونعرف 5 من 14 سؤالاً» @param array{known: int, assumed: int, unknown: int} $n */
    public static function known(array $n): string
    {
        $said = array_filter([$n['unknown'] ? 'لا نعرف ' . $n['unknown'] : null, $n['assumed'] ? 'نفترض ' . $n['assumed'] : null, $n['known'] ? 'نعرف ' . $n['known'] : null]);

        return implode('، و', $said) . ' من ' . Counted::of(array_sum($n), 'question') . '.';
    }

    /** @return array<string, MarketPaper> آخرُ ورقةٍ لكلِّ سوق @param list<string> $ids */
    public static function latest(array $ids): array
    {
        $q = MarketPaper::query();
        $q->whereIn('market_id', $ids)->orderBy('version');

        return $q->get()->keyBy('market_id')->all();
    }

    /** لماذا لا يُكتب «ندخل» على هذه النسخة بعد؟ @return list<string> */
    public static function blocks(MarketPaper $p): array
    {
        $state = array_column($p->asks, 'state', 'key');
        $open = array_values(array_filter(Questions::ASKS, fn ($k) => ($state[$k] ?? 'open') === 'open', ARRAY_FILTER_USE_KEY));

        return [...$open === [] ? [] : ['لم يُحسم بعد: ' . implode('، ', $open)], ...filled($p->stops) ? [] : ['لم تقل الورقةُ متى نتوقف']];
    }

    /** @return array<string, mixed> */
    private static function head(Market $m): array
    {
        return ['id' => $m->id, 'company_id' => $m->company_id, 'name' => $m->name, 'country' => $m->country, 'about' => $m->about, 'buyers' => $m->buyers, 'buyers_label' => Questions::BUYERS[$m->buyers], 'state' => $m->state, 'state_why' => $m->state_why, 'state_on' => $m->state_on?->toDateString()];
    }

    /** @param list<string> $moved @return array<string, mixed> */
    private static function brief(MarketPaper $p, array $moved): array
    {
        return ['id' => $p->id, 'version' => $p->version, 'on' => $p->created_at?->toDateString(), 'verdict' => $p->verdict, 'verdict_label' => $p->verdict === null ? 'تنتظر قراراً' : self::VERDICTS[$p->verdict], 'decided_on' => $p->decided_at?->toDateString(),
            'moved' => array_map(fn ($q) => $q === 'market' ? 'تعريفُ السوق' : (Questions::ALL[$q][0] ?? $q), $moved)];
    }

    /** @param array<string, string> $people @return array<string, mixed> */
    private static function written(User $u, MarketPaper $p, array $people): array
    {
        $given = array_column($p->asks, null, 'key');
        $asks = [];
        foreach (Questions::ASKS as $k => $label) {
            $state = $given[$k]['state'] ?? 'open';
            $asks[] = ['key' => $k, 'label' => $label, 'state' => $state, 'state_label' => Questions::ASK_STATES[$state], 'note' => $given[$k]['note'] ?? null];
        }
        $parts = ['known' => 0, 'assumed' => 0, 'unknown' => 0];
        foreach ($p->stood as $s) if ($s['q'] !== 'market') $parts[Facts::part($s['state'])]++;
        $title = $p->decision_id === null || hub_field_mode($u, 'decisions', 'title') === 'hide' ? null : hub_read('decisions', $u)?->where('id', $p->decision_id)->value('title');

        return ['offer' => $p->offer, 'asks' => $asks, 'blocks' => $p->verdict === null ? self::blocks($p) : [], 'stops' => array_values(array_filter(array_map('trim', explode("\n", (string) $p->stops)))), 'note' => $p->note, 'by' => $people[$p->written_by] ?? 'حسابٌ حُذف', 'written_by' => $p->written_by,
            'stood' => $parts, 'stood_said' => self::known($parts), 'decided_by' => $p->decided_by === null ? null : ($people[$p->decided_by] ?? 'حسابٌ حُذف'), 'decision' => $title === null ? null : ['id' => (string) $p->decision_id, 'name' => (string) $title, 'url' => route('m.show', ['decisions', $p->decision_id])]];
    }

    /** @param array<string, string> $people @return array<string, mixed> */
    private static function fact(MarketFact $f, array $people): array
    {
        return ['id' => $f->id, 'said' => Questions::say($f), 'kind' => $f->kind, 'kind_label' => Questions::KINDS[$f->kind], 'source' => $f->source, 'url' => $f->url, 'seen_on' => $f->seen_on->toDateString(), 'by' => $people[$f->written_by] ?? 'حسابٌ حُذف'];
    }

    /** ما في سجل المنافسين عن هذا البلد: لا يُجيب عن سؤال، ويُعين من يكتب جوابَه @return list<array<string, mixed>> */
    private static function rivals(User $u, Market $m): array
    {
        $at = hub_ar_norm($m->country);
        if ($at === '') return [];
        $out = [];
        // حقلٌ حُجب عنه يعود فارغاً من `RivalBook`، فلا يُقال إن المنافسَ هناك من حقلٍ لا يراه
        foreach (RivalBook::rivals($u, $m->company_id) as $c) if (str_contains(hub_ar_norm((string) $c->market), $at)) $out[$c->id] = ['id' => $c->id, 'name' => RivalBook::name($u, $c), 'items' => []];
        foreach (RivalBook::items($u, $m->company_id)['rows'] as $r) {
            if ($r['state'] !== 'shown' || hub_ar_norm((string) $r['country']) !== $at) continue;
            $out[$r['rival_id']] ??= ['id' => $r['rival_id'], 'name' => $r['rival'], 'items' => []];
            $out[$r['rival_id']]['items'][] = ['id' => $r['id'], 'name' => $r['name'], 'price' => $r['price'] === null ? null : RivalBook::money($r['price']['money']), 'seen_on' => $r['price']['seen_on'] ?? null];
        }

        return array_values($out);
    }
}
