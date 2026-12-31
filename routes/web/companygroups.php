<?php

/*
|---------------------------------------------------------------------------
| مساراتُ الويب — مجموعاتُ الشركات وقوائمُها
|---------------------------------------------------------------------------
| جزءٌ من مجموعة `auth` في routes/web.php يُضمَّن في موضعه. البابُ `App\Support\Group\Groups`: ما لا يصله القارئُ ٤٠٤.
*/

use App\Http\Controllers\Web\CompanyGroupsController;
use Illuminate\Support\Facades\Route;

    Route::prefix('company-groups')->name('companygroups.')->group(function () {
        Route::get('/', [CompanyGroupsController::class, 'index'])->name('index');
        Route::post('/', [CompanyGroupsController::class, 'store'])->middleware('throttle:30,1,groups')->name('store');
        Route::get('{id}', [CompanyGroupsController::class, 'show'])->whereUuid('id')->name('show');
        Route::post('{id}', [CompanyGroupsController::class, 'act'])->whereUuid('id')->middleware('throttle:60,1,groups')->name('act');
    });
