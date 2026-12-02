<?php

use App\Http\Controllers\BrandAssetController;
use Illuminate\Support\Facades\Route;

Route::get('/merek/{asset}', BrandAssetController::class)->whereIn('asset', ['logo', 'favicon'])->name('branding.asset');

Route::view('/', 'welcome');
