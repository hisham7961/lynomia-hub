<?php

namespace App\Support\Ai\Verify\Checks;

/** فحصٌ حتميٌّ واحدٌ لنصٍّ كتبه نموذج. لا نداءَ فيه ولا قراءةَ من القاعدة */
interface Check
{
    /**
     * null = لا عيب. و`tell` ما يُقال للنموذج ليعيد كتابتَه (null = لا تستحقّ نداءً ثانياً)، و`note` ما يُقال للقارئ إن بقي.
     *
     * @return array{tell: ?string, note: string}|null
     */
    public function look(Made $made): ?array;
}
