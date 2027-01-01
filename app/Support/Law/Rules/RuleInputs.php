<?php

namespace App\Support\Law\Rules;

use App\Models\LawRuleVersion;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\FactKey;
use App\Support\Law\Facts\Ownership;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Rules/{RuleInputs,EntityAttribute}.php
 *
 * ما تستطيع القاعدةُ أن تسأل عنه: هويّةُ الكيان، وحقائقُه المؤرَّخة، وما يُكتب ساعةَ التقييم (`asked.N`) ولا يُحفظ.
 * والمحسوبُ من سجلات النظام (إيرادُ سنة) يُضاف هنا مصدراً ثالثاً يوم يُبنى، فلا يُعلَن قبلَه.
 *
 * @phpstan-type Input array{label: string, type: string, many: bool, unit?: ?string, choices?: array<string, string>, from?: string, field?: string, private?: bool}
 */
final class RuleInputs
{
    /** ما يُسأل عنه ساعةَ التقييم */
    public const ASKED = 'asked.';

    public const MAX_ASKED = 4;

    /** الاسمُ ⇒ [المصدر، الحقل، النوع، قائمة، العنوان]. والمصدرُ `entity` أو مفتاحُ حقيقة */
    private const ALL = [
        'entity.kind' => ['entity', 'kind', 'choice', false, 'نوع الكيان'], 'entity.status' => ['entity', 'status', 'choice', false, 'حال الكيان'], 'entity.form' => ['entity', 'form', 'text', false, 'الشكل القانوني'],
        'entity.place' => ['entity', 'place', 'text', false, 'الإمارة أو المنطقة'], 'entity.formed_on' => ['entity', 'formed_on', 'date', false, 'يوم التأسيس'], 'entity.currency' => ['entity', 'currency', 'currency', false, 'عملة الكيان'],
        'capital.issued' => ['share_capital', 'amount', 'amount', false, 'رأس المال المصدَر'], 'capital.paid' => ['share_capital', 'paid_up', 'amount', false, 'رأس المال المدفوع'],
        'employees' => ['employee_count', 'count', 'whole', false, 'عدد الموظفين'], 'year.month' => ['fiscal_year', 'month', 'whole', false, 'شهر بداية السنة المالية'],
        'address.country' => ['registered_address', 'country', 'country', false, 'دولة العنوان المسجَّل'],
        'owners.share' => ['shareholder', 'percentage', 'percent', true, 'حصص الملاك'], 'owners.country' => ['shareholder', 'country', 'country', true, 'دول الملاك'],
        'beneficial.country' => ['beneficial_owner', 'nationality', 'country', true, 'جنسيات المستفيدين النهائيين'], 'directors.country' => ['director', 'nationality', 'country', true, 'جنسيات المديرين'],
        'branches.country' => ['branch', 'country', 'country', true, 'دول الفروع'], 'licensed.code' => ['licensed_activity', 'code', 'text', true, 'رموز الأنشطة المرخَّصة'], 'licensed.label' => ['licensed_activity', 'label', 'text', true, 'الأنشطة المرخَّصة'],
        'actual.code' => ['actual_activity', 'code', 'text', true, 'رموز الأنشطة الفعلية'], 'accounts.country' => ['bank_account', 'country', 'country', true, 'دول الحسابات البنكية'],
    ];

    /** @param array<string, array{label: string, type: string, unit?: ?string}>|null $asked @return array<string, Input> */
    public static function all(?array $asked = null): array
    {
        $out = [];
        foreach (self::ALL as $k => [$from, $field, $type, $many, $label]) {
            $out[$k] = ['label' => $label, 'type' => $type, 'many' => $many, 'from' => $from, 'field' => $field, 'private' => $from !== 'entity' && FactKey::isPrivate($from)]
                + ($type === 'choice' ? ['choices' => $field === 'kind' ? LegalEntity::KINDS : LegalEntity::STATUSES] : []);
        }
        foreach ((array) $asked as $k => $x) if (str_starts_with((string) $k, self::ASKED)) $out[$k] = ['label' => $x['label'], 'type' => $x['type'], 'many' => false, 'unit' => $x['unit'] ?? null, 'from' => 'asked'];

        return $out;
    }

