<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Finance\Closing\Closings;

/** **«حتى متى أُقفلت الدفاتر؟»** — آخرُ يومٍ مقفلٍ لكلِّ شركة، وطلبٌ ينتظر. لا يطلب ولا يعتمد */
final class ClosedPeriodsTool implements AskTool
{
    public function key(): string
    {
        return 'hub_closed_periods';
    }

    public function modules(): array
    {
        return ['entries', 'fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        return Closings::companies($u) === [] ? null : ['description' => 'حتى أيِّ يومٍ أُقفلت دفاترُ كلِّ شركة، ومن وقّع، وهل طلبُ إقفالٍ ينتظر. القيدُ والمستندُ المؤرَّخان في فترةٍ مقفلةٍ يُرفضان.', 'properties' => []];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $all = Closings::companies($u);
        if ($all === []) return AskToolResult::unavailable('لا شركةَ مفعَّلٌ إقفالُ فتراتها ضمن ما يراه هذا القارئ');
        $rows = [];
        foreach ($all as $id => $name) {
            $s = Closings::state($u, (string) $id);
            $last = collect($s['history'])->where('state', 'closed')->firstWhere('through', $s['through']);   // من وقّع هذا اليومَ بعينه، لا إقفالاً أقدمَ منه
            $rows[] = ['company' => $name, 'closed_through' => $s['through'], 'asked_by' => $last['asked_by'] ?? null, 'approved_by' => $last['decided_by'] ?? null, 'waiting_through' => $s['waiting']['through'] ?? null, 'in_hub' => route('closing.index', ['company' => (string) $id], false)];
        }

        return AskToolResult::ok($rows, [], [], '`closed_through` فارغٌ يعني لا فترةَ مقفلة. الإقفالُ وإعادةُ الفتح بيد إنسانين في صفحته، فلا تقل إنّك أقفلت.', false, ['companies' => array_map('strval', array_keys($all))]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        return $ids !== [] && array_diff($ids, array_map('strval', array_keys(Closings::companies($u)))) === [];
    }
}
