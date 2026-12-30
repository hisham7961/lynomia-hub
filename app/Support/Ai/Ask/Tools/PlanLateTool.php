<?php

namespace App\Support\Ai\Ask\Tools;

use App\Support\Insights\Strategy\PlanStanding;

/** **«ما الذي تأخر في الخطة؟»** — ما فات موعدُه أو تأخر أو توقف، ومعه السببُ المكتوبُ في آخر مراجعة */
final class PlanLateTool extends PlanStandingTool
{
    public function key(): string
    {
        return 'hub_plan_late';
    }

    protected function about(): string
    {
        return 'ما تأخر أو فات موعدُه أو توقف في خطة الشركة الاستراتيجية، ومن المسؤول، والسببُ المكتوبُ في آخر مراجعة. **استعملها لسؤال «ما الذي تأخر؟» عن الخطة أو الأهداف أو المبادرات.**';
    }

    protected function pick(array $lines): array
    {
        return array_values(array_filter($lines, fn ($l) => in_array($l['state'], PlanStanding::LATE, true)));
    }
}
