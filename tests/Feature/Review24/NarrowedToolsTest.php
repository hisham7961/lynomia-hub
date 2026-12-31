<?php

namespace Tests\Feature\Review24;

use App\Support\Ai\Ask\Specialists\AskSpecialists;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NarrowedToolsTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function asked(): array
    {
        return ['راكدُ المخزون' => ['ما الذي لا يباع', 'hub_stock_cover'], 'أقساطُ العقود' => ['أقساط العقود المتأخرة', 'hub_books_debts']];
    }

    #[DataProvider('asked')]
    public function test_سؤالٌ_يفقد_الأداةَ_التي_تجيبه(string $q, string $tool): void
    {
        $this->assertNotContains($tool, AskSpecialists::for($q)['without'], $q);
    }
}
