<?php

namespace App\Console\Commands;

use App\Models\Fabric\FabricEntity;
use App\Support\Fabric\Identity\Matcher;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * يبحث عمّا هو شيءٌ واحدٌ بين المتاجر وأودو ومزوّدي الدفع والبنك: ما جدّ من الطلبات والتحويلات كلَّ ساعة، والكلُّ ليلاً. الأكيدُ يُربط، والمحتملُ سؤالٌ
 * ينتظر شخصاً. ولا يبدأ شركةً بعد انتهاء وقته، ومن لم يصله الدورُ يبدأ به في المرّة التالية.
 */
class HubFabricMatch extends Command
{
    protected $signature = 'hub:fabric-match {--company= : شركةٌ واحدةٌ برقمها} {--kind= : order أو product أو customer أو transfer} {--new : ما جدّ من الطلبات والتحويلات وحده} {--seconds=240 : كم يعمل}';

    protected $description = 'يربط الطلبات والأصناف والعملاء والتحويلات بين المصادر وأودو والبنك حيث لا شك، ويسأل عما هو محتمل';

    /** ما جدّ في هذه الساعات يُنظر فيه كلَّ ساعة: تشغيلٌ فات يلحق به ما بعده */
    private const HOURS = 3;

    public function handle(Matcher $matcher): int
    {
        $t0 = microtime(true);
        $until = $t0 + max(1, (int) $this->option('seconds'));
        $isNew = (bool) $this->option('new');
        $kinds = $isNew ? Matcher::OFTEN : array_keys(FabricEntity::KINDS);   // العملاءُ بعد الطلبات: يُعرفون منها
        if ($this->option('kind') !== null) $kinds = array_values(array_intersect($kinds, [(string) $this->option('kind')]));
        if ($kinds === []) {
            $this->error('النوعُ order أو product أو customer أو transfer، ومع --new الطلباتُ والتحويلاتُ وحدها.');

            return self::INVALID;
        }
        $companies = Matcher::due();
        if ($this->option('company') !== null) $companies = array_values(array_intersect($companies, [(string) $this->option('company')]));
        // كلَّ يومٍ يبدأ بغير من بدأ به أمس
        if ($companies !== []) $companies = [...array_slice($companies, $at = (int) CarbonImmutable::now()->format('z') % count($companies)), ...array_slice($companies, 0, $at)];

        [$linked, $asked, $over, $failed, $left] = [0, 0, 0, 0, 0];
        foreach ($companies as $company) foreach ($kinds as $kind) {
            if (microtime(true) >= $until) {
                $left++;
                continue;
            }
            // عطلُ شركةٍ لا يوقف غيرَها
            try {
                $done = $matcher->propose($company, $kind, $isNew ? CarbonImmutable::now('UTC')->subHours(self::HOURS) : null, $until);
                [$linked, $asked, $over] = [$linked + $done->linked, $asked + $done->asked, $over + $done->withdrawn + $done->let];
                if (! $done->isWhole) $left++;
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                ErrorLog::capture('php', 'ربط المصادر: ' . class_basename($e), $e->getFile(), $e->getLine());
                $this->error("{$company} · {$kind} — تعذّر الربط");
            }
        }
        $this->line("رُبط {$linked}، وسُئل عن {$asked}، وسقط {$over} ذهب دليلُه." . ($left > 0 ? " وبقي {$left} لم يكتمل في وقته." : ''));
        Health::beat($isNew ? 'fabric-match-new' : 'fabric-match', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : ($left > 0 && ! $isNew ? 'partial' : 'ok'), $failed ? "تعذّر في {$failed}" : ($left > 0 ? "لم يكتمل {$left} في وقته" : null));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
