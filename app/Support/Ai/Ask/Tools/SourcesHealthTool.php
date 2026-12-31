<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Said;
use App\Support\Connect\Shown\Connected;
use App\Support\Connect\Shown\WhatIsConnected;
use App\Support\Platform\BusinessDate;
use App\Support\Sources\SourceQuality;

/**
 * **«هل تصل أرقامُ مصادرنا؟»** — حالُ كلِّ مصدرٍ كما تقوله شاشتُه: «الموصلات» (`WhatIsConnected`)، وأودو في «جودة المصادر»
 * (`SourceQuality`). ومن يرى إحداهما وحدَها يُجاب عنها، ويُقال له ذلك.
 */
final class SourcesHealthTool implements AskAnyModule
{
    private const NOTE = 'الحالةُ محسوبةٌ ممّا قُرئ فعلاً. `complete_until` آخرُ ما قُرئ كاملاً، وفراغُه يعني لم يكتمل بعد: لا تقل عن رقمٍ بعده إنّه كامل، ولا إنّه صفر. '
        . '`next` ما يفعله شخصٌ على الشاشة: لا تقل إنّك فعلته، ولا تطلب مفتاحاً ولا كلمةَ سرٍّ في المحادثة.';

    public function __construct(private readonly WhatIsConnected $connected)
    {
    }

    public function key(): string
    {
        return 'hub_sources_health';
    }

    public function modules(): array
    {
        return [Keepers::MODULE, 'fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        return self::companies($u) === [] ? null : ['description' => 'حالُ المصادر التي تأتي منها أرقامُ شركة (المتاجر وبوّابات الدفع والإعلانات والشحن وأودو وغيرها): ما يعمل وما تأخّر أو توقّف ولماذا، وإلى أيِّ يومٍ اكتملت القراءة. **استعملها لكلِّ سؤالٍ عن وصول البيانات أو تأخّرها أو انقطاع مصدر.**',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(self::companies($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $isSeen = Keepers::readers($u, [$c->id]) !== [];
        $odoo = self::odoo($u, $c->id);
        $all = $isSeen ? $this->connected->of([$c->id]) : [];
        $rows = [...array_map(self::told(...), $all), ...array_values($odoo)];
        $shown = array_slice($rows, 0, AskPolicy::MAX_ROWS_PER_TOOL);
        $more = count($rows) - count($shown);
        $count = static fn (string $label, int $n, string $means): MeasuredValue => new MeasuredValue($label, (string) $n, 'count', null, route('connect.index', ['company' => $c->id]), $means, null, null);
        $measured = $isSeen ? [
            $count('عددُ الموصلات التي قُرئت كاملةً ولا ينقصها شيء', count(array_filter($all, static fn (Connected $one): bool => $one->isWell())), 'قراءةٌ بلغت آخرَها من كلِّ نوعٍ اختير، ولم يتأخّر جديدُها'),
            $count('عددُ الموصلات التي تنتظر شخصاً', count(array_filter($all, static fn (Connected $one): bool => $one->needsSomebody())), 'لا تعود وحدَها: لها خطوةٌ في صفحتها'),
        ] : [];
        $note = implode(' ', array_filter(['الشركة: ' . $c->name . '.', $rows === [] ? 'لا مصدرَ يُقرأ لها ممّا يراه هذا القارئ.' : null, $isSeen ? null : 'لا يرى هذا القارئُ الموصلات، أو لم تُفعَّل لهذه الشركة: قل إنّ الجوابَ عن أودو وحدَه.',
            $odoo === [] ? 'أودو ليس في هذا الجواب: لا يراه هذا القارئ، أو ليس مربوطاً ومفعَّلاً لهذه الشركة.' : null, $more > 0 ? "وبقي {$more} غيرَ معروض: قل إن القائمةَ جزءٌ." : null, self::NOTE]));

        return AskToolResult::ok($shown, $measured, [], $note, $more > 0, ['companies' => [$c->id], 'connect' => $isSeen, 'odoo' => array_keys($odoo)]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));
        if ($ids === [] || array_diff($ids, self::companies($u)) !== []) return false;
        // قائمةُ شركاتٍ بلا أرقام
        if (! array_key_exists('connect', $seen)) return true;

        // جوابٌ جمع الشاشتين لا يبقى لمن سُحبت منه إحداهما
        return (! $seen['connect'] || Keepers::readers($u, $ids) !== []) && array_diff((array) ($seen['odoo'] ?? []), array_keys(self::odoo($u, $ids[0]))) === [];
    }

    /** @return list<string> */
    private static function companies(User $u): array
    {
        return array_values(array_unique([...Keepers::readers($u), ...array_map('strval', array_keys(SourceQuality::companies($u)))]));
    }

    /** @return array<string, mixed> */
    private static function told(Connected $one): array
    {
        return ['source' => $one->name, 'provider' => $one->provider, 'area' => Said::of('area', $one->area), 'state' => $one->said(), 'why' => $one->why === null ? null : Said::why($one->why), 'next' => $one->next === null ? null : Said::of('next', $one->next),
            'complete_until' => $one->until?->setTimezone(BusinessDate::tz())->format('Y-m-d H:i'), 'missing' => implode('، ', array_map(static fn (string $what, int $n): string => Said::of('missing', $what) . ': ' . $n, array_keys($one->missing), $one->missing)) ?: null, 'right_ends_on' => $one->rightEndsAt?->toDateString()];
    }

    /** أجزاءُ أودو المفعَّلةُ التي يقرؤها، بمفاتيحها @return array<string, array<string, mixed>> */
    private static function odoo(User $u, string $company): array
    {
        $rows = [];
        foreach (isset(SourceQuality::companies($u)[$company]) ? SourceQuality::rows($u, $company) : [] as $one) {
            if ($one['on']) $rows[$one['key']] = ['source' => 'أودو: ' . $one['label'], 'provider' => 'Odoo', 'area' => null, 'state' => $one['state'], 'why' => $one['gaps'] === [] ? null : implode(' ', $one['gaps']), 'next' => null,
                'complete_until' => $one['through']?->setTimezone(BusinessDate::tz())->format('Y-m-d H:i'), 'missing' => null, 'right_ends_on' => null];
        }

        return $rows;
    }
}
