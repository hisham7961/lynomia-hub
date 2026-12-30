<?php

namespace Tests\Concerns;

use App\Support\Connect\Contracts\NamesAPerson;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use Carbon\CarbonImmutable;

/** بديلٌ لباب الحقائق حتى يُدمج: يردّ الحقلَ المجهولَ والناقصَ، ويعدّ ما أُدخل لكلِّ شركة */
final class StandInForTheFacts implements NamesAPerson, TakesFactsIn
{
    /** @var array<string, array<string, true>> بـ`الشركة|المصدر|النوع` ثم المفتاح */
    public array $held = [];

    public function digest(string $company, string $kind, string $value): ?string
    {
        $plain = mb_strtolower(trim($value));
        if ($plain === '' || preg_match('/^[\s\-0]*$/', $plain) === 1) return null;
        $letter = $kind === 'email' || str_contains($plain, '@') ? 'e' : (['phone' => 't', 'account' => 'a', 'number' => 'n'][$kind] ?? 'n');

        return $letter.hash_hmac('sha256', "{$letter}|{$plain}", $company);
    }

    public function take(SourceScope $source, string $dataset, iterable $rows, Taking $how): Taken
    {
        $set = Datasets::get($dataset);
        $its = &$this->held["{$source->company}|{$source->source}|{$dataset}"];
        $its ??= [];
        [$seen, $fresh, $same, $gone, $refused] = [0, 0, 0, 0, []];

        foreach ($rows as $row) {
            $seen++;
            if ($row->isGone) {
                $gone += isset($its[$row->key]) ? 1 : 0;
                unset($its[$row->key]);

                continue;
            }
            $why = self::wrong($set, $row->values, $row->children);
            if ($why !== null) {
                $refused[] = ['key' => $row->key, 'why' => $why[0], 'field' => $why[1]];

                continue;
            }
            isset($its[$row->key]) ? $same++ : $fresh++;
            $its[$row->key] = true;
        }

        return new Taken($seen, fresh: $fresh, same: $same, gone: $gone, refused: $refused);
    }

    public function missing(SourceScope $source, string $dataset, Span $whole, array $there, Taking $how, ?CarbonImmutable $began = null): Taken
    {
        return new Taken(0);
    }

    public function bringBack(SourceScope $source, string $dataset, array $states, Taking $how): Taken
    {
        return new Taken(0);
    }

    /** @return array{0: string, 1: ?string}|null */
    private static function wrong(Dataset $set, array $values, array $children): ?array
    {
        foreach (array_keys($values) as $name) if (! isset($set->fields[$name])) return ['unknown_field', (string) $name];
        foreach ($set->fields as $name => $field) if ($field->isRequired && ! isset($values[$name])) return ['missing', $name];
        foreach ($children as $part => $rows) {
            if (! isset($set->children[$part])) return ['unknown_part', (string) $part];
            foreach ($rows as $row) {
                if (! isset($row['key'])) return ['missing', "{$part}.key"];
                $wrong = self::wrong($set->children[$part], array_diff_key($row, ['key' => 1]), []);
                if ($wrong !== null) return [$wrong[0], "{$part}.{$wrong[1]}"];
            }
        }

        return null;
    }
}
