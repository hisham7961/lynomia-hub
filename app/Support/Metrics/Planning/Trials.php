<?php

namespace App\Support\Metrics\Planning;

use App\Models\PlanningTrial;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** تجاربُ «ماذا لو» المحفوظة: لصاحبها وحدَه، ومقابضُها لا ناتجُها، فتُحسب على أرقام اليوم كلَّ مرّة */
final class Trials
{
    public const MOST = 20;

    /** @return list<array{id: string, name: string, levers: array<string, mixed>, says: list<string>}> */
    public static function of(User $u, string $companyId, string $currency): array
    {
        $out = [];
        foreach (PlanningTrial::query()->where('user_id', $u->id)->where('company_id', $companyId)->orderBy('name')->orderBy('id')->get() as $t) {
            try {
                $x = Levers::from((array) $t->levers);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $out[] = ['id' => (string) $t->id, 'name' => (string) $t->name, 'levers' => $x->toArray(), 'says' => $x->inWords($currency)];
        }

        return $out;
    }

    /** الاسمُ نفسُه يستبدل ما قبله */
    public static function save(User $u, string $companyId, string $name, Levers $x): PlanningTrial
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) throw ValidationException::withMessages(['name' => 'سمِّ التجربةَ، بثمانين حرفاً على الأكثر']);
        if ($x->isZero()) throw ValidationException::withMessages(['name' => 'لا مقبضَ تحرّك، فلا تجربةَ تُحفظ']);

        return DB::transaction(function () use ($u, $companyId, $name, $x) {
            User::query()->whereKey($u->id)->lockForUpdate()->first(['id']);
            $mine = PlanningTrial::query()->where('user_id', $u->id)->where('company_id', $companyId);
            $had = (clone $mine)->where('name', $name)->orderBy('id')->first();
            if ($had === null && $mine->count() >= self::MOST) throw ValidationException::withMessages(['name' => 'لك ' . self::MOST . ' تجربةً محفوظة. احذف واحدةً ثم احفظ.']);
            $row = $had ?? new PlanningTrial(['user_id' => $u->id, 'company_id' => $companyId, 'name' => $name]);
            $row->fill(['levers' => $x->toArray()])->save();

            return $row;
        });
    }

    public static function delete(User $u, string $companyId, string $id): bool
    {
        return PlanningTrial::query()->where('user_id', $u->id)->where('company_id', $companyId)->whereKey($id)->delete() > 0;
    }
}
