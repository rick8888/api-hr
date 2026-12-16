<?php

declare(strict_types=1);

use App\Http\Controllers\IclockController;
use Illuminate\Support\Facades\Route;

/*
| 2.5 — Pointeuses ZKTeco (protocole ADMS). Chemins imposés par le micrologiciel
| des pointeuses : pas de préfixe /api, pas de session ni de jeton.
*/
Route::prefix('iclock')->middleware('throttle:240,1')->group(function () {
    Route::get('cdata', [IclockController::class, 'handshake']);
    Route::post('cdata', [IclockController::class, 'receive']);
    Route::get('getrequest', [IclockController::class, 'poll']);
    Route::post('devicecmd', [IclockController::class, 'commandResult']);
});
