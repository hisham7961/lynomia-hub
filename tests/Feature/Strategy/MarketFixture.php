<?php

namespace Tests\Feature\Strategy;

use App\Models\Company;
use App\Models\Competitor;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Strategy\CompetitorItem;
use App\Models\User;
use App\Support\Insights\Strategy\Market\OurOffer;
use App\Support\Insights\Strategy\Market\PriceBeside;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\Cache;

/** شركةٌ تتابع منافساً واحداً، ولها خدمةٌ باشتراكٍ شهريّ بخمسين ديناراً. واليومُ الثاني من يوليو 2026 */
trait MarketFixture
{
    use StrategyFixture;

    protected User $rep;

    protected Competitor $rival;

    protected Service $service;

    protected function bootMarket(): void
    {
        $this->bootStrategy();
        $this->feature(SectionAccess::MARKET);
        $this->rep = $this->reader([$this->co->id], self::marketMatrix());
        $this->rival = Competitor::create(['name' => 'متاجر الخليج', 'status' => 'نشط']);
        $this->service = Service::create(['name' => 'باقة المتاجر', 'company_id' => $this->co->id, 'price' => '50', 'currency' => 'د.ك', 'cycle' => 'شهري', 'status' => 'نشطة', 'owner_id' => $this->rep->id]);
    }

    protected function feature(string $key, ?Company $c = null, bool $on = true): void
    {
        CompanyFeatures::set($this->owner, $key, (string) ($c ?? $this->co)->id, $on, 'تجربة');
    }

    protected function policy(string $key, string $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget('settings:all');
    }

    /** @return array<string, array<string, int>> */
    protected static function marketMatrix(): array
    {
        return array_fill_keys(['competitors', 'services', 'products', 'stock', 'tasks'], ['v' => 1, 'a' => 1, 'e' => 1]);
    }

    /** صنفٌ للمنافس بسعرٍ رُئي أمس @param array<string, mixed> $x */
    protected function item(array $x = [], ?User $u = null): CompetitorItem
    {
        return RivalDesk::add($u ?? $this->rep, (string) $this->co->id, (string) $this->rival->id, $x + ['name' => 'باقة النمو', 'period' => 'month', 'amount' => '45', 'currency' => 'KWD', 'seen_on' => '2026-07-01', 'price_url' => 'https://rival.example.test/plans'])->refresh();
    }

    /** @param array<string, mixed> $x */
    protected function link(CompetitorItem $i, array $x = [], string $key = '', ?User $u = null): CompetitorItem
    {
        RivalDesk::link($u ?? $this->rep, $i, $key ?: 'services:' . $this->service->id, $x, PriceBeside::theirPrint($i->refresh()));

        return $i->refresh();
    }

    /** ما يراه القارئُ من مقارنة هذا الصنف @return array<string, mixed> */
    protected function beside(CompetitorItem $i, ?User $u = null): array
    {
        foreach (RivalBook::items($u ?? $this->rep, (string) $this->co->id)['rows'] as $r) if ($r['id'] === $i->id) return $r['beside'] ?? [];
        $this->fail('الصنفُ لا يظهر');
    }

    protected function ours(): ?OurOffer
    {
        return OurOffer::one((string) $this->co->id, 'services', (string) $this->service->id);
    }

    private static function plainText(string $html): string
    {
        // بلا معرّفات الصفحة ورموزها: لا يُقرع على أرقامها
        return (string) preg_replace('/\s+/u', ' ', strip_tags((string) preg_replace(['#<(script|style)\b.*?</\1>#su', '/[0-9a-f]{8}-[0-9a-f-]{27}/'], '', $html)));
    }
}
