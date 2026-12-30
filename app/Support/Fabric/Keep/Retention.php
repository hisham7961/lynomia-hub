<?php

namespace App\Support\Fabric\Keep;

use App\Models\Company;
use App\Models\Fabric\FabricKeepRule;
use App\Models\User;
use App\Support\Fabric\Contracts\SaysHowLongToKeep;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Words;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **كم يبقى عند الشركة ما قاله مصدر.** لا يذهب شيءٌ قبل أن يختار صاحبُ الحقِّ مدّتَه، وقاعدةٌ أخرى أطولُ منها تسري مكانها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Keep/Retention.php
 */
final class Retention
{
    public const LEAST_DAYS = 30;

    public const AUDIT_ACTION = 'اختيار مدة حفظ حقائق';

    /** @param iterable<SaysHowLongToKeep> $others */
    public function __construct(private readonly iterable $others = []) {}

    /** للمالك وحده، بسببٍ مكتوب. كلُّ اختيارٍ نسخةٌ، والسابقةُ تبقى @param ?int $days null = يبقى بلا نهايةٍ من جديد */
    public function choose(string $company, string $dataset, ?int $days, string $why, User $by): FabricKeepRule
    {
        abort_unless((bool) $by->role?->is_owner, 403);
        abort_unless(isset(Datasets::all()[$dataset]) && Company::query()->whereKey($company)->exists(), 404);
        abort_if($days !== null && $days < self::LEAST_DAYS, 422, 'أقلُّ مدّةٍ ' . self::LEAST_DAYS . ' يوماً');
        abort_if(trim($why) === '', 422, 'السببُ مطلوب');

        return DB::transaction(function () use ($company, $dataset, $days, $why, $by): FabricKeepRule {
            // اثنان يختاران معاً: الثاني نسخةٌ بعد الأوّل
            Company::query()->whereKey($company)->lockForUpdate()->value('id');
            $before = $this->rule($company, $dataset);
            $rule = FabricKeepRule::query()->create(['company_id' => $company, 'dataset' => $dataset, 'version' => ($before->version ?? 0) + 1, 'days' => $days, 'why' => mb_substr(trim($why), 0, 300), 'set_by' => $by->id, 'set_at' => now()]);
            hub_audit(self::AUDIT_ACTION, 'companies', $company, Words::dataset($dataset), ['before' => ['days' => $before?->days], 'after' => ['dataset' => $dataset, 'days' => $days, 'why' => $rule->why, 'version' => $rule->version]]);

            return $rule;
        }, 3);
    }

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
