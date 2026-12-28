<?php


// TODO :: put admin only roles
use App\Http\Controllers\BookmarksController;
use App\Http\Controllers\BranchesController;
use App\Http\Controllers\CouponsController;
use App\Http\Controllers\DietPlansController;
use App\Http\Controllers\AreasController;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\HotelRoomsController;
use App\Http\Controllers\InvoicesController;
use App\Http\Controllers\OrdersController;
use App\Http\Controllers\ReservationsController;
use App\Http\Controllers\SeatsController;
use App\Http\Controllers\WebAppController;
use App\Http\Middleware\SetRequestModel;
use App\Http\Middleware\SetTenantFromRoute;
use Spatie\ResponseCache\Middlewares\CacheResponse;

// Routes for api/webapp
Route::group(['prefix' => 'webapp',
//    'middleware' => ['recaptcha']
], function () {


    Route::get('menus/{id}', [WebAppController::class, 'nestedMenu']);

    // caching for 24 hours; the tenant is the slug's business (SetTenantFromRoute)
    Route::get('branches/{slug}', [WebAppController::class, 'branchMenu'])
        ->middleware([SetTenantFromRoute::class, CacheResponse::class.':86400']);

    Route::get('branches/{slug}/menu-type', [WebAppController::class, 'menuType'])
        ->middleware(SetTenantFromRoute::class);


    // business/{businessId}/...: tenant from the URL, branch must belong to it (SetTenantFromRoute)
    Route::group(['prefix' => 'business', 'middleware' => [SetRequestModel::class, SetTenantFromRoute::class]], function () {
        Route::get('/', [BusinessController::class, 'businessList']);
        Route::get('/types', [WebAppController::class , 'businessTypes']);

        // Business branches
        Route::group(['prefix' => '/{businessId}/branches'], function () {
            Route::get('/', [BranchesController::class, 'index']);

            Route::group(['prefix' => '/{branchId}'], function () {
                Route::group(['prefix' => 'reservations'], function () {
                    Route::get('/filter', [ReservationsController::class, 'filterWebApp']);
                });
                // Logged in only features
                Route::group([ 'middleware'=>'auth:sanctum', ], function () {
                    // orders
                    Route::group(['prefix' => 'orders'], function () {
                        Route::post('/', [OrdersController::class, 'create']);
                        Route::get('/', [OrdersController::class, 'userOrders']);
                        Route::get('/{id}', [OrdersController::class, 'showForCreator']);
                    });
                    // bookmarks
                    Route::group(['prefix' => 'bookmarks'], function () {
                        Route::get('/', [BookmarksController::class, 'userBookmarks']);
                        Route::post('/sync', [BookmarksController::class, 'syncBookmarks']);
                    });
                    //reservations
                    Route::group(['prefix' => 'reservations'], function () {
                        Route::get('/', [ReservationsController::class, 'userReservations']);
                        Route::get('/{id}', [ReservationsController::class, 'showForReservationOwner']);
                        Route::post('/', [ReservationsController::class, 'create']);
                        Route::post('/check', [ReservationsController::class, 'isAvailable']);
                    });

                    //invoices
                    Route::group(['prefix' => 'invoices'], function () {
                        Route::get('/', [InvoicesController::class, 'userInvoices']);
                        Route::get('/{id}', [InvoicesController::class, 'showForInvoiceOwner']);
//                        Route::post('/', [InvoicesController::class, 'create']);
                    });

                    Route::group(['prefix' => 'coupons'], function () {
                        Route::post('/check-code', [CouponsController::class, 'checkCode']);
                    });
                });

                // Business Branch areas
                Route::group(['prefix' => '/areas'], function () {
                    Route::get('/', [AreasController::class, 'index']);
                    Route::get('/{areaId}/seats', [SeatsController::class, 'index']);
                });

                // Hotel rooms: free rooms and price of a stay
                Route::get('hotel-rooms/available', [HotelRoomsController::class, 'available']);
                Route::get('hotel-rooms/{itemId}/quote', [HotelRoomsController::class, 'quote']);

                Route::get('reservables/filter', [ReservationsController::class, 'filterReservables']);

            });
        });

    });


    Route::group(['prefix' => 'diet-plans'], function () {
        Route::get('/', [DietPlansController::class, 'index']);
        Route::get('/{id}', [DietPlansController::class, 'show']);
    });

});
