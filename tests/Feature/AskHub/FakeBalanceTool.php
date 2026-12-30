<?php

namespace Tests\Feature\AskHub;

use App\Models\User;
use App\Support\Ai\Ask\Tools\AskTool;
use App\Support\Ai\Ask\Tools\AskToolResult;
use App\Support\Ai\Ask\Tools\MeasuredValue;

/** أداةٌ مسجَّلةٌ وهميّة: رصيدُ شركةٍ من مستنداتِها — تحترم شركاتِ القارئ */
final class FakeBalanceTool implements AskTool
{
    public int $ran = 0;

    /** كم مرّةً سُئلت أهي متاحةٌ لصاحب السؤال */
    public int $asked = 0;

    public bool $offered = true;

    public function key(): string { return 'hub_test_balance'; }

    /** @var list<string> */
    public array $needs = ['fin', 'companies'];

    public function modules(): array { return $this->needs; }

    public function schema(User $u, array $catalog): ?array
    {
        $this->asked++;

        return $this->offered ? ['description' => 'رصيدٌ للاختبار', 'properties' => [
            'company' => ['type' => 'string'], 'mode' => ['type' => 'string', 'enum' => ['net', 'gross']], 'top' => ['type' => 'integer'],
        ], 'required' => ['company']] : null;
    }

    public function check(array $args): ?string { return ($args['top'] ?? 1) > 5 ? 'خمسةٌ على الأكثر' : null; }

    public function run(User $u, array $args): AskToolResult
    {
        $this->ran++;
        if (! $this->mine($u, $args['company'])) return AskToolResult::unavailable('شركةٌ غيرُ متاحةٍ لك');

        return AskToolResult::ok([['label' => 'فرعُ السالمية', 'amount' => '40.500']], [
            new MeasuredValue('الرصيد', '1234.500', 'currency', 'KWD', 'المستندات', 'مجموعُ الإجماليّ', ['from' => '2026-12-01', 'to' => '2026-12-29'], '2026-12-29'),
        ], [], 'الرصيدُ من المستنداتِ المعتمدة وحدَها.', false, ['company' => $args['company']]);
    }

    public function stillVisible(User $u, array $seen): bool { return $this->mine($u, (string) ($seen['company'] ?? '')); }

    private function mine(User $u, string $id): bool
    {
        $ids = hub_company_ids($u);

        return $ids === null || in_array($id, array_map('strval', $ids), true);
    }
}
