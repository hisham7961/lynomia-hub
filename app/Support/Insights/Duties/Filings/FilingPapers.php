<?php

namespace App\Support\Insights\Duties\Filings;

use App\Models\Attachment;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Law\EntityScope;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * أوراقُ التقديمات وإيصالاتُها وقيودُها: للشركة التي قُدّم عنها، لا لمن صار له السجلُّ الذي هي عليه. وما فيه بيانٌ خاصٌّ من ملفّ الكيان لا
 * يُفتح إلا لمن يراه، ككلام التقديم نفسِه. تسأله `DocumentPolicy` و`Privilege::audits`، فيسري على كلِّ بابٍ يسألهما.
 */
final class FilingPapers
{
    private const TABLE = 'compliance_filing_papers';

    /** قيودٌ على سجلِّ امتثالٍ تصف تقديماً أو دليلاً، لا السجلَّ نفسَه. وما يسمّي ورقةً يحمل معرّفَها (`trail`) */
    private const ENTRIES = [FilingDesk::AUDIT, Evidence::AUDIT_ACTION, TwoPeople::AUDIT_OWNER_SELF];

    /** @var array<string, array{company: string, entity: string, private: bool, away: bool}|null> ما قُرئ لقائمةٍ تُسأل ورقةً ورقة */
    private static array $memo = [];

    /** @var array<string, list<string>> قارئٌ ⇒ كياناتٌ يرى خاصَّها، ما دامت قائمةٌ تُقرأ */
    private static array $sees = [];

    public static function on(): bool
    {
        return SchemaCache::hasTable(self::TABLE);
    }

    // ── الكتابة: من `FilingDesk` وحدَه ──

    public static function keep(ComplianceFiling $f, string $attachment, bool $private): void
    {
        if (! self::on()) return;
        // نصٌّ استُخرج منها أو فُهرس وهي مفتوحة يُمحى الآن
        if ($private && (self::facts([$attachment])[$attachment]['private'] ?? true) === false && ($a = Attachment::withTrashed()->find($attachment)) !== null) Privilege::unread($a);
        DB::table(self::TABLE)->upsert([['id' => $attachment, 'filing_id' => $f->id, 'item_id' => $f->item_id, 'company_id' => $f->company_id, 'legal_entity_id' => $f->legal_entity_id, 'private' => $private, 'created_at' => now(), 'updated_at' => now()]], ['id'], ['private', 'updated_at']);
        DocumentPolicy::forget($attachment);
    }

    public static function isPrivate(?string $attachment): bool
    {
        return $attachment !== null && (self::fact($attachment)['private'] ?? false);
    }

    // ── لمن هي ──

    /** @param list<string> $ids @return array<string, string> ما هو منها من تقديمٍ ⇒ شركتُه */
    public static function companies(array $ids): array
    {
        return array_column(self::rows($ids), 'company_id', 'id');
    }

    /** أهذه الورقةُ ممّا لا يعرف به هذا القارئ؟ */
    public static function held(User $u, string $id): bool
    {
        $p = self::fact($id);
        if ($p === null) return false;
        $mine = hub_company_ids($u);
        if ($mine !== null && ! in_array($p['company'], $mine, true) || $p['away'] && ! ModuleGate::isWhole($u)) return true;

        return $p['private'] && ! in_array($p['entity'], self::isOutward() ? [] : self::$sees[(string) $u->id] ?? EntityScope::privateOfFiled($u), true);
    }

    /** أيجوز أن تخرج من النظام؟ */
    public static function stays(string $id): bool
    {
        $p = self::fact($id);

        return $p !== null && ($p['private'] || $p['away']);
    }

    /** قائمةٌ ستُسأل ورقةً ورقة: تُقرأ مرّة @param list<string> $ids */
    public static function prime(array $ids): void
    {
        self::$sees = [];
        self::$memo = self::facts($ids);
        $u = auth()->user();
        if (array_filter(self::$memo, fn (?array $p) => $p !== null && $p['private']) !== [] && $u instanceof User) self::$sees[(string) $u->id] = EntityScope::privateOfFiled($u);
    }

    public static function forget(?string $id = null): void
    {
        self::$sees = [];
        if ($id === null) self::$memo = [];
        else unset(self::$memo[$id]);
    }

    /** بلا ما لا يعرف به هذا القارئ */
    public static function known($q, ?User $u)
    {
        if ($u === null) return self::outward($q);
        if (! self::on()) return $q;

        return $q->whereNotIn('attachments.id', self::heldFrom($u)->select('fp.id'));
    }

