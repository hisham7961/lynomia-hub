<?php

namespace App\Support\Insights\Strategy\Entry;

use App\Models\Strategy\Market;
use App\Models\Strategy\MarketIdea;
use App\Models\Strategy\PageVersion;
use App\Models\User;
use App\Support\Insights\Strategy\Market\PageBook;
use App\Support\Insights\Strategy\Market\PageFinds;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\Counted;
use App\Support\Platform\SchemaCache;
use App\Support\Research\Statistics\Countries;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;

/**
 * **بلادٌ قد تستحقّ أن تُدرس**، ممّا قُرئ: عملاءُ اشتروا منها، وأصنافُ منافسين فيها، وصفحاتٌ مراقَبةٌ تذكرها. كلُّ سببٍ بمصدره
 * ويومه وبحقِّ قارئه، وما لا يومَ له لا يدخل. ليست توصيةً ولا درجة: يدرسها إنسانٌ أو يقول لماذا لا تناسبنا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Markets/MarketIdeas.php
 */
final class Places
{
    use Refuses;

    public const AUDIT = 'سوقٌ مقترح';

    private const KINDS = ['customers' => 'عملاء اشتروا', 'rivals' => 'منافسون يبيعون', 'pages' => 'صفحاتٌ تذكره'];

    /** مبيعاتُ سنة: أبعدُ منها لا يقول عن اليوم */
    private const DAYS = 365;

    private const MOST = 8;

    public static function areReady(): bool
    {
        return SchemaCache::hasTable('market_ideas');
    }

    /** @return array{new: list<array<string, mixed>>, refused: list<array<string, mixed>>} */
    public static function of(User $u, string $companyId): array
    {
        if (! self::areReady() || ! SectionAccess::mayRead(SectionAccess::MARKET, $u, $companyId)) return ['new' => [], 'refused' => []];
        $by = self::reasons($u, $companyId);
        foreach (Market::query()->where('company_id', $companyId)->orderBy('id')->pluck('country') as $c) unset($by[(string) Countries::code($c)]);
        $no = MarketIdea::query()->where('company_id', $companyId)->orderBy('country')->get();
        $people = User::withTrashed()->whereIn('id', $no->pluck('made_by')->all())->pluck('name', 'id')->all();
        $out = ['new' => [], 'refused' => []];
        foreach ($by as $code => $reasons) {
            $r = $no->firstWhere('country', $code);
            $kinds = self::kinds($reasons);
            $row = ['country' => $code, 'name' => Countries::name($code), 'reasons' => $reasons, 'print' => self::print($reasons), 'again' => $r === null ? null : "قيل في {$r->updated_at?->toDateString()} إنه لا يناسبنا: {$r->why}. وظهر بعدها سببٌ من نوعٍ آخر."];
            if ($r === null || array_diff($kinds, $r->kinds) !== []) $out['new'][] = $row;
        }
        usort($out['new'], fn (array $a, array $b) => count(self::kinds($b['reasons'])) <=> count(self::kinds($a['reasons'])) ?: strcmp($a['name'], $b['name']));
        $shown = array_column($out['new'], 'country');
        foreach ($no as $r) if (! in_array($r->country, $shown, true)) $out['refused'][] = ['name' => Countries::name($r->country), 'why' => $r->why, 'by' => $people[$r->made_by] ?? 'حسابٌ حُذف', 'on' => $r->updated_at?->toDateString()];
        $out['new'] = array_slice($out['new'], 0, self::MOST);

        return $out;
    }

