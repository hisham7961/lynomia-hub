<?php

namespace App\Support\Insights\Strategy\Entry;

use App\Models\Strategy\Market;
use App\Models\Strategy\MarketPartner;
use App\Models\User;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * **من قد نعمل معه في هذا السوق**، وما فُحص عنه قبل الاتفاق. «نعم» لا تُقبل بلا ورقة، والورقةُ التي انتهت تعيد الفحصَ
 * مفتوحاً، وصفحةٌ عامةٌ ليست اتفاقاً. لا يراسل Hub أحداً ولا يعطي أحداً درجة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Markets/PartnerDesk.php
 */
final class Partners
{
    use Refuses;

    public const AUDIT = 'شريكٌ محتمل';

    public const ROLES = ['distributor' => 'موزّع', 'reseller' => 'بائع', 'supplier' => 'مورّد', 'maker' => 'مصنع', 'platform' => 'منصة بيع', 'partner' => 'شريك'];

    /** ما يُفحص، وما الورقةُ التي تُثبته */
    public const CHECKS = [
        'right' => ['يحقّ له أن يعمل هناك', 'رقمُ السجل أو الترخيص'],
        'conflict' => ['لا يعارض عملُه معنا عملَه مع غيرنا', 'ما قاله كتابةً ومتى'],
        'reach' => ['يصل إلى من نقصدهم', 'قائمةُ عملائه أو فروعه'],
        'terms' => ['شروطُه مكتوبة', 'عرضُه وتاريخُه'],
        'agreement' => ['اتفاقٌ موقَّع', 'رقمُ العقد'],
    ];

    public const ANSWERS = ['open' => 'لم يُفحص', 'yes' => 'نعم', 'no' => 'لا'];

    public const STATES = ['found' => 'ننظر فيه', 'agreed' => 'اتفقنا', 'dropped' => 'تركناه'];

    public static function areReady(): bool
    {
        return SchemaCache::hasTable('market_partners');
    }

    /** @return list<array<string, mixed>> ما ننظر فيه أولاً */
    public static function of(Market $m): array
    {
        if (! self::areReady()) return [];
        $q = MarketPartner::query()->where('market_id', $m->id);
        $q->orderByRaw("case state when 'agreed' then 0 when 'found' then 1 else 2 end")->orderBy('name')->orderBy('id');
        $all = $q->get();
        $people = User::withTrashed()->whereIn('id', $all->map(fn (MarketPartner $p) => $p->changed_by ?? $p->made_by)->unique()->all())->pluck('name', 'id')->all();
        $out = [];
        foreach ($all as $p) {
            $checks = self::standing($p->checks);
            $left = array_values(array_filter($checks, fn (array $c) => $c['state'] !== 'yes'));
            $out[] = ['id' => $p->id, 'name' => $p->name, 'role' => $p->role, 'role_label' => self::ROLES[$p->role] ?? $p->role, 'source' => $p->source, 'url' => $p->url, 'seen_on' => $p->seen_on->toDateString(), 'note' => $p->note, 'state' => $p->state, 'state_label' => self::STATES[$p->state], 'why' => $p->why,
                'checks' => $checks, 'left' => array_column($left, 'label'), 'lapsed' => $p->state === 'agreed' && $left !== [], 'version' => $p->version, 'by' => $people[$p->changed_by ?? $p->made_by] ?? 'حسابٌ حُذف', 'on' => $p->updated_at?->toDateString()];
        }

        return $out;
    }

    /** @param array<string, mixed> $in */
    public static function add(User $u, Market $m, array $in): MarketPartner
    {
        return self::locked($u, $m, function (Market $m) use ($u, $in) {
            $name = trim((string) $in['name']);
            // جهةٌ واحدةٌ مرّةً في السوق، ولو كُتبت بهمزةٍ أو بلا
            foreach (MarketPartner::query()->where('market_id', $m->id)->orderBy('id')->pluck('name') as $n) self::refuse(hub_ar_norm((string) $n) === hub_ar_norm($name), 'هذه الجهةُ مسجّلةٌ في هذا السوق.', 'name');
            $p = MarketPartner::query()->create(['company_id' => $m->company_id, 'market_id' => $m->id, 'name' => $name, 'made_by' => $u->id, 'checks' => self::checks([])] + self::said($in));
            self::log($p, 'إضافة');

            return $p;
        });
    }