    /** أوراقٌ لا يعرف بها هذا القارئ */
    private static function heldFrom(User $u): \Illuminate\Database\Query\Builder
    {
        [$mine, $whole, $sees] = [hub_company_ids($u), ModuleGate::isWhole($u), self::isOutward() ? [] : EntityScope::privateOfFiled($u)];

        return self::table()->where(fn ($w) => $w->where(fn ($p) => $p->where('fp.private', true)->whereNotIn('fp.legal_entity_id', $sees))
            ->when($mine !== null, fn ($x) => $x->orWhereNotIn('fp.company_id', $mine))->when(! $whole, fn ($x) => $x->orWhere(fn ($a) => self::away($a))));
    }

    /** بلا ما لا يخرج من النظام لأحد */
    public static function outward($q)
    {
        return self::on() ? $q->whereNotIn('attachments.id', self::table()->where(fn ($w) => $w->where('fp.private', true)->orWhere(fn ($a) => self::away($a)))->select('fp.id')) : $q;
    }

    /** ورقةُ تقديمٍ لم يعد سجلُّها في شركته: يفتحها من يقرأ سجلَّ تقديمات الشركة، والباقي على `DocumentPolicy` */
    public static function opensAway(?User $u, Attachment $a): bool
    {
        $p = $u === null ? null : self::fact((string) $a->id);

        return $u !== null && $p !== null && ($p['away'] || ComplianceItem::whereKey($a->record_id)->doesntExist()) && ModuleGate::isWhole($u) && FilingBook::companies($u, [$p['company']]) !== [];
    }

    /** بلا قيودِ ما كان عن شركةٍ لا يصل إليها هذا القارئ، ولا ما يسمّي ورقةً لا يعرف بها */
    public static function audits($q, ?User $u)
    {
        if ($u !== null && self::on()) $q = $q->whereNotExists(self::heldFrom($u)->selectRaw('1')->where('audits.module', ComplianceItem::MODULE)->whereColumn('fp.id', 'audits.after->doc'));
        $mine = hub_company_ids($u);
        $whole = $u !== null && ModuleGate::isWhole($u);
        if ($mine === null && $whole || ! SchemaCache::hasColumn('audits', 'company_id')) return $q;

        return $q->whereNot(fn ($w) => $w->whereNotNull('audits.module')->where('audits.module', ComplianceItem::MODULE)->whereIn('audits.action', self::ENTRIES)->whereNotNull('audits.company_id')
            ->where(fn ($x) => $x->when($mine !== null, fn ($c) => $c->whereNotIn('audits.company_id', $mine))
                ->when(! $whole, fn ($c) => $c->orWhereNotExists(fn ($i) => $i->selectRaw('1')->from('compliance_items as filed_on')->whereColumn('filed_on.id', 'audits.record_id')->whereColumn('filed_on.company_id', 'audits.company_id')))));
    }

    /** ورقةُ تقديمٍ في قيدٍ تُعرف بمعرّفها: الاسمُ الواحد لورقتين في شركتين @param array<string, mixed> $extra @return array<string, mixed> */
    public static function trail(Attachment $a, array $extra): array
    {
        return self::fact((string) $a->id) === null ? $extra : ['after' => ['doc' => (string) $a->id] + (array) ($extra['after'] ?? [])] + $extra;
    }

    // ── داخلي ──

    /** مفتاحُ تكاملٍ لا يرى الخاصَّ، أيّاً كان صاحبُه */
    private static function isOutward(): bool
    {
        return request()->attributes->has('api_token');
    }

    private static function table(): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABLE . ' as fp')->leftJoin('compliance_items as filed_on', 'filed_on.id', '=', 'fp.item_id');
    }

    /** نُقل سجلُّه إلى شركةٍ أخرى، أو لم يبقَ له سجلّ */
    private static function away($q): void
    {
        $q->whereNull('filed_on.company_id')->orWhereColumn('filed_on.company_id', '!=', 'fp.company_id');
    }

    /** @param list<string> $ids @return list<\stdClass> */
    private static function rows(array $ids): array
    {
        if ($ids === [] || ! self::on()) return [];
        $out = [];
        foreach (array_chunk($ids, 500) as $some) array_push($out, ...self::table()->whereIn('fp.id', $some)->orderBy('fp.id')->get(['fp.*', 'filed_on.company_id as now_of'])->all());

        return $out;
    }

    /** @param list<string> $ids @return array<string, array{company: string, entity: string, private: bool, away: bool}|null> */
    private static function facts(array $ids): array
    {
        $out = array_fill_keys($ids, null);
        foreach (self::rows($ids) as $r) $out[(string) $r->id] = ['company' => (string) $r->company_id, 'entity' => (string) $r->legal_entity_id, 'private' => (bool) $r->private, 'away' => (string) $r->now_of !== (string) $r->company_id];

        return $out;
    }

    /** @return array{company: string, entity: string, private: bool, away: bool}|null */
    private static function fact(string $id): ?array
    {
        return array_key_exists($id, self::$memo) ? self::$memo[$id] : self::facts([$id])[$id] ?? null;
    }
}
