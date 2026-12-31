<?php

namespace App\Console\Commands;

use App\Support\Fabric\Reconcile\Looked;
use App\Support\Fabric\Reconcile\Reconciling;
use App\Support\Fabric\Reconcile\ReviewWatch;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * يضع الطلبَ بجانب أمره في أودو ودفعته، والتحويلَ بجانب ما فيه وما وصل إلى البنك: ما جدّ كلَّ ساعة، وما مضى عليه أربعةُ
 * أشهرٍ وكلُّ ما لم يُغلق ليلاً. ما لا يتّفق حالةٌ تنتظر شخصاً، ولا تُصحَّح به حقيقة.
 */
class HubFabricReconcile extends Command
{
    protected $signature = 'hub:fabric-reconcile {--company= : شركةٌ واحدةٌ برقمها} {--new : آخرُ الأيّام وحدها} {--seconds=240 : كم يعمل}';

    protected $description = 'يقارن ما تقوله المتاجر وأودو ومزوّدو الدفع والبنك عن الشيء نفسه، ويفتح حالة حيث لا يتّفقون';

    public function handle(Reconciling $all): int
    {
        $t0 = microtime(true);
        $until = CarbonImmutable::now()->addSeconds(max(1, (int) $this->option('seconds')));
        $isNew = (bool) $this->option('new');
        $companies = Reconciling::due();
        if ($this->option('company') !== null) $companies = array_values(array_intersect($companies, [(string) $this->option('company')]));
        // كلَّ يومٍ يبدأ بغير من بدأ به أمس
        if ($companies !== []) $companies = [...array_slice($companies, $at = (int) CarbonImmutable::now()->format('z') % count($companies)), ...array_slice($companies, 0, $at)];

        [$sum, $failed, $left] = [new Looked, 0, 0];
        foreach ($companies as $company) {
            if (CarbonImmutable::now()->greaterThanOrEqualTo($until)) {
                $left++;
                continue;
            }
            // عطلُ شركةٍ لا يوقف غيرَها
            try {
                $done = $all->last($company, $isNew ? Reconciling::NEW_DAYS : Reconciling::NIGHTLY_DAYS, $until, withOlder: ! $isNew);
                $sum->and($done);
                if (! $done->isWhole) $left++;
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                ErrorLog::capture('php', 'مطابقة المصادر: ' . class_basename($e), $e->getFile(), $e->getLine());
                $this->error("{$company} — تعذّرت المطابقة");
            }
        }
        // وما ينتظر من يقرّر يُقال له، ولو أُطفئت شركتُه بعد أن قيل
        try {
            ReviewWatch::tell();
        } catch (\Throwable $e) {
            $failed++;
            report($e);
            ErrorLog::capture('php', 'تنبيه مراجعة المصادر: ' . class_basename($e), $e->getFile(), $e->getLine());
            $this->error('تعذّر التنبيه إلى ما ينتظر قراراً');
        }
        $this->line('فُتح ' . ($sum->opened + $sum->reopened) . "، وفُسّر {$sum->explained}، وتغيّر {$sum->moved}، وسُوّي {$sum->settled}." . ($left > 0 ? " وبقي {$left} لم يكتمل في وقته." : ''));
        Health::beat($isNew ? 'fabric-reconcile-new' : 'fabric-reconcile', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : ($left > 0 && ! $isNew ? 'partial' : 'ok'), $failed ? "تعذّر في {$failed}" : ($left > 0 ? "لم يكتمل {$left} في وقته" : null));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
