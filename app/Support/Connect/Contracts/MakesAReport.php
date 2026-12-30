<?php

namespace App\Support\Connect\Contracts;

/**
 * مزوّدٌ يكتب تقريراً أوّلاً ثم يسلّمه. يسمّي الأسئلةَ بترتيبها ويقرأ الأجوبة، والبوّابةُ هي التي تسأل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/MakesAReport.php
 */
interface MakesAReport
{
    /** @param  array<string, string>  $settings */
    public function order(string $dataset, Wanted $wanted, array $settings): Call;

    /** @return Call|null سؤالُ «أجاهزٌ هو؟»، وnull حيث يحمله الجوابُ الأوّل */
    public function look(string $dataset, Reply $ordered): ?Call;

    /**
     * حيث يعطي المزوّدُ عنوانَ التقرير أوّلاً يخرج ذلك السؤالُ باسم `<النوع>.address` ويعود جوابُه إلى هنا.
     *
     * @return Call|null حيث يؤخذ متى جهز، وnull ما دام لم يجهز
     */
    public function take(string $dataset, Reply $looked): ?Call;

    /** @return iterable<array<string, mixed>> الصفوفُ كما يخرّطها البيان */
    public function rows(string $dataset, Reply $taken): iterable;
}
