<?php

namespace App\Support\Insights\Duties\Filings;

use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\User;
use App\Support\Law\EntityScope;
use App\Support\Platform\SchemaCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** ما يفعله الشخصُ في تقديمات سجلٍّ من صفحته، وما يُعرض له منها */
final class FilingActions
{
    /** @param array<string, mixed> $in @return string ما يُقال له */
    public static function run(User $u, string $itemId, string $do, array $in, ?UploadedFile $file): string
    {
        if ($do === 'open') {
            FilingDesk::open($u, $itemId, $in, $file);

            return 'فُتح التقديم. أكمله ثم أرسله للقرار.';
        }
        $f = ComplianceFiling::where('item_id', $itemId)->findOr(hub_str($in['filing'] ?? null), fn () => abort(404));
        abort_if(FilingBook::item($u, $itemId) === null && ! ($do === 'drop' && FilingBook::leaves($u, $f)), 404);
        $why = hub_str($in['why'] ?? null);
        if (in_array($do, ['record', 'receipt'], true) && $file === null) throw ValidationException::withMessages(['file' => 'ارفع إيصالَ الجهة. لا يُسجَّل تقديمٌ بلا إيصال.']);

        switch ($do) {
            case 'amend': FilingDesk::amend($u, $f, $in, $file); return 'فُتح تصحيحٌ للفترة نفسِها، وبقي ما قُدّم كما هو.';
            case 'write': FilingDesk::write($u, $f, $in, $file); return 'حُفظ. أرسله للقرار حين يكتمل.';
            case 'send': FilingDesk::send($u, $f); return 'أُرسل للقرار. يعتمده من لم يكتب فيه.';
            case 'approve': FilingDesk::approve($u, $f, hub_str($in['seen'] ?? null)); return 'اعتُمد. قدّمه عند الجهة، ثم سجّل يومَه وإيصالَه.';
            case 'return': FilingDesk::giveBack($u, $f, $why); return 'أُعيد إلى الإعداد.';
            case 'record': assert($file !== null); FilingDesk::record($u, $f, $file, $in); return 'سُجّل التقديمُ بإيصاله.';
            case 'receipt': assert($file !== null); FilingDesk::replaceReceipt($u, $f, $file, $in); return 'حُفظ الإيصالُ البديل.';
            case 'answer': FilingDesk::answered($u, $f, $in); return 'حُفظ جوابُ الجهة.';
            case 'drop': FilingDesk::drop($u, $f, $why); return 'تُرك التقديم، وبقي سببُه.';
            default: abort(422);
        }
    }

    /**
     * لوحُ التقديمات في صفحة السجلّ، أو null لمن لا يراه.
     *
     * @return array{item: ComplianceItem, rows: list<array<string, mixed>>, writes: bool, entity: ?string, open: bool, applying: array<string, string>, forms: array<string, array{seen: string, why: ?string, decides: bool, lacks: list<string>, applying: array<string, string>, raw: ComplianceFiling, stuck: ?string, veiled: bool}>, private: bool}|null
     */
    public static function panel(?User $u, ComplianceItem $row): ?array
    {
        $i = $u === null || $row->trashed() ? null : FilingBook::item($u, (string) $row->id);
        if ($u === null || $i === null) return null;
        $rows = FilingBook::ofItem($u, $i);
        $writes = FilingBook::writes($u, $i);
        $decides = FilingBook::decides($u, $i);
        $e = $writes ? EntityScope::forCompany($u, (string) $i->company_id) : null;
        $private = EntityScope::privateOfFiled($u);
        $forms = [];
        $live = array_column(array_filter($rows, fn (array $r) => in_array($r['state'], ['draft', 'waiting', 'approved'], true)), 'id');
        foreach (ComplianceFiling::whereIn('id', $live)->orderBy('id')->get() as $f) {
            $forms[$f->id] = ['seen' => FilingBook::seen($f, $i), 'why' => $decides && $f->state === 'waiting' ? FilingDesk::whyNotApprove($u, $f, $i) : null, 'decides' => $decides, 'lacks' => FilingDesk::lacks($f, $i),
                'applying' => $writes ? FilingBook::applying($u, (string) $i->company_id, $f->day()) : [], 'raw' => $f,
                'stuck' => $writes && $f->state === 'approved' ? FilingDesk::whyNotRecord($u, $f, $i) : null, 'veiled' => FilingBook::veiled($f, in_array($f->legal_entity_id, $private, true))];
        }

        return ['item' => $i, 'rows' => $rows, 'writes' => $writes, 'entity' => $e === null ? null : EntityScope::name($u, $e), 'open' => $live !== [], 'applying' => $writes && $live === [] ? FilingBook::applying($u, (string) $i->company_id, today()->toDateString()) : [], 'forms' => $forms, 'private' => $e !== null && in_array((string) $e->id, $private, true)];
    }

    /** ما اعتُمد على سجلٍّ ثم أُوقفت تقديماتُ شركته: يمنع حذفَه، فيُترك بسببه، ولا يُعرض غيرُ ذلك @return list<array{id: string, from: string, to: string, state: string}> */
    public static function stranded(?User $u, ComplianceItem $row): array
    {
        if ($u === null || $row->trashed() || ! SchemaCache::hasTable('compliance_filings') || FilingBook::item($u, (string) $row->id) !== null) return [];
        $open = ComplianceFiling::where('item_id', $row->id)->where('company_id', $row->company_id)->where('state', 'approved')->orderBy('id')->get()->filter(fn (ComplianceFiling $f) => FilingBook::leaves($u, $f));

        return array_values($open->map(fn (ComplianceFiling $f) => ['id' => (string) $f->id, 'from' => (string) $f->period_from->toDateString(), 'to' => (string) $f->period_to->toDateString(), 'state' => $f->state])->all());
    }

    /**
     * ما ينتظر هذا الشخصَ نفسَه: قرارُه فيما لم يكتبه، وما عليه بعد القرار.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{0: array<string, mixed>, 1: string}>
     */
    public static function mine(User $u, array $rows, string $company): array
    {
        $act = array_filter($rows, fn (array $r) => $r['needs'] !== null && $r['state'] !== 'draft' && ! $r['moved'] && ! $r['gone'] && $r['basis']['says'] !== FilingBook::PRIVATE);
        if ($act === []) return [];
        [$writes, $approves] = [FilingBook::writesIn($u, $company), FilingBook::decidesIn($u, $company)];
        $open = [];
        foreach (ComplianceFiling::whereIn('id', $approves ? array_column(array_filter($act, fn (array $r) => $r['state'] === 'waiting'), 'id') : [])->orderBy('id')->get()->take(50) as $f) {
            $i = $f->item()->get()->get(0);
            if ($i !== null && FilingDesk::whyNotApprove($u, $f, $i) === null) $open[(string) $f->id] = true;
        }
        $out = [];
        foreach ($act as $r) {
            if ($r['state'] === 'waiting') {
                if (isset($open[$r['id']])) $out[] = [$r, 'اقرأه واعتمده أو أعده'];
            } elseif ($writes) $out[] = [$r, match (true) {
                $r['state'] !== 'approved' => 'ارفع إيصالاً بديلاً',
                $r['needs'] === FilingBook::FILE_IT => 'قدّمه وسجّل إيصالَه',
                default => 'أعده إلى الإعداد',
            }];
        }

        return $out;
    }
}
