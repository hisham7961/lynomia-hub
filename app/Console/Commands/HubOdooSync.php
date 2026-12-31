<?php

namespace App\Console\Commands;

use App\Models\Mirror\OdooSyncRun;
use App\Models\OdooConnection;
use App\Support\Metrics\Commerce\Warm;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\Odoo\ConnectionPurge;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\ReadModels;
use Illuminate\Console\Command;

/**
 * **استيرادُ أودو** — قراءةٌ فقط، محدودةُ الزمن، تستأنف من حيث وقفت. المبيعاتُ أوّلاً في كلِّ تشغيلة،
 * ثم الدفاترُ والمخزونُ والمشتريات لكلِّ شركةٍ فُعّلت لها.
 *
 *     php artisan hub:odoo-sync                                 # كلُّ الحسابات التي لها شركةٌ مفعَّلة
 *     php artisan hub:odoo-sync --connection=<id> --seconds=600 # حسابٌ واحد بزمنٍ أطول (أوّلُ استيراد)
 *     php artisan hub:odoo-sync --entity=ledger
 */
class HubOdooSync extends Command
{
    protected $signature = 'hub:odoo-sync {--connection= : معرّفُ اتصالٍ واحد، أو default لاتصال الإعدادات} {--entity= : كيانٌ واحد، مثل orders أو ledger (الاسمُ الخاطئ يعرض القائمة)}
        {--seconds=240 : الزمنُ الأقصى للتشغيلة كلِّها} {--allow-removal : قبولُ حذفٍ جماعيٍّ وقع في أودو فعلاً}';

    protected $description = 'استيراد المبيعات والدفاتر والمخزون والمشتريات من أودو للقراءة فقط، للشركات المفعَّلة وحدها';

    public function handle(): int
    {
        if (! SchemaCache::hasTable('odoo_sync_runs')) return self::SUCCESS;   // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: لا عملَ بعد، ولا يُقال «تعثّر»
        $t0 = microtime(true);
        $entity = trim((string) $this->option('entity')) ?: null;
        if ($entity !== null && ! isset(ReadModels::SPECS[$entity])) {
            $this->error('كيانٌ غيرُ معروف: ' . $entity . ' — المتاح: ' . implode(' · ', array_keys(ReadModels::SPECS)));

            return self::INVALID;
        }
        $seconds = min(3600, max(1, (int) $this->option('seconds')));
        $only = trim((string) $this->option('connection'));
        if ($only === 'default') $only = (string) (OdooConnection::adopted()->id ?? $only);

        // مسحٌ أمر به المالكُ ولم يكتمل في شاشته: يُكمل قبل الاستيراد، وربعُ الوقت له
        foreach ($only === '' ? ConnectionPurge::resume(max(1, intdiv($seconds, 4))) : [] as $name => $status) $this->line("مسحُ «{$name}» — " . self::STATUS[$status]);

        // الأقدمُ تشغيلاً أولاً: حسابٌ كبيرٌ في أوّل استيراده لا يحجب بقيّةَ الحسابات
        $last = OdooSyncRun::query()->selectRaw('connection_id, max(started_at) as at')->groupBy('connection_id')->pluck('at', 'connection_id');
        $all = OdooConnection::query()->where('active', true);
        if ($only !== '') $all->whereKey($only);
        $conns = $all->get()->filter(fn (OdooConnection $c) => MirrorSync::wanted($c))
            ->sortBy(fn (OdooConnection $c) => ($last[$c->id] ?? '0') . '|' . $c->id)->values();
        if ($conns->isEmpty()) {
            $this->line($only !== '' ? 'لا استيراد: الاتصالُ غيرُ موجودٍ أو معطّل، أو لا شركةَ مربوطةً مفعَّلةً فيه.' : 'لا استيراد: لا شركةَ مربوطةً مفعَّلةً في أيِّ حساب.');
            if ($only === '') Health::beat('odoo-sync', $this->ms($t0), 'ok', 'لا شركةَ مفعَّلة');

            return self::SUCCESS;
        }

        $failed = [];
        $worked = false;
        foreach ($conns as $i => $c) {
            $left = $seconds - (int) (microtime(true) - $t0);
            if ($left <= 0) break;
            // نصيبٌ عادلٌ ممّا بقي، وما يوفّره السريعُ ينتقل إلى من بعده
            $r = MirrorSync::run($c, max(1, intdiv($left, $conns->count() - $i)), $entity, (bool) $this->option('allow-removal'));
            $this->line(sprintf('%s %s — %s%s', $r['status'] === 'failed' ? '✗' : '✓', $c->name, self::STATUS[$r['status']], $r['error'] ? ': ' . $r['error'] : ''));
            foreach ($r['entities'] as $e => $x) $this->line(sprintf('    %-22s %s · قُرئ %d', $e, self::STATUS[$x['status']], $x['read']));
            if ($r['status'] === 'failed') $failed[] = $c->name;
            else $worked = true;
        }
        if ($worked && $entity === null) Warm::books(120);
        Health::beat('odoo-sync', $this->ms($t0), $failed ? 'fail' : 'ok', $failed ? 'تعثّر: ' . implode('، ', $failed) : null);

        // حسابٌ متعثّرٌ بين سليمةٍ يظهر في النبضة وصحّة التكاملات. وفشلُ الجميع فشلُ المهمّة
        return $failed && ! $worked ? self::FAILURE : self::SUCCESS;
    }

    public const STATUS = ['done' => 'اكتمل', 'partial' => 'يُستكمل في التشغيلة التالية', 'failed' => 'تعثّر', 'absent' => 'غيرُ مثبّتٍ في المصدر', 'busy' => 'تشغيلةٌ أخرى جارية', 'off' => 'غيرُ مفعَّل', 'running' => 'جارٍ'];

    private function ms(float $t0): int
    {
        return (int) round((microtime(true) - $t0) * 1000);
    }
}
