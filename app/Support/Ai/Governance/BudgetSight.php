<?php

namespace App\Support\Ai\Governance;

use App\Models\AiBudget;
use App\Models\User;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Drafts;
use App\Support\Ai\Workforce\Offices;
use App\Support\Insights\Strategy\PlanPage;

/**
 * **من يرى سقفَ إنفاق؟** بابٌ واحدٌ لكلِّ نطاق: القائمةُ والإضافةُ والتعطيلُ والحذفُ تسأله، ونطاقٌ لا يعرفه لا يُرى.
 * السقفُ يقول كم صُرف: فما يجمع شركاتٍ عدّة (كلُّ الذكاء، ودورٌ، وغرض) لمن يرى الشركاتِ كلَّها وحدَه، وما هو لسجلٍّ لمن يرى ذلك السجلّ.
 */
final class BudgetSight
{
    /** @param iterable<AiBudget> $all @return array<string, true> بمعرّف ما يراه منها */
    public static function among(User $u, iterable $all): array
    {
        $out = [];
        foreach (collect($all)->groupBy(static fn (AiBudget $b) => (string) $b->scope_type) as $type => $rows) {
            $seen = self::things($u, (string) $type, array_values($rows->map(static fn (AiBudget $b) => (string) $b->scope_id)->unique()->all()));
            foreach ($rows as $b) if ($seen === null || isset($seen[(string) $b->scope_id])) $out[(string) $b->id] = true;
        }

        return $out;
    }

    public static function sees(User $u, AiBudget $b): bool
    {
        return isset(self::among($u, [$b])[(string) $b->id]);
    }

    /** أله أن يضع سقفاً على هذا؟ */
    public static function reaches(User $u, string $type, string $id): bool
    {
        $seen = self::things($u, $type, [$id]);

        return $seen === null || isset($seen[$id]);
    }

    /** ما يراه من هذه المعرّفات، وnull = كلُّها @param list<string> $ids @return array<string, true>|null */
    private static function things(User $u, string $type, array $ids): ?array
    {
        $mine = hub_company_ids($u);

        return match ($type) {
            // سقفُ مهمّةٍ يقول إنها بيد موظفٍ رقميّ: فلمن يرى مسؤولَها
            'order' => Board::hides($u, null) ? [] : array_fill_keys(array_map(strval(...), array_keys(Drafts::tasks($u, $ids))), true),
            'office' => array_fill_keys(Offices::visible($u)->pluck('id')->map(strval(...))->all(), true),
            'research' => array_fill_keys(PlanPage::plans($u)->pluck('id')->map(strval(...))->all(), true),
            'company' => $mine === null ? null : array_fill_keys(array_map(strval(...), $mine), true),
            'user' => $mine === null ? null : self::people($u, $ids, array_map(strval(...), $mine)),
            'global', 'role', 'purpose' => $mine === null ? null : [],
            default => [],
        };
    }

    /** نفسُه، ومن شركاتُه كلُّها من شركاته @param list<string> $ids @param array<int, string> $mine @return array<string, true> */
    private static function people(User $u, array $ids, array $mine): array
    {
        $out = [];
        foreach (User::query()->with('role')->tap(static fn ($q) => $q->whereIn('id', $ids))->oldest('id')->get() as $p) {
            $his = hub_company_ids($p);
            if ((string) $p->id === (string) $u->id || (is_array($his) && $his !== [] && array_diff(array_map(strval(...), $his), $mine) === [])) $out[(string) $p->id] = true;
        }

        return $out;
    }
}
