<?php

namespace App\Http\Controllers\Api;

use App\Support\Insights\Strategy\Presence\PresenceBook;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** الحضورُ الرقمي على الجوال: ما يُجيب من مواقعنا الآن وما يحتاج نظراً، وحساباتُنا وعلاماتُنا. قراءةٌ، والسجلاتُ تُعدَّل من أبوابها */
class MobilePresenceController extends MobileSectionController
{
    protected const SECTION = SectionAccess::PRESENCE;

    /** أيُّ سجلٍّ يفتحه ما يحتاج نظراً */
    private const OPENS = ['down' => 'websites', 'cert' => 'websites', 'domain' => 'websites', 'unwatched' => 'websites', 'quiet' => 'social', 'tm' => 'brands', 'brand_site' => 'brands'];

    /** `GET ops/strategy/presence?company=` */
    public function presence(Request $r): Response
    {
        $u = $this->reader($r);
        $at = $this->chosen($r, $u);
        $all = PresenceBook::of($u, $at['company']);
        $stand = PresenceBook::stand($all['sites']);
        $loose = PresenceBook::ownerless($u);

        return $this->ok($at + ['stand' => self::only($stand, 'of', 'up', 'unknown') + ['last' => self::iso($stand['last'])], 'needs' => array_map(fn (array $n) => self::only($n, 'kind', 'id', 'said', 'why') + ['module' => self::OPENS[$n['kind']] ?? null], PresenceBook::needs($all)),
            'sites' => array_map(fn (array $s) => self::only($s, 'id', 'name', 'host', 'url', 'status', 'works', 'state', 'said', 'percent', 'checks', 'downs', 'down_last', 'cert', 'domain', 'audit') + ['since' => self::iso($s['since']), 'last' => self::iso($s['last'])], $all['sites']),
            // null = وحدةٌ لا يقرؤها هذا الحساب، لا قائمةٌ خالية
            'accounts' => $all['accounts'] === null ? null : array_map(fn (array $a) => self::only($a, 'id', 'name', 'url', 'status', 'followers', 'said', 'post_on', 'post_said', 'quiet'), $all['accounts']),
            'brands' => $all['brands'] === null ? null : array_map(fn (array $b) => self::only($b, 'id', 'name', 'status', 'host', 'tm', 'tm_near', 'tm_past'), $all['brands']), 'twice' => $all['twice'], 'ownerless' => $loose['rows'], 'ownerless_more' => $loose['more']]);
    }
}
