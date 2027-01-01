<?php

namespace App\Console\Commands;

use App\Support\Ai\Voice\VoiceLeftovers;
use Illuminate\Console\Command;

/** تسجيلاتٌ ماتت عمليّتُها قبل أن تمحوها (C-027) */
class HubVoiceSweep extends Command
{
    protected $signature = 'hub:voice-sweep';

    protected $description = 'يمحو من مجلّد الرفع المؤقّت تسجيلاتٍ صوتيةً تركها طلبٌ انقطع قبل أن يقرأها';

    public function handle(): int
    {
        $this->line('مُحي ' . VoiceLeftovers::sweep());

        return self::SUCCESS;
    }
}
