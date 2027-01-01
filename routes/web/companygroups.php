<?php

/*
|---------------------------------------------------------------------------
| مساراتُ الويب — مجموعاتُ الشركات وقوائمُها
|---------------------------------------------------------------------------
| جزءٌ من مجموعة `auth` في routes/web.php يُضمَّن في موضعه. البابُ `App\Support\Group\Groups`: ما لا يصله القارئُ ٤٠٤.
*/

use App\Http\Controllers\Web\CompanyGroupsController;
use App\Http\Controllers\Web\GroupStatementController;
use Illuminate\Support\Facades\Route;

    Route::prefix('company-groups')->name('companygroups.')->group(function () {
        Route::get('/', [CompanyGroupsController::class, 'index'])->name('index');
        Route::post('/', [CompanyGroupsController::class, 'store'])->middleware('throttle:30,1,groups')->name('store');
        Route::get('{id}', [CompanyGroupsController::class, 'show'])->whereUuid('id')->name('show');
        Route::post('{id}', [CompanyGroupsController::class, 'act'])->whereUuid('id')->middleware('throttle:60,1,groups')->name('act');
        // القوائمُ: كما هي الآن، ثم ما أُرسل منها. والإعدادُ والقيودُ لمن يُعدّها
        Route::get('{id}/statement', [GroupStatementController::class, 'live'])->whereUuid('id')->name('statement');
        Route::post('{id}/statement', [GroupStatementController::class, 'submit'])->whereUuid('id')->middleware('throttle:30,1,groups')->name('submit');
        Route::get('{id}/setup', [GroupStatementController::class, 'setup'])->whereUuid('id')->name('setup');
        Route::post('{id}/setup', [GroupStatementController::class, 'saveSetup'])->whereUuid('id')->middleware('throttle:60,1,groups')->name('setup.save');
        Route::get('{id}/entries', [GroupStatementController::class, 'entries'])->whereUuid('id')->name('entries');
        Route::post('{id}/entries', [GroupStatementController::class, 'writeEntry'])->whereUuid('id')->middleware('throttle:60,1,groups')->name('entries.write');
        Route::get('runs/{run}', [GroupStatementController::class, 'run'])->whereUuid('run')->name('run');
        Route::post('runs/{run}', [GroupStatementController::class, 'decide'])->whereUuid('run')->middleware('throttle:30,1,groups')->name('decide');
    });
