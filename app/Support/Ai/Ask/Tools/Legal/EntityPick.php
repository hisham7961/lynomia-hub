<?php

namespace App\Support\Ai\Ask\Tools\Legal;

use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\Tools\AskToolResult;
use App\Support\Law\EntityScope;

/** أيُّ كيانٍ يسأل عنه؟ واحدٌ يصله يُقرأ، وأكثرُ منه أو اسمٌ لا يعرفه يعود بأسماء ما يصله وحدَه */
final readonly class EntityPick
{
    private function __construct(public ?LegalEntity $entity, public ?AskToolResult $ask)
    {
    }

    public static function of(User $u, mixed $asked): self
    {
        $all = EntityScope::query($u)->orderBy('id')->get();
        $asked = mb_strtolower(trim(hub_str($asked)));
        $of = $asked === '' ? $all : $all->filter(fn (LegalEntity $e) => $asked === mb_strtolower((string) $e->id) || $asked === mb_strtolower(EntityScope::name($u, $e)))->values();
        if ($of->count() === 1) return new self($of->get(0), null);
        $some = $all->take(AskPolicy::MAX_ROWS_PER_TOOL);
        $rows = [];
        foreach ($some as $e) $rows[] = ['entity' => EntityScope::name($u, $e), 'entity_id' => (string) $e->id];
        $why = $all->isEmpty() ? 'لا كيانَ قانونيّاً يظهر لهذا القارئ. قل ذلك، ولا تقل إنّ الشركة بلا كيان.'
            : ($asked === '' ? 'للقارئ أكثرُ من كيان' : 'لا كيانَ واحداً بهذا الاسم فيما يصله') . '. أعِد النداءَ بـ`entity` من القائمة، أو اسأله أيَّها يريد.';

        return new self(null, AskToolResult::ok($rows, [], [], $why, $all->count() > $some->count(), ['entities' => array_column($rows, 'entity_id')]));
    }

    /** @param array<string, mixed> $seen */
    public static function stillReads(User $u, array $seen): bool
    {
        $ids = array_values(array_unique(array_map('strval', (array) ($seen['entities'] ?? []))));

        return $ids === [] || EntityScope::query($u)->whereIn('id', $ids)->count() === count($ids);
    }

    /** شركاتُه التي يقرؤها السائل: يُحجب بها الجوابُ المحفوظُ عمّن يعمل على شركةٍ أخرى @return list<string> */
    public static function companies(User $u, LegalEntity $e): array
    {
        return EntityScope::companies($u, $e)['rows']->map(fn ($c) => (string) $c->id)->values()->all();
    }
}
