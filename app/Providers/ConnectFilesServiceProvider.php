<?php

namespace App\Providers;

use App\Support\Connect\Contracts\TellsWhatWasBrought;
use App\Support\Connect\Files\Reach;
use App\Support\Connect\Files\Takes;
use Illuminate\Support\ServiceProvider;

/** ملفّاتُ المصادر: إلى أين تبلغ، وما يقوم على حقائقها فلا يُسترجع من تحته ملفّ */
class ConnectFilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TellsWhatWasBrought::class, Reach::class);
        $this->app->when(Takes::class)->needs('$holders')->giveTagged('fabric.holds');
    }
}
