<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ErrorReportController;
use App\Http\Middleware\LimitErrorReports;
// Both public aliases share one guard and one rate-limit key space.
Route::middleware(LimitErrorReports::class)->group(function(){
    Route::post('api/error-reports',[ErrorReportController::class,'store']);
    Route::post('api/v1/error-reports',[ErrorReportController::class,'store']);
});
