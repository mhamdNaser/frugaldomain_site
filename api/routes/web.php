<?php

use Illuminate\Support\Facades\Route;


Route::get('/', function () {
    return view('welcome');
});

Route::middleware(['auth', 'role:partner'])->prefix('partner')->group(function () {
    Route::get('/notifications', function () {
        return view('partner.notifications.index');
    })->name('partner.notifications.index');

    Route::get('/notifications/{id}', function (string $id) {
        return view('partner.notifications.show', ['notificationId' => $id]);
    })->name('partner.notifications.show');
});


use App\Modules\Marketing\LinkedInAccess;
use App\Modules\Marketing\LinkedInController;

Route::controller(LinkedInController::class)->group(function () {
    Route::post('admin/linkedin/login', 'login')->middleware([LinkedInAccess::class.':login','throttle:5,1,li-login']);
    Route::middleware([LinkedInAccess::class,'throttle:20,1,li-admin'])->group(function () {
        Route::get('admin/linkedin', 'settings')->name('linkedin.settings');
        Route::post('admin/linkedin/{action}', 'action')->whereIn('action',['verify','disconnect']);
        Route::get('api/integrations/linkedin/connect', 'connect')->name('linkedin.connect');
        Route::get('api/integrations/linkedin/callback', 'callback')->name('linkedin.callback');
    });
});
