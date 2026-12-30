<?php

namespace App\Support\Fabric\Contracts;

use InvalidArgumentException;

/**
 * شيءٌ واحدٌ حيث يُقال: ما هو، ورقمُ من يحمل، والرقم. `source:<uuid>` مصدرٌ من الموصلات، و`odoo:<uuid>` خادمُ أودو في
 * مرآته. والرقمُ بلا أصله لا معنى له.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/Reference.php
 */
final class Reference
{
    /** @param  string  $kind  نوعُ حقيقة، أو نوعُ شيءٍ لما في المرآة */
    public function __construct(public readonly string $kind, public readonly string $origin, public readonly string $key)
    {
        if (preg_match('/^(source|odoo):[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $origin) !== 1 || $key === '') throw new InvalidArgumentException('الإشارةُ تسمّي أصلَها ورقمَها');
    }

    public static function toSource(string $source, string $dataset, string $key): self
    {
        return new self($dataset, 'source:' . $source, $key);
    }

    public static function toOdoo(string $connection, string $kind, string $key): self
    {
        return new self($kind, 'odoo:' . $connection, $key);
    }

    /** المصدرُ الذي يقوم فيه، أو null لما في المرآة */
    public function source(): ?string
    {
        return str_starts_with($this->origin, 'source:') ? substr($this->origin, 7) : null;
    }
}
