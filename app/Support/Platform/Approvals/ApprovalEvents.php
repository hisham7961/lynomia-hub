<?php

namespace App\Support\Platform\Approvals;

use App\Models\Approval;
use App\Models\ApprovalEvent;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Platform\Api;
use App\Support\Platform\SchemaCache;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Approvals/{ApprovalEventLog,ApprovalWords}.php
 *
 * **سيرةُ الطلب**: قُدّم، عُدّل، حُسم، سُحب، انتهى — وكلُّ محاولةٍ رُفضت وسببُها. الخطوةُ تُكتب في
 * معاملتها فلا تقع بلا سطر، والمرفوضةُ خارجَها لأنّ معاملتَها لم تترك أثراً.
 */
final class ApprovalEvents
{
    public const REQUESTED = 'requested';

    public const AMENDED = 'amended';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const STEP = 'step';

    public const WITHDRAWN = 'withdrawn';

    public const SUPERSEDED = 'superseded';

    public const EXPIRED = 'expired';

    public const TAKEN_BACK = 'taken_back';

    public const REOPENED = 'reopened';

    public const REROUTED = 'rerouted';

    public const REFUSED = 'refused';

    private const WORDS = [
        self::REQUESTED => 'قُدّم الطلب', self::AMENDED => 'تغيّر محتواه', self::APPROVED => 'اعتُمد', self::REJECTED => 'رُفض',
        self::STEP => 'وافق وانتقل الدور', self::WITHDRAWN => 'سحبه صاحبُه', self::SUPERSEDED => 'حلّ محلَّه طلبٌ أحدث',
        self::EXPIRED => 'انتهت مهلتُه', self::TAKEN_BACK => 'استُرجع القرار', self::REOPENED => 'عاد إلى الانتظار لتغيّر محتواه',
        self::REROUTED => 'تغيّر مسارُ الموافقة فبدأ من أوّله',
        self::REFUSED => 'محاولةٌ رُفضت',
    ];

    /** @param array{from?:?string,to?:?string,seen?:?string,step?:?int,reason?:?string,note?:?string,surface?:?string} $x */
    public static function log(Approval $a, string $action, ?User $actor = null, array $x = []): void
    {
        if (! SchemaCache::hasTable('approval_events')) return;   // نُشرت الشيفرةُ ولم تُنفَّذ الهجرةُ بعد: الحسمُ لا يتوقّف
        ApprovalEvent::create([
            'approval_id' => (string) $a->id, 'action' => $action, 'actor_id' => $actor?->exists ? (string) $actor->id : null,
            'from_status' => $x['from'] ?? null, 'to_status' => $x['to'] ?? (string) $a->status,
            'digest' => ApprovalContent::digest($a), 'seen_digest' => self::hex($x['seen'] ?? null), 'step' => $x['step'] ?? null,
            'reason' => $x['reason'] ?? null, 'note' => filled($x['note'] ?? null) ? mb_substr((string) $x['note'], 0, 2000) : null,
            'surface' => $x['surface'] ?? self::surface(), 'created_at' => now(),
        ]);
    }

    /** محاولةٌ لم تمرّ. تعذُّرُ كتابتها لا يُغيّر الجوابَ على صاحبها */
    public static function refused(string $id, ?User $actor, string $reason, array $x = []): void
    {
        try {
            if ($a = Approval::withTrashed()->find($id)) self::log($a, self::REFUSED, $actor, ['reason' => mb_substr($reason, 0, 40)] + $x);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * السيرةُ كما تُعرض. المحاولاتُ المرفوضةُ وأصحابُها لمن يعتمد أو يدقّق، لا لكلِّ من يرى الطلب.
     *
     * @return list<array{action:string,label:string,by:?string,at:string,note:?string}>
     */
    public static function trail(Approval $a, User $viewer): array
    {
        if (! SchemaCache::hasTable('approval_events')) return [];
        $all = hub_is_owner($viewer) || CompanyAuthority::approves($viewer, $a) || hub_flag($viewer, 'audit');
        $rows = ApprovalEvent::query()->where('approval_id', $a->id)->when(! $all, fn ($q) => $q->where('action', '!=', self::REFUSED))
            ->orderByDesc('id')->limit(40)->get()->reverse()->values();
        $names = User::withTrashed()->whereIn('id', $rows->pluck('actor_id')->filter()->unique()->values())->pluck('name', 'id');

        return $rows->map(fn ($e) => [
            'action' => (string) $e->action,
            'label' => self::WORDS[$e->action] ?? (string) $e->action,
            'by' => $names[$e->actor_id] ?? null,
            'at' => (string) $e->created_at?->toIso8601String(),
            'note' => $e->action === self::REFUSED ? ApprovalWords::of((string) $e->reason) : $e->note,
        ])->all();
    }

    public static function hex(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9a-f]{64}$/', $v) === 1 ? $v : null;
    }

    private static function surface(): string
    {
        return mb_substr(Api::requestSource(), 0, 12);
    }
}
