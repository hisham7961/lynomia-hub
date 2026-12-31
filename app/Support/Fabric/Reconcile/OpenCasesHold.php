<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Contracts\HoldsFacts;
use App\Support\Fabric\Identity\Bound;
use App\Support\Fabric\Identity\Plain;
use App\Support\Fabric\Identity\Said;
use App\Support\Fabric\Identity\Transfers;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * **ما تقوم عليه حالةٌ لم تُغلق يبقى بطرفيه.** لو ذهب الطلبُ سُوّيت حالتُه وحدَها، ولو ذهبت دفعتُه وبقي هو صارت «لم يُدفع».
 *
 * يُقرأ من الجداول نفسِها لا من `FactScope`: مدّةُ الحفظ تسري والقدرةُ مطفأة، والحالةُ كذلك. ويأخذ كلَّ ما قد يكون من
 * الطرفين لا ما أُخذ به وحدَه.
 */
final class OpenCasesHold implements HoldsFacts
{
    private const AT_ONCE = 500;

    /** رقمُ طلبٍ عند غير متجره: لا يُؤخذ إلا قريباً من أيّامه (`Payments`) */
    private const DAYS_BEFORE = 10;

    private const DAYS_AFTER = 120;

    /** @var array<string, array<string, true>> بالنوع: `المصدر|المفتاح` */
    private array $held = [];

    private ?string $of = null;

    public function why(): string
    {
        return 'open_case';
    }

    public function among(string $company, string $dataset, array $facts): array
    {
        if ($facts === [] || ! in_array($dataset, ['orders', 'charges', 'refunds', 'disputes', 'payouts', 'movements'], true)) return [];
        // مرّةً لكلِّ شركة: الشرائحُ كثيرةٌ والحالاتُ هي هي
        if ($this->of !== $company) [$this->held, $this->of] = [$this->of($company), $company];

        return array_values(array_map(static fn (array $one): int => $one['id'], array_filter($facts, fn (array $one): bool => isset($this->held[$dataset]["{$one['source']}|{$one['key']}"]))));
    }

    /** @return array<string, array<string, true>> */
    private function of(string $company): array
    {
        $held = array_fill_keys(['orders', 'charges', 'refunds', 'disputes', 'payouts', 'movements'], []);
        $orders = $payouts = $days = [];
        foreach (DB::table('reconciliation_cases')->where('company_id', $company)->whereIn('state', ReconciliationCase::LIVE)->orderBy('id')->select(['id', 'about', 'connect_source_id', 'about_key'])->lazyById(self::AT_ONCE) as $case) {
            $key = (string) $case->about_key;
            if ($case->about === 'movements') $held['movements']["{$case->connect_source_id}|{$key}"] = true;
            elseif ($case->about === 'payouts') $payouts["source:{$case->connect_source_id}|" . Transfers::PAYOUT . $key] = true;
            elseif (str_starts_with($key, ReconciliationCase::OF_A_DAY)) $days[$case->connect_source_id][] = substr($key, strlen(ReconciliationCase::OF_A_DAY));
            else $orders["source:{$case->connect_source_id}|{$key}"] = true;
        }
        foreach ($days as $source => $its) foreach (array_chunk(array_values(array_unique($its)), self::AT_ONCE) as $some) {
            foreach (DB::table('fabric_orders')->where('company_id', $company)->where('connect_source_id', $source)->whereIn('on_day', $some)->pluck('key') as $key) $orders["source:{$source}|{$key}"] = true;
        }
        $this->orders($company, array_map(strval(...), array_keys($orders)), $held);
        $this->payouts($company, array_map(strval(...), array_keys($payouts)), $held);

        return $held;
    }

    /** @param list<string> $refs @param array<string, array<string, true>> $held */
    private function orders(string $company, array $refs, array &$held): void
    {
        foreach (array_chunk($refs, self::AT_ONCE) as $some) {
            [, $on] = Bound::to($company, 'order', $some);
            $rows = $this->rows($company, 'orders', self::bySource(array_unique([...$some, ...array_merge([], ...array_values($on))])), ['number', 'refs', 'on_day']);
            $keys = $numbers = $named = [];
            foreach ($rows as $row) {
                $held['orders']["{$row->connect_source_id}|{$row->key}"] = true;
                $keys["{$row->connect_source_id}|{$row->key}"] = (string) $row->key;
                if (($number = Plain::number($row->number)) !== null) $numbers[$number][] = substr((string) $row->on_day, 0, 10);
                $payment = ((array) json_decode((string) ($row->refs ?? '[]'), true))['payment'] ?? null;
                if (is_scalar($payment)) $named[] = (string) $payment;
            }
            $spelled = $numbers === [] ? [] : array_merge(...array_map(static fn (string|int $one): array => Plain::spellings((string) $one), array_keys($numbers)));
            $charges = [];
            foreach (['order_key' => [...array_values($keys), ...$spelled], 'order_number' => $spelled, 'key' => $named] as $field => $words) foreach (array_chunk(array_values(array_unique($words)), self::AT_ONCE) as $many) {
                foreach (DB::table('fabric_charges')->where('company_id', $company)->whereIn($field, $many)->get(['connect_source_id', 'key', 'order_key', 'order_number', 'on_day']) as $row) {
                    $isIts = $field === 'key' || isset($keys["{$row->connect_source_id}|{$row->order_key}"]);
                    if ($isIts || self::isNear($numbers[(string) Plain::number($row->order_number ?? $row->order_key)] ?? [], substr((string) $row->on_day, 0, 10))) $charges["{$row->connect_source_id}|{$row->key}"] = (string) $row->key;
                }
            }
            $held['charges'] += array_fill_keys(array_keys($charges), true);
            $this->beside($company, $charges, $keys, $held);
        }
    }

