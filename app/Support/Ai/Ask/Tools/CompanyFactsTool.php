<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\Company;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\FactKey;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\Facts\FactSource;
use Illuminate\Support\Collection;

/**
 * **«أين كان عنوانُنا المسجَّل في 2024؟»** (E-031) — حقائقُ الشركة وكيانِها كما كانت في ذلك اليوم، وكلٌّ بمصدرها.
 *
 * الخاصُّ (الملاكُ والمديرون والحسابُ البنكيّ والحدود) لا يُحمَّل هنا لأحد: يُقرأ في صفحته، ولا يُرسَل إلى نموذج.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Tools/Definitions/StrategyProfileTool.php
 */
final class CompanyFactsTool implements AskTool
{
    public function key(): string
    {
        return 'hub_company_facts';
    }

    public function modules(): array
    {
        return ['companies'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (EntityScope::companyIds($u) === []) return null;

        return ['description' => 'ما نعرفه عن الشركة نفسِها في يومٍ بعينه: اسمُها القانونيُّ وأرقامُها وعنوانُها المسجَّل وفروعُها وأنشطتُها وعددُ موظفيها، وكيف تربح وأسواقُها وعملاؤها وما لا تعمله. كلُّ حقيقةٍ بمدّتها ومصدرها. '
            . '**استعملها لكلِّ سؤالٍ عن الشركة نفسِها: من هي، وأين، وماذا تعمل، ومتى تغيّر ذلك.** ولا تقرأ الملاكَ والمديرين والحساباتِ البنكية.',
            'properties' => ['day' => ['type' => 'string', 'description' => 'YYYY-MM-DD — يومٌ مضى تُقرأ الحالُ كما كانت فيه؛ وبلا يومٍ فاليوم'], 'company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة']]];
    }

    public function check(array $args): ?string
    {
        if (! isset($args['day'])) return null;
        if (! FactShape::isDay($args['day'])) return '`day` يومٌ بصورة YYYY-MM-DD';

        return $args['day'] > today()->toDateString() ? 'الحقائقُ تُقرأ ليومٍ مضى أو لليوم' : null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(EntityScope::companyIds($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $day = $args['day'] ?? today()->toDateString();
        $company = Company::query()->find($c->id);
        if ($company === null) return AskToolResult::unavailable('لا شركةَ بهذا الاسم في نطاقك');
        $e = EntityScope::forCompany($u, $c->id);
        $hidden = EntityScope::hidden($u);

        $rows = $refs = [];
        $then = $e === null ? null : EntityDesk::on($e, $day);
        if ($then !== null) foreach (EntityDesk::SAYS as $f => $label) {
            $v = in_array($f, ['formed_on', 'dissolved_on'], true) ? $then->$f?->toDateString() : $then->$f;
            if (filled($v) && ! in_array($f, $hidden, true)) $rows[] = ['about' => $label, 'said' => EntityDesk::say($f, (string) $v), 'more' => null, 'from' => null, 'to' => null, 'source' => 'ملفُّ الكيان'];
        }
        $link = $e === null ? route('law.company', $c->id) : route('law.entity', ['id' => $e->id] + ($day === today()->toDateString() ? [] : ['on' => $day]));
        foreach (array_filter([$e, $company]) as $of) {
            $facts = FactBook::on($of, $day, false);
            array_push($rows, ...self::told($u, $facts, $refs));
        }
        $n = count($rows);
        $shown = array_slice($rows, 0, AskPolicy::MAX_ROWS_PER_TOOL);

        return AskToolResult::ok($shown, [new MeasuredValue('حقائقُ مكتوبةٌ لذلك اليوم', (string) $n, 'count', null, $link, 'ما كان قائماً في ' . $day . ' ممّا كُتب', null, $day)], array_values(array_unique($refs)),
            implode(' ', array_filter(["الشركة: {$c->name}. اليوم: {$day}.", count($shown) < $n ? 'وبقي ' . ($n - count($shown)) . ' غيرَ معروض: قل إن القائمةَ جزءٌ.' : null, $n === 0 ? 'لم يُكتب عنها شيءٌ لذلك اليوم.' : null, $e === null ? 'لا كيانَ قانونيّاً مربوطاً بها يصله حسابُه.' : null,
                'اذكر اليومَ ومصدرَ كلِّ حقيقة. و`source` فارغٌ يعني أن كاتبَها لم يذكر مصدراً: قل ذلك. وما ليس هنا لم يُكتب، ولا يعني أنه ليس لها. والملاكُ والمديرون والحساباتُ البنكية في صفحة الكيان لمن له أن يقرأها، ولا تُقال هنا.'])),
            count($shown) < $n, ['companies' => [$c->id], 'entity' => $e === null ? null : (string) $e->id, 'hidden' => $hidden]);
    }

    /** @param Collection<int, \App\Models\LegalEntityFact> $facts @param list<string> $refs @return list<array<string, mixed>> */
    private static function told(User $u, Collection $facts, array &$refs): array
    {
        $from = FactSource::said($u, $facts);
        $out = [];
        foreach ($facts as $f) {
            if (! $f->isReadable() || $f->fact_key === FactKey::WAS) continue;
            $s = $from[(string) $f->id];
            $more = FactShape::details($f->fact_key, $f->said());
            if ($s['label'] !== null) $refs[] = "{$f->source_module}:{$f->source_id}";
            $out[] = ['about' => FactKey::label($f->fact_key), 'said' => FactShape::headline($f->fact_key, $f->said()), 'more' => implode('، ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($more), $more)) ?: null, 'from' => $f->from(), 'to' => $f->to(),
                'source' => implode('، ', array_filter([$s['label'], $s['note'], $s['hidden'] ? 'مصدرٌ لا يظهر لحسابه' : null])) ?: null];
        }

        return $out;
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));
        if ($ids === [] || array_diff($ids, EntityScope::companyIds($u)) !== []) return false;
        // عمودٌ حُجب بعد أن قُرئ
        if (isset($seen['hidden']) && array_diff(EntityScope::hidden($u), (array) $seen['hidden']) !== []) return false;
        $e = $seen['entity'] ?? null;

        return $e === null || (string) EntityScope::forCompany($u, $ids[0])?->id === (string) $e;
    }
}
