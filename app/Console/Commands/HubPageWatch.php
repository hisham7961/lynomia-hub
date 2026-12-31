<?php

namespace App\Console\Commands;

use App\Support\Insights\Strategy\Market\PageWatch;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Command;

/** ما حان موعدُه من الصفحات المراقَبة، كلَّ ساعة. وصفحةٌ لا تُقرأ لا توقف غيرَها. */
class HubPageWatch extends Command
{
    protected $signature = 'hub:page-watch';

    protected $description = 'يقرأ الصفحاتِ العامةَ التي كتب الناسُ عناوينَها، ويُخبر بما تغيّر فيها';

    public function handle(): int
    {
        if (! SchemaCache::hasTable('watched_pages')) return self::SUCCESS;   // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: لا عملَ بعد
        $t0 = microtime(true);
        $r = PageWatch::run();
        $said = "قُرئت {$r['looked']}، تغيّرت {$r['changed']}، تعذّرت {$r['missed']}";
        Health::beat('page-watch', (int) round((microtime(true) - $t0) * 1000), $r['broken'] ? 'fail' : 'ok', $r['broken'] ? "تعذّر حفظُ {$r['broken']} من الصفحات" : $said);
        $this->line($said . ($r['broken'] ? "، وتعذّر حفظُ {$r['broken']}" : ''));

        return $r['broken'] ? self::FAILURE : self::SUCCESS;
    }
}
