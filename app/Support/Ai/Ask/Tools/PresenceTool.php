<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Strategy\Presence\PresenceBook;
use App\Support\Insights\Strategy\SectionAccess;

/** **«ما حالُ مواقعنا وحساباتنا؟»** — ما في صفحة الحضور الرقمي نفسِها */
final class PresenceTool extends SectionTool
{
    protected const SECTION = SectionAccess::PRESENCE;

    protected const ABOUT = 'مواقعُ الشركة وحساباتُها على المنصات وعلاماتُها: ما يُجيب من المواقع وما لا يُجيب ومنذ متى، والشهاداتُ والنطاقاتُ التي تنتهي، والمتابعون بيومهم. **استعملها لكلِّ سؤالٍ عن المواقع أو الحسابات أو العلامات.**';

    protected const NOTE = 'ما لا نراقبه لا نعرف إن كان يُجيب، فلا تقل إنه يعمل. وعددُ المتابعين رقمٌ سُجِّل في يومه لا رقمُ المنصة الآن: اذكر اليوم. و«ساكن» تعني أن أحداً لم يسجّل له منشوراً هنا، لا أنه لم ينشر. ولا نقرأ ما يقوله الناسُ عنا: لا تتكلّم عن السمعة.';

    public function key(): string
    {
        return 'hub_presence';
    }

    protected function read(User $u, CompanyPick $c, array $args): AskToolResult
    {
        $all = PresenceBook::of($u, $c->id);
        $needs = PresenceBook::needs($all);
        $stand = PresenceBook::stand($all['sites']);
        $link = route('presence.index', ['company' => $c->id]);
        $look = [];
        foreach ($needs as $n) $look[(string) $n['id']][] = $n['said'];
        $measured = [
            self::count('مواقعُ تُجيب', $stand['up'], $link, "من {$stand['of']} نراقبها ونعرف حالَها"),
            self::count('مواقعُ نراقبها ونعرف حالَها', $stand['of'], $link, 'فُحصت في يومها، ويُنتظر منها أن تعمل'),
            self::count('مواقعُ لا نعرف حالَها', $stand['unknown'], $link, 'لا تُراقَب أو لم تُفحص، ويُنتظر منها أن تعمل'),
            self::count('ما يحتاج نظراً', count($needs), $link, 'موقعٌ لا يُجيب، أو شيءٌ ينتهي، أو سجلٌّ ينقصه شيء'),
        ];
        $rows = $refs = [];
        foreach ($all['sites'] as $s) {
            $refs[] = "websites:{$s['id']}";
            $rows[] = ['kind' => 'موقع', 'name' => $s['name'], 'address' => $s['host'], 'state' => $s['said'], 'down_since' => $s['since']?->format('Y-m-d H:i'), 'answered_percent_30_days' => $s['percent'], 'outages_90_days' => $s['state'] === 'hidden' ? null : $s['downs'],
                'certificate' => $s['cert']['said'] ?? null, 'domain' => $s['domain']['said'] ?? null, 'needs' => self::look($look, $s['id'])];
        }
        foreach ($all['accounts'] ?? [] as $a) {
            $refs[] = "social:{$a['id']}";
            $rows[] = ['kind' => 'حساب', 'name' => $a['name'], 'state' => $a['status'], 'followers' => $a['followers']['n'] ?? null, 'followers_said' => $a['said'], 'posts' => $a['post_said'], 'needs' => self::look($look, $a['id'])];
        }
        foreach ($all['brands'] ?? [] as $b) {
            $refs[] = "brands:{$b['id']}";
            $rows[] = ['kind' => 'علامة', 'name' => $b['name'], 'state' => $b['status'], 'address' => $b['host'], 'registration' => $b['tm'], 'needs' => self::look($look, $b['id'])];
        }
        // ما يحتاج نظراً أولاً: إن طالت القائمةُ فهو ما لا يُطوى
        usort($rows, fn (array $a, array $b) => ($a['needs'] === null) <=> ($b['needs'] === null));
        $blind = array_keys(array_filter(['حساباتِ المنصات' => $all['accounts'] === null, 'العلامات' => $all['brands'] === null]));

        return self::told($u, $c, $rows, $measured, $refs, ['social', 'brands', 'domains', 'posts'], [$rows === [] ? 'لا موقعَ ولا حسابَ ولا علامةَ مسجَّلاً لها فيما يقرؤه السائل.' : null, $blind === [] ? null : 'هذا القارئُ لا يرى ' . implode(' ولا ', $blind) . ': قل ذلك.',
            $all['twice'] === [] ? null : 'لها أكثرُ من سجلٍّ لموقعٍ واحد: ' . implode('، ', array_column($all['twice'], 'host')) . '.']);
    }

    /** @param array<string, list<string>> $look */
    private static function look(array $look, string $id): ?string
    {
        return isset($look[$id]) ? implode('. ', $look[$id]) : null;
    }
}
