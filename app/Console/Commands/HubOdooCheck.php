<?php

namespace App\Console\Commands;

use App\Models\OdooConnection;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\KeyLife;
use App\Support\Sources\Odoo\KeyRights;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\SourceCheck;
use Illuminate\Console\Command;

/**
 * **مطابقةُ المستورد مع أودو** — قراءةٌ فقط: عددُ كلِّ شهرٍ مغلقٍ ومجموعُه من الجانبين، للأوامر والفواتير والدفتر والدفعات والمشتريات.
 * وما لا تاريخَ له في أودو (المتبقّي لنا، والمتبقّي علينا، وكميّاتُ المخزون) يُقارَن كما هو ساعتَها.
 *
 * ومعها ما يُسأل عن الاتصالات مرّةً في اليوم، ولو لم يُستورد منها شيء: أيُّها يقترب انتهاءُ مفتاحه، وأيُّها يملك مفتاحُه الكتابة.
 *
 *     php artisan hub:odoo-check
 *     php artisan hub:odoo-check --connection=<id> --all   # ولو قورن اليوم
 */
class HubOdooCheck extends Command
{
    protected $signature = 'hub:odoo-check {--connection= : معرّفُ اتصالٍ واحد} {--seconds=180 : الزمنُ الأقصى للتشغيلة كلِّها} {--all : كلُّ الشهور ولو قورنت قريباً}';

    protected $description = 'يقارن المستورد من أودو بما يقوله أودو: الشهورُ المغلقة، والمتبقّي، والمخزون. وينبّه عند فرقٍ حقيقيّ';

    public function handle(): int
    {
        if (! SchemaCache::hasTable('odoo_checks')) return self::SUCCESS;   // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: لا عملَ بعد، ولا يُقال «تعثّر»
        $t0 = microtime(true);
        $only = trim((string) $this->option('connection'));
        $seconds = min(3600, max(1, (int) $this->option('seconds')));
        if ($only === '') $this->keys(min(60, intdiv($seconds, 3)));
        $conns = OdooConnection::query()->where('active', true)->when($only !== '', fn ($q) => $q->whereKey($only))->get()->sortBy([['name', 'asc'], ['id', 'asc']])
            ->filter(fn (OdooConnection $c) => MirrorSync::wanted($c))->values();
        $failed = [];
        $checked = $differs = 0;
        foreach ($conns as $i => $c) {
            $left = $seconds - (int) (microtime(true) - $t0);
            if ($left <= 0) break;
            $r = SourceCheck::run($c, max(1, intdiv($left, $conns->count() - $i)), (bool) $this->option('all'));
            $checked += $r['checked'];
            $differs += $r['differs'];
            $this->line(sprintf('%s %s — قورن %d · اختلف %d · تبدّل بعد الاستيراد %d · بقي %d%s', $r['error'] ? '✗' : '✓', $c->name, $r['checked'], $r['differs'], $r['moved'], $r['left'], $r['error'] ? ': ' . $r['error'] : ''));
            if ($r['error']) $failed[] = $c->name;
        }
        SourceCheck::tell();
        Health::beat('odoo-check', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : 'ok', $failed ? 'تعذّرت المطابقة: ' . implode('، ', $failed) : ($conns->isEmpty() ? 'لا شركةَ مفعَّلة' : null));

        return $failed && $checked === 0 ? self::FAILURE : self::SUCCESS;
    }

    /** المفاتيح: التذكيرُ بانتهائها، ثم سؤالُ أودو عمّا تملكه، الأقدمُ سؤالاً أوّلاً. وعطلُها لا يمنع المطابقة */
    private function keys(int $seconds): void
    {
        $until = microtime(true) + $seconds;
        try {
            $due = KeyLife::remind();
            if ($due > 0) $this->line('مفاتيحُ انتهت أو يقترب انتهاؤها: ' . $due);
            if (! OdooConnection::extended()) return;
            // اتصالُ الإعدادات يُسأل عنه كغيره، ولو لم يفتح أحدٌ شاشتَه بعد هذه النسخة
            DefaultConnection::adopt();
            $rows = OdooConnection::query()->where('active', true)->where(fn ($q) => $q->whereNull('rights_at')->orWhere('rights_at', '<', now()->subHours(20)))->get()
                ->sortBy([fn ($a, $b) => (int) $a->rights_at?->timestamp <=> (int) $b->rights_at?->timestamp, ['id', 'asc']]);
            foreach ($rows as $c) {
                if (($left = (int) ($until - microtime(true))) < 1) break;
                if (DefaultConnection::stopped($c)) continue;
                if (KeyRights::ask($c, min(20, $left)) === KeyRights::MAY_WRITE) $this->line('⚠ مفتاحُ «' . $c->name . '» يملك الكتابةَ في أودو');
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