    /** @return array<string, Input> ما تسأل عنه هذه النسخة */
    public static function of(LawRuleVersion $v): array
    {
        return array_intersect_key(self::all($v->inputs), array_flip(RuleGrammar::reads($v->expression)));
    }

    /** أتقوم على بيانٍ خاصّ؟ فحكمُها، ومنه أنّها «تنطبق»، يقول ذلك البيان */
    public static function restsOnPrivate(LawRuleVersion $v): bool
    {
        return array_filter(self::of($v), fn (array $in) => $in['private'] ?? false) !== [];
    }

    /**
     * ما يعرفه الملفُّ في يومٍ عمّا يسأل، لهذا القارئ. يُقرأ مرّةً للقواعد كلِّها
     *
     * @param  ?array{then: LegalEntity, private: bool, facts: Collection<int, LegalEntityFact>, hidden: list<string>}  $kept  ما قُرئ لكياناتٍ كثيرةٍ معاً (`Simulation`)
     * @return \Closure(LawRuleVersion, array<string, string>): array<string, Held>
     */
    public static function reader(User $u, LegalEntity $e, string $day, ?array $kept = null): \Closure
    {
        $then = $kept['then'] ?? EntityDesk::on($e, $day);
        $private = $kept['private'] ?? EntityScope::seesPrivate($u, $e);
        $facts = ($kept['facts'] ?? FactBook::on($e, $day, $private))->groupBy('fact_key');
        $hidden = $kept['hidden'] ?? EntityScope::hidden($u);

        return function (LawRuleVersion $v, array $asked) use ($then, $private, $facts, $hidden): array {
            $out = [];
            foreach (self::of($v) as $k => $in) {
                $from = $in['from'] ?? '';
                $field = $in['field'] ?? '';
                $out[$k] = match (true) {
                    $from === 'asked' => ($asked[$k] ?? '') === '' ? Held::unclear('لم يُكتب جوابُه') : Held::one($asked[$k], $in['unit'] ?? null, ['said']),
                    $from === 'entity' => in_array($field, $hidden, true) ? Held::hidden() : self::ofEntity($then, $field),
                    ($in['private'] ?? false) && ! $private => Held::hidden(),
                    default => self::ofFacts($facts, $from, $field, $in),
                };
            }

            return $out;
        };
    }

    private static function ofEntity(LegalEntity $e, string $field): Held
    {
        $x = EntityDesk::said($e)[$field];

        return $x === null || $x === '' ? Held::missing('ليس مكتوباً في الملف') : Held::one($x, null, ['file']);
    }

    /** @param Collection<string, Collection<int, LegalEntityFact>> $facts @param Input $in */
    private static function ofFacts(Collection $facts, string $key, string $field, array $in): Held
    {
        $rows = $facts->get($key, collect());
        $none = $facts->only(FactKey::NONE)->flatten(1)->first(fn (LegalEntityFact $f) => ($f->said()['what'] ?? '') === $key && ($f->said()['where'] ?? '') === '');
        if ($rows->contains(fn (LegalEntityFact $f) => ! $f->isReadable())) return Held::unclear('في الملف قيمةٌ لا تُقرأ');
        $grades = $rows->pluck('provenance')->unique()->sort()->values()->all();
        if ($in['many']) {
            // لا تُغلق القائمةُ إلا بما يغلقها: قولُ «ليس له»، أو حصصٌ تمّت مئة
            $closed = $rows->isEmpty() ? $none !== null : $key === 'shareholder' && Ownership::of($rows->values())['state'] === 'complete';

            return Held::set($rows->map(fn (LegalEntityFact $f) => $f->said()[$field] ?? null)->values()->all(), $closed, $rows->isEmpty() && $none !== null ? [$none->provenance] : $grades);
        }
        if ($rows->isEmpty()) return $none !== null && $in['type'] === 'whole' ? Held::one('0', null, [$none->provenance]) : Held::missing('ليس مكتوباً في الملف');
        if ($rows->count() > 1) return Held::unclear('في الملف أكثرُ من قيمةٍ له، والقاعدةُ تسأل عن واحدة');
        $said = $rows->get(0)?->said() ?? [];

        return isset($said[$field]) ? Held::one($said[$field], $in['type'] === 'amount' ? $said['currency'] ?? null : null, $grades) : Held::missing('ليس مكتوباً في الملف');
    }
}
