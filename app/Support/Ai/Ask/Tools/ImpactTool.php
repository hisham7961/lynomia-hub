<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Auditor\Text;
use App\Support\Insights\RelationshipProjection;
use App\Support\Platform\Modules\FieldMask;

/**
 * **«ماذا يتأثر لو توقف هذا الخادم؟»** (C-037) — من روابط السجلّات نفسها (`RelationshipProjection`) ومن سجلّ الاعتماديات، بلا جدولٍ ثانٍ.
 *
 * الرابطُ له اتّجاه: الموقعُ على الخادم يقف بوقوفه، والشركةُ مالكةُ الخادم لا تقف. فلا يُتبع إلا ما في `STOPS` و`REACHES`.
 * ولا يُعرض إلا سجلٌّ يراه السائل من حقلٍ يراه: ما لا يراه لا يُعبر من خلاله ولا يُعدّ، ويُقال له إن ما وراءه مجهول.
 */
final class ImpactTool implements AskAnyModule
{
    /** ما يُسأل عن توقّفه */
    private const ROOTS = ['servers', 'websites', 'domains', 'dbs', 'apis', 'apps', 'services', 'assets', 'stations'];

    /** حقلٌ في التابع يشير إلى ما يقوم عليه: وقف المشارُ إليه فوقف صاحبُ الحقل */
    private const STOPS = ['websites.server_id', 'websites.domain_id', 'dbs.server_id', 'services.server_id', 'services.domain_id', 'emails.domain_id', 'apis.app_id', 'servers.asset_id', 'servers.station_id', 'assets.station_id'];

    /** حقلٌ في الواقف يشير إلى ما يصيبه: وقف الموقعُ فتأثر مشروعُه */
    private const REACHES = ['servers.project_id', 'websites.project_id', 'dbs.project_id', 'apis.project_id', 'apps.project_id', 'services.project_id'];

    /** كيف يُسمّي سجلُّ الاعتماديات نوعَ المعتمَد عليه */
    private const NAMED = ['servers' => 'سيرفر', 'dbs' => 'قاعدة بيانات', 'domains' => 'دومين', 'apis' => 'API خارجي', 'services' => 'خدمة سحابية'];

    /** نوعُ المعتمِد في سجلّ الاعتماديات ⇐ حقلُه ووحدتُه */
    private const LEANS = ['مشروع' => ['projectId', 'project_id', 'projects'], 'تطبيق' => ['appId', 'app_id', 'apps'], 'سيرفر' => ['serverId', 'server_id', 'servers']];

    private const DEPTH = 3;

    private const MAX_VISITS = 25;

    public function key(): string
    {
        return 'hub_impact';
    }

    public function modules(): array
    {
        return self::ROOTS;
    }

    public function schema(User $u, array $catalog): ?array
    {
        $kinds = array_values(array_filter(self::ROOTS, fn (string $m) => isset($catalog[$m])));
        if ($kinds === [] || hub_is_client($u)) return null;

        return ['description' => 'ما الذي يتأثر لو توقف خادمٌ أو موقعٌ أو نطاقٌ أو قاعدةُ بياناتٍ أو تطبيقٌ بعينه: ما يقوم عليه، ثم ما يقوم على ذلك، من روابط السجلّات وسجلّ الاعتماديات. **استعملها لكلِّ سؤالٍ عن أثر توقّف شيءٍ أو ما يعتمد عليه.**',
            'properties' => ['kind' => ['type' => 'string', 'enum' => $kinds, 'description' => implode(' · ', array_map(fn (string $m) => $m . ' ' . $catalog[$m]['label'], $kinds))],
                'name' => ['type' => 'string', 'description' => 'اسمُه أو جزءٌ منه، أو معرّفُه']], 'required' => ['kind', 'name']];
    }

