<?php

namespace App\Support\Ai\Ask\Tools\Legal;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\Tools\AskTool;
use App\Support\Ai\Ask\Tools\AskToolResult;
use App\Support\Ai\Ask\Tools\CompanyPick;
use App\Support\Law\EntityScope;
use Carbon\CarbonImmutable;

/** مواعيدُ العقود السارية من سجلِّها، والأقربُ نهايةً أولاً. لا يُقرأ نصُّ عقدٍ ولا ورقةٌ مرفقةٌ به */
final class LawContractsTool implements AskTool
{
    public const KEY = 'hub_law_contracts';

    private const LIVE = ['ساري', 'قيد التجديد'];

    public function key(): string
    {
        return self::KEY;
    }

    public function modules(): array
    {
        return ['contracts'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        // الموعدُ بلا حالِه لا يقول أهو عقدٌ سارٍ
        if (EntityScope::companyIds($u) === [] || array_diff(['status', 'end'], $catalog['contracts']['fields'] ?? []) !== []) return null;

        return ['description' => 'عقودُ شركةٍ السارية بمواعيدها: نهايتُها، وكيف تتجدّد، وآخرُ يومٍ للإشعار. **استعملها لسؤال «أيُّ عقودنا تنتهي أو تتجدّد قريباً».**',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت'], 'within_days' => ['type' => 'integer', 'description' => 'ما ينتهي خلال هذا العدد من الأيام، أو فات']]];
    }

    public function check(array $args): ?string
    {
        return isset($args['within_days']) && ((int) $args['within_days'] < 0 || (int) $args['within_days'] > 3650) ? 'الأيامُ من 0 إلى 3650' : null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(EntityScope::companyIds($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $q = hub_read('contracts', $u)?->where('company_id', $c->id)->whereIn('status', self::LIVE);
        if ($q === null) return AskToolResult::unavailable('العقودُ غيرُ متاحة');
        $undated = (clone $q)->whereNull('date_end')->count();
        if (isset($args['within_days'])) $q->whereDate('date_end', '<=', today()->addDays((int) $args['within_days'])->toDateString());
        $all = (clone $q)->count();
        $see = fn (string $f) => hub_field_mode($u, 'contracts', $f) !== 'hide';
        $rows = [];
        // ما لا نهايةَ له آخراً: المحرّكان يختلفان في موضع الفارغ
        foreach ($q->orderByRaw('case when date_end is null then 1 else 0 end')->orderBy('date_end')->orderBy('id')->limit(AskPolicy::MAX_ROWS_PER_TOOL)->get() as $r) {
            $end = blank($r->date_end) ? null : CarbonImmutable::parse(substr((string) $r->date_end, 0, 10));
            $notice = $see('notice') && is_numeric($r->notice) ? (int) $r->notice : null;
            $rows[] = array_filter(['contract' => $see('title') ? $r->title : null, 'type' => $see('type') ? $r->type : null, 'other_party' => $see('party') ? $r->party : null, 'renewal' => $see('renewal') ? $r->renewal : null], fn ($x) => filled($x))
                + ['status' => $r->status, 'end' => $end?->toDateString(), 'days_left' => $end === null ? null : (int) today()->diffInDays($end, false), 'notice_days' => $notice, 'last_day_for_notice' => $end === null || $notice === null ? null : $end->subDays($notice)->toDateString()];
        }
        $note = 'الشركة: ' . $c->name . '. من سجل العقود وحدَه: **لم يُقرأ نصُّ عقدٍ ولا مرفق**، فلا تقل ما فيه من بنود. `last_day_for_notice` حسابُ النهاية ناقصَ مدّة الإشعار المكتوبة، لا حكمُ قانون. '
            . ($undated > 0 ? "وفيها {$undated} بلا نهايةٍ مكتوبة: لا نعرف متى تنتهي، فقل ذلك. " : '') . ($rows === [] ? 'لا عقدَ سارياً يطابق ممّا يراه القارئ.' : '');

        return AskToolResult::ok($rows, [], [], trim($note), $all > count($rows), ['companies' => [$c->id]]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        return $ids !== [] && array_diff($ids, EntityScope::companyIds($u)) === [];
    }
}
