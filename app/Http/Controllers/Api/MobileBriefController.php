<?php

namespace App\Http\Controllers\Api;

use App\Support\Ai\Brief\ExecBrief;
use App\Support\Collaboration\Inbox;
use App\Support\Collaboration\NotificationLink;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** **موجزُ الأسبوع على الجوال** — `ExecBrief` نفسُه، وللمالك وحدَه كصفحته على الويب */
class MobileBriefController extends MobileWorkflowController
{
    /** @return array{brief: bool} */
    public static function access(mixed $u): array
    {
        return ['brief' => hub_is_owner($u) && ExecBrief::ready()];
    }

    /** `GET ops/brief` — آخرُ موجز، و`brief` فارغٌ إن لم يُبنَ بعد */
    public function latest(Request $r): Response
    {
        if ($deny = $this->gate($r)) return $deny;

        return $this->ok(['week' => ExecBrief::week(), 'scheduled' => ExecBrief::enabled(), 'brief' => self::briefOf($r)]);
    }

    /** `POST ops/brief` — يُعاد بناءُ موجز هذا الأسبوع */
    public function rebuild(Request $r): Response
    {
        if ($deny = $this->gate($r)) return $deny;

        return $this->idempotent($r, function () use ($r): Response {
            ExecBrief::run(false, true, $r->user());

            return $this->ok(['week' => ExecBrief::week(), 'scheduled' => ExecBrief::enabled(), 'brief' => self::briefOf($r)]);
        });
    }

    private function gate(Request $r): ?Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;

        return self::access($r->user())['brief'] ? null : Api::error(Api::FORBIDDEN, 403, 'موجزُ الأسبوع للمالك');
    }

    /** @return ?array<string, mixed> */
    private static function briefOf(Request $r): ?array
    {
        if (($b = ExecBrief::shown($r->user())) === null) return null;

        return ['week' => $b['week'], 'built_at' => $b['built_at']?->toIso8601String(), 'signals' => $b['signals'], 'phrased' => $b['phrased'], 'why' => $b['why'], 'missing' => $b['missing'],
            'items' => array_map(fn (array $i) => ['title' => (string) $i['title'], 'why' => $i['why'] ?: null, 'decision' => $i['decision'] ?: null, 'severity' => $i['sev'] ?: null] + self::to($i['url'] ?? null), $b['items']),
            'sections' => array_map(fn (array $s) => ['key' => $s['key'], 'label' => $s['label'], 'state' => $s['state'], 'says' => $s['says'], 'missing' => $s['missing'], 'more' => $s['more']] + self::to($s['url'])
                + ['lines' => array_map(fn (array $l) => ['text' => $l['text']] + self::to($l['url']), $s['lines'])], $b['sections'])];
    }

    /**
     * وجهةُ الرابط في التطبيق: سجلٌّ أو شاشة، ولا يخرج رابطُ الويب
     *
     * @return array{target: ?array<string, string>, screen: ?array<string, mixed>}
     */
    private static function to(?string $url): array
    {
        $record = Inbox::target($url);

        return ['target' => $record === null ? null : $record + ['action' => 'show'], 'screen' => $record === null && $url !== null ? NotificationLink::screenOf($url) : null];
    }
}