    /** لا يناسبنا، بسببه. و`$print` ما كان أمام من قاله */
    public static function refuseIt(User $u, string $companyId, string $country, string $print, string $why): void
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $companyId);
        abort_unless(self::areReady(), 404);
        DB::transaction(function () use ($u, $companyId, $country, $print, $why) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');
            $now = self::reasons($u, $companyId)[$country] ?? null;
            if ($now === null || ! hash_equals(self::print($now), $print)) throw self::no('تغيّرت أسبابُ هذا الاقتراح بعد أن فتحت الصفحة. اقرأها ثم اختر.', 'why');
            $was = MarketIdea::query()->where('company_id', $companyId)->where('country', $country)->orderBy('id')->first();
            MarketIdea::query()->updateOrCreate(['company_id' => $companyId, 'country' => $country], ['kinds' => array_values(array_unique([...($was->kinds ?? []), ...self::kinds($now)])), 'why' => $why, 'made_by' => $u->id]);
            hub_audit(self::AUDIT, 'competitors', null, 'لا يناسبنا: ' . Countries::name($country), ['company_id' => $companyId]);
        });
    }

    /** @return array<string, list<array{kind: string, label: string, said: string, source: string, url: ?string, on: string}>> البلدُ ⇒ أسبابُه */
    private static function reasons(User $u, string $companyId): array
    {
        $out = [];
        $add = function (?string $code, string $kind, string $said, string $source, ?string $url, string $on) use (&$out) {
            if ($code !== null) $out[$code][] = ['kind' => $kind, 'label' => self::KINDS[$kind], 'said' => $said, 'source' => $source, 'url' => $url, 'on' => $on];
        };
        if (MirrorScope::seesCustomers($u) && ($src = MirrorScope::sources($u, [$companyId]))->isNotEmpty()) {
            $q = DB::table('odoo_sales_orders as o')->join('odoo_partners as p', fn ($j) => $j->on('p.connection_id', '=', 'o.connection_id')->on('p.odoo_id', '=', 'o.partner_odoo_id'));
            $q->whereIn('o.odoo_company_id', $src->pluck('id')->all())->whereIn('o.state', ['sale', 'done'])->whereNotNull('p.country_code')->where('o.order_day', '>=', today()->subDays(self::DAYS)->toDateString());
            foreach ($q->groupBy('p.country_code')->orderBy('p.country_code')->selectRaw('p.country_code as code, count(distinct p.id) as n, max(o.order_day) as last')->get() as $r) {
                $add(Countries::isKnown((string) $r->code) ? (string) $r->code : null, 'customers', 'اشترى منا منه ' . Counted::of((int) $r->n, 'customer') . ' في آخر سنة', 'أوامر البيع في أودو', null, substr((string) $r->last, 0, 10));
            }
        }
        $by = [];
        foreach (RivalBook::items($u, $companyId)['rows'] as $r) if ($r['state'] === 'shown' && $r['price'] !== null && ($c = Countries::code($r['country'])) !== null) $by[$c][] = $r;
        foreach ($by as $c => $rows) {
            usort($rows, fn (array $a, array $b) => strcmp($b['price']['seen_on'], $a['price']['seen_on']) ?: strcmp($a['id'], $b['id']));
            $add($c, 'rivals', 'يُعرض فيه ' . Counted::of(count($rows), 'item') . ' للمنافسين، منها «' . $rows[0]['name'] . '» من ' . $rows[0]['rival'], 'سجل المنافسين', $rows[0]['price']['url'], $rows[0]['price']['seen_on']);
        }
        foreach (self::pages($u, $companyId) as $c => $p) $add($c, 'pages', 'في صفحة «' . $p['name'] . '»: «' . $p['line'] . '»', 'صفحةٌ نراقبها', $p['url'], $p['on']);
        ksort($out);

        return $out;
    }

    /** أحدثُ ما ذُكر فيه كلُّ بلدٍ من نصوص الصفحات التي يراها @return array<string, array{name: string, line: string, url: string, on: string}> */
    private static function pages(User $u, string $companyId): array
    {
        if (! PageFinds::ready() || ! RivalBook::seesPrices($u)) return [];
        $names = array_column(PageBook::pages($u, $companyId), 'name', 'id');
        if ($names === []) return [];
        $last = PageVersion::query()->whereIn('page_id', array_keys($names))->selectRaw('max(id) as id')->groupBy('page_id', 'url_key');
        $q = PageVersion::query()->whereIn('id', $last->pluck('id')->all());
        if (SchemaCache::hasColumn('page_versions', 'left_at')) $q->whereNull('left_at');
        $out = [];
        foreach ($q->orderByDesc('last_read_at')->orderByDesc('id')->limit(200)->get(['id', 'page_id', 'url', 'text', 'last_read_at']) as $v) {
            foreach (explode("\n", $v->text) as $line) foreach (Countries::named($line) as $code) $out[$code] ??= ['name' => (string) $names[$v->page_id], 'line' => hub_fit(trim($line), 160), 'url' => $v->url, 'on' => $v->last_read_at->toDateString()];
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $reasons @return list<string> */
    private static function kinds(array $reasons): array
    {
        return array_values(array_unique(array_column($reasons, 'kind')));
    }

    /** @param list<array<string, mixed>> $reasons */
    private static function print(array $reasons): string
    {
        return sha1(implode("\n", array_map(fn (array $r) => implode('|', [$r['kind'], $r['said'], $r['url'], $r['on']]), $reasons)));
    }
}
