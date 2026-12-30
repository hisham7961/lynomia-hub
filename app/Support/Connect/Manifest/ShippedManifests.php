<?php

namespace App\Support\Connect\Manifest;

use App\Models\Connect\ConnectAccount;
use App\Support\Connect\Contracts\GivesManifests;

/**
 * البياناتُ التي تأتي مع Hub، ملفٌّ لكلِّ مزوّد: `shopify.php` النسخةُ القائمة، و`shopify.v3.php` أقدمُ منها قد يعمل
 * عليها حساب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Manifest/ShippedManifests.php
 */
final readonly class ShippedManifests implements GivesManifests
{
    /** ما يُعرف عن مزوّدٍ فقط، وليس بياناً. */
    public const CATALOGUE = 'catalogue';

    /** ملفّاتُ هذا المجلّد التي ليست موصلاً: الدليل، وما تعرفه `Connect\Files` عن الملفّات. */
    public const NO_CONNECTOR = [self::CATALOGUE, 'files', 'headings', 'words'];

    public function __construct(public string $folder) {}

    public function origin(): string
    {
        return ConnectAccount::SHIPPED;
    }

    public function all(?string $company = null): array
    {
        $all = [];

        foreach (glob($this->folder.'/*.php') ?: [] as $file) {
            $name = basename($file, '.php');

            if (! in_array($name, self::NO_CONNECTOR, true) && preg_match('/^[a-z][a-z0-9_]+$/D', $name) === 1) {
                $all[] = self::told($file);
            }
        }

        return $all;
    }

    public function find(string $provider, ?int $version, string $company): ?array
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,62}$/D', $provider) !== 1 || in_array($provider, self::NO_CONNECTOR, true)) {
            return null;
        }

        foreach (["{$this->folder}/{$provider}.php", ...($version === null ? [] : ["{$this->folder}/{$provider}.v{$version}.php"])] as $file) {
            $told = is_file($file) ? self::told($file) : null;

            if (is_array($told) && ($version === null || ($told['version'] ?? null) === $version)) {
                return $told;
            }
        }

        return null;
    }

    /** يُقرأ منفصلاً، وإلا كُتب ما يسمّيه البيانُ كلماتِه فوق كلمات من يقرؤه. */
    private static function told(string $file): mixed
    {
        return (static function (string $file): mixed {
            return require $file;
        })($file);
    }
}
