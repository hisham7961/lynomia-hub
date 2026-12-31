<?php

namespace App\Console\Commands;

use App\Models\OdooConnection;
use App\Models\Webhook;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ops\Odoo;
use App\Support\Ops\Uptime;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\Odoo\OdooAddress;
use Illuminate\Console\Command;

/**
 * **أيُّ اتصالٍ محفوظٍ لا يخرج؟** يسأل الحارسَ نفسَه عن كلِّ وجهةٍ محفوظة، ويقول ما يُرفض منها وسببَه.
 *
 * للقراءة فقط: يحلّ الأسماءَ ولا يتصل بأحد، ولا يغيّر إعداداً، ولا يطبع مفتاحاً ولا مساراً (مسارُ الناقل قد يحمل سرَّه).
 * يُشغَّل بعد كلِّ تحديثٍ يضيّق الحارس: ما كان يعمل على شبكةٍ خاصة (Tailscale مثلاً) يُعرف باسمه لا بانقطاعه.
 */
class HubOutboundCheck extends Command
{
    protected $signature = 'hub:outbound-check';
    protected $description = 'يقول أيُّ اتصالٍ محفوظ (أودو، بوّابة الذكاء، n8n، النواقل، المراقبة) يرفضه حارسُ الوجهات، ولماذا';

    public function handle(): int
    {
        $all = $this->saved();
        if ($all === []) {
            $this->info('لا اتصالَ محفوظاً.');

            return self::SUCCESS;
        }
        if ((bool) setting('monitor.allow_private')) $this->warn('«السماح بمراقبة عناوين داخلية» مفعَّل: العناوينُ الخاصة مفتوحةٌ لكلِّ اتصال.');

        $refused = 0;
        foreach ($all as [$name, $url, $gate]) {
            $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'عنوانٌ لا يُقرأ');
            if ($gate['ok']) {
                $this->line("✓ {$name} — {$host}");

                continue;
            }
            $refused++;
            $this->error("✗ {$name} — {$host}: {$gate['why']}");
        }
        $this->info($refused === 0 ? 'كلُّ اتصالٍ محفوظٍ مسموح: ' . count($all) . '.' : "مرفوض: {$refused} من " . count($all) . '.');

        return $refused === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<array{0: string, 1: string, 2: array{ok: bool, why: string, ip: ?string}}> */
    private function saved(): array
    {
        $out = [];
        $add = function (string $name, ?string $url, ?\Closure $ask = null) use (&$out): void {
            $url = trim((string) $url);
            if ($url !== '') $out[] = [$name, $url, $ask ? $ask($url) : hub_outbound_ok($url)];
        };

        $add('أودو (الافتراضي)', Odoo::for(null)->host(), fn (string $url) => OdooAddress::way('default', $url));   // لأودو حارسُه: إذنُ الوجهة الخاصة، وما لا يفتحه شيء
        if (SchemaCache::hasTable('odoo_connections')) {
            foreach (OdooConnection::servers()->where('active', true)->orderBy('id')->get() as $c) $add('أودو: ' . $c->name, $c->url, fn (string $url) => OdooAddress::way($c->id, $url));
        }
        $add('بوّابة الذكاء', AiGateway::baseUrl(), AiGateway::outboundGate(...));
        $add('n8n', (string) setting('n8n.url', ''));
        if (SchemaCache::hasTable('webhooks')) {
            foreach (Webhook::where('active', true)->orderBy('id')->get() as $h) $add('ناقل: ' . $h->name, $h->url);
        }
        foreach (Uptime::enabled() as [$module, $row]) $add('مراقبة: ' . ($row->name ?? $row->id), Uptime::urlOf($module, $row));

        return $out;
    }
}
