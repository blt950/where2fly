<?php

use App\Http\Controllers\Auth\ConnectController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\EfbxBootController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\SceneryController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\TopController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserListController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::controller(UserListController::class)->group(function () {
        Route::get('/lists', 'index')->name('list.index');
        Route::get('/lists/create', 'create')->name('list.create');
        Route::post('/lists/create', 'store')->middleware('throttle:saving')->name('list.store');
        Route::post('/lists/import/msfs', 'importMsfs')->middleware('throttle:20,1')->name('list.import.msfs');
        Route::get('/lists/{list}/edit', 'edit')->name('list.edit');
        Route::post('/lists/{list}/edit', 'update')->middleware('throttle:saving')->name('list.update');
        Route::get('/lists/{list}/delete', 'destroy')->middleware('throttle:saving')->name('list.delete');
        Route::get('/lists/{list}/toggle', 'toggle')->middleware('throttle:saving')->name('list.toggle');
    });

    Route::controller(SceneryController::class)->group(function () {
        Route::get('/scenery/create', 'create')->name('scenery.create');
        Route::post('/scenery/create', 'store')->middleware('throttle:saving')->name('scenery.store');
        Route::get('/scenery/{scenery}/edit', 'edit')->name('scenery.edit');
        Route::post('/scenery/{scenery}/edit', 'update')->middleware('throttle:saving')->name('scenery.update');
        Route::get('/scenery/{scenery}/delete', 'destroy')->middleware('throttle:saving')->name('scenery.delete');
    });

    // The efbX app's sign-in
    Route::controller(ConnectController::class)->group(function () {
        Route::get('/connect', 'show')->middleware('throttle:connect')->name('connect');
        Route::post('/connect', 'approve')->middleware('throttle:connect')->name('connect.approve');
        Route::post('/account/devices/{token}/disconnect', 'disconnect')->whereNumber('token')->name('connect.disconnect');
    });

    Route::controller(FeedbackController::class)->group(function () {
        Route::post('/feedback/vote', 'storeVote')->middleware('throttle:saving')->name('feedback.vote');
        Route::get('/feedback/vote/{id}/delete', 'destroyVote')->middleware('throttle:saving')->name('feedback.vote.delete');
    });
});

// SearchController
Route::controller(SearchController::class)->group(function () {
    Route::get('/', 'indexArrivalSearch')->middleware('throttle:search-pages')->name('front'); // If you change this path, remember correcting it in searchForm.js for metrics as well
    Route::get('/departures/', 'indexDepartureSearch')->name('front.departures'); // If you change this path, remember correcting it in searchForm.js for metrics as well
    Route::get('/routes/', 'indexRouteSearch')->name('front.routes');

    Route::middleware('throttle:search-pages')->group(function () {
        Route::get('/search', 'search')->name('search');
        Route::get('/search/routes', 'searchRoutes')->name('search.routes');

        Route::post('/search/edit', 'searchEdit')->name('search.edit');
    });
});

// TopController
Route::controller(TopController::class)->middleware('throttle:search-pages')->group(function () {
    Route::get('/top', 'index')->name('top');
    Route::get('/top/{continent}', 'index')->name('top.filtered');
});

// Scenery
Route::controller(SceneryController::class)->middleware('throttle:scenery-pages')->group(function () {
    Route::get('/scenery', 'indexAirports')->name('scenery');
    Route::get('/scenery/{simulator}', 'indexAirports')->name('scenery.filtered');
});

// User account related routes
Route::controller(LoginController::class)->group(function () {
    Route::get('/register', 'showRegister')->name('register');
    Route::get('/login', 'showLogin')->name('login');
    Route::post('/login', 'login')->middleware('throttle:login')->name('user.login');
    Route::get('/logout', 'logout')->name('user.logout');
});

// User account related routes
Route::controller(UserController::class)->group(function () {

    // Account creation
    Route::post('/register', 'store')->middleware(['guest', 'throttle:register'])->name('user.register');

    // Account reset
    Route::get('/account/recovery', 'resetRequestForm')->name('account.recovery');
    Route::post('/account/recovery', 'resetSendLink')->middleware('throttle:recovery');
    Route::get('/account/recovery/reset/{token}', 'resetForm')->name('password.reset');
    Route::post('/account/recovery/reset/', 'resetPassword')->middleware('throttle:recovery')->name('password.update');

    // Account pages
    Route::get('/account', 'show')->middleware(['auth', 'verified'])->name('user.account');
    Route::post('/account/delete', 'destroy')->middleware('auth')->name('user.delete');

    // Account email verification
    Route::get('/account/verify/', 'verifyNotice')->name('verification.notice');
    Route::get('/account/verify/{id}/{hash}', 'verifyEmail')->middleware(['auth', 'signed'])->name('verification.verify');
    Route::post('/account/verify/resend', 'verifyResendEmail')->middleware(['auth', 'throttle:1,10,user'])->name('verification.send');

    // Admin
    Route::get('/admin', 'showAdmin')->middleware(['auth', 'verified'])->name('admin');
});

Route::controller(FeedbackController::class)->group(function () {
    Route::get('/feedback', 'index')->name('feedback');
    Route::get('/feedback/{id}', 'show')->name('feedback.show');
});

// Where the efbX app starts. No session: it has none yet
Route::get('/efbx/boot', EfbxBootController::class)->withoutMiddleware('web')->middleware('throttle:efbx-boot')->name('efbx.boot');

// Pure views
foreach (['changelog', 'privacy', 'api', 'about'] as $page) {
    Route::get("/{$page}", [ContentController::class, 'show'])->defaults('page', $page)->name($page);
}
Route::redirect('/donate', 'https://ko-fi.com/X7X21V3MEX');

// Old routes
Route::permanentRedirect('/advanced', '/');
Route::permanentRedirect('/advanced/search', '/');

// Unknown URLs get the site's 404 inside the shell, with a session so it knows who's viewing. Paths
// that look like files (a missing image, /wp-login.php) skip it and get the plain, cheap 404.
Route::fallback(fn () => abort(404))->where('fallbackPlaceholder', '[^.]*');
