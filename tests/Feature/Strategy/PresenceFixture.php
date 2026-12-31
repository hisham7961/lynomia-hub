<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\PresenceCheck;
use App\Models\User;
use App\Models\Website;
use App\Support\Insights\Strategy\Presence\PresenceBook;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** شركةٌ لها موقعٌ واحدٌ يُراقَب، وقراءاتُ المراقب تُكتب كما يكتبها `Uptime`. واليومُ الثاني من يوليو 2026 */
trait PresenceFixture
{
    use MarketFixture;

    protected User $keeper;

    protected Website $site;

    protected function bootPresence(): void
    {
        $this->bootStrategy();
        $this->feature(SectionAccess::PRESENCE);
        $this->keeper = $this->reader([$this->co->id], self::presenceMatrix());
        $this->site = $this->site('متجر الشركة', 'https://shop.example.test/');
    }

    /** @return array<string, array<string, int>> */
    protected static function presenceMatrix(): array
    {
        return array_fill_keys(['websites', 'social', 'posts', 'brands', 'domains', 'tasks'], ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]);
    }

    /** @param array<string, mixed> $x */
    protected function site(string $name, string $url, array $x = []): Website
    {
        return Website::create($x + ['name' => $name, 'url' => $url, 'company_id' => $this->co->id, 'status' => 'يعمل', 'monitor_on' => true, 'dev_id' => $this->keeper->id]);
    }

    /** قراءةُ مراقبٍ في وقت @param array<string, mixed> $meta */
    protected function read(Website $w, string $at, bool $up, array $meta = ['error' => 'cURL error 28: timed out']): void
    {
        hub_metric_put('websites', $w->id, 'up', $up ? 1 : 0, $at, 'sync', $up ? ['code' => 200] : $meta);
    }

    /** ثلاثُ قراءاتٍ كلَّ خمس دقائق تنتهي في هذا الوقت، ثم يمرّ المتابع @param array<string, mixed> $meta */
    protected function goes(Website $w, string $at, bool $up, array $meta = ['error' => 'cURL error 28: timed out']): void
    {
        foreach ([10, 5, 0] as $ago) $this->read($w, Carbon::parse($at)->subMinutes($ago)->toDateTimeString(), $up, $meta);
        $this->look($at);
    }

    protected function look(string $at): void
    {
        $this->travelTo($at);
        $this->artisan('hub:presence-watch')->assertExitCode(0);
    }

    /** شهادةٌ قُرئت من الموقع في يومٍ وتنتهي في آخر */
    protected function cert(Website $w, string $on, string $to, string $from = '2026-05-01'): void
    {
        hub_metric_put('websites', $w->id, 'cert_end', Carbon::parse($to . ' 12:00')->timestamp, Carbon::parse($on)->startOfDay(), 'sync', ['from' => Carbon::parse($from)->timestamp]);
    }

    /** @return array<string, mixed> */
    protected function shown(Website $w, ?User $u = null): array
    {
        foreach (PresenceBook::sites($u ?? $this->keeper, (string) $this->co->id) as $s) if ($s['id'] === $w->id) return $s;
        $this->fail('الموقعُ لا يظهر');
    }

    /** @return list<string> */
    protected function alerts(): array
    {
        return DB::table('alert_instances')->where('dedup_key', 'like', 'presence:%')->where('status', '!=', 'resolved')->orderBy('id')->pluck('title')->all();
    }

    /** @return list<array{string, ?string, ?string}> الصنفُ وبدايتُه ونهايتُه */
    protected function spans(): array
    {
        return PresenceCheck::query()->orderBy('id')->get()->map(fn (PresenceCheck $c) => [$c->kind, $c->since?->format('m-d H:i'), $c->over_at === null ? null : $c->over_at->format('m-d H:i') . ' ' . $c->ended])->all();
    }
}
