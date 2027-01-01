<?php

namespace App\Support\Insights\Strategy\Entry;

use App\Models\Strategy\Market;
use App\Models\Strategy\MarketFact;
use App\Models\Strategy\MarketGap;
use App\Models\User;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * **فجواتُ السوق**: ما كُتب أنهم لا يجدونه، وصنفٌ لمنافسٍ اختفى من هناك، وصنفٌ يُباع هناك ولا نقابله. كلٌّ بمصدره ويومه.
 * يجدها Hub ممّا سُجّل، ولا تصير فجوةً إلا بكلمة إنسان، وكلمتُه تبقى. ولا يُقال إن أحداً سيدفع فيها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Markets/{GapFinder,GapDesk}.php
 */
final class Gaps
{
    use Refuses;

    public const AUDIT = 'فجوةُ سوق';

    /** ما يكتبه إنسان */
    public const KINDS = ['asked' => 'طُلب منا ولم نلبّه', 'absent' => 'لا يُباع هناك', 'complaint' => 'شكوى مما يُباع', 'price' => 'مستوى سعرٍ خالٍ', 'service' => 'خدمةٌ ناقصة'];

    /** ما يجده Hub */
    private const FOUND = ['lack' => 'كُتب أنهم لا يجدونه', 'gone' => 'لم يعد منافسٌ يعرضه', 'loose' => 'يعرضه منافسٌ ولا نقابله'];

    public const STATES = ['kept' => 'فجوة', 'refused' => 'ليست فجوة', 'over' => 'زالت'];

    public static function areReady(): bool
    {
        return SchemaCache::hasTable('market_gaps');
    }

    /** @return array{found: list<array<string, mixed>>, kept: list<array<string, mixed>>, past: list<array<string, mixed>>} */
    public static function of(User $u, Market $m): array
    {
        if (! self::areReady()) return ['found' => [], 'kept' => [], 'past' => []];
        $q = MarketGap::query()->where('market_id', $m->id);
        $q->orderByDesc('seen_on')->orderByDesc('created_at')->orderBy('id');
        $all = $q->get();
        $found = self::found($u, $m);
        $out = ['found' => array_values(array_diff_key($found, $all->whereNotNull('found_key')->keyBy('found_key')->all())), 'kept' => [], 'past' => []];
        $people = User::withTrashed()->whereIn('id', $all->flatMap(fn (MarketGap $g) => [$g->made_by, $g->closed_by])->filter()->unique()->all())->pluck('name', 'id')->all();
        $sees = self::seesRivals($u);
        foreach ($all as $g) {
            $now = $g->found_key === null ? null : ($found[$g->found_key] ?? null);
            // ما جاء من سجل المنافسين يُقرأ بحقِّ قارئه اليوم، لا بنصٍّ حفظه غيرُه
            $mine = self::isRivals($g->found_key) ? ($now ?? ($sees ? [] : ['said' => 'فجوةٌ من سجل المنافسين، وبعضُه محجوبٌ عن دورك', 'source' => 'سجل المنافسين', 'url' => null])) : [];
            $out[$g->state === 'kept' ? 'kept' : 'past'][] = array_intersect_key($mine, ['said' => 1, 'source' => 1, 'url' => 1]) + ['id' => $g->id, 'kind' => $g->kind, 'kind_label' => self::label($g->kind), 'said' => $g->said, 'offer' => $g->offer, 'source' => $g->source, 'url' => $g->url, 'seen_on' => $g->seen_on->toDateString(), 'state' => $g->state, 'state_label' => self::STATES[$g->state],
                'why' => $g->why, 'by' => $people[$g->closed_by ?? $g->made_by] ?? 'حسابٌ حُذف', 'on' => ($g->closed_at ?? $g->created_at)?->toDateString(),
                'stands' => $g->found_key === null || $now !== null || (self::isRivals($g->found_key) && ! $sees)];   // ما لا يراه لا يُقال إنه زال
        }

        return $out;
    }

    /** كلمةُ إنسانٍ فيما وجده Hub @param 'kept'|'refused' $state */
    public static function say(User $u, Market $m, string $key, string $print, string $state, ?string $note): void
    {
        self::locked($u, $m, function (Market $m) use ($u, $key, $print, $state, $note) {
            self::refuse(MarketGap::query()->where('market_id', $m->id)->where('found_key', $key)->exists(), 'قال غيرُك كلمتَه في هذه.', 'note');
            $f = self::found($u, $m)[$key] ?? null;
            if ($f === null || ! hash_equals($f['print'], $print)) throw self::no('تغيّر ما وُجد بعد أن فتحت الصفحة. اقرأه ثم اختر.', 'note');
            self::refuse($state === 'refused' && blank($note), 'اكتب لماذا ليست فجوة.', 'note');
            $g = MarketGap::query()->create(['company_id' => $m->company_id, 'market_id' => $m->id, 'found_key' => $key, 'made_by' => $u->id, 'state' => $state, $state === 'kept' ? 'offer' : 'why' => $note] + array_intersect_key($f, array_flip(['kind', 'said', 'source', 'url', 'seen_on'])));
            self::log($g, $m, self::STATES[$state]);
        });
    }

