<?php

namespace App\Support\Fabric\Keep;

use App\Models\Fabric\FabricKeepRule;
use App\Support\Fabric\Contracts\SaysHowLongToKeep;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;

/**
 * **كم يبقى عند الشركة ما قاله مصدر.** لا يذهب شيءٌ قبل أن يختار صاحبُ الحقِّ مدّتَه، وقاعدةٌ أخرى أطولُ منها تسري مكانها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Keep/Retention.php
 */
final class Retention
{
    public const LEAST_DAYS = 30;

    /** @param iterable<SaysHowLongToKeep> $others */
    public function __construct(private readonly iterable $others = []) {}

    /** @return list<Limit> كم يبقى كلُّ نوعٍ عند هذه الشركة */
    public function limits(string $company): array
    {
        // قراءةٌ واحدةٌ للأنواع كلِّها
        $rules = [];
        foreach (FabricKeepRule::query()->with('setBy')->where('company_id', $company)->get()->sortBy('version') as $rule) $rules[$rule->dataset] = $rule;

        return array_values(array_map(fn (Dataset $set): Limit => $this->of($company, $set->key, $rules[$set->key] ?? null), Datasets::all()));
    }

    public function limit(string $company, string $dataset): Limit
    {
        return $this->of($company, $dataset, $this->rule($company, $dataset));
    }

    /** أوّلُ يومٍ ما زال يُحفظ، أو null حيث يُحفظ كلُّ شيء. وما قبله لا يدخل ثانيةً أيضاً */
    public function keptFrom(string $company, string $dataset): ?string
    {
        if (Datasets::get($dataset)->isStanding()) return null;
        $days = $this->limit($company, $dataset)->days;

        return $days === null ? null : CarbonImmutable::parse(BusinessDate::today())->subDays($days)->toDateString();
    }

    private function of(string $company, string $dataset, ?FabricKeepRule $rule): Limit
    {
        if ($rule?->days === null) return new Limit($dataset, version: $rule?->version, setBy: $rule?->setBy?->name, setAt: $rule?->set_at);

        [$days, $whose] = [$rule->days, 'company'];
        foreach ($this->others as $other) {
            $its = $other->days($company, $dataset);
            if ($its !== null && $its > $days) [$days, $whose] = [$its, $other->whose()];
        }

        return new Limit($dataset, $days, $whose, $rule->days, $rule->version, $rule->setBy?->name, $rule->set_at);
    }

    private function rule(string $company, string $dataset): ?FabricKeepRule
    {
        return FabricKeepRule::query()->where('company_id', $company)->where('dataset', $dataset)->latest('version')->first();
    }
}
