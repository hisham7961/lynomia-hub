<?php

namespace App\Support\Sources\Odoo;

use App\Models\OdooConnection;
use App\Support\Ops\ConnectionProbe;

/**
 * **زرُّ الاختبار** في الشاشتين (الإعدادات وخوادم أودو): الفاحصُ الواحد، ثم أثرُه على صفّ الاتصال، ثم سؤالُ أودو
 * عمّا يملكه المفتاح ({@see KeyRights}). ومفتاحٌ يملك الكتابةَ تحذيرٌ لا فشل.
 */
final class ConnectionTest
{
    /** @param ?OdooConnection $c null = اتصالُ الإعدادات @return array{0: array<string, mixed>, 1: ?string} نتيجةُ الفاحص، والتحذيرُ إن وُجد */
    public static function run(?OdooConnection $c): array
    {
        $res = ConnectionProbe::odoo($c);
        if ($res['up'] !== true) return [$res, null];
        $row = $c ?? DefaultConnection::adopt();
        $row?->forceFill(['last_ok_at' => now(), 'last_version' => hub_str($res['detail']['version'] ?? '')])->save();
        if ($row === null || ! OdooConnection::extended()) return [$res, null];

        KeyRights::ask($row);
        $says = KeyRights::says($row);

        return [$res, $says === null || $says['tone'] === 'ok' ? null : $says['text']];
    }
}
