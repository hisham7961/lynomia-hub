<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * GitHub يسمّي كلَّ طلب دمجٍ مسألةً أيضاً، ويقول في ثلاثة مواضعَ ما صار إليه. ولأيِّ مستودعٍ هو لا تقوله إلا العناوينُ
 * فيه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/GitHub.php
 */
final class GitHub implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $isChange = is_array($told['pull_request'] ?? null);
        $told['@kind'] = $isChange ? 'change' : 'issue';
        $told['@state'] = match (true) {
            $isChange && ($told['pull_request']['merged_at'] ?? null) !== null => 'merged',
            ($told['state'] ?? null) === 'closed' && in_array($told['state_reason'] ?? null, ['not_planned', 'duplicate'], true) => $told['state_reason'],
            default => $told['state'] ?? null,
        };

        if (is_string($told['url'] ?? null) && preg_match('~/repos/[^/]+/([^/?]+)(?:/|$)~D', $told['url'], $name) === 1) {
            $told['@project'] = rawurldecode($name[1]);
        }

        return [$told];
    }
}
