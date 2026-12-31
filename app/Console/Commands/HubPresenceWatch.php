<?php

namespace App\Console\Commands;

use App\Support\Insights\Strategy\Presence\PresenceWatch;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Command;

/** ما قاله فحصُ المواقع: أيُّها توقّف وأيُّها عاد. لا يطلب صفحة، ويعمل بعد `hub:uptime-check` بدقائق. */
class HubPresenceWatch extends Command
{
    protected $signature = 'hub:presence-watch';

    protected $description = 'ينبّه حين يتوقّف موقعٌ من مواقع الشركة أو تقترب نهايةُ شهادته، ويُغلق ما عاد';

    public function handle(): int
    {
        if (! SchemaCache::hasTable('presence_checks')) return self::SUCCESS;   // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: لا عملَ بعد
        $t0 = microtime(true);
        $r = PresenceWatch::run();
        $said = "مواقعُ مراقَبة {$r['sites']}، جديدٌ {$r['opened']}، انتهى {$r['closed']}";
        Health::beat('presence-watch', (int) round((microtime(true) - $t0) * 1000), $r['broken'] ? 'fail' : 'ok', $r['broken'] ? "تعذّر حفظُ {$r['broken']} من المواقع" : $said);
        $this->line($said . ($r['broken'] ? "، وتعذّر حفظُ {$r['broken']}" : ''));

        return $r['broken'] ? self::FAILURE : self::SUCCESS;
    }
}
