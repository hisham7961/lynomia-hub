<?php

namespace App\Console\Commands;

use App\Support\Ai\Governance\AiLedger;
use Illuminate\Console\Command;

/** الإفراجُ عن حجوزاتِ ميزانيّةِ الذكاء التي مات مسارُها — كلَّ خمسِ دقائق لا مرّةً في اليوم */
class HubAiHolds extends Command
{
    protected $signature = 'hub:ai-holds';
    protected $description = 'يُفرج عن حجوزاتِ ميزانيّةِ الذكاء العالقة فوق مهلتها (ai.reservation_ttl_min)';

    public function handle(): int
    {
        $n = \Illuminate\Support\Facades\Schema::hasTable('ai_usage_events') ? AiLedger::expireStale() : 0;
        $this->info("أُفرج عن {$n} حجزاً");

        return self::SUCCESS;
    }
}
