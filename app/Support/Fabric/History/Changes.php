<?php

namespace App\Support\Fabric\History;

use App\Models\User;
use App\Support\Fabric\Contracts\Reference;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Intake\Reads;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * كيف سار حقلٌ على ما قاله مصدرُه من حالات: ما كان السعرُ أو الميزانيةُ أو الحالةُ في يوم.
 *
 * الحالاتُ بترتيب المصدر لا بترتيب مجيئها، فالأقدمُ المتأخّرُ يأخذ مكانَه بينها. ومن اثنتين للحظةٍ واحدةٍ تُعدّ الأخيرة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/History/Changes.php
 */
final class Changes
{
    /** أيّامُ المدّة بتوقيت الشركة. ومن لا يقرأ المجالَ أو الشركةَ لا يعرف شيئاً */
    public static function of(Reference $thing, string $field, Span $days, ?User $reader): Course
    {
        return self::in($thing, $field, $days, FactScope::companies(Datasets::get($thing->kind)->area, $reader));
    }

    /** للعمل المجدول بلا مستخدم. ناتجُه لا يُعرض على أحدٍ إلا بعد `FactScope::denied`/`companies` على قارئه */
    public static function forCompany(Reference $thing, string $field, Span $days, string $company): Course
    {
        return self::in($thing, $field, $days, FactScope::isOn($company) ? [$company] : []);
    }

    /** @param list<string> $companies */
    private static function in(Reference $thing, string $field, Span $days, array $companies): Course
    {
        $set = Datasets::get($thing->kind);
        $source = $thing->source();
        if ($source === null || ! isset($set->fields[$field]) || in_array($field, $set->withheld(), true)) throw new InvalidArgumentException("لا يُقال من هنا كيف سار {$field} في {$thing->kind}");

        $zone = BusinessDate::tz();
        [$from, $until] = [CarbonImmutable::parse($days->from->toDateString(), $zone), CarbonImmutable::parse($days->to->toDateString(), $zone)->addDay()];
        $states = DB::table('fabric_records')->whereIn('company_id', $companies)->where('connect_source_id', $source)->where('dataset', $set->key)->where('key', $thing->key)
            ->where('seen_at', '<', $until->utc()->format(Reads::MOMENT))->orderBy('seen_at')->orderBy('revision')->get(['id', 'revision', 'seen_at', 'is_gone', 'body'])->all();
        [$start, $steps] = [null, []];
        foreach ($states as $nth => $state) {
            // اثنتان للحظةٍ واحدة: لم يُصدَّق إلا ما جاء بعد
            if (isset($states[$nth + 1]) && $states[$nth + 1]->seen_at === $state->seen_at) continue;
            $step = new Step(CarbonImmutable::parse($state->seen_at, 'UTC'), json_decode($state->body, true)[$field] ?? null, (bool) $state->is_gone, (int) $state->id, (int) $state->revision);
            if ($step->at->lessThan($from)) {
                $start = $start !== null && self::isSame($start, $step) ? $start : $step;

                continue;
            }
            $last = $steps === [] ? $start : $steps[count($steps) - 1];
            if ($last === null || ! self::isSame($last, $step)) $steps[] = $step;
        }

        return new Course($start, $steps, $states === [] ? null : CarbonImmutable::parse($states[0]->seen_at, 'UTC'));
    }

    private static function isSame(Step $one, Step $other): bool
    {
        return $one->isGone === $other->isGone && $one->value === $other->value;
    }
}
