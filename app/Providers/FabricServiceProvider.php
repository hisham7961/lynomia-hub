<?php

namespace App\Providers;

use App\Support\Fabric\Contracts\NotesAConflict;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\TellsWhatHappened;
use App\Support\Fabric\Intake\Intake;
use App\Support\Fabric\Intake\Persons;
use App\Support\Fabric\Keep\Retention;
use App\Support\Fabric\NobodyHears;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** حقائقُ المصادر: من يُدخلها، ومن يسمع بها، وكم تبقى */
class FabricServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TakesFactsIn::class, Intake::class);
        $this->app->singletonIf(TellsWhatHappened::class, NobodyHears::class);
        $this->app->singletonIf(NotesAConflict::class, NobodyHears::class);
        // مفاتيحُ البصمات تُفتح مرّةً في العمليّة
        $this->app->singleton(Persons::class);
        $this->app->when(Retention::class)->needs('$others')->giveTagged('fabric.keeps');
    }

    public function boot(): void
    {
        // مفتاحٌ صُنع في معاملةٍ أُبطلت لم يعد موجوداً
        Event::listen(TransactionRolledBack::class, function (): void {
            if ($this->app->resolved(Persons::class)) $this->app->make(Persons::class)->forgetKeys();
        });
    }
}
