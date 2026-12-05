<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ErrorReportController;

Route::get('/', function () {
    return view('welcome');
});

// Runtime revision probe: boots the application, exposes no environment values.
Route::get('/_deployment/health', function () {
    $path = base_path('.release-revision');
    $revision = is_file($path) ? trim(file_get_contents($path)) : '';
    abort_unless(preg_match('/^[a-f0-9]{40}$/D', $revision), 503);

    return response()->json(['revision' => $revision])->header('Cache-Control', 'no-store');
});

