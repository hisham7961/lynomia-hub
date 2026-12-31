<?php

namespace App\Support\Fabric\Lineage;

use App\Support\Fabric\Contracts\Span;

/**
 * رقمٌ واحدٌ لأيّامٍ من شركةٍ كما قيل لقارئ. والمصدرُ معه يضيّقه إلى ما قاله وحدَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Lineage/FigureReference.php
 */
final class FigureReference
{
    public function __construct(public readonly string $figure, public readonly string $company, public readonly Span $days, public readonly ?string $source = null) {}
}
