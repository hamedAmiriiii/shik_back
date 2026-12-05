<?php

use App\Http\Controllers\CartController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerAddressController;
use App\Http\Controllers\CustomerRegisterController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ShopStorefrontController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| ویترین آنلاین هر فروشگاه — پیشوند: api/{shop}
| مثال: GET /api/milito ، POST /api/milito/customer/login
| {shop} همان code فروشگاه در جدول ateliers است.
|--------------------------------------------------------------------------
*/

Route::pattern('shop', '[a-zA-Z0-9][a-zA-Z0-9_-]*');

Route::prefix('{shop}')
    ->middleware('shop.from.route')
    ->name('shop.')
    ->group(function () {
        Route::get('/', [ShopStorefrontController::class, 'show'])->name('show');

        Route::prefix('customer-register')->name('customer-register.')->group(function () {
            Route::post('send-code', [CustomerRegisterController::class, 'sendVerificationCode'])
                ->middleware('throttle:sms');
            Route::post('verify', [CustomerRegisterController::class, 'verifyAndRegister'])
                ->middleware('throttle:login');
            Route::post('check-phone', [CustomerRegisterController::class, 'checkPhone'])
                ->middleware('throttle:login');
            Route::post('login', [CustomerRegisterController::class, 'verifyAndLogin'])
                ->middleware('throttle:login');
        });

        Route::post('customer/login', [CustomerRegisterController::class, 'verifyAndLogin'])
            ->middleware('throttle:login')
            ->name('customer.login');

        Route::middleware('auth:sanctum')->post('customer-register/logout', [CustomerRegisterController::class, 'logout'])
            ->name('customer-register.logout');

        Route::get('product', [ProductController::class, 'index'])->name('product.index');
        Route::get('product/best-selling', [ProductController::class, 'bestSelling'])->name('product.best-selling');
        Route::get('product/{product}', [ProductController::class, 'show'])->where('product', '[0-9]+')->name('product.show');

        Route::get('category', [CategoryController::class, 'index'])->name('category.index');
        Route::get('category/{category}', [CategoryController::class, 'show'])->where('category', '[0-9]+')->name('category.show');
        Route::get('category/{category}/children', [CategoryController::class, 'children'])->where('category', '[0-9]+')->name('category.children');
        Route::get('category/{category}/products', [CategoryController::class, 'products'])->where('category', '[0-9]+')->name('category.products');

        // ===== سفارش پای میز (QR) — بدون نیاز به لاگین =====
        Route::get('tables/{tableNumber}', [\App\Http\Controllers\TableOrderController::class, 'tableInfo'])
            ->where('tableNumber', '[0-9]+')
            ->middleware('throttle:60,1')
            ->name('table.info');
        Route::post('table-order', [\App\Http\Controllers\TableOrderController::class, 'store'])
            ->middleware('throttle:storefront-write')
            ->name('table-order.store');
        Route::get('table-orders', [\App\Http\Controllers\TableOrderController::class, 'guestIndex'])
            ->middleware('throttle:30,1')
            ->name('table-order.index');
        Route::get('table-order/{tableOrder}', [\App\Http\Controllers\TableOrderController::class, 'guestShow'])
            ->middleware('throttle:30,1')
            ->name('table-order.show');
        Route::post('table-order/{tableOrder}/receipt', [\App\Http\Controllers\TableOrderController::class, 'uploadReceipt'])
            ->middleware('throttle:storefront-write')
            ->name('table-order.receipt');
        Route::post('table-order/{tableOrder}/cancel', [\App\Http\Controllers\TableOrderController::class, 'guestCancel'])
            ->middleware('throttle:storefront-write')
            ->name('table-order.cancel');
        Route::post('table-order/{tableOrder}/pay-online', [\App\Http\Controllers\TableOrderController::class, 'guestPayOnline'])
            ->middleware('throttle:storefront-write')
            ->name('table-order.pay-online');

        Route::get('shop-services', [\App\Http\Controllers\ShopServiceController::class, 'publicIndex'])
            ->middleware('throttle:60,1')
            ->name('shop-services.index');
        Route::post('table-service-request', [\App\Http\Controllers\TableServiceRequestController::class, 'guestStore'])
            ->middleware('throttle:storefront-write')
            ->name('table-service-request.store');
        Route::get('table-service-requests', [\App\Http\Controllers\TableServiceRequestController::class, 'guestIndex'])
            ->middleware('throttle:30,1')
            ->name('table-service-request.index');
        Route::post('table-service-request/{tableServiceRequest}/cancel', [\App\Http\Controllers\TableServiceRequestController::class, 'guestCancel'])
            ->middleware('throttle:storefront-write')
            ->name('table-service-request.cancel');

        Route::post('table-pager', [\App\Http\Controllers\TablePagerController::class, 'guestStore'])
            ->middleware('throttle:storefront-write')
            ->name('table-pager.store');
        Route::get('table-pagers', [\App\Http\Controllers\TablePagerController::class, 'guestIndex'])
            ->middleware('throttle:30,1')
            ->name('table-pager.index');
        Route::post('table-pager/{tablePagerCall}/cancel', [\App\Http\Controllers\TablePagerController::class, 'guestCancel'])
            ->middleware('throttle:storefront-write')
            ->name('table-pager.cancel');

        // اعتبار و سفارش‌های قبلی با شماره موبایل — بدون لاگین
        Route::match(['get', 'post'], 'guest/lookup', [\App\Http\Controllers\GuestCustomerController::class, 'lookup'])
            ->middleware('throttle:storefront-write')
            ->name('guest.lookup');

        Route::middleware('auth:sanctum')->prefix('cart')->name('cart.')->group(function () {
            Route::get('/', [CartController::class, 'show']);
            Route::post('/', [CartController::class, 'store']);
            Route::put('/shipping-info', [CartController::class, 'updateShippingInfo']);
            Route::post('/set-address', [CartController::class, 'setAddress']);
            Route::get('/default-address', [CartController::class, 'getDefaultAddress']);
            Route::post('/complete-order', [CartController::class, 'completeOrder']);
            Route::delete('/', [CartController::class, 'destroy']);
            Route::get('/my-orders', [CartController::class, 'myOrders']);
            Route::get('/my-orders/{cartId}', [CartController::class, 'showOrder'])
                ->whereNumber('cartId');
        });

        Route::middleware('auth:sanctum')->prefix('customer-addresses')->name('customer-addresses.')->group(function () {
            Route::get('/', [CustomerAddressController::class, 'index']);
            Route::post('/', [CustomerAddressController::class, 'store']);
            Route::get('/{address}', [CustomerAddressController::class, 'show']);
            Route::put('/{address}', [CustomerAddressController::class, 'update']);
            Route::delete('/{address}', [CustomerAddressController::class, 'destroy']);
            Route::post('/{address}/set-default', [CustomerAddressController::class, 'setDefault']);
        });
    });
