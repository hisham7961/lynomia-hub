<?php

namespace App\Support\Connect\Contracts;

/**
 * يسمع أنّ مصدراً تأخّر أو وقف أو تغيّر شكلُه أو فقد حقَّه أو عاد، في المعاملة التي يُكتب فيها ذلك. تحت الوسم
 * `connect.hears`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/HearsOfASource.php
 */
interface HearsOfASource
{
    public const TAG = 'connect.hears';

    public function hear(SourceNews $news): void;
}
