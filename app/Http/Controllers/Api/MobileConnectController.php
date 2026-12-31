<?php

namespace App\Http\Controllers\Api;

use App\Models\Company;
use App\Models\User;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Said;
use App\Support\Connect\Shown\AccountPage;
use App\Support\Connect\Shown\Catalogue;
use App\Support\Connect\Shown\Connected;
use App\Support\Connect\Shown\SourcePage;
use App\Support\Connect\Shown\StandingStops;
use App\Support\Connect\Shown\WhatIsConnected;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * «الموصلات» على الجوال: قراءةٌ بقارئ الشاشة نفسِه. ربطُ حسابٍ ومفتاحُه وإسنادُ مصادره وإيقافُ قراءته على الويب.
 * ولا يخرج من هنا سرٌّ ولا اسمُ خادمٍ ينتظر أحداً.
 */
class MobileConnectController extends MobileWorkflowController
{
    /** `GET ops/connect?company=` — ما يُقرأ لشركات القارئ وحالُه: ما ينتظر شخصاً أوّلاً، ومعه ما أُوقف */
    public function connected(Request $r, WhatIsConnected $connected, StandingStops $stops): Response
    {
        $u = $this->reader($r);
        if ($u instanceof Response) return $u;
        $readable = Keepers::readers($u);
        $names = $readable === [] ? [] : Company::query()->whereIn('id', $readable)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all();
        $pick = hub_str($r->query('company'));
        if ($pick !== '' && ! isset($names[$pick])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك');
        $shown = $pick === '' ? array_map(strval(...), array_keys($names)) : [$pick];
        $all = $connected->of($shown);

        return $this->ok([
            'companies' => array_map(static fn (string $id, string $name): array => ['key' => $id, 'label' => $name], array_map(strval(...), array_keys($names)), array_values($names)), 'company' => $pick === '' ? null : $pick,
            // قدرةٌ لم تُفعَّل ليست «لا حقَّ لك»
            'reason' => $names === [] ? ['code' => 'not_enabled', 'label' => 'لم تُفعَّل «مصادر الشركة» لأيٍّ من شركاتك بعد. التفعيل للمالك.'] : null,
            'waiting' => count(array_filter($all, static fn (Connected $one): bool => $one->needsSomebody())), 'items' => array_map(static fn (Connected $one): array => $one->told(), $all),
            'stops' => array_map(static fn (array $one): array => ['id' => $one['id'], 'what' => $one['what'], 'company' => $one['company'], 'is_for_all' => $one['is_for_all'], 'why' => $one['why'], 'by' => $one['by'], 'since' => self::iso($one['since']), 'until' => self::iso($one['until'])], $stops->of($shown, $u)),
        ]);
    }

    /** `GET ops/connect/catalogue` — من يمكن أن يُقرأ منه وإلى أين ثبت موصلُه */
    public function catalogue(Request $r, Catalogue $catalogue): Response
    {
        $u = $this->reader($r);
        if ($u instanceof Response) return $u;
        $areas = [];
        foreach ($catalogue->of($u) as $area => $those) {
            $areas[] = ['code' => $area, 'label' => Said::of('area', $area), 'items' => array_map(static fn (array $one): array => [
                'key' => $one['key'], 'name' => $one['name'], 'state' => ['code' => $one['state'], 'label' => $one['said']], 'why' => $one['why'], 'can_be_connected' => $one['can_be_connected'], 'by_file' => $one['by_file'],
                'datasets' => array_map(static fn (array $its): array => ['code' => $its['key'], 'label' => $its['name'], 'every' => $its['every'], 'new_by' => $its['new_by'], 'goes_back' => $its['goes_back']], $one['datasets']),
            ], $those)];
        }

        return $this->ok(['areas' => $areas]);
    }

    /** `GET ops/connect/accounts/{id}` — حسابٌ واحد: كيف يُقرأ، وما بقي ليُقرأ، ومصادرُه، وما رُدّ ولماذا، وما لا يقوله مزوّدُه */
    public function account(Request $r, AccountPage $page, string $id): Response
    {
        $u = $this->reader($r);
        if ($u instanceof Response) return $u;
        $p = $page->of(Keepers::account($u, $id), $u);
        $a = $p['account'];

        return $this->ok([
            'id' => $a->id, 'name' => $a->name, 'company' => ['id' => $a->company_id, 'name' => $p['company']], 'provider' => ['code' => $a->provider, 'label' => $p['provider']],
            'state' => ['code' => $a->state, 'label' => $p['state']], 'state_why' => $p['state_why'], 'may_manage' => $p['may_manage'], 'health' => self::howItIs($p['health']),
            'steps' => array_map(static fn (string $key, array $one): array => ['key' => $key, 'state' => $one['state'], 'title' => $one['title'], 'says' => $one['says']], array_keys($p['steps']), array_values($p['steps'])), 'now' => $p['now'],
            'sources' => array_map(static fn (array $one): array => ['id' => $one['is_seen'] ? $one['source']->id : null, 'name' => $one['source']->name, 'kind' => $one['kind'], 'is_given' => $one['is_given'], 'company' => $one['company'], 'held_back' => $one['held_back']], $p['sources']),
            // من الحقّ أنّه موجودٌ وإلى متى
            'rights' => array_map(static fn (array $one): array => ['name' => $one['name'], 'is_there' => $one['is_there'], 'is_over' => $one['is_over'], 'ends_soon' => $one['ends_soon'], 'until' => self::iso($one['until'])], $p['secrets']),
            'refused' => array_map(static fn (array $one): array => ['source_id' => $one['source'], 'source' => $one['name'], 'dataset' => $one['dataset'], 'why' => $one['why'], 'count' => $one['count']], $p['aside']),
            'gaps' => $p['gaps'], 'confirmed' => array_map(static fn (array $one): array => ['kind' => $one['kind'], 'dataset' => $one['dataset'], 'rows' => (int) $one['rows'], 'at' => self::iso($one['at']), 'by' => $one['by']], $p['proofs']),
            'changes' => array_map(static fn (array $one): array => ['what' => $one['said'], 'why' => $one['why'], 'at' => self::iso($one['at']), 'by' => $one['by']], $p['changes']),
        ]);
    }

    /** `GET ops/connect/sources/{id}` — مصدرٌ واحد: ما يُقرأ منه وإلى أين بلغ، والقراءاتُ الأخيرة، وما لم يُدخَل */
    public function source(Request $r, SourcePage $page, string $id): Response
    {
        $u = $this->reader($r);
        if ($u instanceof Response) return $u;
        $source = Keepers::source($u, $id, false);
        $p = $page->of($source, $u);

        return $this->ok([
            'id' => $source->id, 'name' => $source->name, 'kind' => $p['kind'], 'state' => ['code' => $source->state, 'label' => $p['state']], 'company' => $p['is_given'] ? ['id' => $source->company_id, 'name' => $p['company']] : null,
            'account' => $p['account'] === null ? null : ['id' => $p['account']->id, 'name' => $p['account']->name], 'zone' => $source->zone ?: null, 'currency' => $source->currency, 'why_not_read' => $p['held_back'] ?? $p['why_not'],
            'streams' => array_map(self::oneKind(...), $p['streams']),
            'runs' => array_map(static fn (array $one): array => ['id' => $one['id'], 'dataset' => $one['dataset'], 'mode' => $one['mode'], 'state' => ['code' => $one['code'], 'label' => $one['state']], 'why' => $one['why'], 'by' => $one['by'], 'at' => self::iso($one['at']), 'ended_at' => self::iso($one['ended_at']),
                'pages' => $one['pages'], 'seen' => $one['seen'], 'fresh' => $one['fresh'], 'changed' => $one['changed'], 'gone' => $one['gone'], 'refused' => $one['refused']], $p['runs']),
            'refused' => array_map(static fn (array $one): array => ['id' => $one['id'], 'dataset' => $one['dataset'], 'key' => $one['key'], 'field' => $one['field'], 'why' => $one['why'], 'times' => $one['times'], 'last_at' => self::iso($one['last_at'])], $p['refused']),
            'refused_count' => $p['refused_all'],
        ]);
    }

    /** @return array{connect: bool} */
    public static function access(mixed $u): array
    {
        return ['connect' => $u instanceof User && Keepers::sees($u) && (hub_is_owner($u) || Keepers::readers($u) !== [])];
    }

    /** من يقرأ، أو جوابُ منعه */
    private function reader(Request $r): User|Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $u = $r->user();
        $no = Keepers::denied($u instanceof User ? $u : null);

        return $no === null && $u instanceof User ? $u : Api::error(Api::FORBIDDEN, 403, (string) $no);
    }

