<?php

namespace App\Console\Commands;

use App\Support\Ai\Governance\AiBills;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** كلفةُ نداءاتٍ لم تصل مع أجوبتها، من سجلِّ إنفاق البوّابة (`AiBills`). ولا اتّصالَ إن لم ينتظرها نداء */
class HubAiBills extends Command
{
    protected $signature = 'hub:ai-bills';
    protected $description = 'يقرأ من سجلِّ البوّابة كلفةَ نداءات الذكاء التي لم تصل مع أجوبتها، ويعدّل الفرق';

    public function handle(): int
    {
        if (! Schema::hasColumn('ai_usage_events', 'call_id')) return self::SUCCESS;

        $r = AiBills::collect();
        $this->info("نداءاتٌ تنتظر كلفتَها: {$r['waiting']}، ووصلت كلفةُ {$r['billed']}");
        // بوّابةٌ بلا سجلِّ إنفاقٍ إعدادٌ لا عطل: التقديرُ باقٍ، والشاشةُ تقول كم نداءً ينتظر
        if ($r['why'] !== null) $this->warn($r['why']);

        return self::SUCCESS;
    }
}
