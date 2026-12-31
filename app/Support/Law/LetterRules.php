<?php

namespace App\Support\Law;

use App\Models\Document;
use App\Models\LegalCase;
use App\Models\LegalLetter;
use App\Support\Documents\Privilege;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\RecordCompany;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Documents/{CorrespondenceThread,CorrespondenceVocabulary}.php
 *
 * ما لا يصحّ في مراسلة. يُسأل عند كلِّ حفظ. «مرسلة» و«مستلمة» قولٌ عن الجهة لا عنّا، فلا يُكتبان بلا يومٍ وما يثبته. وموعدُ الردِّ من
 * الكتاب نفسِه: لا يُحسب هنا.
 */
final class LetterRules
{
    /** سلسلةُ «ردٌّ على» لا تطول إلى غير حدّ */
    private const CHAIN = 60;

    /** ما يصحّ من الأحوال لكلِّ اتجاه */
    public const STATES = [LegalLetter::IN => [LegalLetter::RECEIVED, LegalLetter::CLOSED], LegalLetter::OUT => [LegalLetter::DRAFT, LegalLetter::SENT, LegalLetter::CLOSED]];

    public static function check(LegalLetter $l): void
    {
        $company = (string) $l->company_id;
        $in = $l->direction === LegalLetter::IN;
        $states = self::STATES[(string) $l->direction] ?? null;
        [$dated, $handed, $reply] = [$l->letter_on?->toDateString(), $l->handed_on?->toDateString(), $l->reply_by?->toDateString()];
        if (blank($l->status)) $l->status = $in ? LegalLetter::RECEIVED : ($handed === null ? LegalLetter::DRAFT : LegalLetter::SENT);
        $moved = $l->isDirty(['company_id', 'deleted_at']);   // وما عاد من السلة يُسأل كما لو كُتب الآن
        $bound = $l->exists && $l->isDirty(['company_id', 'direction', 'handed_on']) && LegalLetter::where('answers_id', $l->id)->exists();

        $wrong = array_filter([
            'companyId' => match (true) {
                $company === '' => 'اختر الشركةَ صاحبةَ المراسلة.',
                ! $moved => null,
                ! CompanyFeatures::on(EntityScope::FEATURE, $company) => 'المراسلاتُ غيرُ مفعَّلةٍ لهذه الشركة.',
                $bound && $l->isDirty('company_id') => 'على هذه المراسلة ردٌّ مسجَّل، فلا تُنقل إلى شركةٍ أخرى.',
                default => null,
            },
            'direction' => match (true) {
                $states === null => 'اختر: واردةٌ أم صادرة.',
                $bound && $l->isDirty('direction') => 'على هذه المراسلة ردٌّ مسجَّل، فلا يتغيّر اتجاهُها.',
                default => null,
            },
            'status' => $states !== null && ! in_array($l->status, $states, true)
                ? ($in ? 'الواردةُ «مستلمة» أو «مغلقة».' : 'الصادرةُ «مسودة» أو «مرسلة» أو «مغلقة».') : null,
            'handedOn' => match (true) {
                $handed > today()->toDateString() => 'هذا اليومُ لم يأتِ بعد.',
                $handed === null && $in => 'اكتب يومَ وصولها.',
                $handed === null && $l->status === LegalLetter::SENT => 'اكتب يومَ إرسالها.',
                $handed === null && $bound => 'سُجِّل ردُّ الجهة عليها، فيومُ إرسالها يبقى.',
                $handed !== null && $l->status === LegalLetter::DRAFT => 'المسودةُ لم تُرسل بعد. امسح يومَ الإرسال، أو اجعل حالَها «مرسلة».',
                $handed !== null && $dated !== null && $handed < $dated => 'هذا اليومُ قبل تاريخ الكتاب نفسِه.',
                default => null,
            },
            'proof' => match (true) {
                filled($l->proof) => null,
                $in && blank($l->ref_no) && blank($l->document_id) => 'اكتب رقمَ الكتاب أو من سلّمه، أو اختره من الملفات.',
                ! $in && $handed !== null => 'اكتب ما يثبت إرسالها: رقمَ الإيصال أو القيد لدى الجهة.',
                default => null,
            },
            'replyBy' => $reply !== null && $dated !== null && $reply < $dated ? 'موعدُ الردِّ قبل تاريخ الكتاب نفسِه.' : null,
            'answersId' => $moved || $l->isDirty(['answers_id', 'direction']) ? self::answers($l, $company) : null,
            'caseId' => ($moved || $l->isDirty('case_id')) && filled($l->case_id) && ! RecordCompany::admits(LegalCase::MODULE, (string) $l->case_id, $company) ? 'اختر قضيةً من الشركة نفسِها.' : null,
            'documentId' => ($moved || $l->isDirty('document_id')) && filled($l->document_id) ? self::paper((string) $l->document_id, $company) : null,
        ]);
        if ($wrong !== []) throw ValidationException::withMessages($wrong);
    }

    /** ما رُدَّ عليه لا يُحذف: يُغلق */
    public static function mayDelete(LegalLetter $l): void
    {
        if (LegalLetter::where('answers_id', $l->id)->exists()) throw ValidationException::withMessages(['title' => 'على هذه المراسلة ردٌّ مسجَّل، فلا تُحذف. أغلقها إن انتهى أمرُها.']);
    }

    /** لا تخرج ورقةٌ سريةٌ مهنياً مع كتابٍ إلى جهة، ولا يذكرها كتابٌ يقرؤه غيرُ أهلها */
    private static function paper(string $id, string $company): ?string
    {
        $why = 'اختر ورقةً من ملفات الشركة نفسِها.';

        return RecordCompany::admits(Document::MODULE, $id, $company) ? Privilege::bars($id, $why) : $why;
    }

    /** الردُّ على كتابٍ من الاتجاه الآخر للشركة نفسِها، وصل أو أُرسل، ولا يعود الردُّ إلى نفسه */
    private static function answers(LegalLetter $l, string $company): ?string
    {
        $seen = [(string) $l->id => true];
        for ($id = (string) $l->answers_id; $id !== ''; $id = (string) $row->answers_id) {
            $row = LegalLetter::withTrashed()->find($id);
            if (count($seen) === 1 && ($row === null || $row->trashed() || $row->company_id !== $company || $row->direction === $l->direction || $row->handed_on === null)) {
                return $l->direction === LegalLetter::IN ? 'اختر كتاباً أرسلناه من الشركة نفسِها.' : 'اختر كتاباً وارداً إلى الشركة نفسِها.';
            }
            if ($row === null) return null;
            if (isset($seen[$id]) || count($seen) > self::CHAIN) return 'لا يكون الكتابُ ردّاً على ما هو ردٌّ عليه.';
            $seen[$id] = true;
        }

        return null;
    }
}