    /** @return array<string, mixed>|null */
    private static function howItIs(?AccountState $does): ?array
    {
        if ($does === null) return null;
        $e = $does->evidence;

        return [
            'state' => ['code' => $does->state, 'label' => Said::of('health', $does->state)], 'why' => $does->why === null ? null : ['code' => $does->why, 'label' => Said::why($does->why)], 'next' => $does->next === null ? null : ['code' => $does->next, 'label' => Said::of('next', $does->next)],
            'answered_at' => self::iso($e['answered_at']), 'whole_at' => self::iso($e['whole_at']), 'failing_since' => self::iso($e['failing_since']), 'resting_until' => self::iso($e['resting_until']), 'right_ends_at' => self::iso($e['right_ends_at']),
            'streams' => $e['streams'], 'well' => $e['well'], 'asked_today' => $e['asked_today'], 'a_day' => $e['a_day'],
        ];
    }

    /**
     * @param  array<string, mixed>  $one
     * @return array<string, mixed>
     */
    private static function oneKind(array $one): array
    {
        $c = $one['covered'];

        return [
            'dataset' => ['code' => $one['dataset'], 'label' => $one['name']], 'is_on' => $one['is_on'], 'every' => $one['every'], 'from_day' => $one['from_day']?->toDateString(), 'next_at' => self::iso($one['next_at']), 'why' => $one['why'], 'untold' => $one['offers']['untold'] ?? [],
            'covered' => $c === null ? null : ['state' => ['code' => $c['state'], 'label' => $c['said']], 'from' => self::iso($c['from']), 'to' => self::iso($c['to']), 'is_from_the_beginning' => $c['is_from_the_beginning'], 'holes' => $c['holes'], 'kept_aside' => $c['kept_aside'], 'asked_at' => self::iso($c['asked_at']), 'whole_at' => self::iso($c['whole_at'])],
        ];
    }
}
