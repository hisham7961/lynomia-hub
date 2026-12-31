<?php

namespace App\Console\Commands;

use App\Support\Ai\Benchmark\Runs;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Command;

/** دفعةٌ من قياسِ النماذج (C-054). بلا جولةٍ بدأها المالكُ لا يفعل شيئاً */
class HubAiBenchmark extends Command
{
    protected $signature = 'hub:ai-benchmark {--seconds=' . Runs::SECONDS . ' : أقصى ما يبدأ فيه سؤالاً جديداً}';

    protected $description = 'يسأل النماذجَ المقيسةَ الدفعةَ التالية من أسئلةِ القياس، ضمن ميزانيّتِه';

    public function handle(): int
    {
        if (! SchemaCache::hasTable('ai_benchmark_runs')) return self::SUCCESS;
        $this->line('سُئل: ' . Runs::tick(max(1, min(600, (int) $this->option('seconds')))));

        return self::SUCCESS;
    }
}
