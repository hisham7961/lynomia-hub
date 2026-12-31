<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Competitor;
use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\CompetitorPrice;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\Remediation;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use Illuminate\Support\Facades\DB;

/**
 * ما يحتاج انتباهاً في السوق: سعرُ منافسٍ تحرّك (كلُّ تحرّكٍ تنبيهٌ واحد)، وأسعارٌ قدُمت فخرجت من المقارنة (تنبيهٌ
 * واحد للشركة). وأخبارُ الصفحات في `PageWatch`. النصُّ لا يحمل سعرَنا، ويحمل نسبةَ سعرهم فيُحجب عمّن حُجبت عنه أسعارُهم.
 */
final class MarketWatch
{
    public const DOMAIN = 'market';

    /** خبرُ السعر يبقى مفتوحاً أسبوعين ثم يصير تاريخاً */
    private const NEWS_DAYS = 14;

    /** بعد تسجيل سعرٍ لصنفٍ مربوطٍ بما نبيعه */
    public static function moved(CompetitorItem $i, CompetitorPrice $p): void
    {
        $now = PriceBeside::current($i->load('prices')->prices, today()->toDateString());
        // من كتب سعراً قديماً لم يأتِ بخبر
        if ($i->our_id === null || $now === null || $now->id !== $p->id || PriceBeside::age($p, today()->toDateString()) > self::NEWS_DAYS || ! CompanyFeatures::on(SectionAccess::MARKET, $i->company_id)) return;
        $m = RivalBook::moved($i->load('prices')->prices, $p);
        // السعرُ نفسُه في يومٍ جديد ليس خبراً: خبرُه يومَ رُئي أوّلَ مرة
        if ($m === null || $m['percent'] === null || $m['on'] !== $p->seen_on->toDateString()) return;
        self::settleMoves($i->id);
        $down = str_starts_with($m['percent'], '-');
        $rival = (string) Competitor::withTrashed()->whereKey($i->competitor_id)->value('name');
        $owner = OurOffer::one($i->company_id, $i->our_module, $i->our_id)?->ownerId;
        AlertEngine::raise(self::DOMAIN . ":moved:{$p->id}", ['title' => ($down ? 'نزل' : 'ارتفع') . " سعرُ «{$i->name}» عند {$rival}", 'body' => 'تغيّر بـ' . ltrim($m['percent'], '-') . "٪ منذ {$m['was_on']}. رُئي في {$m['on']}." . ($p->kind === 'offer' ? ' عرضٌ' . ($p->ends_on ? " حتى {$p->ends_on->toDateString()}." : ' لم يُذكر متى ينتهي.') : ''),
            'module' => 'competitors', 'record_id' => $i->competitor_id, 'company_id' => $i->company_id, 'severity' => $down ? 'medium' : 'low', 'domain' => self::DOMAIN, 'subject' => $i->id, 'link' => route('market.rival', ['id' => $i->competitor_id, 'company' => $i->company_id], false) . '#i-' . $i->id,
            'recipients' => array_values(array_diff(array_filter([$owner, $i->linked_by, $i->created_by]), [$p->seen_by])), 'fields' => [...RivalBook::PRICE_FIELDS, 'name']]);
    }

    /** يُغلق خبرُ السعر حين يأتي بعده غيرُه أو يُسحب */
    public static function settleMoves(string $itemId): void
    {
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', self::DOMAIN)->where('subject', $itemId)->where('status', '!=', 'resolved')->orderBy('id')->pluck('dedup_key');
        foreach ($open as $key) AlertEngine::settle((string) $key);
    }

    /** أسعارُ الشركة التي قدُمت، وكم منها. لمن سجّلها: هو يعرف أين رآها @return 'off'|'fine'|'raised'|'updated'|'reopened'|'unavailable' */
    public static function old(string $companyId): string
    {
        $key = self::DOMAIN . ":old:{$companyId}";
        $rows = CompanyFeatures::on(SectionAccess::MARKET, $companyId) ? self::stale($companyId) : null;
        if (! $rows) {
            AlertEngine::settle($key);

            return $rows === null ? 'off' : 'fine';
        }

        return AlertEngine::raise($key, ['title' => 'أسعارُ منافسين تحتاج أن تُرى من جديد', 'body' => Counted::of(count($rows), 'price') . ' جاوز عمرَه (' . Counted::of(PriceBeside::maxAge(), 'day') . ')، فلا يدخل مقارنةً حتى يراه أحدٌ ويسجّله.', 'module' => 'competitors', 'company_id' => $companyId, 'severity' => 'low',
            'domain' => self::DOMAIN, 'link' => route('market.index', ['company' => $companyId], false) . '#old', 'recipients' => array_values(array_unique(array_values($rows))), 'reopen_after_min' => 7 * 1440])['outcome'];
    }

    /** يوميّاً: ما بقي مفتوحاً من أخبارٍ قديمة أو لشركةٍ أُطفئت قدرتُها */
    public static function sweep(): void
    {
        $on = CompanyFeatures::onlyEnabled(SectionAccess::MARKET);
        $q = DB::table('alert_instances')->whereNull('rule_id')->where('domain', self::DOMAIN)->where('status', '!=', 'resolved');
        foreach ($q->orderBy('id')->get(['dedup_key', 'company_id', 'first_at']) as $r) {
            $news = preg_match('/^' . self::DOMAIN . ':(moved|page):/', (string) $r->dedup_key) === 1 && $r->first_at !== null && now()->subDays(self::NEWS_DAYS)->gt($r->first_at);
            if ($news || ! in_array((string) $r->company_id, $on, true)) AlertEngine::settle((string) $r->dedup_key);
        }
    }

    /** مهمةٌ لصنفٍ يحتاج نظراً. الضغطةُ الثانية تفتح المهمةَ نفسَها @return array{task: Task, created: bool} */
    public static function task(User $u, CompetitorItem $i, string $why): array
    {
        $r = Competitor::query()->findOrFail($i->competitor_id);

        return Remediation::open(['kind' => 'market', 'module' => 'competitors', 'record' => $r->id, 'key' => "market:item:{$i->id}", 'title' => "سعر «{$i->name}» عند " . RivalBook::name($u, $r), 'body' => $why, 'company_id' => $i->company_id, 'project_id' => null,
            'name' => $i->name, 'link' => route('market.rival', ['id' => $r->id, 'company' => $i->company_id], false) . '#i-' . $i->id], [], $u);
    }

    /** الصنفُ المعروضُ الذي قدُم آخرُ سعرٍ له ⇒ من سجّله @return array<string, string> */
    private static function stale(string $companyId): array
    {
        $last = CompetitorPrice::query()->whereNull('withdrawn_at')->where('company_id', $companyId);
        $last->whereIn('item_id', CompetitorItem::query()->where('company_id', $companyId)->where('state', 'shown')->whereIn('competitor_id', Competitor::query()->select('id'))->select('id'));
        $out = [];
        $limit = today()->subDays(PriceBeside::maxAge())->toDateString();
        foreach ($last->orderBy('item_id')->orderByDesc('seen_on')->orderByDesc('id')->get(['id', 'item_id', 'seen_on', 'seen_by']) as $p) $out[$p->item_id] ??= $p->seen_on->toDateString() < $limit ? $p->seen_by : '';

        return array_filter($out);
    }
}
