<?php

namespace App\Support\Platform\Outward;

use App\Models\Attachment;
use App\Models\ClientMembership;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\OutwardDecision as Decision;
use App\Models\Ticket;

/**
 * ما يصل عميلاً في بوّابته بلا رسالة: وثيقةٌ صارت له، وملفٌّ وُضع عليها، وردٌّ يقرؤه، وعضويةٌ تفتح له ما لعميله. يُكتب من فعلها
 * (`Outward::shown`) ولا يوقَف شيء. وما كتبه العميلُ نفسُه ليس قرارَنا. ولا يُكتب في السجل عنوانٌ ولا نصّ.
 */
final class PortalDoor
{
    public static function document(Document $d, bool $made): void
    {
        if (self::seen($d) && ($made || $d->wasChanged(['audience', 'client_id', 'att_id', 'link', 'deleted_at']))) {
            self::said('وثيقةٌ صارت لعميل', $d, $d->client_id . '|' . $d->att_id . '|' . $d->link);
        }
    }

    public static function file(Attachment $f, bool $made): void
    {
        if ($f->module !== Document::MODULE || $f->deleted_at !== null || ! ($made || $f->wasChanged(['checksum', 'deleted_at']))) return;
        $d = Document::query()->whereKey($f->record_id)->first(['id', 'audience', 'client_id']);
        if ($d !== null && self::seen($d)) self::said('ملفٌّ على وثيقةِ عميل', $d, $d->client_id . '|' . $f->checksum);
    }

    public static function comment(Comment $c, bool $made): void
    {
        if ($c->internal || ! ($made || $c->wasChanged(['body', 'internal', 'att'])) || ! self::reaches($c)) return;
        self::said($c->module === Ticket::MODULE ? 'ردٌّ على تذكرةِ عميل' : 'رسالةٌ إلى عميل', $c, $c->body . '|' . $c->att);
    }

    /** والمدعوُّ يقبل الدعوةَ بنفسه: القرارُ قرارُ من دعاه */
    public static function member(ClientMembership $m, bool $made): void
    {
        if (in_array($m->status, ['invited', 'active'], true) && ($made || $m->getOriginal('status') === 'suspended')) {
            self::said('فتحُ البوّابة لعضو', $m, $m->client_id . '|' . $m->user_id, Decision::STANDING);
        }
    }

    private static function seen(Document $d): bool
    {
        return filled($d->client_id) && in_array($d->audience, Document::CLIENT_AUDIENCES, true);
    }

    private static function reaches(Comment $c): bool
    {
        if ($c->module === Ticket::MODULE) return Ticket::query()->whereKey($c->record_id)->whereNotNull('client_id')->exists();

        return filled($c->conversation_id) && Conversation::query()->whereKey($c->conversation_id)->where(fn ($q) => $q->whereIn('audience', Document::CLIENT_AUDIENCES))->exists();
    }

    private static function said(string $what, Document|Comment|ClientMembership $about, string $print, string $as = Decision::PERSON): void
    {
        if (! hub_is_client()) Outward::shown($what, $about, $print, $as);
    }
}
