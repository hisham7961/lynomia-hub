<?php

namespace App\Console\Commands;

use App\Support\Ops\Health;
use App\Support\Research\Rules\Manners;
use App\Support\Research\Statistics\OfficialNumbers;
use Illuminate\Console\Command;

/** إحصاءاتٌ رسميةٌ طلبها الناسُ لبلاد أسواقهم (C-053) */
class HubOfficialNumbers extends Command
{
    protected $signature = 'hub:official-numbers';

    protected $description = 'يقرأ الإحصاءاتِ الرسميةَ المطلوبةَ لبلاد الأسواق، ويعيد قراءتَها كلَّ شهر';

    public function handle(): int
    {
        if (! OfficialNumbers::ready()) return self::SUCCESS;
        $t0 = microtime(true);
        $r = OfficialNumbers::run();
        $said = "قُرئ {$r['read']}، وتعذّر {$r['failed']}" . ($r['held'] === null ? '' : '. توقّفنا: ' . Manners::OURS[$r['held']]);
        Health::beat('official-numbers', (int) round((microtime(true) - $t0) * 1000), 'ok', $said);
        $this->line($said);

        return self::SUCCESS;
    }
}