    public function check(array $args): ?string
    {
        return trim((string) ($args['name'] ?? '')) === '' ? 'اسمُ السجلّ لازم' : null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        // الإسقاطُ يقرأ بعين صاحب الجلسة، فلا يُسأل عن غيره
        if ((string) auth()->id() !== (string) $u->id) return AskToolResult::unavailable('لا يُقرأ الأثرُ إلا لصاحب الجلسة');
        $kind = (string) $args['kind'];
        if (! hub_can($u, $kind, 'v')) return AskToolResult::unavailable('وحدةٌ غيرُ متاحةٍ لك');
        $found = self::find($u, $kind, trim((string) $args['name']));
        if (count($found) !== 1) {
            $rows = array_map(fn (string $id, string $t) => ['what' => $t, 'module' => $kind, 'id' => $id], array_keys($found), $found);

            return AskToolResult::ok(array_slice($rows, 0, 10), [], array_map(fn (array $r) => $r['module'] . ':' . $r['id'], array_slice($rows, 0, 10)),
                $rows === [] ? 'لا سجلَّ بهذا الاسم يراه القارئ. لا تقل إن شيئاً لا يتأثر: لم يُعرف المقصود.' : 'أكثرُ من سجلٍّ بهذا الاسم: اسأل أيَّها يقصد، ولا تختر عنه.', count($rows) > 10, ['fields' => []]);
        }

        $id = (string) array_key_first($found);
        [$hit, $partial, $veiled, $fields] = self::spread($u, $kind, $id);
        $shown = array_slice($hit, 0, AskPolicy::MAX_ROWS_PER_TOOL);
        $partial = $partial || count($hit) > count($shown);
        $direct = count(array_filter($hit, fn (array $r) => $r['step'] === 1));
        $link = route('m.show', [$kind, $id]);
        $measured = [new MeasuredValue('يتأثر مباشرةً', (string) $direct, 'count', null, $link, 'سجلّاتٌ يراها القارئ ومربوطةٌ به رأساً' . ($partial ? '، ممّا قُرئ' : ''), null, null),
            new MeasuredValue('يتأثر كلُّه', (string) count($hit), 'count', null, $link, 'المباشرُ وما يقوم عليه حتى ' . self::DEPTH . ' خطوات' . ($partial ? '، ممّا قُرئ' : ''), null, null)];
        $note = implode(' ', array_filter(['المقصود: ' . $found[$id] . '.', $hit === [] ? 'لا سجلَّ يراه القارئُ مربوطاً به: قل إن الروابطَ المسجّلة لا تُظهر أثراً، لا إنه لا أثر.' : null,
            $veiled ? 'وفي الطريق رابطٌ محجوبٌ عن القارئ: الأثرُ قد يكون أوسع.' : null, $partial ? 'والقائمةُ جزءٌ: قل ذلك.' : null,
            'هذا من الروابط التي سُجّلت وما يراه القارئُ منها وحدَه، وقد يتأثر ما لم يُربط أو ما لا يراه.']));

        return AskToolResult::ok($shown, $measured, array_values(array_unique([$kind . ':' . $id, ...array_map(fn (array $r) => $r['module'] . ':' . $r['id'], $shown)])), $note, $partial, ['fields' => $fields]);
    }

    /** يبقى ما بقي كلُّ حقلٍ مررنا به مرئياً؛ والسجلّاتُ نفسُها يُعاد فحصُها من `sources` */
    public function stillVisible(User $u, array $seen): bool
    {
        if (hub_is_client($u)) return false;
        foreach ((array) ($seen['fields'] ?? []) as $f) {
            [$m, $key] = explode('.', (string) $f, 2) + [1 => ''];
            if (! hub_can($u, $m, 'v') || FieldMask::hidden($m, $key, $u)) return false;
        }

        return true;
    }

    /** @return array<string, string> معرّفٌ ⇐ اسم. والاسمُ المحجوبُ لا يُبحث به */
    private static function find(User $u, string $kind, string $name): array
    {
        if (preg_match('/^[0-9a-f-]{36}$/i', $name) === 1) return AskTools::titles($u, $kind, [$name]);
        $display = (string) (hub_mod($kind)['display'] ?? 'name');
        $q = hub_read($kind, $u);
        if ($q === null || FieldMask::hidden($kind, $display, $u)) return [];
        $col = hub_display_col($kind);
        $ids = $q->where($col, 'like', '%' . addcslashes($name, '%_\\') . '%')->orderBy($col)->orderBy('id')->limit(50)->pluck('id')->map(fn ($x) => (string) $x)->all();
        $all = AskTools::titles($u, $kind, $ids);
        $same = array_filter($all, fn (string $t) => Text::norm($t) === Text::norm($name));

        return $same !== [] ? $same : $all;
    }

    /** @return array{list<array<string, mixed>>, bool, bool, list<string>} المتأثرُ، أناقصٌ؟ أفي الطريق محجوب؟ والحقولُ التي مررنا بها */
    private static function spread(User $u, string $kind, string $id): array
    {
        $seen = [$kind . ':' . $id => true];
        $queue = [[$kind, $id, 0, '']];
        $hit = $fields = [];
        $partial = $veiled = false;
        for ($visits = 0; $queue !== []; $visits++) {
            if ($visits >= self::MAX_VISITS) { $partial = true; break; }
            [$m, $at, $step, $title] = array_shift($queue);
            if ($step >= self::DEPTH) continue;
            foreach (self::next($u, $m, $at, $partial, $veiled, $fields) as [$nm, $nid, $why, $says]) {
                if (isset($seen[$nm . ':' . $nid])) continue;
                $name = AskTools::titles($u, $nm, [$nid])[$nid] ?? null;
                if ($name === null) continue;
                $seen[$nm . ':' . $nid] = true;
                $hit[] = array_filter(['what' => $name, 'kind' => (string) (hub_mod($nm)['label'] ?? $nm), 'module' => $nm, 'id' => $nid, 'step' => $step + 1, 'because' => $why, 'through' => $title] + $says, fn ($v) => $v !== null && $v !== '');
                $queue[] = [$nm, $nid, $step + 1, $name];
            }
        }

        return [$hit, $partial, $veiled, array_values(array_unique($fields))];
    }

