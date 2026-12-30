<?php

namespace App\Support\Insights\Duties;

use App\Models\Attachment;
use App\Models\EvidenceLink;
use App\Models\User;
use App\Support\Collaboration\AttachmentService;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\RecordCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **أدلّةُ سجلّاتٍ كثيرةٍ بقراءةٍ واحدة، وأيُّها قائم.** القولُ والتقديرُ لا يُعدّان دليلاً هنا، وكذلك ما سُحب أو انتهى أو
 * تغيّر مصدرُه. والحكمُ واحدٌ لكلِّ القرّاء؛ أمّا اسمُ الوثيقة فلمن يراها (`Evidence::read`).
 */
final class Proof
{
    /**
     * @param  list<string>  $ids
     * @return array<string, list<array{stands: bool, until: ?string, on: string, why: ?string}>>
     */
    public static function of(string $module, array $ids): array
    {
        $out = array_fill_keys($ids, []);
        foreach (array_chunk($ids, 500) as $some) {
            $links = EvidenceLink::where('module', $module)->whereIn('record_id', $some)->whereNull('withdrawn_at')->where('role', 'supports')
                ->whereIn('kind', Evidence::CHECKABLE)->orderBy('created_at')->orderBy('id')->get();
            if ($links->isEmpty()) continue;
            $stale = Evidence::staleMany($links);
            // وثيقةٌ مسجَّلةٌ لها تاريخُ انتهائها، فإن لم يُكتب مع الإسناد فهو تاريخُ الدليل
            $docs = DB::table('documents')->whereIn('id', $links->where('source_module', 'files')->pluck('source_id')->unique()->values())->pluck('expiry', 'id');
            foreach ($links as $e) {
                $until = $e->valid_until?->toDateString() ?? ($e->source_module === 'files' && filled($docs[$e->source_id] ?? null) ? substr((string) $docs[$e->source_id], 0, 10) : null);
                $why = $stale[$e->id] ?? ($until !== null && $until < today()->toDateString() ? 'انتهت صلاحيته في ' . $until : null);
                $out[(string) $e->record_id][] = ['stands' => $why === null, 'until' => $until, 'on' => ($e->seen_on ?? $e->created_at)->toDateString(), 'why' => $why];
            }
        }

        return $out;
    }

    /** السجلّاتُ التي يُسند إليها دليلٌ من هنا */
    public const MODULES = ['compliance', 'obligations', 'issues'];

    /** أيُسند هذا المستخدمُ دليلاً إلى هذا السجلّ؟ بابُ الإرفاق القائم نفسُه */
    public static function mayAttach(?User $u, string $module, Model $record): bool
    {
        return $u !== null && ! hub_is_client($u) && in_array($module, self::MODULES, true) && (hub_can($u, $module, 'e') || hub_can($u, $module, 'attach'))
            && CompanyFeatures::on(DutyBook::FEATURE, RecordCompany::of($module, $record))
            && hub_scope($record->newQuery(), $module, $u)->whereKey($record->getKey())->exists();
    }

    /** أيكتب الموعدَ القادم؟ لمن يملك تعديلَ حقله @return bool */
    public static function mayMove(User $u, string $module, Model $record): bool
    {
        return isset(DutyBook::SOURCES[$module]) && hub_can($u, $module, 'e') && ! hub_needs_approval($u, $module, 'e') && hub_field_mode($u, $module, 'due') === '' && self::mayAttach($u, $module, $record);
    }

    /**
     * يرفع ملفّاً ويسنده دليلاً بتاريخه وسريانه، وينقل الموعدَ إن كتب صاحبُه موعداً تالياً. كلُّه أو لا شيء.
     *
     * @param  array{issued_at?: ?string, valid_until?: ?string, note?: ?string, next_due?: ?string}  $in
     */
    public static function upload(User $u, string $module, Model $record, UploadedFile $file, array $in): EvidenceLink
    {
        abort_unless(self::mayAttach($u, $module, $record), 403, 'إسنادُ الدليل يحتاج تعديلَ السجلّ أو صلاحيةَ «إرفاق الملفات»');
        $next = filled($in['next_due'] ?? null) ? (string) $in['next_due'] : null;
        abort_if($next !== null && ! self::mayMove($u, $module, $record), 403, 'نقلُ الموعد يحتاج تعديلَ السجلّ');

        // الملفُّ نفسُه مرّتين نقرةٌ مكرّرة لا دليلٌ ثانٍ
        $same = EvidenceLink::where('module', $module)->where('record_id', $record->getKey())->whereNull('withdrawn_at')
            ->where('source_module', 'attachments')->where('source_value', (string) hash_file('sha256', $file->getRealPath()))->pluck('source_id');
        if (Attachment::query()->whereIn('id', $same)->exists()) throw ValidationException::withMessages(['file' => 'هذا الملفُّ نفسُه مُسنَدٌ إلى السجلّ. اسحبه أوّلاً إن أردت تغييرَ تاريخه.']);

        return DB::transaction(function () use ($u, $module, $record, $file, $in, $next) {
            [$a] = AttachmentService::attach($module, (string) $record->getKey(), [$file], ['note' => $in['note'] ?? null, 'issued_at' => $in['issued_at'] ?? null, 'expires_at' => $in['valid_until'] ?? null]);
            $e = Evidence::attachFile($u, $module, $record, $a, ['valid_until' => $in['valid_until'] ?? null, 'seen_on' => $in['issued_at'] ?? null, 'statement' => $in['note'] ?? null]);
            if ($next !== null) $record->update(['due' => $next] + ($module === 'compliance' ? ['renewed_at' => today()] : []));

            return $e;
        });
    }

    public static function stands(string $module, string $id): bool
    {
        return in_array(true, array_column(self::of($module, [$id])[$id], 'stands'), true);
    }
}
