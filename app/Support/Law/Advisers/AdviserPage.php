<?php

namespace App\Support\Law\Advisers;

use App\Models\AdviserEngagement;
use App\Models\AdviserOpening;
use App\Models\AdviserQuestion;
use App\Models\AdviserShare;
use App\Models\Attachment;
use App\Models\User;
use App\Support\Collaboration\AttachmentService;
use App\Support\Documents\DocumentPolicy;

/** صفحاتُ الفريق: ارتباطاتُ المستشارين وما عند كلٍّ منهم. والورقةُ السريةُ مهنياً غائبةٌ عمّن لا يحمل إذنَها، لا محجوبة */
final class AdviserPage
{
    private const LAST = 60;

    /** @return array{waiting: list<array<string, mixed>>, open: list<array<string, mixed>>, over: list<array<string, mixed>>} */
    public static function index(User $u): array
    {
        $all = AdviserScope::list($u);
        $asked = AdviserShare::whereIn('engagement_id', $all->pluck('id')->all())->where('state', 'asked')->orderBy('id')->get()->filter(fn (AdviserShare $s) => AdviserDesk::knows($u, $s))->countBy('engagement_id');
        $out = ['waiting' => [], 'open' => [], 'over' => []];
        foreach ($all as $e) {
            $waits = ! $e->isOver() && ($e->state === 'asked' || ($asked[$e->id] ?? 0) > 0);
            $out[$e->isOver() ? 'over' : ($waits ? 'waiting' : 'open')][] = self::brief($e);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function brief(AdviserEngagement $e): array
    {
        return ['id' => (string) $e->id, 'name' => $e->name, 'discipline' => AdviserEngagement::DISCIPLINES[$e->discipline] ?? $e->discipline, 'kind' => AdviserScope::SUBJECTS[$e->subject_type] ?? '', 'title' => $e->title,
            'company' => (string) $e->company?->name_ar, 'from' => $e->starts_on->toDateString(), 'until' => $e->ends_on->toDateString(), 'state' => self::say($e)];
    }

    private static function say(AdviserEngagement $e): string
    {
        return match (true) {
            $e->state !== 'standing' => AdviserEngagement::STATES[$e->state] ?? $e->state,
            $e->ends_on->lt(today()) => 'انتهت مدّتُه',
            $e->starts_on->isFuture() => 'يبدأ ' . $e->starts_on->toDateString(),
            ! AdviserRoom::isOpen($e) => 'مغلق: القدرةُ أُطفئت، أو نُقل الموضوعُ أو حُذف',
            $e->user?->isOpen() !== true => 'حسابُه موقوفٌ أو محذوف، فلا يفتح شيئاً',
            default => 'قائم',
        };
    }

    /** @return array<string, mixed> */
    public static function form(User $u, string $type, string $id): array
    {
        $of = AdviserScope::subject($u, $type, $id);
        abort_if($of === null, 404, \App\Support\Law\EntityScope::GONE);
        $sets = [];
        foreach ($of['companies'] as $c) $sets += self::choices($u, new AdviserEngagement(['subject_type' => $type, 'subject_id' => $of['id'], 'company_id' => $c]));

        return ['of' => $of, 'kind' => AdviserScope::SUBJECTS[$type], 'papers' => $sets, 'companies' => count($of['companies']) < 2 ? [] : \App\Models\Company::whereIn('id', $of['companies'])->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all()];
    }

    /** ما يُعرض ليُختار من الأوراق @return array<string, array{name: string, is_privileged: bool, needs_download: bool}> */
    private static function choices(User $u, AdviserEngagement $e): array
    {
        $there = $e->exists ? AdviserShare::where('engagement_id', $e->id)->whereIn('state', ['asked', 'standing'])->pluck('attachment_id')->flip()->all() : [];

        return AdviserScope::papers($u, $e)->reject(fn (Attachment $a) => isset($there[$a->id]))->map(fn (Attachment $a) => ['name' => AdviserDesk::name($a), 'is_privileged' => AdviserScope::isPrivileged($a),
            'needs_download' => ! in_array($a->mime, AttachmentService::INLINE_MIMES, true)])->all();
    }

    /** @return array<string, mixed> */
    public static function show(User $u, AdviserEngagement $e): array
    {
        $shares = $e->shares()->get()->filter(fn (AdviserShare $s) => AdviserDesk::knows($u, $s));
        $asked = AdviserDesk::waiting($e, $u);
        $files = DocumentPolicy::known(Attachment::whereIn('id', $shares->pluck('attachment_id')->all()), $u, 'attachments')->orderBy('id')->get()->keyBy('id');
        $opened = AdviserOpening::where('engagement_id', $e->id)->whereIn('share_id', $shares->pluck('id')->all())->orderByDesc('created_at')->orderByDesc('id')->limit(self::LAST)->get();
        $label = $shares->pluck('label', 'id');
        $questions = $e->questions()->get();
        $names = User::withTrashed()->whereIn('id', $shares->flatMap(fn (AdviserShare $s) => [$s->shared_by, $s->decided_by, $s->ended_by])->merge([$e->asked_by, $e->decided_by, $e->ended_by])->merge($questions->pluck('asked_by'))->filter()->unique()->all())->pluck('name', 'id');
        $who = fn (?string $id) => $id === null ? null : (string) ($names[$id] ?? 'حسابٌ محذوف');
        $subject = AdviserScope::subject($u, $e->subject_type, (string) $e->subject_id);
        $waits = ! $e->isOver() && ($e->state === 'asked' || $asked->isNotEmpty());
        $paper = fn (AdviserShare $s): array => ['id' => (string) $s->id, 'label' => $s->label, 'file' => ($a = $files[$s->attachment_id] ?? null) === null ? null : ['name' => AdviserDesk::name($a), 'url' => DocumentPolicy::allows($u, $a) ? route('att.dl', $a->id) : null],
            'state' => $s->state, 'state_label' => AdviserShare::STATES[$s->state], 'may_download' => $s->may_download, 'is_privileged' => $s->is_privileged, 'reason' => $s->reason, 'by' => $who($s->shared_by), 'decided_by' => $who($s->decided_by),
            'ended_by' => $who($s->ended_by), 'ended_reason' => $s->ended_reason];
        $mail = $e->user_id === null ? null : User::find($e->user_id);
        $sees = DocumentPolicy::opensPrivileged($u);
        $written = ! $sees ? [] : DocumentPolicy::known(Attachment::whereIn('id', $questions->pluck('attachment_id')->filter()->all()), $u, 'attachments')->orderBy('id')->get()->keyBy('id');

        return ['e' => self::brief($e) + ['email' => $e->email, 'purpose' => $e->purpose, 'asked_by' => $who($e->asked_by), 'decided_by' => $who($e->decided_by), 'ended_by' => $who($e->ended_by), 'ended_reason' => $e->ended_reason],
            'subject' => $subject, 'shares' => array_map($paper, $shares->values()->all()), 'waits' => $waits, 'seal' => $waits ? AdviserDesk::seal($e, $asked) : null, 'why' => $waits ? AdviserDesk::whyNot($u, $e, $asked) : null,
            'over' => $e->isOver(), 'standing' => $e->state === 'standing' && ! $e->isOver(), 'open' => AdviserRoom::isOpen($e), 'mail' => $mail !== null && ! AdviserAccount::isIn($mail) && AdviserDesk::mayEnter($e),
            'questions' => array_map(fn (AdviserQuestion $q): array => ['id' => (string) $q->id, 'body' => $q->body, 'by' => $who($q->asked_by), 'answer' => $q->answer, 'at' => $q->answered_at?->format('Y-m-d H:i')], $questions->where('kind', 'question')->whereNull('withdrawn_at')->values()->all()),
            'opinions' => $sees ? array_map(fn (AdviserQuestion $q): array => ['note' => $q->body, 'at' => $q->created_at?->format('Y-m-d H:i'), 'gone' => ($a = $written[$q->attachment_id] ?? null) === null, 'url' => $a !== null && DocumentPolicy::allows($u, $a) ? route('att.dl', $a->id) : null], $questions->where('kind', 'opinion')->values()->all()) : [],
            'opened' => array_map(fn (AdviserOpening $o): array => ['label' => (string) $label[$o->share_id], 'how' => $o->how === 'read' ? 'قرأها' : 'نزّلها', 'at' => $o->created_at->format('Y-m-d H:i'), 'ip' => $o->ip], $opened->values()->all()),
            'papers' => $e->isOver() ? [] : self::choices($u, $e)];
    }

    /** لصفحة القضية أو العقد أو الكيان: أوراقُها عند من، وهل له أن يسلّم غيرَها؟ null لمن لا شأنَ له @return ?array{url: string, rows: list<array<string, mixed>>} */
    public static function on(?User $u, string $type, string $id): ?array
    {
        if ($u === null || AdviserScope::denied($u) !== null || AdviserScope::subject($u, $type, $id) === null) return null;

        return ['url' => route('law.advisers.create', ['of' => $type, 'id' => $id]), 'rows' => AdviserScope::list($u)->filter(fn (AdviserEngagement $e) => $e->subject_type === $type && $e->subject_id === $id && ! $e->isOver())->map(self::brief(...))->values()->all()];
    }
}
