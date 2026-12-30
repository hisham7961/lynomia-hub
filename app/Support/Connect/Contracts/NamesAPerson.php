<?php

namespace App\Support\Connect\Contracts;

/** ما يقوم مقامَ شخصٍ في الحقائق: بصمةٌ لا تصنعها إلا شركتُه. يجيبه مخزنُ الحقائق، والقارئُ لا يحفظ ما دخل. */
interface NamesAPerson
{
    /**
     * @param  string  $kind  `email` أو `phone` أو `account` أو `number`، أو كلمةٌ لمن هو (`customer`) فيُعرف ممّا أُعطي
     * @return ?string null حيث لا يدلّ على أحد
     */
    public function digest(string $company, string $kind, string $value): ?string;
}