    /**
     * ما يقف أو يتأثر بوقوف هذا السجلّ، خطوةً واحدة.
     *
     * @param  list<string>  $fields
     * @return list<array{string, string, string, array<string, string|null>}>
     */
    private static function next(User $u, string $m, string $id, bool &$partial, bool &$veiled, array &$fields): array
    {
        $out = [];
        $g = RelationshipProjection::expand($m, $id, 1, true);
        if ($g !== null) {
            $partial = $partial || $g['capped'];
            foreach ($g['edges'] as $e) {
                $stops = $e['to'] === $g['root'] && in_array($e['via'], self::STOPS, true);
                if (! $stops && ! ($e['from'] === $g['root'] && in_array($e['via'], self::REACHES, true))) continue;
                [$nm, $nid] = explode(':', $stops ? $e['from'] : $e['to'], 2);
                $out[] = [$nm, $nid, $e['label'], []];
                [$fm, $col] = explode('.', $e['via'], 2);
                $fields[] = $fm . '.' . self::field($fm, $col);
            }
        }
        foreach ([...self::STOPS, ...self::REACHES] as $via) {
            [$fm, $col] = explode('.', $via, 2);
            $key = self::field($fm, $col);
            $touches = in_array($via, self::REACHES, true) ? $fm === $m : self::points($fm, $key, $m);
            if ($touches && hub_can($u, $fm, 'v') && FieldMask::hidden($fm, $key, $u)) $veiled = true;
        }

        return [...$out, ...self::leaning($u, $m, $id, $fields)];
    }

    /**
     * من سجلّ الاعتماديات: ما كُتب أنه يعتمد على هذا، بنوعه واسمه أو برابط الـAPI.
     *
     * @param  list<string>  $fields
     * @return list<array{string, string, string, array<string, string|null>}>
     */
    private static function leaning(User $u, string $m, string $id, array &$fields): array
    {
        $type = self::NAMED[$m] ?? null;
        $q = $type === null ? null : hub_read('deps', $u);
        $see = fn (string $f) => ! FieldMask::hidden('deps', $f, $u);
        if ($q === null || ! $see('status')) return [];
        $name = FieldMask::hidden($m, (string) (hub_mod($m)['display'] ?? 'name'), $u) ? '' : Text::norm(AskTools::titles($u, $m, [$id])[$id] ?? '');
        $byName = $name !== '' && $see('depType') && $see('depName');
        $byLink = $m === 'apis' && $see('apiId');
        if (! $byName && ! $byLink) return [];

        $out = [];
        $rows = $q->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', ['مُستبدَلة', 'ملغاة']))
            ->where(fn ($w) => $w->when($byName, fn ($x) => $x->orWhere('dep_type', $type))->when($byLink, fn ($x) => $x->orWhere('api_id', $id)))->orderBy('id')->limit(500)->get();
        foreach ($rows as $r) {
            $named = $byName && $r->dep_type === $type && Text::norm((string) $r->dep_name) === $name;
            if (! $named && ! ($byLink && (string) $r->api_id === $id)) continue;
            array_push($fields, 'deps.status', ...($named ? ['deps.depType', 'deps.depName'] : ['deps.apiId']));
            $says = ['stops' => $see('impact') ? Text::clip(\App\Support\Platform\Redactor::text((string) $r->impact), 200) : null, 'fallback' => $see('fallback') ? Text::clip(\App\Support\Platform\Redactor::text((string) $r->fallback), 200) : null,
                'criticality' => $see('criticality') ? (string) $r->criticality : null];
            foreach (['stops' => 'impact', 'fallback' => 'fallback', 'criticality' => 'criticality'] as $k => $f) if (filled($says[$k])) $fields[] = 'deps.' . $f;
            $out[] = ['deps', (string) $r->id, 'سجلُّ الاعتماديات', $says];
            [$key, $col, $to] = self::LEANS[(string) $r->src_type] ?? ['', '', ''];
            if ($key === '' || ! $see('srcType') || ! $see($key) || blank($r->{$col})) continue;
            array_push($fields, 'deps.srcType', 'deps.' . $key);
            $out[] = [$to, (string) $r->{$col}, 'يعتمد عليه في سجلّ الاعتماديات', []];
        }

        return $out;
    }

    private static function field(string $module, string $col): string
    {
        foreach ((array) (hub_mod($module)['fields'] ?? []) as $f) if (($f['col'] ?? '') === $col) return (string) $f['key'];

        return $col;
    }

    private static function points(string $module, string $key, string $to): bool
    {
        foreach ((array) (hub_mod($module)['fields'] ?? []) as $f) if (($f['key'] ?? '') === $key) return ($f['ref'] ?? '') === $to;

        return false;
    }
}