    /** يحفظ الفحوصَ والحال. و`$on` النسخةُ التي كانت أمام من كتب @param array<string, mixed> $in */
    public static function change(User $u, Market $m, string $id, array $in, int $on): void
    {
        self::locked($u, $m, function (Market $m) use ($u, $id, $in, $on) {
            $q = MarketPartner::query()->where('market_id', $m->id)->whereKey($id);
            $q->orderBy('id')->lockForUpdate();
            $p = $q->first() ?? abort(404);
            self::refuse($p->version !== $on, 'غيّر غيرُك ما عنه بعد أن فتحت الصفحة. اقرأه ثم اكتب.', 'state');
            $checks = self::checks((array) ($in['checks'] ?? []));
            $state = (string) $in['state'];
            $why = trim((string) ($in['why'] ?? '')) ?: null;
            self::refuse($state === 'dropped' && $why === null, 'اكتب لماذا تركناه.', 'why');
            $left = array_column(array_filter(self::standing($checks), fn (array $c) => $c['state'] !== 'yes'), 'label');
            self::refuse($state === 'agreed' && $left !== [], 'لا يُكتب «اتفقنا» قبل أن يُثبت: ' . implode('، ', $left) . '.', 'state');
            $was = $p->state;
            $p->update(['checks' => $checks, 'state' => $state, 'why' => $state === 'dropped' ? $why : null, 'version' => $p->version + 1, 'changed_by' => $u->id] + self::said($in));
            self::log($p, $was === $state ? 'تعديل' : self::STATES[$state]);
        });
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private static function said(array $in): array
    {
        return ['role' => $in['role'], 'source' => $in['source'], 'url' => $in['url'] ?? null, 'seen_on' => $in['seen_on'], 'note' => $in['note'] ?? null];
    }

    /** @param array<string, mixed> $given @return list<array{key: string, state: string, paper: ?string, until: ?string}> */
    private static function checks(array $given): array
    {
        $out = [];
        foreach (self::CHECKS as $k => [$label, $paper]) {
            $one = (array) ($given[$k] ?? []);
            $state = isset(self::ANSWERS[$one['state'] ?? '']) ? (string) $one['state'] : 'open';
            $shown = trim((string) ($one['paper'] ?? '')) ?: null;
            self::refuse($state === 'yes' && $shown === null, "«{$label}»: اكتب ما يُثبته، مثل {$paper}.", "checks.{$k}.paper");
            $out[] = ['key' => $k, 'state' => $state, 'paper' => $shown === null ? null : hub_fit($shown, 200), 'until' => ($one['until'] ?? null) ?: null];
        }

        return $out;
    }

    /** حالُ كلِّ فحصٍ اليوم: «نعم» بورقةٍ انتهت ليست نعم @param list<array<string, mixed>> $checks @return list<array{key: string, label: string, hint: string, state: string, said: string, paper: ?string, until: ?string, given: string}> */
    private static function standing(array $checks): array
    {
        $by = array_column($checks, null, 'key');
        $out = [];
        foreach (self::CHECKS as $k => [$label, $hint]) {
            $c = $by[$k] ?? ['state' => 'open', 'paper' => null, 'until' => null];
            $past = $c['state'] === 'yes' && $c['until'] !== null && $c['until'] < today()->toDateString();
            $out[] = ['key' => $k, 'label' => $label, 'hint' => $hint, 'state' => $past ? 'past' : $c['state'], 'said' => $past ? 'انتهت ورقتُه في ' . $c['until'] : self::ANSWERS[$c['state']], 'paper' => $c['paper'], 'until' => $c['until'], 'given' => $c['state']];
        }

        return $out;
    }

    /** السوقُ يُقفل قبل قراءة أيِّ شيءٍ عنه @template T @param callable(Market): T $do @return T */
    private static function locked(User $u, Market $m, callable $do): mixed
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $m->company_id);
        abort_unless(self::areReady(), 404);

        return DB::transaction(function () use ($m, $do) {
            $m = Market::query()->whereKey($m->id)->lockForUpdate()->firstOrFail();
            self::refuse($m->state !== 'open', 'تركنا هذا السوق. أعد فتحَه ثم اكتب.', 'name');

            return $do($m);
        });
    }

    private static function log(MarketPartner $p, string $what): void
    {
        hub_audit(self::AUDIT, 'competitors', null, hub_fit("{$what}: {$p->name}", 300), ['company_id' => $p->company_id, 'after' => ['partner' => $p->id, 'state' => $p->state]]);
    }
}
