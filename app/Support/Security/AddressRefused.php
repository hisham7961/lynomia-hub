<?php

namespace App\Support\Security;

use RuntimeException;

/**
 * مكانٌ لم يُتّصل به، وأيُّ الأسباب القليلة كان. والعنوانُ ليس في الرسالة: قد تنتهي في سجلّ، واسمٌ يقود إلى الداخل
 * معلومةٌ عن الشبكة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/AddressRefused.php
 */
final class AddressRefused extends RuntimeException
{
    public const NOT_ENCRYPTED = 'not_encrypted';

    public const DOES_NOT_RESOLVE = 'host_does_not_resolve';

    public const NOT_PUBLIC = 'address_is_not_public';

    public const OUTBOUND_OFF = 'outbound_off';

    public const BAD_ADDRESS = 'bad_address';

    public function __construct(public readonly string $reason)
    {
        parent::__construct("لم يُفتح اتصال: {$reason}");
    }
}
