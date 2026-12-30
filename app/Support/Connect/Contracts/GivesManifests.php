<?php

namespace App\Support\Connect\Contracts;

/**
 * من أين تأتي البيانات، تحت الوسم `connect.manifests`: المجلّدُ الذي يأتي مع Hub، وما يُكتب هنا لاحقاً. وكلُّ بيانٍ
 * يُفحص قبل أن يعمل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/GivesManifests.php
 */
interface GivesManifests
{
    /** لأيِّ الحسابات يجيب: `shipped` أو `written`. */
    public function origin(): string;

    /** @return list<array<string, mixed>> أحدثُ نسخةٍ قائمةٍ من كلِّ بيانٍ يجوز لشركة */
    public function all(?string $company = null): array;

    /** @return array<string, mixed>|null نسخةٌ بعينها ولو أقدمَ ما زال حسابٌ عليها؛ وnull تعني القائمة */
    public function find(string $provider, ?int $version, string $company): ?array;
}
