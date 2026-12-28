<?php

use App\Http\Controllers\Api\AcademyController;
use App\Http\Controllers\Api\AddressController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CampaignTrackingController;
use App\Http\Controllers\Api\CoachController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\FollowController;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\JoinController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SportController;
use App\Http\Controllers\Api\TrainingController;
use App\Http\Controllers\Api\TrainingPaymentController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VenueBookingController;
use App\Http\Controllers\Api\VenueController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;
use Stevebauman\Location\Facades\Location;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Read-only demo catalog is isolated from booking IDs, payments and FCM-token updates.
Route::get('mobile-catalog', [\App\Http\Controllers\Api\MobileCatalogController::class, 'index']);

// Public campaign click & self-serve registration attribution routes (no FCM token required).
Route::prefix('campaigns')->controller(CampaignTrackingController::class)->group(function () {
    Route::get('/offer', 'offer')->middleware('throttle:120,1');
    Route::post('/click', 'trackClick')->middleware('throttle:60,1');
    Route::post('/lead', 'storeLead')->middleware('throttle:20,1');
    Route::post('/register', 'register')->middleware('throttle:15,1');
});

// Called by Geidea and by its payment page, not by the app.
Route::post('geidea/callback', [TrainingPaymentController::class, 'callback'])->middleware('throttle:120,1');
Route::get('geidea/return', fn () => response('يمكنك الآن العودة إلى التطبيق. You can return to the app now.')->header('Content-Type', 'text/plain; charset=utf-8'));

Route::post('refresh-token', [AuthController::class, 'refreshToken'])->middleware('throttle:30,1');

Route::group(['middleware' => ['api', 'fcm_token']], function () {
    Route::controller(AuthController::class)->group(function () {
        Route::post('/register','register');
        Route::post('/login','login');
        Route::post('/resendCode','resendCode');
        Route::post('/verify-otp','verifyCode');
        Route::post('/social-login','socialLogin')->middleware(['setLang', 'throttle:60,1']);
    });
});

Route::group(['middleware' => ['setLang', 'fcm_token']], function () {
    Route::controller(SportController::class)->group(function () {
        Route::get('/sports', 'getSports');
    });

    Route::controller(AddressController::class)->group(function () {
        Route::get('/countries', 'getCountries');
        Route::post('/cities', 'getCitiesByCountry');
        Route::post('/areas', 'getAreasByCity');
        Route::get('/all-area', 'getAreas');
    });

    Route::get('home',[HomeController::class,'home']);
    Route::get('terms',[HomeController::class,'terms']);
    Route::get('settings',[HomeController::class,'getSetting']);


    Route::controller(TrainingController::class)->group(function (){
        Route::get('trainings/list', 'getAllTrainings');
        Route::get('trainingDetails/{id}', 'trainingDetails');
        Route::post('explore','index');
    });

    Route::controller(AcademyController::class)->group(function (){
        Route::get('academies','getAllAcademies');
        Route::get('academyDetails/{id}','academyDetails');
        Route::get('academyTrainings/{id}','getTrainingsByAcademy');
    });

    Route::controller(CoachController::class)->group(function (){
        Route::get('coach/trainings/{id}','getTrainingsByCoach');
        Route::get('coachProfile/{id}','coachProfile');
    });

    // Courts rented by the hour.
    Route::controller(VenueController::class)->prefix('venue-spaces')->group(function () {
        Route::get('/', 'index');
        Route::get('/{id}', 'show')->whereNumber('id');
        Route::get('/{id}/slots', 'slots')->whereNumber('id');
    });


    Route::group(['middleware' => ['auth:api']], function () {
        Route::post('/user/update_personal_data', [AuthController::class, 'updatePersonalData']);
        Route::post('/user/update_sports_data',[AuthController::class, 'updateSportsData']);

        Route::get('delete/account', [AuthController::class, 'deleteAccount']);
        Route::post('update/user-profile', [AuthController::class, 'updateProfile']);

        Route::get('faqs',[HomeController::class,'getFaqs']);
        Route::controller(HomeController::class)->group(function (){
            Route::post('/language', 'changeLang');
        });

        Route::controller(FollowController::class)->group(function (){
            Route::get('follows','followList');
            Route::post('follow/addFollow','addFollow');
            Route::post('follow/deleteFollow','deleteFollow');
        });

        Route::controller(JoinController::class)->group(function (){
            Route::post('addJoin','addJoin');
            Route::get('join','join');
            Route::post('cancelBooking','cancelBooking');
            Route::post('payment','payment');
            Route::get('callback','callback');
        });

        Route::controller(TrainingPaymentController::class)->prefix('training-payments')->group(function () {
            Route::post('/', 'store')->middleware('throttle:20,1');
            Route::post('/{reference}/confirm', 'confirm')->middleware('throttle:60,1');
        });

        Route::controller(VenueBookingController::class)->prefix('venue-bookings')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store')->middleware('throttle:20,1');
            Route::post('/{id}/cancel', 'cancel')->whereNumber('id');
        });

        Route::controller(FavoriteController::class)->group(function (){
            Route::get('favorites','favoriteList');
            Route::post('addFavorite','addFavorite');
            Route::post('deleteFavorite/{id}','deleteFavorite');
        });
        Route::get('/profile', [ProfileController::class,'getProfile']);

        Route::get('/user/sports', [SportController::class,'getSportsNotSelected']);
        Route::get('coach/user/sports', [UserController::class, 'coachSportByUserFavSports']);
        Route::get('user/notifications', [UserController::class, 'userNotifications']);
        Route::get('user/notification/{id}', [UserController::class, 'markAsRead']);

        Route::post('/logout',[AuthController::class,'logout']);
});


});
