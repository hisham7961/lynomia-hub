<?php

namespace App\Support\Fabric\Identity;

use Illuminate\Support\Facades\DB;

/** ما رُبط به كلُّ مفتاح: الشيءُ الذي يقوم عليه، وكلُّ ما يقوم على ذلك الشيء. السؤالُ الذي لم يُجَب عنه ليس منه */
final class Bound
{
    /**
     * @param  list<string>  $refs  `الأصل|المفتاح`
     * @return array{0: array<string, int>, 1: array<int, list<string>>} المفتاحُ ⇒ شيئُه، والشيءُ ⇒ مفاتيحُه كلُّها بترتيب دخولها
     */
    public static function to(string $company, string $kind, array $refs): array
    {
        $by = $of = $on = [];
        foreach (array_unique($refs) as $ref) {
            [$origin, $key] = Said::parts($ref);
            $by[$origin][] = $key;
        }
        foreach ($by as $origin => $keys) foreach (array_chunk($keys, 500) as $some) {
            $rows = DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->where('origin', $origin)->whereIn('live_key', $some)->get(['live_key', 'fabric_entity_id']);
            foreach ($rows as $row) $of["{$origin}|{$row->live_key}"] = (int) $row->fabric_entity_id;
        }
        foreach (array_chunk(array_values(array_unique($of)), 500) as $some) {
            $rows = DB::table('fabric_entity_links')->where('company_id', $company)->whereIn('fabric_entity_id', $some)->whereNotNull('live_key')->orderBy('id')->get(['fabric_entity_id', 'origin', 'live_key']);
            foreach ($rows as $row) $on[(int) $row->fabric_entity_id][] = "{$row->origin}|{$row->live_key}";
        }

        return [$of, $on];
    }

    /**
     * كم سؤالاً ينتظر عن كلٍّ منها.
     *
     * @param  list<string>  $refs
     * @return array<string, int>
     */
    public static function asked(string $company, string $kind, array $refs): array
    {
        [$of] = self::to($company, $kind, $refs);
        $things = $by = $asked = [];
        foreach ($of as $ref => $thing) $things[$thing][] = $ref;
        foreach (array_unique($refs) as $ref) {
            [$origin, $key] = Said::parts($ref);
            $by[$origin][] = $key;
        }
        $open = static fn () => DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->where('state', 'proposed')->whereNull('valid_to');
        foreach ($by as $origin => $keys) foreach (array_chunk($keys, 500) as $some) {
            foreach ($open()->where('origin', $origin)->whereIn('key', $some)->get(['key']) as $row) $asked["{$origin}|{$row->key}"] = ($asked["{$origin}|{$row->key}"] ?? 0) + 1;
        }
        foreach (array_chunk(array_keys($things), 500) as $some) {
            foreach ($open()->whereIn('fabric_entity_id', $some)->get(['fabric_entity_id']) as $row) foreach ($things[(int) $row->fabric_entity_id] as $ref) $asked[$ref] = ($asked[$ref] ?? 0) + 1;
        }

        return $asked;
    }
}
