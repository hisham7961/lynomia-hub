<?php

namespace App\Support\Law;

use App\Models\LegalLetter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** ما يُقرأ عن مراسلةٍ فوق حقولها: من ينتظر من، وما رُدَّ به. وما يُعرض منها في ملفِّ الكيان. الشاشةُ والجوالُ يقرآن هنا */
final class LetterPage
{
    /** @return array<string, mixed>|null null لمن حُجب عنه الاتجاهُ أو الردّ: لا يُقال له من ينتظر من */
    public static function of(User $u, LegalLetter $l): ?array
    {
        $sees = fn (string $f) => hub_field_mode($u, LegalLetter::MODULE, $f) !== 'hide';
        if (! $sees('direction') || ! $sees('answersId') || ! $sees('status')) return null;
        $in = $l->direction === LegalLetter::IN;
        $say = fn (object $r) => ['id' => (string) $r->id, 'title' => $sees('title') ? (string) $r->title : LawDates::UNTITLED, 'on' => $sees('handedOn') && $r->handed_on ? substr((string) $r->handed_on, 0, 10) : null, 'url' => route('m.show', [LegalLetter::MODULE, $r->id])];
        $of = fn (string $col, ?string $id) => blank($id) ? collect() : hub_read(LegalLetter::MODULE, $u)?->where($col, $id)->orderByRaw('handed_on is null')->orderBy('handed_on')->orderBy('id')->limit(20)->get() ?? collect();
        $replies = $of('answers_id', (string) $l->id);
        $sent = $replies->filter(fn (object $r) => $r->handed_on !== null)->values();
        $waits = $sent->isEmpty() && in_array($l->status, [LegalLetter::RECEIVED, LegalLetter::SENT], true);
        $by = $sees('replyBy') ? $l->reply_by?->toDateString() : null;
        $first = $sent->isEmpty() ? null : $say($sent->get(0));

        return ['in' => $in, 'waits' => $waits, 'reads' => $sees('replyBy'), 'dates' => array_map(fn (array $d) => ['title' => $d['kind'], 'kind' => null, 'authority' => null, 'url' => null] + $d, LawDates::ofLetter($u, $l, ! $waits)),
            'answer' => $first, 'late' => $first && $first['on'] && $by !== null && $first['on'] > $by ? (int) CarbonImmutable::parse($by)->diffInDays(CarbonImmutable::parse($first['on'])) : 0,
            'more' => $sent->slice(1)->map($say)->values()->all(), 'drafts' => $replies->filter(fn (object $r) => $r->handed_on === null)->map($say)->values()->all(), 'about' => $of('id', $l->answers_id)->map($say)->values()->all(),
            'reply' => $waits && hub_can($u, LegalLetter::MODULE, 'a') ? self::replyTo($l, $sees) : null];
    }

    /** ما يُكتب في نموذج الردِّ ممّا يُعرف من الكتاب نفسِه @return array<string, string> */
    private static function replyTo(LegalLetter $l, \Closure $sees): array
    {
        return ['direction' => $l->direction === LegalLetter::IN ? LegalLetter::OUT : LegalLetter::IN, 'answersId' => (string) $l->id, 'companyId' => (string) $l->company_id] + array_filter([
            'title' => $sees('title') ? hub_fit('ردٌّ على: ' . $l->title, 300) : null, 'authority' => $sees('authority') ? $l->authority : null, 'caseId' => $sees('caseId') ? $l->case_id : null]);
    }

    /**
     * المراسلاتُ التي لم تُغلق لشركاتِ كيان، كما يقرؤها هذا الحساب. وما له موعدٌ أولاً.
     *
     * @param  Collection<int, \App\Models\Company>  $companies
     * @return ?array{rows: list<array<string, mixed>>, open: int, closed: int, dates: list<array<string, mixed>>} null لمن لا يقرؤها، أو حُجبت عنه حالُها
     */
    public static function ofCompanies(User $u, Collection $companies): ?array
    {
        $q = hub_read(LegalLetter::MODULE, $u)?->whereIn('company_id', $companies->pluck('id')->all());
        $hide = fn (string $f) => hub_field_mode($u, LegalLetter::MODULE, $f) === 'hide';
        if (! $q || $hide('status')) return null;
        $open = (clone $q)->where('status', '!=', LegalLetter::CLOSED)->orderByRaw('reply_by is null')->orderBy('reply_by')->orderByDesc('created_at')->orderBy('id')->get();
        $done = LegalLetter::answered($open->pluck('id')->map('strval')->all());
        $say = fn (object $r) => ['id' => (string) $r->id, 'title' => $hide('title') ? LawDates::UNTITLED : (string) $r->title, 'url' => route('m.show', [LegalLetter::MODULE, $r->id]),
            'status' => $hide('answersId') || ! isset($done[$r->id]) ? $r->status : 'رُدَّ عليها',
            'about' => implode('، ', array_filter([$hide('direction') ? null : $r->direction, $hide('kind') ? null : $r->kind, $hide('authority') ? null : $r->authority]))];

        return ['rows' => $open->map($say)->all(), 'open' => $open->count(), 'closed' => $q->count() - $open->count(), 'dates' => $open->flatMap(fn (object $r) => LawDates::ofLetter($u, $r, isset($done[$r->id])))->all()];
    }
}
