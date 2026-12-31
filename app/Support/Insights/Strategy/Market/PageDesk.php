<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Company;
use App\Models\Strategy\WatchedPage;
use App\Models\Strategy\WatchedPageChange;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\Remediation;
use App\Support\Platform\Counted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Watching/Watchlists.php
 *
 * ما يكتبه الناسُ في الصفحات المراقَبة: صفحةٌ جديدة، وما يهمّ منها، وإيقافُها، وأنّ تغيُّراً قُرئ. العنوانُ يكتبه
 * إنسان: لا يبحث النظامُ عن صفحاتٍ ولا يقترحها.
 */
final class PageDesk
{
    use Refuses;

    public const AUDIT_ACTION = 'مراقبة الصفحات';

    private const MOST = 200;

    /** @param array{url: string, name: string, words?: ?string, every?: ?string, rival?: ?string} $in */
    public static function add(User $u, string $companyId, array $in): WatchedPage
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $companyId);
        $at = PageAddress::of($in['url']);
        if (is_string($at)) throw self::no($at, 'url');
        $of = self::fields($u, $companyId, $in);

        return DB::transaction(function () use ($u, $companyId, $at, $of) {
            // الشركةُ تُقفل أولاً: نموذجان معاً لا يكتبان الصفحةَ مرتين ولا يتجاوزان العدد
            Company::query()->whereKey($companyId)->lockForUpdate()->value('id');
            $q = WatchedPage::query()->where('company_id', $companyId)->where('url_key', $at->key);
            $had = $q->first();
            if ($had !== null) {
                self::refuse($had->state === 'on', PageBook::sees($u, $had) ? "هذه الصفحةُ مراقَبةٌ من قبل باسم «{$had->name}»." : 'هذه الصفحةُ مراقَبةٌ من قبل لهذه الشركة.', 'url');
                $had->fill($of + ['url' => $at->url, 'state' => 'on', 'created_by' => $u->id, 'next_at' => now()] + self::FRESH)->save();
                self::log($had, 'استئناف مراقبة صفحة');

                return $had;
            }
            self::room($companyId);
            $p = WatchedPage::query()->create($of + ['company_id' => $companyId, 'url' => $at->url, 'url_key' => $at->key, 'created_by' => $u->id, 'next_at' => now()]);
            self::log($p, 'مراقبة صفحة');

            return $p;
        });
    }

    private static function room(string $companyId): void
    {
        self::refuse(WatchedPage::query()->where('company_id', $companyId)->where('state', 'on')->count() >= self::MOST, 'تراقب الشركةُ ' . Counted::of(self::MOST, 'page') . '، وهذا حدُّها. أوقف ما لم يعد يهمّ.', 'url');
    }

    /** ما يهمّ إن تغيّر بدأت المقارنةُ من جديد: ما حُفظ كان لكلامٍ آخر */
    private const FRESH = ['prints' => null, 'kept' => null, 'last' => null, 'misses' => 0, 'in_a_row' => 0];

    /** @param array{name: string, words?: ?string, every?: ?string, rival?: ?string} $in */
    public static function edit(User $u, WatchedPage $p, array $in): void
    {
        self::locked($u, $p, function (WatchedPage $p) use ($u, $in) {
            $p->fill(self::fields($u, $p->company_id, $in));
            if ($p->isDirty('words')) $p->fill(['next_at' => now()] + self::FRESH);
            // ما طُلب استخراجُه يُقرأ الآن: بصماتُ ما قرأناه لا نصَّ معها
            elseif ($p->isDirty('facts') && $p->facts) $p->next_at = Carbon::now();
            elseif ($p->isDirty('every') && $p->next_at?->gt(now()->addDay())) $p->next_at = Carbon::now()->addDay();
            $was = array_intersect_key($p->getOriginal(), $p->getDirty(), ['name' => 1, 'words' => 1, 'every' => 1, 'competitor_id' => 1, 'facts' => 1, 'within' => 1]);
            if (! $p->isDirty()) return;
            $p->save();
            self::log($p, 'تعديل صفحةٍ مراقَبة', ['before' => $was, 'after' => array_intersect_key($p->getAttributes(), $was)]);
        });
    }

    /** @param 'on'|'off' $state */
    public static function turn(User $u, WatchedPage $p, string $state): void
    {
        self::locked($u, $p, function (WatchedPage $p) use ($state) {
            if ($p->state === $state) return;
            if ($state === 'on') self::room($p->company_id);
            $p->fill(['state' => $state] + ($state === 'on' ? ['next_at' => now(), 'misses' => 0] : []))->save();
            if ($state === 'off') PageWatch::hush($p);
            self::log($p, $state === 'on' ? 'استئناف مراقبة صفحة' : 'إيقاف مراقبة صفحة');
        });
    }

    /** قرأ إنسانٌ ما تغيّر حتى هذا الخبر: يُغلق تنبيهُه، وما جاء بعده يبقى */
    public static function done(User $u, WatchedPage $p, int $upTo): void
    {
        self::locked($u, $p, function (WatchedPage $p) use ($u, $upTo) {
            $q = WatchedPageChange::query()->where('page_id', $p->id)->where('id', '<=', $upTo);
            $q->whereNull('done_at')->orderBy('id');
            $open = $q->get();
            foreach ($open as $c) {
                $c->update(['done_by' => $u->id, 'done_at' => now()]);
                AlertEngine::settle(PageWatch::key($c));
            }
            if ($open->isNotEmpty()) self::log($p, 'قراءة تغيُّر صفحة', ['after' => ['changes' => $open->pluck('id')->all()]]);
        });
    }

    /** نظرةٌ يطلبها إنسانٌ الآن. تُحسب من حدِّ اليوم @return string ما كان، بكلماته */
    public static function look(User $u, WatchedPage $p, bool $asked = true): string
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $p->company_id);
        abort_unless(PageBook::sees($u, $p), 404);
        $came = PageWatch::look($p->id, $asked);

        return PageWatch::answer($came, $p->refresh());
    }

    /** مهمةٌ لصفحةٍ تغيّرت أو لم تعد تُقرأ. الضغطةُ الثانية تفتح المهمةَ نفسَها @return array{task: Task, created: bool} */
    public static function task(User $u, WatchedPage $p): array
    {
        abort_unless(PageBook::sees($u, $p), 404);

        return Remediation::open(['kind' => 'market', 'module' => 'competitors', 'record' => $p->competitor_id, 'key' => "market:page:{$p->id}", 'title' => "صفحة «{$p->name}»", 'body' => $p->last === null || $p->last === 'read' ? 'افتح الصفحةَ وانظر ما تغيّر فيها، ثم سجّل أنك قرأته.' : 'لم تعد الصفحةُ تُقرأ: ' . PageLook::STATES[$p->last] . '. افتحها وصحّح عنوانَها أو أوقف مراقبتَها.', 'company_id' => $p->company_id, 'project_id' => null,
            'name' => $p->name, 'link' => PageWatch::link($p)], [], $u);
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private static function fields(User $u, string $companyId, array $in): array
    {
        $words = PageLines::words($in['words'] ?? null);

        $of = ['name' => $in['name'], 'words' => $words === [] ? null : trim((string) $in['words']), 'every' => $in['every'] ?? 'day',
            'facts' => ($in['facts'] ?? null) === '1', 'within' => ($in['facts'] ?? null) === '1' ? (int) ($in['within'] ?? 0) : 0,
            'competitor_id' => filled($in['rival'] ?? null) ? RivalBook::rival($u, $companyId, (string) $in['rival'])->id : null];

        return PageFinds::ready() ? $of : array_diff_key($of, ['facts' => 1, 'within' => 1]);
    }

    /** @param callable(WatchedPage): void $do */
    private static function locked(User $u, WatchedPage $p, callable $do): void
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $p->company_id);
        abort_unless(PageBook::sees($u, $p), 404);
        $q = WatchedPage::query()->whereKey($p->id);
        $q->lockForUpdate();
        DB::transaction(fn () => $do($q->firstOrFail()));
    }

    /** @param array<string, mixed> $extra */
    private static function log(WatchedPage $p, string $what, array $extra = []): void
    {
        // عند الشركة لا على المنافس: سجلُّه قد تقرؤه شركاتٌ أخرى
        hub_audit(self::AUDIT_ACTION, 'competitors', null, hub_fit("{$what}: {$p->name}", 300), ['company_id' => $p->company_id, 'after' => ['page' => $p->id] + ($extra['after'] ?? [])] + $extra);
    }
}
