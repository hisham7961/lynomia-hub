<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Insights\Strategy\SectionAccess;

/**
 * أدواتُ أقسام الاستراتيجية: شركةٌ واحدةٌ يقرأ السائلُ القسمَ فيها، والجوابُ من قارئ الشاشة نفسِه. ويُحفظ مع الجواب ما
 * كان يراه من الوحدات التي قُرئت، فلا يبقى لمن حُجب عنه اليومَ شيءٌ منها.
 */
abstract class SectionTool implements AskTool
{
    /** كما في `SectionAccess` */
    protected const SECTION = '';

    /** لأيِّ سؤالٍ تُستعمل */
    protected const ABOUT = '';

    /** كيف يُقرأ ما تعيده */
    protected const NOTE = '';

    /** @param array<string, mixed> $args */
    abstract protected function read(User $u, CompanyPick $c, array $args): AskToolResult;

    /** وسائطُ غيرُ الشركة @return array<string, array<string, mixed>> */
    protected function args(): array
    {
        return [];
    }

    public function modules(): array
    {
        return [SectionAccess::module(static::SECTION)];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (SectionAccess::companyIds(static::SECTION, $u) === []) return null;

        return ['description' => static::ABOUT, 'properties' => $this->args() + ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(SectionAccess::companyIds(static::SECTION, $u), $args['company'] ?? '');

        return $c->ask ?? $this->read($u, $c, $args);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));
        if ($ids === [] || array_diff($ids, SectionAccess::companyIds(static::SECTION, $u)) !== []) return false;
        $then = (array) ($seen['fields'] ?? []);
        $now = $then === [] ? [] : AskTools::catalog($u);
        foreach ($then as $module => $fields) if (array_diff((array) $fields, $now[$module]['fields'] ?? []) !== []) return false;

        return true;
    }

    /**
     * الجوابُ بسقف صفوفه. وما بقي يُقال عددُه
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<MeasuredValue>  $measured
     * @param  list<string>  $refs  سجلاتٌ في الصفوف `module:id`
     * @param  list<string>  $also  وحداتٌ قُرئت غيرُ وحدة القسم: تُحفظ حقولُها التي يراها، ولو كان لها سجلٌّ في `$refs`
     * @param  list<?string>  $say  ما يُقال عن هذا الجواب بعينه: آخراً، فإن طالت الملاحظةُ قُصّ منه لا من تعليماتها
     * @param  array<string, mixed>  $seen  ما يفحصه `stillVisible` في أداةٍ بعينها
     */
    protected static function told(User $u, CompanyPick $c, array $rows, array $measured, array $refs, array $also, array $say, array $seen = []): AskToolResult
    {
        $shown = array_slice($rows, 0, AskPolicy::MAX_ROWS_PER_TOOL);
        $more = count($rows) - count($shown);
        $note = array_filter(['الشركة: ' . $c->name . '.', $more > 0 ? "وبقي {$more} غيرَ معروض: قل إن القائمةَ جزءٌ." : null, static::NOTE, ...$say]);
        $catalog = $also === [] ? [] : AskTools::catalog($u);

        return AskToolResult::ok($shown, $measured, array_values(array_unique($refs)), implode(' ', $note), $more > 0,
            $seen + ['companies' => [$c->id], 'fields' => array_map(fn (string $m) => $catalog[$m]['fields'] ?? [], array_combine($also, $also))]);
    }

    /** عددٌ حيٌّ من شاشة القسم */
    protected static function count(string $label, int $n, string $link, string $means): MeasuredValue
    {
        return new MeasuredValue($label, (string) $n, 'count', null, $link, $means, null, today()->toDateString());
    }
}
