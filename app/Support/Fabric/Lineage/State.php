<?php

namespace App\Support\Fabric\Lineage;

use Carbon\CarbonImmutable;

/** حالةٌ واحدةٌ لشيء: متى كانت عند المصدر، ومتى عرفناها ومن قرأها، وما تغيّر فيها عمّا قبلها */
final class State
{
    /**
     * @param  bool  $isOurs  لم يقل المصدرُ متى، فاللحظةُ لحظةُ القراءة
     * @param  bool  $holds  هي القائمةُ الآن
     * @param  list<array{field: string, label: string, was: ?string, is: ?string, isHidden: bool}>  $differences  والأولى: كلُّ ما قيل
     */
    public function __construct(
        public readonly int $revision,
        public readonly ?CarbonImmutable $seenAt,
        public readonly ?CarbonImmutable $takenAt,
        public readonly bool $isOurs,
        public readonly bool $isGone,
        public readonly bool $holds,
        public readonly string $readBy,
        public readonly int $version,
        public readonly string $mode,
        public readonly ?string $run,
        public readonly array $differences,
    ) {}
}
