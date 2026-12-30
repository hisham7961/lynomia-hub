<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * LiteLLM تقول عن يومٍ نماذجَها كلَّها دفعةً، كلٌّ باسمه. وأيُّ مفتاحٍ وأيُّ شخصٍ يقفان هناك أيضاً ويُتركان مكانَهما.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/LiteLlm.php
 */
final readonly class LiteLlm implements ShapesARow
{
    private Counted $use;

    public function __construct()
    {
        $this->use = new Counted([
            'prompt_tokens' => [['prompt_tokens'], 'tokens'], 'cache_read_tokens' => [['cache_read_input_tokens'], 'tokens'], 'cache_write_tokens' => [['cache_creation_input_tokens'], 'tokens'],
            'tokens_out' => [['completion_tokens'], 'tokens'], 'calls' => [['api_requests'], 'requests'], 'failed_calls' => [['failed_requests'], 'requests'],
        ], ['name'], ['name']);
    }

    public function shape(string $dataset, array $told): array
    {
        $rows = [];

        foreach ((array) ($told['breakdown']['models'] ?? []) as $name => $model) {
            $one = ['date' => $told['date'] ?? null, 'name' => (string) $name, 'model' => Charge::code((string) $name)] + (array) ($model['metrics'] ?? []);
            $rows = [...$rows, ...$this->use->shape($dataset, $one)];
        }

        return $rows;
    }
}
