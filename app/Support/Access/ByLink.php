<?php

namespace App\Support\Access;

use App\Models\AccountActivation;
use App\Models\AccountRecovery;
use App\Models\ContractSigner;
use App\Models\InboundHook;
use App\Models\ShareLink;
use App\Models\SignRequest;
use App\Support\Platform\SchemaCache;
use SensitiveParameter;

/**
 * **سلطةُ رابطٍ لا حساب**: من يحمل رمزَه يفعل ما فُتح له به، داخلاً كان أو زائراً.
 *
 * لا يُصنع إلا هنا، ومن رمزٍ له صفٌّ قائم: فلا يدخله من دخل بحسابه ولا رمزَ معه، ولا يفتحه بابٌ لم يقل على نفسه نوعَه
 * (`by.link:نوع` في المسارات). وما يُسمح به بعدها يقوله بابُه: كلمةُ السرّ والرمزُ البريديّ والتوقيعُ والأجل.
 */
final readonly class ByLink
{
    /** النوعُ ⇒ أين رمزُه: النموذجُ وعمودُه، وأهو مبصوم */
    public const KINDS = [
        'sign' => [[ContractSigner::class, 'token', false], [SignRequest::class, 'token', false]],
        'share' => [[ShareLink::class, 'token', false]],
        'hook' => [[InboundHook::class, 'token', false]],
        'activate' => [[AccountActivation::class, 'token_hash', true]],
        'recover' => [[AccountRecovery::class, 'link_hash', true], [AccountRecovery::class, 'stop_hash', true]],
    ];

    private function __construct(public string $kind) {}

    public static function of(string $kind, #[SensitiveParameter] string $token): ?self
    {
        if ($token === '') return null;
        foreach (self::KINDS[$kind] as [$class, $column, $hashed]) {
            $holder = new $class;
            if (! SchemaCache::hasTable($holder->getTable())) continue;
            $is = $hashed ? hash('sha256', $token) : $token;
            $found = $holder->newQuery()->where($column, $is)->orderBy($holder->getKeyName())->toBase()->value($column);
            if (is_string($found) && hash_equals($found, $is)) return new self($kind);   // القاعدةُ لا تفرّق كبيرَ الحرف من صغيره
        }

        return null;
    }
}
