<?php

namespace App\Support\Fabric\Contracts;

/**
 * كيف دخلت الصفوف: من أيِّ طريق، وبأيِّ قارئٍ ونسخته، وهل هي كلُّ ما عند المصدر في مدّة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/Taking.php
 */
final class Taking
{
    public const FULL = 'full';

    public const INCREMENTAL = 'incremental';

    public const BACKFILL = 'backfill';

    public const RECONCILE = 'reconcile';

    public const REPLAY = 'replay';

    public const FILE = 'file';

    public const MESSAGE = 'message';

    /**
     * @param  string  $readBy  `myfatoorah` لموصل، أو `file:mt940` لملف
     * @param  ?string  $run  صفُّ `connect_runs` أو `connect_imports` الذي جاءت به
     * @param  ?Span  $whole  الصفوفُ كلُّ ما عند المصدر في هذه الأيّام، فما غاب عنها ذهب منه
     */
    public function __construct(
        public readonly string $mode,
        public readonly string $readBy,
        public readonly int $version,
        public readonly ?string $run = null,
        public readonly ?Span $whole = null,
    ) {}
}
