<?php

use App\Domains\Contact\Import\Api\Controllers\ImportController;
use App\Domains\Settings\ManageUsers\Api\Controllers\UserController;
use App\Domains\Vault\ManageVault\Api\Controllers\VaultController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the bootstrap/app.php file and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->name('api.')->group(function () {
    // users
    Route::get('user', [UserController::class, 'user']);
    Route::apiResource('users', UserController::class)->only(['index', 'show']);

    // vaults
    Route::apiResource('vaults', VaultController::class);

    // background contact import (feature-flagged for easy rollback)
    if (config('import.enabled')) {
        Route::get('import', [ImportController::class, 'index']);
        Route::post('import', [ImportController::class, 'store']);
        Route::get('import/{import}', [ImportController::class, 'show']);
        Route::post('import/{import}/cancel', [ImportController::class, 'cancel']);
        Route::get('import/{import}/errors', [ImportController::class, 'errors']);
        Route::get('import/{import}/errors.csv', [ImportController::class, 'errorsCsv']);
    }
});
