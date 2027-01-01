<?php

namespace App\Console\Commands;

use App\Support\Law\Sources\SourceWatch;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Command;

/** ما حان موعدُه من صفحات النصوص الرسمية المتابَعة. لا يقرأ شيئاً حتى تُفعَّل القواعدُ لشركةٍ ويطلب إنسانٌ متابعةَ صفحة. */
class HubLawSources extends Command
{
    protected $signature = 'hub:law-sources';

    protected $description = 'يقرأ صفحاتِ النصوص الرسمية المتابَعة، ويقول ما تغيّر وأيُّ القواعد تحتاج نظراً';

    public function handle(): int
    {
        if (! SchemaCache::hasTable('law_source_watches')) return self::SUCCESS;
        $t0 = microtime(true);
        $r = SourceWatch::run();
        $said = "قُرئت {$r['looked']}، تغيّرت {$r['changed']}، تعذّرت {$r['missed']}" . ($r['broken'] ? "، وتعذّر حفظُ {$r['broken']}" : '');
        Health::beat('law-sources', (int) round((microtime(true) - $t0) * 1000), $r['broken'] ? 'fail' : 'ok', $r['broken'] ? $said : null);
        $this->line($said);

        return $r['broken'] ? self::FAILURE : self::SUCCESS;
    }
}
