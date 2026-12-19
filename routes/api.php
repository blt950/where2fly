<?php

use App\Http\Controllers\API\AirportController;
use App\Http\Controllers\API\ConfigController;
use App\Http\Controllers\API\EfbxDeviceController;
use App\Http\Controllers\API\MapController;
use App\Http\Controllers\API\SearchController;
use App\Http\Controllers\API\TopController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('api-token')->group(function () {
    Route::get('/top', [TopController::class, 'index'])->name('api.top.index');
    Route::post('/top', [TopController::class, 'indexWhitelist'])->name('api.top.index.whitelist');
    Route::post('/search', [SearchController::class, 'search'])->middleware('throttle:api-search')->name('api.search');
});

// Client app endpoints, closed to other API keys
Route::middleware('api-token:efbx')->group(function () {
    Route::get('/config', [ConfigController::class, 'index'])->name('api.config');
    Route::get('/airports', [AirportController::class, 'index'])->name('api.airports.index');
    Route::get('/airports/{icao}', [AirportController::class, 'show'])->name('api.airports.show');
});

// Signing in to the efbX app, see EfbxDeviceCode
Route::controller(EfbxDeviceController::class)->prefix('efbx/device')->group(function () {
    Route::post('/', 'store')->middleware('throttle:efbx-device')->name('api.efbx.device');
    Route::post('/token', 'token')->middleware('throttle:efbx-token')->name('api.efbx.device.token');
});

Route::get('/user/authenticated', [MapController::class, 'isAuthenticated'])->name('api.user.authenticated');

// The map's cards, with limits of their own instead of the API's
Route::controller(MapController::class)->withoutMiddleware('throttle:api')->group(function () {
    Route::middleware('throttle:map-cards')->group(function () {
        Route::post('/airport', 'getAirport')->name('api.airport.show');
        Route::post('/flights', 'getFlights')->name('api.airport.flights');
        Route::post('/mapdata/icao', 'getMapdataFromIcao')->name('api.mapdata.icao');
    });

    Route::post('/scenery', 'getScenery')->middleware('throttle:map-scenery')->name('api.airport.scenery');
});

Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/lists/airports', [MapController::class, 'getListAirports'])->name('api.lists.airports');
    Route::post('/lists/{list}/visibility', [MapController::class, 'setListVisibility'])->name('api.lists.visibility');
});