    /** ما رُدّ عن هذه الدفعات أو الطلبات أو نوزع عليه @param array<string, string> $charges @param array<string, string> $orders @param array<string, array<string, true>> $held */
    private function beside(string $company, array $charges, array $orders, array &$held): void
    {
        foreach (['refunds', 'disputes'] as $set) foreach (['charge_key' => $charges, 'order_key' => $set === 'refunds' ? $orders : []] as $field => $of) foreach (array_chunk(array_values(array_unique($of)), self::AT_ONCE) as $some) {
            foreach (DB::table("fabric_{$set}")->where('company_id', $company)->whereIn($field, $some)->get(['connect_source_id', 'key', "{$field} as named"]) as $row) if (isset($of["{$row->connect_source_id}|{$row->named}"])) $held[$set]["{$row->connect_source_id}|{$row->key}"] = true;
        }
    }

    /** التحويلُ وما فيه وحركتُه @param list<string> $refs @param array<string, array<string, true>> $held */
    private function payouts(string $company, array $refs, array &$held): void
    {
        foreach (array_chunk($refs, self::AT_ONCE) as $some) {
            [, $on] = Bound::to($company, 'transfer', $some);
            $payouts = $bank = [];
            foreach (array_unique([...$some, ...array_merge([], ...array_values($on))]) as $ref) {
                [$origin, $key] = Said::parts($ref);
                [$set, $its] = Transfers::factOf($key);
                if ($set === 'payouts') $payouts[(string) Said::sourceOf($origin)][] = $its;
                else $bank[(string) Said::sourceOf($origin)][] = $its;
            }
            foreach ($bank as $source => $keys) {
                foreach ($keys as $key) $held['movements']["{$source}|{$key}"] = true;
                // وما عكس منها حركةً: بلاها تبدو قائمة
                foreach (array_chunk($keys, self::AT_ONCE) as $many) foreach (DB::table('fabric_movements')->where('company_id', $company)->where('connect_source_id', $source)->whereIn('reverses_key', $many)->pluck('key') as $key) $held['movements']["{$source}|{$key}"] = true;
            }
            $rows = $this->rows($company, 'payouts', $payouts, []);
            foreach ($rows as $row) $held['payouts']["{$row->connect_source_id}|{$row->key}"] = true;
            foreach (['charge' => 'charges', 'refund' => 'refunds', 'dispute' => 'disputes'] as $kind => $set) {
                foreach (array_chunk(array_map(static fn (stdClass $one): int => (int) $one->id, $rows), self::AT_ONCE) as $ids) {
                    foreach (DB::table('fabric_payout_items')->where('company_id', $company)->whereIn('parent_id', $ids)->where('kind', $kind)->whereNotNull('for_key')->get(['connect_source_id', 'for_key']) as $row) $held[$set]["{$row->connect_source_id}|{$row->for_key}"] = true;
                }
            }
            foreach ($payouts as $source => $keys) foreach (array_chunk($keys, self::AT_ONCE) as $many) {
                foreach (DB::table('fabric_charges')->where('company_id', $company)->where('connect_source_id', $source)->whereIn('payout_key', $many)->pluck('key') as $key) $held['charges']["{$source}|{$key}"] = true;
            }
        }
    }

    /** @param array<string, list<string>> $by @param list<string> $also @return list<stdClass> */
    private function rows(string $company, string $set, array $by, array $also): array
    {
        $rows = [];
        foreach ($by as $source => $keys) foreach (array_chunk($keys, self::AT_ONCE) as $some) array_push($rows, ...DB::table("fabric_{$set}")->where('company_id', $company)->where('connect_source_id', $source)->tap(static fn (Builder $q) => $q->whereIn('key', $some)->orderBy('id'))->get(['id', 'connect_source_id', 'key', ...$also])->all());

        return $rows;
    }

    /** @param array<string> $refs @return array<string, list<string>> ممّا في مصدرٍ لا في أودو */
    private static function bySource(array $refs): array
    {
        $by = [];
        foreach ($refs as $ref) {
            [$origin, $key] = Said::parts($ref);
            if (($source = Said::sourceOf($origin)) !== null) $by[$source][] = $key;
        }

        return $by;
    }

    /** @param list<string> $days */
    private static function isNear(array $days, string $on): bool
    {
        foreach ($days as $day) {
            $after = (int) round((strtotime("{$on} UTC") - strtotime("{$day} UTC")) / 86400);
            if ($after >= -self::DAYS_BEFORE && $after <= self::DAYS_AFTER) return true;
        }

        return false;
    }
}
