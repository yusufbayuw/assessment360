<?php

use App\Http\Controllers\AssessmentFileController;
use App\Http\Controllers\BrandAssetController;
use App\Http\Controllers\EmployeePortalController;
use App\Http\Controllers\ReviewerLetterController;
use App\Http\Controllers\ReviewerPortalController;
use App\Http\Middleware\AssessmentLocale;
use App\Http\Middleware\ReviewerPortal;
use App\Http\Middleware\ReviewerSession;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/merek/{asset}', BrandAssetController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->whereIn('asset', ['logo', 'favicon'])->name('branding.asset');

Route::middleware(AssessmentLocale::class)->prefix('pegawai')->name('employee-portal.')->group(function (): void {
    Route::get('/', [EmployeePortalController::class, 'index'])->name('home');
    Route::post('/masuk', [EmployeePortalController::class, 'login'])->name('login');
    Route::post('/kata-sandi', [EmployeePortalController::class, 'changePassword'])->name('password');
    Route::post('/keluar', [EmployeePortalController::class, 'logout'])->name('logout');
    Route::get('/hasil/{result}', [EmployeePortalController::class, 'show'])->whereNumber('result')->name('result');
    Route::post('/hasil/{result}/konfirmasi', [EmployeePortalController::class, 'acknowledge'])->whereNumber('result')->name('acknowledge');
});

Route::middleware([AssessmentLocale::class, ReviewerPortal::class])->name('reviewer.')->group(function (): void {
    Route::get('/', [ReviewerPortalController::class, 'index'])->name('home');
    Route::post('/masuk', [ReviewerPortalController::class, 'login'])->name('login');
    Route::middleware(ReviewerSession::class)->group(function (): void {
        Route::post('/keluar', [ReviewerPortalController::class, 'logout'])->name('logout');
        Route::prefix('/penilaian/{assignment}')->where(['assignment' => '[0-9]+'])->group(function (): void {
            Route::get('/', [ReviewerPortalController::class, 'edit'])->name('assignment');
            Route::post('/draf', [ReviewerPortalController::class, 'autosave'])->name('autosave');
            Route::post('/tinjau', [ReviewerPortalController::class, 'prepareReview'])->name('prepare-review');
            Route::get('/tinjau', [ReviewerPortalController::class, 'review'])->name('review');
            Route::post('/kirim', [ReviewerPortalController::class, 'submit'])->name('submit');
        });
    });
});

Route::middleware(['auth:web', AssessmentLocale::class])->prefix('admin/dokumen-penilai')->name('admin.letters.')->group(function (): void {
    Route::post('/terbitkan', [ReviewerLetterController::class, 'issue'])->name('issue');
    Route::post('/terbitkan-internal-massal', [ReviewerLetterController::class, 'issueInternalMany'])->name('issue-internal-many');
    Route::post('/massal', [ReviewerLetterController::class, 'batch'])->name('batch');
    Route::post('/{account}/atur-ulang', [ReviewerLetterController::class, 'reset'])->name('reset');
    Route::get('/{account}/cetak', [ReviewerLetterController::class, 'print'])->name('print');
});

Route::middleware(['auth:web', AssessmentLocale::class])->prefix('admin')->group(function (): void {
    Route::get('/unduhan/{export}', [AssessmentFileController::class, 'download'])->name('admin.report-download');
    Route::get('/templat-impor/{kind}', [AssessmentFileController::class, 'template'])->name('admin.import-template');
});
