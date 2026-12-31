<?php

namespace App\Providers;

use App\Support\Fabric\Contracts\KnowsFigures;
use App\Support\Fabric\Contracts\NotesAConflict;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Fabric\Contracts\TellsWhatHappened;
use App\Support\Fabric\Figures\Ordered;
use App\Support\Fabric\Identity\LinksForget;
use App\Support\Fabric\Intake\Conflicts;
use App\Support\Fabric\Intake\Intake;
use App\Support\Fabric\Intake\Persons;
use App\Support\Fabric\Keep\Clearing;
use App\Support\Fabric\Keep\Forget;
use App\Support\Fabric\Keep\Retention;
use App\Support\Fabric\Lineage\NobodySaysHowFar;
use App\Support\Fabric\NobodyHears;
use App\Support\Fabric\Reconcile\OpenCasesHold;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** حقائقُ المصادر: من يُدخلها، ومن يسمع بها، وكم تبقى، وأيُّ رقمٍ يقوم عليها */
class FabricServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TakesFactsIn::class, Intake::class);
        $this->app->singletonIf(TellsWhatHappened::class, NobodyHears::class);
        $this->app->singletonIf(NotesAConflict::class, Conflicts::class);
        $this->app->singletonIf(TellsHowFarASourceGoes::class, NobodySaysHowFar::class);
        $this->app->bind(KnowsFigures::class, Ordered::class);
        // مفاتيحُ البصمات تُفتح مرّةً في العمليّة
        $this->app->singleton(Persons::class);
        $this->app->when(Retention::class)->needs('$others')->giveTagged('fabric.keeps');
        $this->app->when(Clearing::class)->needs('$holders')->giveTagged('fabric.holds');
        $this->app->when(Forget::class)->needs('$others')->giveTagged('fabric.forgets');
        $this->app->tag([LinksForget::class], 'fabric.forgets');
        $this->app->tag([OpenCasesHold::class], 'fabric.holds');
    }

    public function boot(): void
    {
        // مفتاحٌ صُنع في معاملةٍ أُبطلت لم يعد موجوداً
        Event::listen(TransactionRolledBack::class, function (): void {
            if ($this->app->resolved(Persons::class)) $this->app->make(Persons::class)->forgetKeys();
        });
    }
}
