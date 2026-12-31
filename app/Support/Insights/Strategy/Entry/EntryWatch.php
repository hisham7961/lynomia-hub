<?php

namespace App\Support\Insights\Strategy\Entry;

use App\Models\Strategy\Market;
use App\Models\Strategy\MarketPaper;
use App\Support\Insights\Strategy\Market\MarketWatch;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use Illuminate\Support\Facades\DB;

/**
 * ورقةٌ لم يُحسم أمرُها وقدُم ما قامت عليه: تنبيهٌ واحدٌ لمن كتبها، يُغلق حين يُرى ما قدُم من جديد أو تُكتب نسخةٌ
 * بعدها. وورقةُ سوقٍ دخلناه أو تركناه تاريخٌ لا يُنبَّه عليه.
 */
final class EntryWatch
{
    /** @return 'fine'|'raised'|'updated'|'reopened'|'unavailable' */
    public static function check(string $marketId): string
    {
        $key = MarketWatch::DOMAIN . ":paper:{$marketId}";
        $m = Market::query()->find($marketId);
        $p = $m === null ? null : EntryBook::latest([$m->id])[$m->id] ?? null;
        $old = $m === null || $p === null ? [] : self::old($m, $p);
        if ($m === null || $p === null || $old === []) {
            AlertEngine::settle($key);

            return 'fine';
        }

        return AlertEngine::raise($key, ['title' => "ورقةُ دخول سوق «{$m->name}» قامت على ما قدُم", 'body' => 'جاوز عمرَه (' . Counted::of(Facts::maxAge(), 'day') . ') جوابُ ' . Counted::of(count($old), 'question') . ' مما قامت عليه. راجع مصادرَها قبل القرار.',
            'module' => 'competitors', 'company_id' => $m->company_id, 'severity' => 'medium', 'domain' => MarketWatch::DOMAIN, 'subject' => $m->id, 'link' => EntryDesk::link($m), 'recipients' => array_values(array_unique(array_filter([$p->written_by, $m->created_by]))),
            'reopen_after_min' => 7 * 1440])['outcome'];
    }

    /** ما له ورقةٌ في الشركات المفعَّلة، وما بقي له تنبيهٌ مفتوح @return list<string> */
    public static function markets(): array
    {
        $q = MarketPaper::query()->whereIn('company_id', CompanyFeatures::onlyEnabled(SectionAccess::MARKET));
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', MarketWatch::DOMAIN)->where('dedup_key', 'like', MarketWatch::DOMAIN . ':paper:%')->where('status', '!=', 'resolved')->orderBy('id')->pluck('subject');

        return array_values(array_unique([...$q->distinct()->orderBy('market_id')->pluck('market_id')->map('strval')->all(), ...$open->map('strval')->all()]));
    }

    /** ما كان معروفاً يومَ كُتبت وقدُم بعدها @return list<string> */
    private static function old(Market $m, MarketPaper $p): array
    {
        if ($m->state !== 'open' || ($p->verdict !== null && $p->verdict !== 'wait') || ! CompanyFeatures::on(SectionAccess::MARKET, $m->company_id)) return [];
        $now = Facts::standing([$m->id])[$m->id];

        return array_column(array_filter($p->stood, fn ($s) => $s['state'] === 'known' && ($now[$s['q']]['state'] ?? null) === 'old'), 'q');
    }
}
