<?php

namespace App\Support\Law;

use App\Models\GovernanceAct;
use App\Models\User;
use Illuminate\Support\Collection;

/** ما يُقرأ عن محضرٍ فوق حقوله: ما ينقصه، ومن ينتظر، ومن اعتمده، وقسمةُ أرباحه. الشاشةُ والجوالُ يقرآن هنا */
final class ActPage
{
    /** ما يغيّره المحضرُ في ملفِّ الكيان، ويكتبه شخصٌ لا المحضرُ نفسُه: نوعُه ⇒ مفتاحُ الحقيقة */
    private const CHANGES = ['تعيين مدير أو عزله' => 'director', 'تغيير رأس المال' => 'share_capital', 'نقل حصص' => 'shareholder'];

    /** @return ?array<string, mixed> null لمن حُجبت عنه حالُه: كلُّ ما هنا يقولها */
    public static function of(User $u, GovernanceAct $a): ?array
    {
        if (! ActDesk::readsState($u)) return null;
        $draft = $a->status === GovernanceAct::DRAFT;
        $now = ActDesk::pending($a);
        $paper = ActDesk::paper($a);
        $opens = ActDesk::opensPaper($u, $a);
        $ask = ActDesk::whyNotAsk($u, $a);
        $no = $now === null ? ActDesk::refused($a) : null;
        $people = EntityPage::people([$a->approved_by, $a->cancelled_by, $now['ap']->requested_by ?? null, $no?->decided_by]);
        $rests = $a->status === GovernanceAct::APPROVED ? ActDesk::rests($a) : [];
        $pays = $a->isDividend() && $a->status === GovernanceAct::APPROVED && Dividends::mayWrite($u);
        $e = $a->status === GovernanceAct::APPROVED && isset(self::CHANGES[$a->kind]) ? EntityScope::forCompany($u, (string) $a->company_id) : null;

        return ['draft' => $draft, 'blind' => ! ActDesk::readsAll($u, $a), 'lacks' => $draft ? ActDesk::lacks($a) : [], 'mayAsk' => $ask === null, 'rests' => $rests,
            'paper' => $paper['doc'] === null ? null : ['id' => $there = $opens && ! $paper['doc']->trashed() ? (string) $paper['doc']->id : null, 'label' => $opens ? (string) $paper['doc']->name : null, 'url' => $there === null ? null : route('m.show', ['files', $there])],
            // بعد الاعتماد: أبقيت الورقةُ التي اعتُمد عليها كما كانت؟
            'moved' => $a->approved_paper === null || hub_field_mode($u, 'acts', 'documentId') === 'hide' ? null : ($paper['why'] ?? ($paper['print'] === $a->approved_paper ? null : 'تغيّرت ملفاتُها بعد الاعتماد')),
            'approved' => $a->approved_at === null ? null : ['by' => $people[$a->approved_by] ?? null, 'on' => $a->approved_at->toDateString()],
            'cancelled' => $a->cancelled_at === null ? null : ['by' => $people[$a->cancelled_by] ?? null, 'on' => $a->cancelled_at->toDateString(), 'why' => $a->cancel_reason],
            'waits' => $now === null ? null : ['cancels' => $now['to'] === GovernanceAct::CANCELLED, 'by' => $people[$now['ap']->requested_by] ?? null, 'on' => $now['ap']->created_at?->toDateString(), 'why' => $now['to'] === GovernanceAct::CANCELLED ? $a->cancel_reason : null,
                'stale' => $now['stale'], 'noApprove' => ActDesk::whyNotApprove($u, $a, $now['ap']), 'noReject' => ActDesk::whyNotReject($u, $now['ap']), 'seen' => ActDesk::seen($a), 'asked' => (string) $now['ap']->id],
            'refused' => $no === null ? null : ['by' => $people[$no->decided_by] ?? null, 'on' => $no->decided_at?->toDateString(), 'why' => $no->decision_note],
            'writes' => $e === null || ! EntityScope::mayWrite($u, $e) || ! EntityScope::seesPrivate($u, $e) ? null : ['label' => $a->kind, 'entity' => (string) $e->id, 'key' => self::CHANGES[$a->kind], 'url' => route('law.fact', ['of' => 'entity', 'id' => $e->id, 'key' => self::CHANGES[$a->kind], 'source' => GovernanceAct::MODULE . ':' . $a->id])],
            'dividend' => ! $a->isDividend() || $a->status === GovernanceAct::CANCELLED ? null : (Dividends::sees($u) ? Dividends::of($u, $a) : ['hidden' => true]),
            'mayWrite' => $pays, 'mayPay' => $pays && $paper['why'] === null, 'documents' => $pays && $paper['why'] === null ? Dividends::documents($u, $a) : []];
    }

    /**
     * محاضرُ شركاتِ كيان، كما يقرؤها هذا الحساب، والأحدثُ أولاً.
     *
     * @param  Collection<int, \App\Models\Company>  $companies
     * @return ?array{rows: list<array<string, mixed>>, count: int} null لمن لا يقرأ المحاضر
     */
    public static function ofCompanies(User $u, Collection $companies, int $limit = 6): ?array
    {
        $q = hub_read('acts', $u)?->whereIn('company_id', $companies->pluck('id')->all());
        if (! $q) return null;
        $see = fn (string $f) => hub_field_mode($u, 'acts', $f) !== 'hide';

        return ['count' => (clone $q)->count(), 'rows' => $q->orderByDesc('decided_on')->orderByDesc('created_at')->orderBy('id')->limit($limit)->get()->map(fn (object $r) => ['id' => (string) $r->id,
            'title' => $see('title') ? (string) $r->title : 'محضرٌ عنوانُه محجوبٌ عنك', 'status' => $see('status') ? $r->status : null, 'url' => route('m.show', ['acts', $r->id]),
            'about' => $see('kind') ? (string) $r->kind : '', 'on' => $see('decidedOn') && $r->decided_on ? substr((string) $r->decided_on, 0, 10) : null])->all()];
    }
}
