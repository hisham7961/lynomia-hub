<?php

namespace App\Support\Finance\Closing;

use App\Models\FinDocument;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **ما أُقفل لا يُكتب فيه من أيّ باب** — القفلُ على النموذج نفسِه، فيسري على الشاشة وواجهة البرمجة والجوال والاستيراد
 * وتنفيذ الموافقات والمجدول واستعادة السلّة والنسخ، وعلى كلِّ بابٍ يُضاف بعدها.
 *
 * - القيدُ والمستندُ المؤرَّخان في فترةٍ أقفلتها الشركة: لا يُنشآن ولا يُعدَّلان ولا يُحذفان ولا يُستعادان، ولا يُنقل إليها تاريخُ غيرهما.
 * - ودفعةٌ اليومَ على فاتورةٍ من فترةٍ مقفلة تبقى ممكنة: تكتب المدفوعَ والحالةَ لا أصلَ المستند، وقيدُها في يومٍ مفتوح (`JournalPosting::openDate`).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Closing/ClosingGuard.php
 */
final class PeriodLock
{
    public const TABLE = 'books_closings';
    public const CLOSED = 'closed';

    /** ما يقوله المستند: تبديلُ شيءٍ منه تبديلٌ لفترةٍ وُقّع عليها */
    private const SAYS = ['date', 'company_id', 'kind', 'doc_no', 'partner', 'client_id', 'project_id', 'service_id', 'amount', 'tax', 'total', 'currency', 'cat', 'cc_id'];

    /** آخرُ يومٍ أقفلته هذه الشركة، أو null. و`$held` لمن يكتب: يقرأ ما اعتُمد بعد بدء معاملته، ولا يُعتمد إقفالٌ حتى تنتهي */
    public static function through(?string $companyId, bool $held = false): ?string
    {
        if (blank($companyId) || ! SchemaCache::hasTable(self::TABLE)) return null;
        $d = DB::table(self::TABLE)->where('company_id', $companyId)->where('state', self::CLOSED)->when($held, fn ($q) => $q->sharedLock())->max('through');

        return $d === null ? null : substr((string) $d, 0, 10);
    }

    public static function register(): void
    {
        foreach ([JournalEntry::class, FinDocument::class] as $class) {
            $class::saving(self::saving(...));
            $class::deleting(self::standing(...));
            $class::restoring(self::standing(...));
        }
        JournalLine::saving(self::line(...));
        JournalLine::deleting(self::line(...));
    }

    /** لمن يحفظ بلا أحداث (`saveQuietly`): يُسأل قبل الحفظ، وما لا قفلَ عليه يمرّ */
    public static function check(Model $m): void
    {
        match (true) {
            $m instanceof JournalEntry, $m instanceof FinDocument => self::saving($m),
            $m instanceof JournalLine => self::line($m),
            default => null,
        };
    }

    private static function saving(Model $m): void
    {
        if ($m->exists && ! self::rewrites($m)) return;
        if ($m->exists) self::refuse((string) $m->getOriginal('company_id'), $m->getOriginal('date'));
        self::refuse((string) $m->getAttribute('company_id'), $m->getAttribute('date'));
    }

    private static function standing(Model $m): void
    {
        self::refuse((string) $m->getOriginal('company_id'), $m->getOriginal('date'));
    }

    private static function line(JournalLine $l): void
    {
        if (JournalEntry::$posting) return;   // قيدٌ آليٌّ فُحص تاريخُه قبل أن تُكتب سطورُه
        // قيدُه الآن وقيدُه قبل هذا الحفظ: نقلُ السطر يغيّرهما معاً
        foreach (DB::table('journal_entries')->whereIn('id', array_filter([$l->entry_id, $l->getOriginal('entry_id')]))->orderBy('id')->get(['company_id', 'date']) as $e) self::refuse((string) $e->company_id, $e->date);
    }

    /** أيُبدّل هذا الحفظُ أصلَ السجلّ؟ القيدُ كلُّه أصل، والمستندُ ما في `SAYS` ودخولُه في الحساب أو خروجُه منه */
    private static function rewrites(Model $m): bool
    {
        if ($m instanceof JournalEntry) return $m->isDirty();
        $dead = (array) config('hub.fin.dead', []);
        $was = in_array((string) $m->getOriginal('state'), $dead, true);

        return $m->isDirty(self::SAYS) || $was !== in_array((string) $m->getAttribute('state'), $dead, true);
    }

    private static function refuse(string $companyId, mixed $day): void
    {
        if ($day === null || $day === '' || $companyId === '') return;
        $day = Carbon::parse($day)->toDateString();
        if (($closed = self::through($companyId, true)) === null || $day > $closed) return;
        throw ValidationException::withMessages(['date' => "تاريخُه {$day}، ودفاترُ الشركة مقفلةٌ حتى {$closed}. اختر تاريخاً بعده، أو اطلب إعادةَ فتح الفترة"]);
    }
}
