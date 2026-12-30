<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\User;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use App\Support\Fabric\FactScope;
use Illuminate\Support\Arr;

/**
 * لمن يُقال ما في ملفّ. أنّ ملفّاً جاء يراه من يجوز له أن يحضر واحداً، وما وُجد فيه لمن يقرأ ما هو عنه، وأسطرُه كما هي بكلِّ
 * ما كتبه أحدٌ فيها لأقلَّ من هؤلاء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/WhoSees.php
 */
final class WhoSees
{
    private const BANK = 'bank_account';

    /** ما وُجد فيه: أيّامُه وحسابُه، وأسطرُه الأولى بلا ما هو مختوم */
    public static function whatItIsAbout(User $reader, ConnectImport $import): bool
    {
        return $import->dataset === null || self::reads($reader, $import, [Datasets::get($import->dataset)->area]);
    }

    /**
     * أسطرُه كما هي: لمن أحضره وقد كان في يده، ولمن يقرأ كلَّ ما قد يكون فيها. وملفُّ حساب البنك ملفُّ بنكٍ أيّاً كان ما
     * أُخذ على أنّه هو، وما لم يقل أحدٌ بعدُ عمّ هو قد يكون فيه أيُّ شيء.
     */
    public static function itsLines(User $reader, ConnectImport $import): bool
    {
        if ((string) $import->brought_by === (string) $reader->id) return true;

        $about = array_filter([$import->dataset, $import->source?->kind === self::BANK ? 'movements' : null]);
        [$areas, $isPrivate] = [[], false];
        foreach ($about === [] ? array_keys(Datasets::all()) : $about as $key) {
            $dataset = Datasets::get($key);
            $areas[$dataset->area] = true;
            $isPrivate = $isPrivate || Arr::some($dataset->fields, static fn (Field $one): bool => $one->type === 'private');
        }

        return self::reads($reader, $import, array_keys($areas)) && (! $isPrivate || FactScope::seesBankWords($reader));
    }

    /** أيجوز أن يقول عمّ هو؟ الكشفُ يقوله بنفسه، والجدولُ يقوله من يرى أسطرَه */
    public static function maySayWhatItIs(User $reader, ConnectImport $import): bool
    {
        return Format::isAStatement($import->format) ? self::whatItIsAbout($reader, $import) : self::itsLines($reader, $import);
    }

    /** @param  list<string>  $areas */
    private static function reads(User $reader, ConnectImport $import, array $areas): bool
    {
        return Arr::every($areas, static fn (string $one): bool => FactScope::companies($one, $reader, [(string) $import->company_id]) !== []);
    }
}
