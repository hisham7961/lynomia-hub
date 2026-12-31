<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\Fabric\ReconciliationCase;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Desk;
use App\Support\Fabric\Reconcile\CaseDesk;
use App\Support\Money\Money;

/**
 * **«ما الذي لا يتفق بين المتجر وأودو والدفع والبنك؟»** — حالاتُ شاشة «مراجعة المصادر» (`CaseDesk`)، وكم سؤالَ ربطٍ ينتظر.
 * كلُّ نوعٍ لمن يرى طرفيه، وما كتبه البنكُ في بيانه لا يُعطى نموذجاً. والقرارُ لشخصٍ على الشاشة.
 */
final class SourceCasesTool implements AskTool
{
    private const NOTE = '`difference` هو `expected` ناقص `observed`. وفراغُ `observed` يعني لم يُعرف منه شيءٌ بعد: لا تقل إنه صفرٌ ولا إنه لم يقع. '
        . 'والسببُ هو ما في `why` وحدَه؛ لا تستنتج خطأَ شخصٍ ولا نقصَ مال. ولا تجمع الفروق. ولا يُربط شيءٌ ولا يُقبل فرقٌ إلا بقرار شخصٍ على الشاشة: لا تقل إنك فعلته.';

    public function __construct(private readonly CaseDesk $cases) {}

    public function key(): string
    {
        return 'hub_source_cases';
    }

    public function modules(): array
    {
        return ['fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (FactScope::companies('selling', $u) === []) return null;
        $says = static fn (array $of): string => implode(' · ', array_map(static fn (string $key, string $label): string => "{$key}: {$label}", array_keys($of), $of));

        return [
            'description' => 'ما لا يتّفق بين مصدرين عن المال نفسِه: طلبُ متجرٍ وأمرُه في أودو، أو ما دُفع عنه، أو تحويلُ بوّابة الدفع وما قيّده البنك. وكم سؤالَ ربطٍ ينتظر جواباً. '
                . '**استعملها لكلِّ سؤالٍ عن فروق المتجر وأودو والدفع والبنك أو عن طلبٍ لم يصل أودو.** بلا `show` تعيد ما ينتظر قراراً، الأكبرُ فرقاً أوّلاً.',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => array_keys(ReconciliationCase::KINDS), 'description' => $says(ReconciliationCase::KINDS)],
                'show' => ['type' => 'string', 'enum' => array_keys(CaseDesk::SHOWS), 'description' => $says(CaseDesk::SHOWS)],
                'company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'],
            ],
        ];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(FactScope::companies('selling', $u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        [$kinds, $asked, $counts] = [CaseDesk::kinds($u, $c->id), Desk::counts($u, $c->id), CaseDesk::counts($u, $c->id)];
        $kind = $args['kind'] ?? null;
        if ($kind !== null && ! in_array($kind, $kinds, true)) return AskToolResult::unavailable('لا يرى هذا القارئُ طرفي «' . ReconciliationCase::KINDS[$kind] . '» معاً في هذه الشركة');
        $show = $args['show'] ?? 'waiting';
        $its = $this->cases->list($u, $c->id, $kind, $show, 1, AskPolicy::MAX_ROWS_PER_TOOL);
        $amount = static fn (?string $of, string $currency): ?string => $of === null ? null : Money::of($of, $currency)->rounded()->toString();
        $rows = array_map(static fn (array $one): array => [
            // مرجعُ حركة البنك من بيانه: لا يُعطى نموذجاً
            'about' => $one['about'] === 'movements' ? 'حركةُ بنكٍ يوم ' . $one['day'] : $one['title'], 'source' => $one['source'], 'compared' => $one['kind_label'], 'day' => $one['day'],
            'expected_is' => $one['sides'][0], 'expected' => $amount($one['expected'], $one['currency']), 'observed_is' => $one['sides'][1], 'observed' => $amount($one['observed'], $one['currency']),
            'difference' => $amount($one['difference'], $one['currency']), 'currency' => $one['currency'], 'state' => $one['state_label'], 'why' => $one['reason_label'], 'limits' => $one['limits'] === [] ? null : implode('، ', $one['limits']), 'expected_by' => $one['due_on'],
        ], $its['rows']);

        $link = static fn (array $x): string => route('sourcereview.index', ['company' => $c->id] + $x);
        $count = static fn (string $label, int $n, string $means, array $x): MeasuredValue => new MeasuredValue($label, (string) $n, 'count', null, $link($x), $means, null, null);
        $measured = [
            $count('حالاتٌ تنتظر قراراً', $counts['waiting'], 'فرقٌ لا يفسّره شيءٌ معروف، حتى يتّفق الطرفان أو يقبله شخص', ['tab' => 'cases', 'show' => 'waiting']),
            $count('حالاتٌ لا يمكن الحكمُ فيها بعد', $counts['unsure'], 'ينقص أحدَ الطرفين ما يُحكم به', ['tab' => 'cases', 'show' => 'unsure']),
            $count('حالاتٌ مفسَّرة', $counts['explained'], 'فرقٌ يُعرف ما يفسّره: رسومٌ أو مُعادٌ أو ما هو في الطريق', ['tab' => 'cases', 'show' => 'explained']),
            $count('أسئلةُ ربطٍ تنتظر جواباً', array_sum($asked), 'ما قد يكون شيئاً واحداً عند مصدرين، ولا يدخل رقماً حتى يُجاب', ['tab' => 'questions']),
        ];
        $unseen = array_diff_key(ReconciliationCase::KINDS, array_flip($kinds));
        $more = $its['all'] - count($rows);
        $note = implode(' ', array_filter(['الشركة: ' . $c->name . '.', 'المعروض: ' . CaseDesk::SHOWS[$show] . '.', $rows === [] ? 'لا حالةَ فيه الآن.' : null,
            $unseen === [] ? null : 'لا يرى هذا القارئُ طرفي: ' . implode('، ', $unseen) . '. فالجوابُ بلا هذه: قل ذلك.', $more > 0 ? "وبقي {$more} غيرَ معروض: قل إن القائمةَ جزءٌ." : null, self::NOTE]));

        return AskToolResult::ok($rows, $measured, [], $note, $more > 0, ['companies' => [$c->id], 'kinds' => $kinds, 'asked' => array_keys($asked)]);
    }

    /** ومن حُجب عنه نوعٌ كان في الجواب لا يفتحه: عددُ الحالات منه */
    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));
        if ($ids === [] || array_diff($ids, FactScope::companies('selling', $u)) !== []) return false;
        foreach ($ids as $id) if (array_diff((array) ($seen['kinds'] ?? []), CaseDesk::kinds($u, $id)) !== [] || array_diff((array) ($seen['asked'] ?? []), Desk::kinds($u, $id)) !== []) return false;

        return true;
    }
}
