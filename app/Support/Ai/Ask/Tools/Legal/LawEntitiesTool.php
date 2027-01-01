<?php

namespace App\Support\Ai\Ask\Tools\Legal;

use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\Tools\AskTool;
use App\Support\Ai\Ask\Tools\AskToolResult;
use App\Support\Law\Countries;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Gaps;

/** ما ينقص ملفَّ الكيان، كما في صفحته (`Gaps`). والملاكُ والمديرون والحساباتُ ورأسُ المال لا تُقرأ هنا، ولو لمن يراها على الشاشة */
final class LawEntitiesTool implements AskTool
{
    public const KEY = 'hub_law_entities';

    public function key(): string
    {
        return self::KEY;
    }

    public function modules(): array
    {
        return ['companies'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (EntityScope::denied($u) !== null) return null;

        return ['description' => 'ملفُّ الكيان القانوني: حالُه، وما ينقص ملفَّه أو يحتاج مراجعة، بنداً بنداً. **استعملها لسؤال «ماذا ينقص ملفَّ الكيان».** بلا `entity` تعيد الكيانات.',
            'properties' => ['entity' => ['type' => 'string', 'description' => 'اسمُ الكيان أو معرّفُه إن تعدّدت']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $pick = EntityPick::of($u, $args['entity'] ?? '');
        $e = $pick->entity;
        if ($e === null) return $pick->ask ?? AskToolResult::unavailable('لا كيانَ يُقرأ');
        // العامُّ وحدَه: الخاصُّ مقيدٌ فلا يخرج إلى مزوّد
        $gaps = Gaps::of($u, $e, FactBook::on($e, today()->toDateString(), false), FactBook::proposed($e, false), false, null);
        $rows = array_map(fn (array $g) => ['item' => $g['label'], 'state' => Gaps::STATES[$g['state']], 'why' => $g['why']], array_slice($gaps, 0, AskPolicy::MAX_ROWS_PER_TOOL));
        $hidden = EntityScope::hidden($u);
        $is = array_filter([$e->kind === 'planned' ? LegalEntity::KINDS['planned'] : LegalEntity::STATUSES[$e->status], in_array('country', $hidden, true) ? null : Countries::name($e->country), in_array('form', $hidden, true) ? null : $e->form]);

        return AskToolResult::ok($rows, [], [], 'الكيان: ' . EntityScope::name($u, $e) . ' (' . implode('، ', $is) . '). «لا نعرف» تعني لم يُكتب، لا «ليس له». وهذا ما يُنتظر من ملفٍّ مكتوب، لا ما يلزم قانوناً: لا تقل إنّه مخالف. '
            . 'ولم يُقرأ الملاكُ والمستفيدون والمديرون ورأسُ المال والحسابات، ولا الرخص: قل إنّها في صفحة الكيان، ولا تقل إنّها كاملةٌ ولا ناقصة.', count($gaps) > count($rows), ['entities' => [(string) $e->id], 'companies' => EntityPick::companies($u, $e)]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        return EntityScope::denied($u) === null && EntityPick::stillReads($u, $seen);
    }
}
