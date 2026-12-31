<?php

namespace App\Support\Connect\Runs;

use RuntimeException;

/**
 * أوقفها شخص، أو سكت حاملُها حتى أخذها غيرُه: ما يحمله هذا لا يُكتب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/LeaseLost.php
 */
final class LeaseLost extends RuntimeException {}
