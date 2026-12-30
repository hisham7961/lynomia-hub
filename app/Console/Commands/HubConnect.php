<?php

namespace App\Console\Commands;

use App\Support\Connect\Runs\Shift;
use App\Support\Connect\Shown\Alerts;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** كلَّ دقيقة: يُعمل بما وصل من رسائل المزوّدين، ويُطلب ما حان من مصادر الشركات ويُحمل شريحةً شريحة. وما انقطع يُستأنف من مؤشّره. وكلَّ عشرٍ يُنبَّه عمّا يلزمه شخص */
class HubConnect extends Command
{
    protected $signature = 'hub:connect {--seconds='.Shift::SECONDS.' : أقصى ما تبدأ فيه شريحةٌ جديدة}';

    protected $description = 'يقرأ مصادرَ الشركات من مزوّديها، للقراءة فقط، حيث فُعّلت القدرةُ ولم يوقفها أحد';

    private const TELL_EVERY_MINUTES = 10;

    public function handle(Shift $shift, Alerts $alerts): int
    {
        if (! SchemaCache::hasTable('connect_runs')) return self::SUCCESS;
        $t0 = microtime(true);

        // تنبيهٌ لم يُكتب لا يمنع القراءة، ووقتُه منها
        if (Cache::add('connect:alerts', 1, now()->addMinutes(self::TELL_EVERY_MINUTES))) rescue(static fn (): int => $alerts->tell());

        try {
            $did = $shift->work(max(1, min(600, (int) $this->option('seconds')) - (microtime(true) - $t0)));
            $this->line($did['companies'] === 0 ? 'لا قراءة: لا شركةَ مفعَّلة.' : "طُلب {$did['asked']}، وحُملت {$did['slices']} شريحة، وانكسر {$did['broke']}، وعُمل بالرسائل {$did['messages']} مرّة");
            $note = $did['companies'] === 0 ? 'لا شركةَ مفعَّلة' : ($did['broke'] > 0 ? "انكسرت {$did['broke']} شريحة، وتُحمل ثانيةً بعد حين" : null);
            $isWell = $did['broke'] === 0;
        } catch (\Throwable $e) {
            report($e);
            ErrorLog::capture('php', 'قراءة المصادر: '.class_basename($e), $e->getFile(), $e->getLine());
            [$note, $isWell] = ['تعذّر العمل، ويُعاد في الدقيقة القادمة', false];
        }

        Health::beat('connect', (int) round((microtime(true) - $t0) * 1000), $isWell ? 'ok' : 'fail', $note);

        return $isWell ? self::SUCCESS : self::FAILURE;
    }
}
