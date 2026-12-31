<?php

namespace App\Support\Sources\Odoo;

use App\Models\OdooConnection;
use App\Models\OdooPrivateRoute;
use App\Support\Ops\Odoo;

/**
 * **ما تقوله بطاقةُ الاتصال**: حالٌ واحدة، ثم ما يلزم المالكَ أن يعرفه، الأخطرُ أوّلاً. ممّا كُتب على الصفّ، بلا نداء.
 */
final class ConnectionCard
{
    /** @return array{tone: string, state: string, lines: list<array{tone: string, text: string}>} */
    public static function of(OdooConnection $c, ?OdooPrivateRoute $route): array
    {
        $url = $c->fromSettings() ? Odoo::for(null)->host() : (string) $c->url;
        // المفتاحُ العامّ يفتح الوجهةَ أيضاً: طلبٌ معلَّقٌ لا يقف به ما يعمل
        $waits = $route !== null && $route->allowed_at === null && ! setting('monitor.allow_private');
        $failing = $c->health === ConnectionHealth::FAILING;
        $bad = $url === '' ? null : OdooAddress::malformed($url);
        $stopped = DefaultConnection::stopped($c);
        [$tone, $state] = match (true) {
            ! $c->active => ['g', 'معطّل'],
            $stopped => ['wn', 'ناقص'],
            $bad !== null => ['bad', 'رابطُه مرفوض'],
            $waits => ['wn', 'ينتظر إذنَ الوجهة'],
            $failing => ['bad', 'متعثّر'],
            $c->last_ok_at !== null => ['ok', filled($c->last_version) ? 'يعمل · أودو ' . $c->last_version : 'يعمل'],
            default => ['wn', 'لم يُختبر'],
        };

        $lines = $bad === null ? [] : [['tone' => 'bad', 'text' => 'يُرفض كلُّ نداءٍ إليه حتى يُصحَّح رابطُه: ' . $bad]];
        if ($stopped) $lines[] = ['tone' => 'wn', 'text' => 'إعداداتُه ناقصة، فلا يُنادى ولا يُستورد منه' . (ConnectionData::any($c->id)
            ? '. وما استُورد محفوظ: أعِد القاعدةَ «' . $c->db . '» على ' . OdooAddress::shown((string) $c->url) . ' فيكمل من حيث وقف، وخادمٌ أو قاعدةٌ أخرى تُخرجه من الأرقام' : '')];
        if ($c->failed_at !== null && filled($c->failed_why)) {
            $lines[] = ['tone' => $failing ? 'bad' : 'g', 'text' => ($failing ? 'آخرُ عطل ' : 'عطلٌ سابق ') . $c->failed_at->diffForHumans() . ': ' . $c->failed_why];
        }
        if (($clear = OdooAddress::inClear($c->routeId(), $url)) !== null) $lines[] = ['tone' => 'bad', 'text' => $clear];
        foreach ([KeyRights::says($c), KeyLife::says($c)] as $say) if ($say !== null) $lines[] = $say;
        $lines[] = ['tone' => 'g', 'text' => 'آخرُ قراءةٍ نجحت: ' . ($c->last_ok_at?->diffForHumans() ?? '—')];

        return ['tone' => $tone, 'state' => $state, 'lines' => $lines];
    }
}