    /** @param array{kind: string, said: string, offer?: ?string, source: string, url?: ?string, seen_on: string} $in */
    public static function write(User $u, Market $m, array $in): void
    {
        self::locked($u, $m, function (Market $m) use ($u, $in) {
            $of = ['kind' => $in['kind'], 'said' => $in['said'], 'offer' => $in['offer'] ?? null, 'source' => $in['source'], 'url' => $in['url'] ?? null, 'seen_on' => $in['seen_on']];
            // ضغطتان على «احفظ» فجوةٌ واحدة
            if (MarketGap::query()->where('market_id', $m->id)->where('state', 'kept')->where('kind', $of['kind'])->where('said', $of['said'])->exists()) return;
            self::log(MarketGap::query()->create($of + ['company_id' => $m->company_id, 'market_id' => $m->id, 'made_by' => $u->id, 'state' => 'kept']), $m, 'كتابة');
        });
    }

    public static function over(User $u, Market $m, string $id, string $why): void
    {
        self::locked($u, $m, function (Market $m) use ($u, $id, $why) {
            $g = MarketGap::query()->where('market_id', $m->id)->findOrFail($id);
            self::refuse($g->state !== 'kept', 'أُغلقت هذه من قبل.', 'why');
            $g->update(['state' => 'over', 'why' => $why, 'closed_by' => $u->id, 'closed_at' => now()]);
            self::log($g, $m, self::STATES['over']);
        });
    }

    public static function label(string $kind): string
    {
        return (self::KINDS + self::FOUND)[$kind] ?? $kind;
    }

    /** ما يراه هذا القارئُ ممّا سُجّل @return array<string, array<string, mixed>> */
    private static function found(User $u, Market $m): array
    {
        $out = [];
        $add = function (string $key, string $kind, string $said, string $source, ?string $url, string $on) use (&$out) {
            $out[$key] = ['key' => $key, 'kind' => $kind, 'kind_label' => self::FOUND[$kind], 'said' => hub_fit($said, 1000), 'source' => hub_fit($source, 200), 'url' => $url, 'seen_on' => $on, 'print' => sha1(implode('|', [$kind, $said, $source, $url, $on]))];
        };
        // المفترضُ لا مصدرَ له، فلا فجوةَ منه
        $q = MarketFact::query()->where('market_id', $m->id)->where('question', 'lack')->whereNull('withdrawn_at')->where('kind', '!=', 'assumed');
        foreach ($q->orderByDesc('seen_on')->orderByDesc('id')->get() as $f) $add("lack:{$f->id}", 'lack', (string) $f->body, ($f->kind === 'told' ? 'قاله ' : '') . $f->source, $f->url, $f->seen_on->toDateString());
        $at = hub_ar_norm((string) $m->country);
        if ($at === '') return $out;
        foreach (RivalBook::items($u, $m->company_id)['rows'] as $r) {
            if (hub_ar_norm((string) $r['country']) !== $at) continue;
            $url = $r['url'] ?? $r['price']['url'] ?? null;
            if ($r['state'] === 'gone') {
                if ($r['state_on'] !== null) $add("gone:{$r['id']}", 'gone', "«{$r['name']}» من {$r['rival']}", 'سجل المنافسين', $url, $r['state_on']);
            } elseif ($r['ours'] === null && $r['price'] !== null) $add("loose:{$r['id']}", 'loose', "«{$r['name']}» من {$r['rival']}", 'سجل المنافسين', $url, $r['price']['seen_on']);
        }

        return $out;
    }

    private static function isRivals(?string $key): bool
    {
        return $key !== null && ! str_starts_with($key, 'lack:');
    }

    private static function seesRivals(User $u): bool
    {
        return hub_field_mode($u, 'competitors', 'name') !== 'hide' && RivalBook::seesPrices($u);
    }

    /** السوقُ يُقفل قبل قراءة أيِّ شيءٍ عنه @param callable(Market): void $do */
    private static function locked(User $u, Market $m, callable $do): void
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $m->company_id);
        abort_unless(self::areReady(), 404);
        DB::transaction(function () use ($m, $do) {
            $m = Market::query()->whereKey($m->id)->lockForUpdate()->firstOrFail();
            self::refuse($m->state !== 'open', 'تركنا هذا السوق. أعد فتحَه ثم اكتب.', 'said');
            $do($m);
        });
    }

    private static function log(MarketGap $g, Market $m, string $what): void
    {
        hub_audit(self::AUDIT, 'competitors', null, hub_fit("{$what}: {$m->name}", 300), ['company_id' => $m->company_id, 'after' => ['gap' => $g->id]]);
    }
}
