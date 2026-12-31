<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\Competitor;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Auditor\Text;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\Redactor;

/**
 * **«من منافسونا؟ وأين يتفوّقون علينا؟»** (C-036) — من سجلّ «المنافسون» نفسِه وحدَه، ما كتبه الفريقُ فيه.
 *
 * السجلُّ بلا شركة: مشتركٌ بين شركات المنشأة، ويُقال ذلك. وسعرٌ بلا عملةٍ مكتوبة لا يُقال مبلغاً. ولا يُعرف من هنا ما لم يُكتب.
 */
final class CompetitorsTool implements AskTool
{
    private const LISTED = 25;

    public function key(): string
    {
        return 'hub_competitors';
    }

    public function modules(): array
    {
        return ['competitors'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (hub_is_client($u)) return null;

        return ['description' => 'المنافسون كما سجّلهم الفريق: مستوى التهديد، وما نتفوّق به عليهم وما يتفوّقون به علينا، وأسعارُهم المعلنة بعملتها، والخدمةُ التي ينافسونها. **استعملها لكلِّ سؤالٍ عن المنافسين.**',
            'properties' => ['name' => ['type' => 'string', 'description' => 'اسمُ منافسٍ بعينه أو جزءٌ منه'], 'threat' => ['type' => 'string', 'enum' => ['مرتفع', 'متوسط', 'منخفض']]]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $see = fn (string $f) => ! FieldMask::hidden('competitors', $f, $u);
        $name = trim((string) ($args['name'] ?? ''));
        // قيدٌ على حقلٍ محجوب يكشفه: من لا يرى التهديدَ لا يرشّح به
        if (($name !== '' && ! $see('name')) || (isset($args['threat']) && ! $see('threat'))) return AskToolResult::unavailable('لا يُرشَّح بحقلٍ محجوبٍ عنك');
        $q = hub_scope(Competitor::query(), 'competitors', $u);
        if ($name !== '') $q->where('name', 'like', '%' . addcslashes($name, '%_\\') . '%');
        if (isset($args['threat'])) $q->where('threat', $args['threat']);
        $total = (clone $q)->count();
        if ($see('threat')) $q->orderByRaw("CASE threat WHEN 'مرتفع' THEN 0 WHEN 'متوسط' THEN 1 WHEN 'منخفض' THEN 2 ELSE 3 END");
        $list = $q->orderBy('id')->limit(min(self::LISTED, AskPolicy::MAX_ROWS_PER_TOOL))->get();

        $services = $see('serviceId') ? AskTools::titles($u, 'services', array_values(array_filter($list->pluck('service_id')->map(fn ($x) => (string) $x)->unique()->all()))) : [];
        $said = fn (Competitor $c, string $f, string $col, int $len = 160) => $see($f) && filled($c->getAttribute($col)) ? Text::clip(Redactor::text((string) $c->getAttribute($col)), $len) : null;
        $rows = $refs = [];
        foreach ($list as $c) {
            if (! $c instanceof Competitor) continue;
            $rows[] = array_filter(['name' => $said($c, 'name', 'name', 120), 'module' => 'competitors', 'id' => (string) $c->id, 'market' => $said($c, 'market', 'market', 80), 'threat' => $said($c, 'threat', 'threat'),
                'against' => $services[(string) $c->service_id] ?? null, 'prices' => self::prices($c, $see), 'we_lead' => $said($c, 'ourEdge', 'our_edge') ?? $said($c, 'weaknesses', 'weaknesses'), 'they_lead' => $said($c, 'theirEdge', 'their_edge') ?? $said($c, 'strengths', 'strengths'),
                'compared' => $said($c, 'comparison', 'comparison'), 'seen_on' => $see('lastSeen') && $c->last_seen ? substr((string) $c->last_seen, 0, 10) : null, 'status' => $said($c, 'status', 'status')], fn ($v) => $v !== null && $v !== '');
            $refs[] = 'competitors:' . $c->id;
            if (isset($services[(string) $c->service_id])) $refs[] = 'services:' . $c->service_id;
        }
        $link = route('m.index', 'competitors');
        $measured = [new MeasuredValue('منافسون مسجّلون', (string) $total, 'count', null, $link, 'سجلّاتُ «المنافسون»' . ($name !== '' || isset($args['threat']) ? ' ممّا سُئل عنه' : ''), null, null)];
        if ($see('nextReview')) $measured[] = new MeasuredValue('فات موعدُ مراجعتهم', (string) $list->filter(fn (Competitor $c) => $c->next_review !== null && substr((string) $c->next_review, 0, 10) < today()->toDateString())->count(), 'count', null, $link, 'من المعروضين هنا', null, null);
        $note = implode(' ', array_filter([$total === 0 ? 'لا منافسَ مسجَّلاً بهذا: قل إن السجلَّ لا يذكره، لا إنه لا منافس.' : null, $total > count($rows) ? 'وبقي ' . ($total - count($rows)) . ' غيرَ معروض: قل إن القائمةَ جزءٌ.' : null,
            'هذا ما كتبه الفريق في تاريخ `seen_on`، لا رصدٌ حيّ للسوق. والسجلُّ مشتركٌ بين شركات المنشأة. وما غاب من الحقول غيرُ مسجَّلٍ أو محجوب.']));

        return AskToolResult::ok($rows, $measured, array_values(array_unique($refs)), $note, $total > count($rows));
    }

    public function stillVisible(User $u, array $seen): bool
    {
        return ! hub_is_client($u);
    }

    private static function prices(Competitor $c, \Closure $see): ?string
    {
        $p = array_values(array_unique(array_filter([$see('priceFrom') ? $c->price_from : null, $see('priceTo') ? $c->price_to : null], fn ($v) => $v !== null && $v !== '')));
        if ($p === []) return null;
        $cur = $see('currency') ? trim((string) $c->currency) : '';

        return $cur === '' ? 'أسعارٌ مسجّلةٌ بلا عملة معروفة' : implode(' إلى ', $p) . ' ' . $cur . ($see('billing') && filled($c->billing) ? ' (' . $c->billing . ')' : '');
    }
}
