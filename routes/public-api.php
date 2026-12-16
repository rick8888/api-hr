<?php

use App\Http\Controllers\PublicApi\PublicApiController;
use Illuminate\Support\Facades\Route;

/*
| API publique (3.3) : /api/public/v1, clé d'API de la société (Authorization: Bearer sirh_…).
| Documentation : docs/API_PUBLIQUE.md.
*/
Route::prefix('api/public/v1')->middleware(['api', 'throttle:120,1'])->group(function () {
    Route::get('employees', [PublicApiController::class, 'employees'])->middleware('api.key:employees.read');
    Route::get('employees/{matricule}', [PublicApiController::class, 'employee'])->middleware('api.key:employees.read');
    Route::get('payrolls', [PublicApiController::class, 'payrolls'])->middleware('api.key:payroll.read');
    Route::get('leave-balances', [PublicApiController::class, 'leaveBalances'])->middleware('api.key:leave.read');
});
