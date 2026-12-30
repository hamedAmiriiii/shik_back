<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\CategoryController;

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

Route::match(['get', 'post'], 'accounting/flow-self-test', [\App\Http\Controllers\AccountingVoucherController::class, 'flowSelfTest'])
    ->middleware('throttle:2,1');

Route::prefix('referrals')->name('referrals.')->group(function () {
    Route::get('dashboard/{token}', [\App\Http\Controllers\PublicReferralController::class, 'dashboard'])
        ->where('token', '[A-Za-z0-9]+');
    Route::get('{identifier}', [\App\Http\Controllers\PublicReferralController::class, 'show'])
        ->where('identifier', '[0-9]{11}|[A-Za-z0-9]{6,64}');
});

Route::name('auth.')->prefix('auth')->group(function () {
    Route::post('register/send-phone-code', [\App\Http\Controllers\Auth\AuthController::class, 'sendRegistrationPhoneCode'])
        ->middleware('throttle:sms');
    Route::post('register', [\App\Http\Controllers\Auth\AuthController::class, 'register'])
        ->middleware('throttle:login');
    Route::post('login', [\App\Http\Controllers\Auth\AuthController::class, 'login'])
        ->middleware('throttle:login');
    Route::get('atelier', [\App\Http\Controllers\Auth\AtelierController::class, 'index'])
        ->middleware('throttle:30,1');
});

Route::get('payments/zarinpal/callback', [\App\Http\Controllers\GatewayPaymentController::class, 'zarinpalCallback'])
    ->middleware('throttle:60,1');
Route::post('payments/zarinpal/callback', [\App\Http\Controllers\GatewayPaymentController::class, 'zarinpalCallback'])
    ->middleware('throttle:60,1');
Route::get('payments/sep/callback', [\App\Http\Controllers\GatewayPaymentController::class, 'sepCallback'])
    ->middleware('throttle:60,1');
Route::post('payments/sep/callback', [\App\Http\Controllers\GatewayPaymentController::class, 'sepCallback'])
    ->middleware('throttle:60,1');
Route::get('payments/sep/go', [\App\Http\Controllers\GatewayPaymentController::class, 'sepGo'])
    ->middleware('throttle:60,1');
Route::get('google-sheet/oauth/callback', [\App\Http\Controllers\ShopGoogleSheetController::class, 'oauthCallback'])
    ->middleware('throttle:30,1');
Route::get('product-plans', [\App\Http\Controllers\ProductPlanController::class, 'index'])
    ->middleware('throttle:60,1');
Route::post('product-plans/purchase', [\App\Http\Controllers\ProductPlanController::class, 'purchase'])
    ->middleware('throttle:20,1');
Route::get('shop-packages', [\App\Http\Controllers\ShopPackageController::class, 'index'])
    ->middleware('throttle:60,1');

Route::prefix('oil')->name('oil.')->group(function () {
    Route::post('login', [\App\Http\Controllers\Oil\OilAuthController::class, 'login'])
        ->middleware('throttle:login');
    Route::post('register/send-code', [\App\Http\Controllers\Oil\OilAuthController::class, 'sendRegistrationPhoneCode'])
        ->middleware('throttle:sms');
    Route::post('register', [\App\Http\Controllers\Oil\OilAuthController::class, 'register'])
        ->middleware('throttle:login');
    Route::match(['get', 'post'], 'reminders/run', [\App\Http\Controllers\Oil\OilReminderController::class, 'run'])
        ->middleware('throttle:12,60');
    Route::get('public/history/{phone}', [\App\Http\Controllers\Oil\OilPublicHistoryController::class, 'show'])
        ->middleware('throttle:30,1')
        ->where('phone', '[^/]+');
    Route::get('public/shop/{code}', [\App\Http\Controllers\Oil\OilPublicHistoryController::class, 'shop'])
        ->middleware('throttle:60,1')
        ->where('code', '[^/]+');
    Route::get('public/shop/{code}/history/{phone}', [\App\Http\Controllers\Oil\OilPublicHistoryController::class, 'shopHistory'])
        ->middleware('throttle:30,1')
        ->where(['code' => '[^/]+', 'phone' => '[^/]+']);

    Route::middleware(['auth:sanctum', 'oil.project'])->group(function () {
        Route::post('logout', [\App\Http\Controllers\Oil\OilAuthController::class, 'logout']);
        Route::get('me', [\App\Http\Controllers\Oil\OilAuthController::class, 'me']);
        Route::patch('shop', [\App\Http\Controllers\Oil\OilAuthController::class, 'updateShop']);
        Route::get('customers', [\App\Http\Controllers\Oil\OilVisitController::class, 'customers']);
        Route::get('customers/{plate}', [\App\Http\Controllers\Oil\OilVisitController::class, 'showCustomer'])
            ->where('plate', '[^/]+');
        Route::get('visits/lookup', [\App\Http\Controllers\Oil\OilVisitController::class, 'lookup']);
        Route::post('visits', [\App\Http\Controllers\Oil\OilVisitController::class, 'store']);
        Route::get('products', [\App\Http\Controllers\Oil\OilProductController::class, 'index']);
        Route::post('products', [\App\Http\Controllers\Oil\OilProductController::class, 'store']);
        Route::patch('products/{oilProduct}', [\App\Http\Controllers\Oil\OilProductController::class, 'update']);
        Route::delete('products/{oilProduct}', [\App\Http\Controllers\Oil\OilProductController::class, 'destroy']);
        Route::get('reports', [\App\Http\Controllers\Oil\OilReportController::class, 'index']);
        Route::get('reminders', [\App\Http\Controllers\Oil\OilReminderController::class, 'index']);
        Route::get('sms-logs', [\App\Http\Controllers\ShopSmsLogController::class, 'index']);
        Route::get('customer-broadcast/list', [\App\Http\Controllers\Oil\OilBroadcastController::class, 'customers']);
        Route::post('customer-broadcast/message', [\App\Http\Controllers\Oil\OilBroadcastController::class, 'message']);
        Route::get('sms-quota', [\App\Http\Controllers\ShopSmsQuotaController::class, 'show']);
        Route::get('sms-packages', [\App\Http\Controllers\ShopSmsPackageController::class, 'index']);
        Route::post('sms-packages/{smsPackage}/purchase', [\App\Http\Controllers\ShopSmsPackageController::class, 'purchase']);
        Route::get('sms-package-orders', [\App\Http\Controllers\ShopSmsPackageController::class, 'orders']);
        Route::get('payments/catalog', [\App\Http\Controllers\GatewayPaymentController::class, 'catalog']);
        Route::post('payments/start', [\App\Http\Controllers\GatewayPaymentController::class, 'start']);
        Route::get('payments/{authority}', [\App\Http\Controllers\GatewayPaymentController::class, 'show'])
            ->where('authority', '[A-Za-z0-9\-]+');
    });
});

Route::prefix('repair')->name('repair.')->group(function () {
    Route::get('config', [\App\Http\Controllers\Repair\RepairAuthController::class, 'config'])
        ->middleware('throttle:60,1');
    Route::post('auth/send-code', [\App\Http\Controllers\Repair\RepairAuthController::class, 'sendCode'])
        ->middleware('throttle:5,1');
    Route::post('tech-auth/verify', [\App\Http\Controllers\Repair\RepairAuthController::class, 'techVerify'])
        ->middleware('throttle:15,1');
    Route::post('tech-auth/register', [\App\Http\Controllers\Repair\RepairAuthController::class, 'techRegister'])
        ->middleware('throttle:10,1');
    Route::post('auth/verify', [\App\Http\Controllers\Repair\RepairAuthController::class, 'verify'])
        ->middleware('throttle:15,1');

    Route::middleware(['auth:sanctum', 'repair.role'])->group(function () {
        Route::get('me', [\App\Http\Controllers\Repair\RepairAuthController::class, 'me']);
        Route::patch('me', [\App\Http\Controllers\Repair\RepairAuthController::class, 'updateProfile']);
        Route::post('me/photo', [\App\Http\Controllers\Repair\RepairAuthController::class, 'updatePhoto'])
            ->middleware('throttle:10,1');
        Route::post('logout', [\App\Http\Controllers\Repair\RepairAuthController::class, 'logout']);
        Route::get('geo/reverse', [\App\Http\Controllers\Repair\RepairAuthController::class, 'reverseGeocode'])
            ->middleware('throttle:40,1');
    });

    Route::middleware(['auth:sanctum', 'repair.role:customer'])->group(function () {
        Route::get('requests', [\App\Http\Controllers\Repair\RepairCustomerController::class, 'index']);
        Route::post('requests', [\App\Http\Controllers\Repair\RepairCustomerController::class, 'store'])
            ->middleware('throttle:10,1');
        Route::get('requests/{repairRequest}', [\App\Http\Controllers\Repair\RepairCustomerController::class, 'show']);
        Route::post('requests/{repairRequest}/cancel', [\App\Http\Controllers\Repair\RepairCustomerController::class, 'cancel']);
        Route::post('requests/{repairRequest}/pay', [\App\Http\Controllers\Repair\RepairCustomerController::class, 'payOnline'])
            ->middleware('throttle:10,1');
        Route::post('requests/{repairRequest}/receipt', [\App\Http\Controllers\Repair\RepairCustomerController::class, 'uploadReceipt'])
            ->middleware('throttle:10,1');
        Route::post('requests/{repairRequest}/rate', [\App\Http\Controllers\Repair\RepairCustomerController::class, 'rate'])
            ->middleware('throttle:10,1');
    });

    Route::prefix('tech')->middleware(['auth:sanctum', 'repair.role:technician'])->group(function () {
        Route::get('requests', [\App\Http\Controllers\Repair\RepairTechnicianController::class, 'index']);
        Route::get('requests/{repairRequest}', [\App\Http\Controllers\Repair\RepairTechnicianController::class, 'show']);
        Route::post('requests/{repairRequest}/start', [\App\Http\Controllers\Repair\RepairTechnicianController::class, 'start']);
        Route::put('requests/{repairRequest}/cost', [\App\Http\Controllers\Repair\RepairTechnicianController::class, 'setCost']);
        Route::get('wallet', [\App\Http\Controllers\Repair\RepairTechnicianController::class, 'wallet']);
    });

    Route::prefix('admin')->middleware(['auth:sanctum', 'repair.role:admin'])->group(function () {
        Route::get('dashboard', [\App\Http\Controllers\Repair\RepairAdminController::class, 'dashboard']);
        Route::get('requests', [\App\Http\Controllers\Repair\RepairAdminController::class, 'requests']);
        Route::get('requests/{repairRequest}', [\App\Http\Controllers\Repair\RepairAdminController::class, 'showRequest']);
        Route::post('requests/{repairRequest}/assign', [\App\Http\Controllers\Repair\RepairAdminController::class, 'assign']);
        Route::put('requests/{repairRequest}/cost', [\App\Http\Controllers\Repair\RepairAdminController::class, 'setCost']);
        Route::post('requests/{repairRequest}/receipt/approve', [\App\Http\Controllers\Repair\RepairAdminController::class, 'approveReceipt']);
        Route::post('requests/{repairRequest}/receipt/reject', [\App\Http\Controllers\Repair\RepairAdminController::class, 'rejectReceipt']);
        Route::post('requests/{repairRequest}/mark-paid', [\App\Http\Controllers\Repair\RepairAdminController::class, 'markPaid']);
        Route::post('requests/{repairRequest}/cancel', [\App\Http\Controllers\Repair\RepairAdminController::class, 'cancel']);
        Route::patch('requests/{repairRequest}/note', [\App\Http\Controllers\Repair\RepairAdminController::class, 'updateNote']);
        Route::get('technicians', [\App\Http\Controllers\Repair\RepairAdminController::class, 'technicians']);
        Route::post('technicians', [\App\Http\Controllers\Repair\RepairAdminController::class, 'storeTechnician']);
        Route::patch('technicians/{technician}', [\App\Http\Controllers\Repair\RepairAdminController::class, 'updateTechnician']);
        Route::post('technicians/{technician}/photo', [\App\Http\Controllers\Repair\RepairAdminController::class, 'updateTechnicianPhoto']);
        Route::post('technicians/{technician}/approve', [\App\Http\Controllers\Repair\RepairAdminController::class, 'approveTechnician']);
        Route::post('technicians/{technician}/reject', [\App\Http\Controllers\Repair\RepairAdminController::class, 'rejectTechnician']);
        Route::get('services', [\App\Http\Controllers\Repair\RepairAdminController::class, 'services']);
        Route::post('services', [\App\Http\Controllers\Repair\RepairAdminController::class, 'storeService']);
        Route::patch('services/{service}', [\App\Http\Controllers\Repair\RepairAdminController::class, 'updateService']);
        Route::delete('services/{service}', [\App\Http\Controllers\Repair\RepairAdminController::class, 'destroyService']);
        Route::get('brands', [\App\Http\Controllers\Repair\RepairAdminController::class, 'brands']);
        Route::post('brands', [\App\Http\Controllers\Repair\RepairAdminController::class, 'storeBrand']);
        Route::patch('brands/{brand}', [\App\Http\Controllers\Repair\RepairAdminController::class, 'updateBrand']);
        Route::delete('brands/{brand}', [\App\Http\Controllers\Repair\RepairAdminController::class, 'destroyBrand']);
        Route::get('payouts', [\App\Http\Controllers\Repair\RepairAdminController::class, 'payouts']);
        Route::post('payouts', [\App\Http\Controllers\Repair\RepairAdminController::class, 'storePayout']);
        Route::delete('payouts/{payout}', [\App\Http\Controllers\Repair\RepairAdminController::class, 'destroyPayout']);
        Route::get('balances', [\App\Http\Controllers\Repair\RepairAdminController::class, 'balances']);
        Route::get('settings', [\App\Http\Controllers\Repair\RepairAdminController::class, 'settings']);
        Route::put('settings', [\App\Http\Controllers\Repair\RepairAdminController::class, 'updateSettings']);
        Route::get('sms/summary', [\App\Http\Controllers\Repair\RepairSmsController::class, 'summary']);
        Route::get('sms/logs', [\App\Http\Controllers\Repair\RepairSmsController::class, 'logs']);
        Route::post('sms/logs/refresh-pending', [\App\Http\Controllers\Repair\RepairSmsController::class, 'refreshPending'])
            ->middleware('throttle:6,1');
        Route::post('sms/logs/{smsLog}/refresh-status', [\App\Http\Controllers\Repair\RepairSmsController::class, 'refreshStatus'])
            ->middleware('throttle:30,1');
        Route::get('sms/orders', [\App\Http\Controllers\Repair\RepairSmsController::class, 'orders']);
        Route::post('sms/purchase', [\App\Http\Controllers\Repair\RepairSmsController::class, 'purchase'])
            ->middleware('throttle:10,1');
        Route::get('sms', [\App\Http\Controllers\Repair\RepairSmsController::class, 'summary']);
        Route::get('sms/logs', [\App\Http\Controllers\Repair\RepairSmsController::class, 'logs']);
        Route::post('sms/logs/refresh-pending', [\App\Http\Controllers\Repair\RepairSmsController::class, 'refreshPending'])
            ->middleware('throttle:6,1');
        Route::post('sms/logs/{smsLog}/refresh-status', [\App\Http\Controllers\Repair\RepairSmsController::class, 'refreshStatus'])
            ->middleware('throttle:30,1');
        Route::get('sms/orders', [\App\Http\Controllers\Repair\RepairSmsController::class, 'orders']);
        Route::post('sms/purchase', [\App\Http\Controllers\Repair\RepairSmsController::class, 'purchase'])
            ->middleware('throttle:10,1');
    });
});

require __DIR__.'/billiard.php';

Route::name('geo.')->prefix('geo')->group(function (){
    Route::get('cities' , [\App\Http\Controllers\CityController::class,'index']);
    Route::get('states' , [\App\Http\Controllers\StateController::class,'index']);
    Route::get('senf-cities' , [\App\Http\Controllers\CityController::class,'senfIndex']);
    Route::get('senf-states' , [\App\Http\Controllers\StateController::class,'senfIndex']);
});

// درخواست اعطای نمایندگی وبینو - بدون نیاز به لاگین
Route::prefix('agency-requests')->name('agency-requests.')->group(function () {
    Route::get('form-options', [\App\Http\Controllers\AgencyRequestController::class, 'formOptions']);
    Route::post('/', [\App\Http\Controllers\AgencyRequestController::class, 'store'])
        ->middleware('throttle:10,60');
});

// درخواست مشاوره / خرید منوی دیجیتال — بدون لاگین
Route::prefix('consultation-requests')->name('consultation-requests.')->group(function () {
    Route::get('form-options', [\App\Http\Controllers\ConsultationRequestController::class, 'formOptions']);
    Route::post('/', [\App\Http\Controllers\ConsultationRequestController::class, 'store'])
        ->middleware('throttle:10,60');
});

Route::name('resetPassword.')->prefix('reset-password')->group(function () {
    Route::post('send-code', [\App\Http\Controllers\Auth\AuthController::class, 'sendForgotPasswordCode'])
        ->middleware('throttle:sms');
    Route::post('confirm', [\App\Http\Controllers\Auth\AuthController::class, 'confirmForgotPassword'])
        ->middleware('throttle:login');
    Route::post('', [\App\Http\Controllers\Auth\AuthController::class, 'resetPassword'])
        ->middleware('throttle:login');
});

Route::name('confirmationCode.')->prefix('confirmation-code')->group(function () {
    Route::post('create', [\App\Http\Controllers\ConfirmationCode\ConfirmationCodeController::class, 'store'])
        ->middleware('throttle:sms');
    Route::post('check', [\App\Http\Controllers\ConfirmationCode\ConfirmationCodeController::class, 'check'])
        ->middleware('throttle:login');
});

// Customer registration / OTP — عمومی ولی با throttle سخت
Route::prefix('customer-register')->name('customer-register.')->group(function () {
    Route::post('send-code', [\App\Http\Controllers\CustomerRegisterController::class, 'sendVerificationCode'])
        ->middleware('throttle:sms');
    Route::post('verify', [\App\Http\Controllers\CustomerRegisterController::class, 'verifyAndRegister'])
        ->middleware('throttle:login');
    Route::post('check-phone', [\App\Http\Controllers\CustomerRegisterController::class, 'checkPhone'])
        ->middleware('throttle:login');
    Route::post('login', [\App\Http\Controllers\CustomerRegisterController::class, 'verifyAndLogin'])
        ->middleware('throttle:login');
});

Route::post('customer/login', [\App\Http\Controllers\CustomerRegisterController::class, 'verifyAndLogin'])
    ->middleware('throttle:login');

// کاتالوگ عمومی (ویترین بدون پیشوند shop) — سبک؛ لیست کامل پشت auth است
Route::get("product", [ProductController::class, 'index'])->middleware('throttle:60,1');
Route::get("product/best-selling", [ProductController::class, 'bestSelling'])->middleware('throttle:60,1');
Route::get("product/stale", [ProductController::class, 'stale'])->middleware('throttle:60,1');
Route::get("product/{product}", [ProductController::class, 'show'])->middleware('throttle:60,1');

Route::get("category", [CategoryController::class, 'index'])->middleware('throttle:60,1');
Route::get("category/{category}", [CategoryController::class, 'show'])->middleware('throttle:60,1');
Route::get("category/{category}/children", [CategoryController::class, 'children'])->middleware('throttle:60,1');
Route::get("category/{category}/products", [CategoryController::class, 'products'])->middleware('throttle:60,1');

// Manufacturer list/show عمومی؛ گزارش فروش فقط با auth
Route::get('manufacturers', [\App\Http\Controllers\ManufacturerController::class, 'index'])->middleware('throttle:60,1');
Route::get('manufacturers/{manufacturer}', [\App\Http\Controllers\ManufacturerController::class, 'show'])
    ->where('manufacturer', '[0-9]+')
    ->middleware('throttle:60,1');

// ===== سفارش پای میز — فقط لیست و تسویه، نیاز به لاگین ادمین =====
Route::middleware('auth:sanctum')->prefix('shop-tables')->name('shop-tables.')->group(function () {
    Route::get('/', [\App\Http\Controllers\ShopTableController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\ShopTableController::class, 'store']);
    Route::post('/create-defaults', [\App\Http\Controllers\ShopTableController::class, 'createDefaults']);
    Route::put('/{shopTable}', [\App\Http\Controllers\ShopTableController::class, 'update']);
    Route::delete('/{shopTable}', [\App\Http\Controllers\ShopTableController::class, 'destroy']);
});

Route::middleware('auth:sanctum')->prefix('table-orders')->name('table-orders.')->group(function () {
    Route::get('/', [\App\Http\Controllers\TableOrderController::class, 'index']);
    Route::get('/pending-count', [\App\Http\Controllers\TableOrderController::class, 'pendingCount']);
    Route::get('/{tableOrder}', [\App\Http\Controllers\TableOrderController::class, 'show']);
    Route::post('/{tableOrder}/pay', [\App\Http\Controllers\TableOrderController::class, 'pay']);
    Route::post('/{tableOrder}/cancel', [\App\Http\Controllers\TableOrderController::class, 'cancel']);
});

Route::middleware('auth:sanctum')->prefix('shop-services')->name('shop-services.')->group(function () {
    Route::get('/', [\App\Http\Controllers\ShopServiceController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\ShopServiceController::class, 'store']);
    Route::put('/{shopService}', [\App\Http\Controllers\ShopServiceController::class, 'update']);
    Route::delete('/{shopService}', [\App\Http\Controllers\ShopServiceController::class, 'destroy']);
});

Route::middleware('auth:sanctum')->prefix('table-service-requests')->name('table-service-requests.')->group(function () {
    Route::get('/', [\App\Http\Controllers\TableServiceRequestController::class, 'index']);
    Route::get('/pending-count', [\App\Http\Controllers\TableServiceRequestController::class, 'pendingCount']);
    Route::post('/{tableServiceRequest}/schedule', [\App\Http\Controllers\TableServiceRequestController::class, 'schedule']);
    Route::post('/{tableServiceRequest}/done', [\App\Http\Controllers\TableServiceRequestController::class, 'done']);
    Route::post('/{tableServiceRequest}/cancel', [\App\Http\Controllers\TableServiceRequestController::class, 'cancel']);
});

Route::middleware('auth:sanctum')->prefix('table-pagers')->name('table-pagers.')->group(function () {
    Route::get('/', [\App\Http\Controllers\TablePagerController::class, 'index']);
    Route::get('/pending-count', [\App\Http\Controllers\TablePagerController::class, 'pendingCount']);
    Route::post('/{tablePagerCall}/ack', [\App\Http\Controllers\TablePagerController::class, 'ack']);
    Route::post('/{tablePagerCall}/cancel', [\App\Http\Controllers\TablePagerController::class, 'cancel']);
});

Route::group(['middleware' => ['auth:sanctum']], function () {
    // گزارش و لیست‌های سنگین — فقط با توکن ادمین
    Route::prefix('reports')->name('reports.')->middleware('throttle:heavy-read')->group(function () {
        Route::get('/', [\App\Http\Controllers\ReportController::class, 'index']);
        Route::get('/daily', [\App\Http\Controllers\ReportController::class, 'daily']);
    });
    Route::get('product-all', [ProductController::class, 'getAll'])->middleware('throttle:heavy-read');
    Route::get('category-all', [CategoryController::class, 'getAll'])->middleware('throttle:heavy-read');
    Route::get('manufacturers/report/sales', [\App\Http\Controllers\ManufacturerController::class, 'salesReport'])
        ->middleware('throttle:heavy-read');

    Route::prefix('purchased-products')->name('purchased-products.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PurchasedProductController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\PurchasedProductController::class, 'store']);
        Route::get('/credit', [\App\Http\Controllers\PurchasedProductController::class, 'getCreditByPhone']);
        Route::get('/installment-credit', [\App\Http\Controllers\PurchasedProductController::class, 'getInstallmentCredit']);
        Route::post('/calculate-installments', [\App\Http\Controllers\PurchasedProductController::class, 'calculateInstallments']);
        Route::get('/{purchase}', [\App\Http\Controllers\PurchasedProductController::class, 'show']);
        Route::put('/{purchase}', [\App\Http\Controllers\PurchasedProductController::class, 'update']);
        Route::delete('/{purchase}', [\App\Http\Controllers\PurchasedProductController::class, 'destroy']);
        Route::delete('/{purchase}/items/{purchasedProduct}', [\App\Http\Controllers\PurchasedProductController::class, 'returnItem']);
        Route::post('/{purchase}/return', [\App\Http\Controllers\PurchasedProductController::class, 'returnPurchase']);
        Route::get('/{purchase}/return-options', [\App\Http\Controllers\PurchasedProductController::class, 'returnOptions']);
    });

    Route::prefix('customers')->name('customers.')->group(function () {
        Route::post('/register', [\App\Http\Controllers\CustomerController::class, 'registerUserShiksho']);
        Route::get('/club-dashboard', [\App\Http\Controllers\CustomerController::class, 'clubDashboard']);
        Route::get('/', [\App\Http\Controllers\CustomerController::class, 'index']);
        Route::get('/{phone}', [\App\Http\Controllers\CustomerController::class, 'show']);
    });

    Route::prefix('returned-products')->name('returned-products.')->group(function () {
        Route::post('/', [\App\Http\Controllers\ReturnedProductController::class, 'store']);
        Route::get('/', [\App\Http\Controllers\ReturnedProductController::class, 'index']);
    });

    // Store/Shop related routes - require authentication
    Route::get('expenses-statistics', [\App\Http\Controllers\ExpenseController::class, 'statistics']);
    Route::get('expenses-by-category', [\App\Http\Controllers\ExpenseController::class, 'byCategory']);
    Route::post('expenses/{expense}/settle', [\App\Http\Controllers\ExpenseController::class, 'settle']);
    Route::post('expenses/{expense}/apply-advance', [\App\Http\Controllers\ExpenseController::class, 'applyAdvance']);
    Route::post('expenses/{expense}/convert-to-invoice', [\App\Http\Controllers\ExpenseController::class, 'convertToInvoice']);
    Route::resource('expenses', \App\Http\Controllers\ExpenseController::class);
    Route::get('proforma-invoices', [\App\Http\Controllers\ProformaInvoiceController::class, 'index']);
    Route::post('proforma-invoices', [\App\Http\Controllers\ProformaInvoiceController::class, 'store']);
    Route::delete('proforma-invoices/{proformaInvoice}', [\App\Http\Controllers\ProformaInvoiceController::class, 'destroy']);

    // چک‌ها (صادره / دریافتی) — وصول دستی / ظهرنویسی بابت بدهی
    Route::get('cheques/upcoming', [\App\Http\Controllers\ChequeController::class, 'upcoming']);
    Route::post('cheques/{cheque}/clear', [\App\Http\Controllers\ChequeController::class, 'clear']);
    Route::post('cheques/{cheque}/unclear', [\App\Http\Controllers\ChequeController::class, 'unclear']);
    Route::post('cheques/{cheque}/transfer', [\App\Http\Controllers\ChequeController::class, 'transfer']);
    Route::post('cheques/{cheque}/untransfer', [\App\Http\Controllers\ChequeController::class, 'untransfer']);
    Route::resource('cheques', \App\Http\Controllers\ChequeController::class)->except(['create', 'edit']);

    // دسته چک (برگه‌های متوالی برای پرداخت چکی)
    Route::get('cheque-books/{chequeBook}/unused-leaves', [\App\Http\Controllers\ChequeBookController::class, 'unusedLeaves']);
    Route::post('cheque-books/{chequeBook}/leaves/{leaf}/void', [\App\Http\Controllers\ChequeBookController::class, 'voidLeaf']);
    Route::resource('cheque-books', \App\Http\Controllers\ChequeBookController::class)->except(['create', 'edit']);
    Route::get('pos-catalog', [\App\Http\Controllers\PosCatalogController::class, 'index']);
    Route::post('raw-materials/bulk-purchase', [\App\Http\Controllers\RawMaterialController::class, 'bulkPurchase']);
    Route::get('raw-materials/{rawMaterial}/used-in', [\App\Http\Controllers\RawMaterialController::class, 'usedIn']);
    Route::resource('raw-materials', \App\Http\Controllers\RawMaterialController::class)->except(['create', 'edit']);
    Route::post('raw-materials/{rawMaterial}/layer-image', [\App\Http\Controllers\RawMaterialController::class, 'uploadLayerImage']);
    Route::delete('raw-materials/{rawMaterial}/layer-image', [\App\Http\Controllers\RawMaterialController::class, 'deleteLayerImage']);
    Route::post('raw-materials/{rawMaterial}/lots', [\App\Http\Controllers\RawMaterialController::class, 'storeLot']);
    Route::put('raw-materials/{rawMaterial}/lots/{lot}', [\App\Http\Controllers\RawMaterialController::class, 'updateLot']);
    Route::delete('raw-materials/{rawMaterial}/lots/{lot}', [\App\Http\Controllers\RawMaterialController::class, 'destroyLot']);
    Route::get('produced-goods/sales-cover', [\App\Http\Controllers\ProducedGoodController::class, 'salesCover']);
    Route::resource('produced-goods', \App\Http\Controllers\ProducedGoodController::class)->except(['create', 'edit']);
    Route::post('produced-goods/{producedGood}/cover-image', [\App\Http\Controllers\ProducedGoodController::class, 'uploadCoverImage']);
    Route::delete('produced-goods/{producedGood}/cover-image', [\App\Http\Controllers\ProducedGoodController::class, 'deleteCoverImage']);
    Route::post('produced-goods/{producedGood}/produce', [\App\Http\Controllers\ProducedGoodController::class, 'produce']);
    Route::get('produced-goods/{producedGood}/productions', [\App\Http\Controllers\ProducedGoodController::class, 'productions']);
    Route::delete('produced-goods/{producedGood}/productions/{production}', [\App\Http\Controllers\ProducedGoodController::class, 'destroyProduction']);
    Route::get('inventory-wastes', [\App\Http\Controllers\InventoryWasteController::class, 'index']);
    Route::post('inventory-wastes', [\App\Http\Controllers\InventoryWasteController::class, 'store']);
    Route::delete('inventory-wastes/{inventoryWaste}', [\App\Http\Controllers\InventoryWasteController::class, 'destroy']);
    Route::get('warehouse-stocktake/production-week', [\App\Http\Controllers\WarehouseStocktakeController::class, 'productionWeek']);
    Route::post('warehouse-stocktake/apply', [\App\Http\Controllers\WarehouseStocktakeController::class, 'apply']);
    Route::get('low-stock-report', [\App\Http\Controllers\LowStockReportController::class, 'show']);
    Route::post('low-stock-report/calculate', [\App\Http\Controllers\LowStockReportController::class, 'calculate']);
    Route::resource('shop-employees', \App\Http\Controllers\ShopEmployeeController::class);
    Route::get('employee-payrolls', [\App\Http\Controllers\EmployeePayrollController::class, 'index']);
    Route::post('employee-payrolls', [\App\Http\Controllers\EmployeePayrollController::class, 'store']);
    // مساعده قبل از محاسبه حقوق — باید قبل از {employeePayroll} باشد
    Route::post('employee-payrolls/advances', [\App\Http\Controllers\EmployeePayrollPaymentController::class, 'storeAdvance']);
    Route::post('employee-payrolls/bulk-calculate', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'bulkCalculate']);
    Route::get('employee-payrolls/{employeePayroll}', [\App\Http\Controllers\EmployeePayrollController::class, 'show']);
    Route::put('employee-payrolls/{employeePayroll}', [\App\Http\Controllers\EmployeePayrollController::class, 'update']);
    Route::delete('employee-payrolls/{employeePayroll}', [\App\Http\Controllers\EmployeePayrollController::class, 'destroy']);
    // پرداخت‌های چندمرحله‌ای هر فیش حقوقی
    Route::get('employee-payrolls/{employeePayroll}/payments', [\App\Http\Controllers\EmployeePayrollPaymentController::class, 'index']);
    Route::post('employee-payrolls/{employeePayroll}/payments', [\App\Http\Controllers\EmployeePayrollPaymentController::class, 'store']);
    Route::delete('employee-payrolls/{employeePayroll}/payments/{payment}', [\App\Http\Controllers\EmployeePayrollPaymentController::class, 'destroy']);
    // ردیف‌های پاداش/کسر/مالیات فیش
    Route::get('employee-payrolls/{employeePayroll}/items', [\App\Http\Controllers\EmployeePayrollItemController::class, 'index']);
    Route::post('employee-payrolls/{employeePayroll}/items', [\App\Http\Controllers\EmployeePayrollItemController::class, 'store']);
    Route::put('employee-payrolls/{employeePayroll}/items/{item}', [\App\Http\Controllers\EmployeePayrollItemController::class, 'update']);
    Route::delete('employee-payrolls/{employeePayroll}/items/{item}', [\App\Http\Controllers\EmployeePayrollItemController::class, 'destroy']);
    // قالب تکرارشونده، وام، حضور، نسیه فروشگاه
    Route::get('shop-employees/{shopEmployee}/unpaid-debts', [\App\Http\Controllers\EmployeePayrollController::class, 'unpaidDebts']);
    Route::get('shop-employees/{shopEmployee}/payroll-templates', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'templatesIndex']);
    Route::post('shop-employees/{shopEmployee}/payroll-templates', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'templatesStore']);
    Route::delete('shop-employees/{shopEmployee}/payroll-templates/{template}', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'templatesDestroy']);
    Route::get('shop-employees/{shopEmployee}/loans', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'loansIndex']);
    Route::post('shop-employees/{shopEmployee}/loans', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'loansStore']);
    Route::post('shop-employees/{shopEmployee}/loans/{loan}/close', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'loansClose']);
    Route::get('shop-employees/{shopEmployee}/attendance', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'attendanceIndex']);
    Route::post('shop-employees/{shopEmployee}/attendance', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'attendanceUpsert']);
    Route::post('shop-employees/{shopEmployee}/attendance/bulk', [\App\Http\Controllers\EmployeePayrollExtraController::class, 'attendanceBulk']);
    
    // Invoice routes - require authentication
    Route::get('beneficiaries', [\App\Http\Controllers\BeneficiaryController::class, 'index']);
    Route::get('beneficiaries/{id}', [\App\Http\Controllers\BeneficiaryController::class, 'show']);
    Route::get('shop-people', [\App\Http\Controllers\ShopPersonController::class, 'index']);
    Route::put('shop-people', [\App\Http\Controllers\ShopPersonController::class, 'update']);
    Route::resource('invoices', \App\Http\Controllers\InvoiceController::class);
    Route::post('invoices/{invoice}/settle', [\App\Http\Controllers\InvoiceController::class, 'settle']);
    Route::post('invoices/{invoice}/apply-advance', [\App\Http\Controllers\InvoiceController::class, 'applyAdvance']);
    Route::post('invoices/{invoice}/convert-to-expense', [\App\Http\Controllers\InvoiceController::class, 'convertToExpense']);
    Route::post('invoices/{invoice}/image', [\App\Http\Controllers\InvoiceController::class, 'uploadImage']);
    Route::delete('invoices/{invoice}/image', [\App\Http\Controllers\InvoiceController::class, 'deleteImage']);

    Route::get('consumable-withdrawals', [\App\Http\Controllers\ConsumableMaterialController::class, 'withdrawals']);
    Route::post('consumable-materials/bulk-move-to-raw', [\App\Http\Controllers\ConsumableMaterialController::class, 'bulkMoveToRaw']);
    Route::post('consumable-materials/{consumableMaterial}/withdraw', [\App\Http\Controllers\ConsumableMaterialController::class, 'withdraw']);
    Route::post('consumable-materials/{consumableMaterial}/move-to-raw', [\App\Http\Controllers\ConsumableMaterialController::class, 'moveToRaw']);
    Route::resource('consumable-materials', \App\Http\Controllers\ConsumableMaterialController::class)->except(['create', 'edit']);
    Route::resource('manual-trades', \App\Http\Controllers\ManualTradeController::class)->except(['create', 'edit']);
    
    // SMS Logs routes - require authentication
    Route::prefix('sms-logs')->name('sms-logs.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\LogSmsController::class, 'index']);
    });
    
    // Shop SMS Logs routes - require authentication (برای فروشگاه)
    Route::prefix('shop-sms-logs')->name('shop-sms-logs.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ShopSmsLogController::class, 'index']);
        Route::post('refresh-pending', [\App\Http\Controllers\ShopSmsLogController::class, 'refreshPending']);
        Route::post('resend-failed', [\App\Http\Controllers\ShopSmsLogController::class, 'resendFailed']);
        Route::post('{shopSmsLog}/refresh-status', [\App\Http\Controllers\ShopSmsLogController::class, 'refreshStatus']);
        Route::get('/{shopSmsLog}', [\App\Http\Controllers\ShopSmsLogController::class, 'show']);
    });

    Route::get('shop-access', [\App\Http\Controllers\ShopAccessController::class, 'show']);
    Route::get('shop-contract', [\App\Http\Controllers\ShopContractController::class, 'show']);
    Route::post('shop-contract/send-code', [\App\Http\Controllers\ShopContractController::class, 'sendCode'])
        ->middleware('throttle:6,1');
    Route::post('shop-contract/accept', [\App\Http\Controllers\ShopContractController::class, 'accept'])
        ->middleware('throttle:15,1');

    // قرارداد خدمات حسابداری فروشگاه (مدیر فروشگاه)
    Route::get('accounting-service', [\App\Http\Controllers\AccountingServiceContractController::class, 'show']);
    Route::post('accounting-service/request', [\App\Http\Controllers\AccountingServiceContractController::class, 'request'])
        ->middleware('throttle:10,1');
    Route::post('accounting-service/send-code', [\App\Http\Controllers\AccountingServiceContractController::class, 'sendCode'])
        ->middleware('throttle:6,1');
    Route::post('accounting-service/accept', [\App\Http\Controllers\AccountingServiceContractController::class, 'accept'])
        ->middleware('throttle:15,1');
    Route::post('accounting-service/invoices/{invoice}/pay', [\App\Http\Controllers\AccountingServiceContractController::class, 'payInvoice'])
        ->where('invoice', '[0-9]+')
        ->middleware('throttle:20,1');

    Route::get('shop-permissions', [\App\Http\Controllers\ShopEmployeeController::class, 'permissionOptions']);

    // حسابرس: صاحب فروشگاه مدیریت می‌کند، حسابرس بین فروشگاه‌هایش جابه‌جا می‌شود
    Route::get('shop-auditors', [\App\Http\Controllers\ShopAuditorController::class, 'index']);
    Route::post('shop-auditors', [\App\Http\Controllers\ShopAuditorController::class, 'store']);
    Route::put('shop-auditors/{shopAuditor}', [\App\Http\Controllers\ShopAuditorController::class, 'update']);
    Route::delete('shop-auditors/{shopAuditor}', [\App\Http\Controllers\ShopAuditorController::class, 'destroy']);
    Route::get('auditor/shops', [\App\Http\Controllers\AuditorShopController::class, 'index']);
    Route::post('auditor/shops/{atelier}/select', [\App\Http\Controllers\AuditorShopController::class, 'select'])
        ->where('atelier', '[0-9]+');

    Route::prefix('formal-invoice')->group(function () {
        Route::get('seller', [\App\Http\Controllers\FormalInvoiceController::class, 'sellerShow']);
        Route::put('seller', [\App\Http\Controllers\FormalInvoiceController::class, 'sellerUpdate']);
        Route::get('buyer/{phone}', [\App\Http\Controllers\FormalInvoiceController::class, 'buyerShow']);
        Route::put('buyer', [\App\Http\Controllers\FormalInvoiceController::class, 'buyerUpdate']);
        Route::get('purchase/{purchase}', [\App\Http\Controllers\FormalInvoiceController::class, 'purchaseBundle']);
    });

    Route::get('shop-backup', [\App\Http\Controllers\ShopBackupController::class, 'show']);
    Route::get('shop-backup/download', [\App\Http\Controllers\ShopBackupController::class, 'download'])
        ->middleware('throttle:5,1');
    Route::post('shop-backup/restore', [\App\Http\Controllers\ShopBackupController::class, 'restore'])
        ->middleware('throttle:2,1');
    Route::get('shop-backup/google-sheet', [\App\Http\Controllers\ShopGoogleSheetController::class, 'show']);
    Route::put('shop-backup/google-sheet', [\App\Http\Controllers\ShopGoogleSheetController::class, 'update'])
        ->middleware('throttle:10,1');
    Route::delete('shop-backup/google-sheet', [\App\Http\Controllers\ShopGoogleSheetController::class, 'destroy']);
    Route::post('shop-backup/google-sheet/oauth-url', [\App\Http\Controllers\ShopGoogleSheetController::class, 'oauthUrl'])
        ->middleware('throttle:10,1');
    Route::put('shop-backup/google-sheet/tables', [\App\Http\Controllers\ShopGoogleSheetController::class, 'updateTables']);
    Route::post('shop-backup/google-sheet/export', [\App\Http\Controllers\ShopGoogleSheetController::class, 'export'])
        ->middleware('throttle:3,1');

    Route::get('referral', [\App\Http\Controllers\ReferralController::class, 'show']);

    Route::get('dashboard/summary', [\App\Http\Controllers\DashboardController::class, 'summary']);
    Route::get('dashboard/sales-by-day', [\App\Http\Controllers\DashboardController::class, 'salesByDay']);
    Route::get('dashboard/daily-sales', [\App\Http\Controllers\DashboardController::class, 'dailySales']);

    Route::get('returned-products/grid', [\App\Http\Controllers\ReturnedProductController::class, 'grid']);
    Route::get('purchase-item-returns/grid', [\App\Http\Controllers\PurchaseItemReturnController::class, 'grid']);

    Route::get('daily-reconciliations', [\App\Http\Controllers\DailyShopReconciliationController::class, 'index']);
    Route::post('daily-reconciliations', [\App\Http\Controllers\DailyShopReconciliationController::class, 'store']);
    Route::match(['get', 'post'], 'daily-reconciliations/{date}/balances', [\App\Http\Controllers\DailyShopReconciliationController::class, 'balances'])
        ->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}');
    Route::get('daily-reconciliations/{date}', [\App\Http\Controllers\DailyShopReconciliationController::class, 'show'])
        ->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}');

    Route::get('shop-accounts', [\App\Http\Controllers\ShopAccountController::class, 'index']);
    Route::get('shop-accounts/balance-adjustments', [\App\Http\Controllers\ShopAccountController::class, 'balanceAdjustments']);
    Route::get('shop-accounts/petty-cash-transactions', [\App\Http\Controllers\ShopAccountController::class, 'pettyCashTransactions']);
    Route::get('shop-accounts/{shopAccount}/transactions', [\App\Http\Controllers\ShopAccountController::class, 'transactions']);
    Route::post('shop-accounts/set-balances', [\App\Http\Controllers\ShopAccountController::class, 'setBalances']);
    Route::post('shop-accounts', [\App\Http\Controllers\ShopAccountController::class, 'store']);
    Route::put('shop-accounts/{shopAccount}', [\App\Http\Controllers\ShopAccountController::class, 'update']);
    Route::delete('shop-accounts/{shopAccount}', [\App\Http\Controllers\ShopAccountController::class, 'destroy']);

    Route::get('shop-partners', [\App\Http\Controllers\ShopPartnerController::class, 'index']);
    Route::post('shop-partners', [\App\Http\Controllers\ShopPartnerController::class, 'store']);
    Route::get('shop-partners/profit-preview', [\App\Http\Controllers\ShopPartnerController::class, 'profitPreview']);
    Route::get('shop-partners/activity-log', [\App\Http\Controllers\ShopPartnerController::class, 'activityLog']);
    Route::post('shop-partners/settle', [\App\Http\Controllers\ShopPartnerController::class, 'settle']);
    Route::get('shop-partners/settlements', [\App\Http\Controllers\ShopPartnerController::class, 'settlements']);
    Route::get('shop-partners/settlements/{settlement}', [\App\Http\Controllers\ShopPartnerController::class, 'showSettlement']);
    Route::delete('shop-partners/settlements/{settlement}', [\App\Http\Controllers\ShopPartnerController::class, 'destroySettlement']);
    Route::post('shop-partners/{shopPartner}/settle-profit', [\App\Http\Controllers\ShopPartnerController::class, 'settlePartner']);
    Route::put('shop-partners/{shopPartner}', [\App\Http\Controllers\ShopPartnerController::class, 'update']);
    Route::delete('shop-partners/{shopPartner}', [\App\Http\Controllers\ShopPartnerController::class, 'destroy']);

    Route::get('accounting/expense-accounts', [\App\Http\Controllers\AccountingAccountController::class, 'expenseAccounts']);
    Route::get('accounting/accounts', [\App\Http\Controllers\AccountingAccountController::class, 'index']);
    Route::post('accounting/accounts', [\App\Http\Controllers\AccountingAccountController::class, 'store']);
    Route::get('accounting/accounts/{accountingAccount}/next-code', [\App\Http\Controllers\AccountingAccountController::class, 'nextCode']);
    Route::put('accounting/accounts/{accountingAccount}', [\App\Http\Controllers\AccountingAccountController::class, 'update']);
    Route::get('accounting/posting-maps', [\App\Http\Controllers\AccountingPostingMapController::class, 'index']);
    Route::put('accounting/posting-maps/{eventKey}', [\App\Http\Controllers\AccountingPostingMapController::class, 'update'])
        ->where('eventKey', '[A-Za-z0-9_.\-]+');

    Route::get('accounting/vouchers', [\App\Http\Controllers\AccountingVoucherController::class, 'index']);
    Route::post('accounting/vouchers/self-test', [\App\Http\Controllers\AccountingVoucherController::class, 'selfTest']);
    Route::post('accounting/vouchers', [\App\Http\Controllers\AccountingVoucherController::class, 'store']);
    Route::get('accounting/vouchers/{accountingVoucher}', [\App\Http\Controllers\AccountingVoucherController::class, 'show']);
    Route::post('accounting/vouchers/{accountingVoucher}/reverse', [\App\Http\Controllers\AccountingVoucherController::class, 'reverse']);
    Route::post('accounting/vouchers/{accountingVoucher}/reverse-operation', [\App\Http\Controllers\AccountingVoucherController::class, 'reverseOperation']);
    Route::post('accounting/vouchers/{accountingVoucher}/reverse-settlement', [\App\Http\Controllers\AccountingVoucherController::class, 'reverseSettlement']);
    Route::get('accounting/opening', [\App\Http\Controllers\AccountingVoucherController::class, 'openingStatus']);
    Route::post('accounting/opening', [\App\Http\Controllers\AccountingVoucherController::class, 'opening']);
    Route::post('accounting/sync-expenses', [\App\Http\Controllers\AccountingVoucherController::class, 'syncExpenses']);
    Route::post('accounting/convert-owner-credit-to-equity', [\App\Http\Controllers\AccountingVoucherController::class, 'convertOwnerCreditToEquity']);
    Route::post('accounting/convert-invoice-credit-to-equity', [\App\Http\Controllers\AccountingVoucherController::class, 'convertInvoiceCreditToEquity']);
    Route::post('accounting/settle-shop-credit-from-cash', [\App\Http\Controllers\AccountingVoucherController::class, 'settleShopCreditFromCash']);
    Route::get('accounting/period-close/preview', [\App\Http\Controllers\AccountingPeriodCloseController::class, 'preview']);
    Route::post('accounting/period-close/reopen', [\App\Http\Controllers\AccountingPeriodCloseController::class, 'reopen']);
    Route::get('accounting/period-close', [\App\Http\Controllers\AccountingPeriodCloseController::class, 'status']);
    Route::post('accounting/period-close', [\App\Http\Controllers\AccountingPeriodCloseController::class, 'store']);
    Route::post('accounting/year-close', [\App\Http\Controllers\AccountingPeriodCloseController::class, 'store']);

    // حسابرس: کار در دوره‌های بسته + لاگ تغییرات
    Route::get('accounting/periods', [\App\Http\Controllers\AccountingAuditorController::class, 'periods']);
    Route::get('accounting/audit-log', [\App\Http\Controllers\AccountingAuditorController::class, 'auditLog']);
    Route::post('accounting/auditor/vouchers', [\App\Http\Controllers\AccountingAuditorController::class, 'store']);
    Route::post('accounting/auditor/vouchers/{accountingVoucher}/correct', [\App\Http\Controllers\AccountingAuditorController::class, 'correct']);
    Route::post('accounting/auditor/vouchers/{accountingVoucher}/reverse', [\App\Http\Controllers\AccountingAuditorController::class, 'reverse']);
    Route::post('accounting/auditor/prior-year-adjust', [\App\Http\Controllers\AccountingAuditorController::class, 'priorYearAdjust']);

    Route::get('accounting/trial-balance', [\App\Http\Controllers\AccountingReportController::class, 'trialBalance']);
    Route::get('accounting/ledger', [\App\Http\Controllers\AccountingReportController::class, 'ledger']);
    Route::get('accounting/journal', [\App\Http\Controllers\AccountingReportController::class, 'journal']);
    Route::get('accounting/electronic-ledger', [\App\Http\Controllers\AccountingReportController::class, 'electronicLedger']);
    Route::get('accounting/tax-readiness', [\App\Http\Controllers\AccountingReportController::class, 'taxReadiness']);
    Route::get('accounting/profit-loss', [\App\Http\Controllers\AccountingReportController::class, 'profitLoss']);
    Route::get('accounting/balance-sheet', [\App\Http\Controllers\AccountingReportController::class, 'balanceSheet']);
    Route::get('accounting/vat', [\App\Http\Controllers\AccountingReportController::class, 'vat']);

    // سامانه مؤدیان (زیر حسابداری)
    Route::prefix('accounting/moadian')->group(function () {
        Route::get('summary', [\App\Http\Controllers\MoadianController::class, 'summary']);
        Route::get('settings', [\App\Http\Controllers\MoadianController::class, 'showSettings']);
        Route::put('settings', [\App\Http\Controllers\MoadianController::class, 'updateSettings']);
        Route::post('generate-key', [\App\Http\Controllers\MoadianController::class, 'generateKey']);
        Route::post('test-connection', [\App\Http\Controllers\MoadianController::class, 'testConnection']);
        Route::post('run', [\App\Http\Controllers\MoadianController::class, 'runNow']);
        Route::get('documents', [\App\Http\Controllers\MoadianController::class, 'documents']);
        Route::post('documents/retry-failed', [\App\Http\Controllers\MoadianController::class, 'retryFailed']);
        Route::get('documents/{id}', [\App\Http\Controllers\MoadianController::class, 'showDocument'])->where('id', '[0-9]+');
        Route::post('documents/{id}/retry', [\App\Http\Controllers\MoadianController::class, 'retryDocument'])->where('id', '[0-9]+');
        Route::get('stuff-ids/lookup', [\App\Http\Controllers\MoadianController::class, 'lookupStuffId']);
        Route::get('stuff-ids', [\App\Http\Controllers\MoadianController::class, 'stuffIds']);
        Route::post('stuff-ids', [\App\Http\Controllers\MoadianController::class, 'storeStuffId']);
        Route::put('stuff-ids/{id}', [\App\Http\Controllers\MoadianController::class, 'updateStuffId'])->where('id', '[0-9]+');
        Route::delete('stuff-ids/{id}', [\App\Http\Controllers\MoadianController::class, 'destroyStuffId'])->where('id', '[0-9]+');
        Route::get('products', [\App\Http\Controllers\MoadianController::class, 'products']);
        Route::post('products/assign', [\App\Http\Controllers\MoadianController::class, 'assignProducts']);
    });

    // شارژ تنخواه از حساب‌های اصلی فروشگاه
    Route::get('shop-account-transfers', [\App\Http\Controllers\ShopAccountTransferController::class, 'index']);
    Route::post('shop-account-transfers', [\App\Http\Controllers\ShopAccountTransferController::class, 'store']);
    Route::delete('shop-account-transfers/{shopAccountTransfer}', [\App\Http\Controllers\ShopAccountTransferController::class, 'destroy']);

    Route::prefix('shop-sms-quota')->name('shop-sms-quota.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ShopSmsQuotaController::class, 'show']);
        Route::post('/estimate', [\App\Http\Controllers\ShopSmsQuotaController::class, 'estimate']);
    });

    Route::prefix('sms-packages')->name('sms-packages.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ShopSmsPackageController::class, 'index']);
        Route::post('/{smsPackage}/purchase', [\App\Http\Controllers\ShopSmsPackageController::class, 'purchase']);
    });
    Route::get('sms-package-orders', [\App\Http\Controllers\ShopSmsPackageController::class, 'orders'])
        ->name('sms-package-orders.index');

    Route::get('payments/catalog', [\App\Http\Controllers\GatewayPaymentController::class, 'catalog']);
    Route::post('payments/start', [\App\Http\Controllers\GatewayPaymentController::class, 'start']);
    Route::get('payments/{authority}', [\App\Http\Controllers\GatewayPaymentController::class, 'show'])
        ->where('authority', '[A-Za-z0-9\-]+');
    Route::post('shop-packages/start', [\App\Http\Controllers\ShopPackageController::class, 'start'])
        ->middleware('throttle:20,1');

    // Manufacturer routes - require authentication (POST/PUT/DELETE)
    Route::post('manufacturers', [\App\Http\Controllers\ManufacturerController::class, 'store']);
    Route::put('manufacturers/{manufacturer}', [\App\Http\Controllers\ManufacturerController::class, 'update']);
    Route::delete('manufacturers/{manufacturer}', [\App\Http\Controllers\ManufacturerController::class, 'destroy']);

        // Broadcast message to selected customers
    Route::get('customer-broadcast/list', [\App\Http\Controllers\CustomerController::class, 'getCustomersForBroadcast'])
        ->middleware('throttle:heavy-read');
    Route::post('customer-broadcast/message', [\App\Http\Controllers\CustomerController::class, 'broadcastMessage'])
        ->middleware('throttle:sms');

    Route::get('shop-customer-groups', [\App\Http\Controllers\ShopCustomerGroupController::class, 'index']);
    Route::post('shop-customer-groups', [\App\Http\Controllers\ShopCustomerGroupController::class, 'store']);
    Route::put('shop-customer-groups/{group}', [\App\Http\Controllers\ShopCustomerGroupController::class, 'update'])
        ->where('group', '[0-9]+');
    Route::delete('shop-customer-groups/{group}', [\App\Http\Controllers\ShopCustomerGroupController::class, 'destroy'])
        ->where('group', '[0-9]+');

    Route::prefix('smart-customer')->group(function () {
        Route::get('overview', [\App\Http\Controllers\SmartCustomerController::class, 'overview']);
        Route::get('customers', [\App\Http\Controllers\SmartCustomerController::class, 'customers']);
        Route::get('thresholds', [\App\Http\Controllers\SmartCustomerController::class, 'thresholds']);
        Route::put('thresholds', [\App\Http\Controllers\SmartCustomerController::class, 'updateThresholds']);
        Route::post('recompute', [\App\Http\Controllers\SmartCustomerController::class, 'recompute']);
        Route::get('product-signals', [\App\Http\Controllers\SmartCustomerController::class, 'productSignals']);
        Route::get('actions', [\App\Http\Controllers\SmartCustomerController::class, 'actions']);
        Route::post('actions/bulk', [\App\Http\Controllers\SmartCustomerController::class, 'bulkActions']);
        Route::post('actions/{action}/dismiss', [\App\Http\Controllers\SmartCustomerController::class, 'dismissAction'])
            ->where('action', '[0-9]+');
        Route::post('actions/{action}/execute', [\App\Http\Controllers\SmartCustomerController::class, 'executeAction'])
            ->where('action', '[0-9]+');

        Route::get('campaigns', [\App\Http\Controllers\SmartCampaignController::class, 'index']);
        Route::get('campaign-products', [\App\Http\Controllers\SmartCampaignController::class, 'products']);
        Route::post('campaign-products/audience', [\App\Http\Controllers\SmartCampaignController::class, 'productAudience']);
        Route::post('campaigns', [\App\Http\Controllers\SmartCampaignController::class, 'store']);
        Route::get('campaigns/{campaign}', [\App\Http\Controllers\SmartCampaignController::class, 'show'])
            ->where('campaign', '[0-9]+');
        Route::put('campaigns/{campaign}', [\App\Http\Controllers\SmartCampaignController::class, 'update'])
            ->where('campaign', '[0-9]+');
        Route::delete('campaigns/{campaign}', [\App\Http\Controllers\SmartCampaignController::class, 'destroy'])
            ->where('campaign', '[0-9]+');
        Route::get('campaigns/{campaign}/preview', [\App\Http\Controllers\SmartCampaignController::class, 'preview'])
            ->where('campaign', '[0-9]+');
        Route::post('campaigns/{campaign}/run', [\App\Http\Controllers\SmartCampaignController::class, 'run'])
            ->where('campaign', '[0-9]+')
            ->middleware('throttle:sms');
        Route::get('campaigns/{campaign}/runs', [\App\Http\Controllers\SmartCampaignController::class, 'runs'])
            ->where('campaign', '[0-9]+');
        Route::get('campaigns/{campaign}/logs', [\App\Http\Controllers\SmartCampaignController::class, 'logs'])
            ->where('campaign', '[0-9]+');
        Route::get('campaigns/{campaign}/report', [\App\Http\Controllers\SmartCampaignController::class, 'report'])
            ->where('campaign', '[0-9]+');
    });

    Route::post('product-stock-notify', [\App\Http\Controllers\ProductStockNotifyController::class, 'store']);
    Route::get('category-stock-notify', [\App\Http\Controllers\CategoryStockNotifyController::class, 'index']);
    Route::post('category-stock-notify', [\App\Http\Controllers\CategoryStockNotifyController::class, 'store']);
    Route::put('category-stock-notify/{id}', [\App\Http\Controllers\CategoryStockNotifyController::class, 'update'])
        ->whereNumber('id');
    Route::delete('category-stock-notify/{id}', [\App\Http\Controllers\CategoryStockNotifyController::class, 'destroy'])
        ->whereNumber('id');

    // Product routes that require authentication
    Route::post("product", [ProductController::class, 'store']);
    Route::put("product/{product}", [ProductController::class, 'update'])->where('product', '[0-9]+')->name('product.update');
    Route::post("product/{product}/set-active", [ProductController::class, 'setActive'])->where('product', '[0-9]+');
    Route::delete("product/{product}", [ProductController::class, 'destroy'])->where('product', '[0-9]+');
    Route::delete("product/{product}/image/{imageId}", [ProductController::class, 'deleteImage']);
    Route::post("products/bulk-store", [ProductController::class, 'bulkStore']);
    Route::post("products/apply-discount", [ProductController::class, 'applyDiscount']);
    Route::put("products/bulk-update", [ProductController::class, 'bulkUpdate']);

    // Category routes that require authentication
    Route::post("category", [CategoryController::class, 'store']);
    Route::put("category/{category}", [CategoryController::class, 'update']);
    Route::delete("category/{category}", [CategoryController::class, 'destroy']);

    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [\App\Http\Controllers\SettingController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\SettingController::class, 'store']);
        Route::get('/loyalty-credit', [\App\Http\Controllers\SettingController::class, 'getLoyaltyCreditStatus']);
        Route::post('/loyalty-credit/toggle', [\App\Http\Controllers\SettingController::class, 'toggleLoyaltyCredit']);
        Route::get('/loyalty-credit-tiers', [\App\Http\Controllers\SettingController::class, 'getLoyaltyCreditTiers']);
        Route::post('/loyalty-credit-tiers', [\App\Http\Controllers\SettingController::class, 'setLoyaltyCreditTiers']);
        Route::put('/loyalty-credit-tiers', [\App\Http\Controllers\SettingController::class, 'setLoyaltyCreditTiers']);
        Route::get('/credit-expiry-days', [\App\Http\Controllers\SettingController::class, 'getCreditExpiryDays']);
        Route::post('/credit-expiry-days', [\App\Http\Controllers\SettingController::class, 'setCreditExpiryDays']);
        Route::put('/credit-expiry-days', [\App\Http\Controllers\SettingController::class, 'setCreditExpiryDays']);
        Route::get('/installment-interest-rate', [\App\Http\Controllers\SettingController::class, 'getInstallmentInterestRate']);
        Route::post('/installment-interest-rate', [\App\Http\Controllers\SettingController::class, 'setInstallmentInterestRate']);
        Route::put('/installment-interest-rate', [\App\Http\Controllers\SettingController::class, 'setInstallmentInterestRate']);
        Route::get('/payroll', [\App\Http\Controllers\SettingController::class, 'getPayrollSettings']);
        Route::post('/payroll', [\App\Http\Controllers\SettingController::class, 'setPayrollSettings']);
        Route::put('/payroll', [\App\Http\Controllers\SettingController::class, 'setPayrollSettings']);
        Route::get('/sale-return-days', [\App\Http\Controllers\SettingController::class, 'getSaleReturnDays']);
        Route::post('/sale-return-days', [\App\Http\Controllers\SettingController::class, 'setSaleReturnDays']);
        Route::put('/sale-return-days', [\App\Http\Controllers\SettingController::class, 'setSaleReturnDays']);
        Route::get('/reserv-menu-theme', [\App\Http\Controllers\SettingController::class, 'getReservMenuTheme']);
        Route::post('/reserv-menu-background', [\App\Http\Controllers\SettingController::class, 'uploadReservMenuBackground']);
        Route::delete('/reserv-menu-background', [\App\Http\Controllers\SettingController::class, 'deleteReservMenuBackground']);
        Route::post('/reserv-menu-icon', [\App\Http\Controllers\SettingController::class, 'uploadReservMenuIcon']);
        Route::delete('/reserv-menu-icon', [\App\Http\Controllers\SettingController::class, 'deleteReservMenuIcon']);
        Route::get('/online-storefront', [\App\Http\Controllers\SettingController::class, 'getOnlineStorefront']);
        Route::put('/online-storefront', [\App\Http\Controllers\SettingController::class, 'updateOnlineStorefront']);
        Route::post('/online-storefront', [\App\Http\Controllers\SettingController::class, 'updateOnlineStorefront']);
        Route::post('/online-storefront-logo', [\App\Http\Controllers\SettingController::class, 'uploadOnlineStorefrontLogo']);
        Route::delete('/online-storefront-logo', [\App\Http\Controllers\SettingController::class, 'deleteOnlineStorefrontLogo']);
        Route::post('/online-storefront-banner', [\App\Http\Controllers\SettingController::class, 'uploadOnlineStorefrontBanner']);
        $reservedSettingKeys = 'loyalty-credit-tiers|loyalty-credit|credit-expiry-days|installment-interest-rate|payroll|sale-return-days|reserv-menu-theme|reserv-menu-background|reserv-menu-icon|online-storefront|online-storefront-logo|online-storefront-banner';
        Route::get('/{key}', [\App\Http\Controllers\SettingController::class, 'show'])
            ->where('key', '^(?!'.$reservedSettingKeys.').+');
        Route::put('/{key}', [\App\Http\Controllers\SettingController::class, 'update'])
            ->where('key', '^(?!'.$reservedSettingKeys.').+');
    });

    // Installment routes - requires admin authentication
    Route::prefix('installments')->name('installments.')->group(function () {
        Route::get('/by-phone', [\App\Http\Controllers\InstallmentController::class, 'getByPhone']);
        Route::get('/unpaid', [\App\Http\Controllers\InstallmentController::class, 'unpaid']);
    });

    // Installment Credit CRUD routes - requires admin authentication
    Route::prefix('installment-credits')->name('installment-credits.')->group(function () {
        Route::get('/', [\App\Http\Controllers\InstallmentCreditController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\InstallmentCreditController::class, 'store']);
        Route::get('/{phone}', [\App\Http\Controllers\InstallmentCreditController::class, 'show']);
        Route::put('/{phone}', [\App\Http\Controllers\InstallmentCreditController::class, 'update']);
        Route::delete('/{phone}', [\App\Http\Controllers\InstallmentCreditController::class, 'destroy']);
    });

    // Purchase installment routes - requires authentication
    Route::prefix('purchased-products')->name('purchased-products.installments.')->group(function () {
        Route::get('/{purchase}/installments', [\App\Http\Controllers\InstallmentController::class, 'index']);
        Route::post('/{purchase}/installments/{installment}/pay', [\App\Http\Controllers\InstallmentController::class, 'pay']);
    });

    Route::prefix('purchase-debts')->name('purchase-debts.')->group(function () {
        Route::post('/', [\App\Http\Controllers\PurchaseDebtController::class, 'store']);
        Route::get('/grid', [\App\Http\Controllers\PurchaseDebtController::class, 'grid']);
        Route::get('/by-phone', [\App\Http\Controllers\PurchaseDebtController::class, 'byPhone']);
        Route::post('/settle-with-cheque', [\App\Http\Controllers\PurchaseDebtController::class, 'settleWithCheque']);
        Route::post('/settle-by-amount', [\App\Http\Controllers\PurchaseDebtController::class, 'settleByAmount']);
        Route::get('/transactions', [\App\Http\Controllers\PurchaseDebtController::class, 'transactions']);
        Route::get('/{purchase}', [\App\Http\Controllers\PurchaseDebtController::class, 'show']);
        Route::post('/{purchase}/settle', [\App\Http\Controllers\PurchaseDebtController::class, 'settle']);
        Route::delete('/{purchase}', [\App\Http\Controllers\PurchaseDebtController::class, 'destroy']);
    });

    // Financial Report routes - requires authentication
    Route::prefix('financial-report')->name('financial-report.')->group(function () {
        Route::get('/monthly', [\App\Http\Controllers\FinancialReportController::class, 'monthlyReport']);
        Route::get('/capital-gap', [\App\Http\Controllers\FinancialReportController::class, 'capitalGap']);
        Route::get('/outstanding', [\App\Http\Controllers\OutstandingSettlementController::class, 'index']);
        Route::get('/reminders', [\App\Http\Controllers\OutstandingSettlementController::class, 'reminders']);
    });

    Route::get('financial-day-activity', [\App\Http\Controllers\FinancialDayActivityController::class, 'index']);

    Route::get('shop-health', [\App\Http\Controllers\ShopDataHealthController::class, 'show']);
    Route::post('shop-health/fix-voided-credit-returns', [\App\Http\Controllers\ShopDataHealthController::class, 'fixVoidedCreditReturns']);

    // Admin routes
    Route::name('admin.')->prefix('admin')->group(function () {
        
        // اضافه کردن روت‌های مدیریت محصولات
        

        Route::middleware(['senf.admin', 'city.access', 'senf.schema'])->group(function () {
            Route::resource("atelier", \App\Http\Controllers\Admin\AtelierController::class);
            Route::post("/atelier/confirm/{atelier}", [\App\Http\Controllers\Admin\AtelierController::class, "confirm"]);
            Route::resource("cameraman", \App\Http\Controllers\Admin\CameramanController::class);
            Route::post("/cameraman/confirm/{cameraman}", [\App\Http\Controllers\Admin\CameramanController::class, "confirm"]);
            Route::post("/cameraman/reset-password/{cameraman}", [\App\Http\Controllers\Admin\CameramanController::class, "resetPassword"]);
            Route::get('senf-admins', [\App\Http\Controllers\Admin\SenfAdminController::class, 'index']);
            Route::post('senf-admins', [\App\Http\Controllers\Admin\SenfAdminController::class, 'store']);
            Route::put('senf-admins/{user}', [\App\Http\Controllers\Admin\SenfAdminController::class, 'update']);
            Route::delete('senf-admins/{user}', [\App\Http\Controllers\Admin\SenfAdminController::class, 'destroy']);
            Route::get('senf-sms', [\App\Http\Controllers\Admin\SenfAdminSmsController::class, 'show']);
            Route::get('senf-sms-packages', [\App\Http\Controllers\Admin\SenfAdminSmsController::class, 'packages']);
            Route::post('senf-sms-packages/{smsPackage}/purchase', [\App\Http\Controllers\Admin\SenfAdminSmsController::class, 'purchase']);
        });

        Route::get('shops', [\App\Http\Controllers\Admin\ShopSmsQuotaController::class, 'index']);
        Route::put('shops/{atelier}', [\App\Http\Controllers\Admin\ShopSmsQuotaController::class, 'update']);
        Route::get('shop-sms-quota', [\App\Http\Controllers\Admin\ShopSmsQuotaController::class, 'index']);
        Route::get('shop-sms-quota/{atelier}', [\App\Http\Controllers\Admin\ShopSmsQuotaController::class, 'show']);
        Route::put('shop-sms-quota/{atelier}', [\App\Http\Controllers\Admin\ShopSmsQuotaController::class, 'update']);
        Route::get('shop-service-access', [\App\Http\Controllers\Admin\ShopRoomServiceAccessController::class, 'index']);
        Route::put('shop-service-access/{atelier}', [\App\Http\Controllers\Admin\ShopRoomServiceAccessController::class, 'update']);
        Route::post('shop-service-access/{atelier}', [\App\Http\Controllers\Admin\ShopRoomServiceAccessController::class, 'update']);

        Route::get('sms-package-orders', [\App\Http\Controllers\Admin\SmsPackageOrderController::class, 'index']);
        Route::get('sms-package-orders/{smsPackageOrder}', [\App\Http\Controllers\Admin\SmsPackageOrderController::class, 'show']);
        Route::post('sms-package-orders/{smsPackageOrder}/approve', [\App\Http\Controllers\Admin\SmsPackageOrderController::class, 'approve']);
        Route::post('sms-package-orders/{smsPackageOrder}/reject', [\App\Http\Controllers\Admin\SmsPackageOrderController::class, 'reject']);

        Route::get('shop-plans', [\App\Http\Controllers\Admin\ShopPlanController::class, 'index']);
        Route::post('shop-plans', [\App\Http\Controllers\Admin\ShopPlanController::class, 'store']);
        Route::put('shop-plans/{shopPlan}', [\App\Http\Controllers\Admin\ShopPlanController::class, 'update']);

        Route::get('shop-packages', [\App\Http\Controllers\Admin\ShopPackageController::class, 'index']);
        Route::put('shop-packages/{slug}', [\App\Http\Controllers\Admin\ShopPackageController::class, 'update'])
            ->where('slug', '[A-Za-z0-9_\-]+');

        Route::get('product-plans', [\App\Http\Controllers\Admin\ProductPlanController::class, 'index']);
        Route::post('product-plans', [\App\Http\Controllers\Admin\ProductPlanController::class, 'store']);
        Route::put('product-plans/{productPlan}', [\App\Http\Controllers\Admin\ProductPlanController::class, 'update']);
        Route::get('product-plan-orders', [\App\Http\Controllers\Admin\ProductPlanOrderController::class, 'index']);

        Route::middleware(['senf.admin', 'city.access', 'senf.schema'])->group(function () {
            Route::resource("ceremony", \App\Http\Controllers\Admin\CeremonyController::class);
            Route::post("/ceremony/confirm/{ceremony}", [\App\Http\Controllers\Admin\CeremonyController::class, "confirm"]);

            Route::resource("talar", \App\Http\Controllers\Admin\TalarController::class);
            Route::post("/talar/confirm/{talar}", [\App\Http\Controllers\Admin\TalarController::class, "confirm"]);

            Route::resource("garden", \App\Http\Controllers\Admin\GardenController::class);
            Route::post("/garden/confirm/{garden}", [\App\Http\Controllers\Admin\GardenController::class, "confirm"]);

            // مدیریت مرخصی‌ها
            Route::resource("leave", \App\Http\Controllers\Admin\LeaveController::class)->only(["index", "update", "show"]);
            Route::post("/leave/confirm/{leave}", [\App\Http\Controllers\Admin\LeaveController::class, "confirm"]);
        });

        // گرید درخواست‌های اعطای نمایندگی
        Route::get('agency-requests', [\App\Http\Controllers\Admin\AgencyRequestController::class, 'index']);
        Route::get('agency-requests/{agencyRequest}', [\App\Http\Controllers\Admin\AgencyRequestController::class, 'show']);
        Route::put('agency-requests/{agencyRequest}', [\App\Http\Controllers\Admin\AgencyRequestController::class, 'update']);
        Route::delete('agency-requests/{agencyRequest}', [\App\Http\Controllers\Admin\AgencyRequestController::class, 'destroy']);

        // گرید درخواست‌های مشاوره / خرید منوی دیجیتال
        Route::get('consultation-requests', [\App\Http\Controllers\Admin\ConsultationRequestController::class, 'index']);
        Route::get('consultation-requests/{consultationRequest}', [\App\Http\Controllers\Admin\ConsultationRequestController::class, 'show']);
        Route::put('consultation-requests/{consultationRequest}', [\App\Http\Controllers\Admin\ConsultationRequestController::class, 'update']);
        Route::delete('consultation-requests/{consultationRequest}', [\App\Http\Controllers\Admin\ConsultationRequestController::class, 'destroy']);

        // قرارداد حسابداری فروشگاه — درخواست‌ها، تنظیم هزینه، آیتم‌های اضافه
        Route::get('accounting-service/offers', [\App\Http\Controllers\Admin\AccountingServiceAdminController::class, 'offers']);
        Route::get('accounting-service/offers/{offer}', [\App\Http\Controllers\Admin\AccountingServiceAdminController::class, 'showOffer'])
            ->where('offer', '[0-9]+');
        Route::post('accounting-service/offers', [\App\Http\Controllers\Admin\AccountingServiceAdminController::class, 'createOfferForShop']);
        Route::put('accounting-service/offers/{offer}', [\App\Http\Controllers\Admin\AccountingServiceAdminController::class, 'configureOffer'])
            ->where('offer', '[0-9]+');
        Route::post('accounting-service/offers/{offer}/cancel', [\App\Http\Controllers\Admin\AccountingServiceAdminController::class, 'cancelOffer'])
            ->where('offer', '[0-9]+');
        Route::get('accounting-service/shops', [\App\Http\Controllers\Admin\AccountingServiceAdminController::class, 'shops']);
        Route::get('accounting-service/addons', [\App\Http\Controllers\Admin\AccountingServiceAdminController::class, 'addons']);
        Route::post('accounting-service/addons', [\App\Http\Controllers\Admin\AccountingServiceAdminController::class, 'storeAddon']);
        Route::put('accounting-service/addons/{addon}', [\App\Http\Controllers\Admin\AccountingServiceAdminController::class, 'updateAddon'])
            ->where('addon', '[0-9]+');

        Route::resource("/log-sms", \App\Http\Controllers\Admin\LogSmsController::class)->only("index");

        Route::get('laravel-log', [\App\Http\Controllers\Admin\LaravelLogController::class, 'index']);
        Route::get('laravel-log/tail', [\App\Http\Controllers\Admin\LaravelLogController::class, 'tail']);
        Route::get('laravel-log/download', [\App\Http\Controllers\Admin\LaravelLogController::class, 'download']);
        Route::delete('laravel-log', [\App\Http\Controllers\Admin\LaravelLogController::class, 'destroy']);

        Route::get('sms-gateway', [\App\Http\Controllers\Admin\SmsGatewayController::class, 'show']);
        Route::put('sms-gateway', [\App\Http\Controllers\Admin\SmsGatewayController::class, 'update']);
        Route::get('sms-gateway/credit', [\App\Http\Controllers\Admin\SmsGatewayController::class, 'credit']);
    });

    Route::name('cameraman.')->prefix('cameraman')->middleware(['senf.schema'])->group(function () {
        Route::resource("leave", \App\Http\Controllers\Cameraman\LeaveController::class);
        Route::resource("ceremony", \App\Http\Controllers\Cameraman\CeremonyController::class)->only(['index', 'show']);
        Route::post("/profile/reset-password", [\App\Http\Controllers\Cameraman\ProfileController::class, "resetPassword"]);
    });

    Route::name('atelier.')->prefix('atelier')->middleware(['senf.schema'])->group(function () {
        Route::resource("talar", \App\Http\Controllers\Atelier\TalarController::class)->only("index");
        Route::resource("garden", \App\Http\Controllers\Atelier\GardenController::class)->only("index");
        Route::resource("cameraman", \App\Http\Controllers\Atelier\CameramanController::class)->only("index");
        Route::resource("ceremony", \App\Http\Controllers\Atelier\CeremonyController::class);
        Route::post("/profile/reset-password", [\App\Http\Controllers\Atelier\ProfileController::class, "resetPassword"]);
    });
});

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    $user = $request->user();
    if (! $user instanceof \App\Models\User) {
        return $user;
    }
    $user->load(['roles', 'atelier', 'city']);
    $shopFields = \App\Services\ShopStaffAccess::sessionFields($user);
    $userArr = $user->toArray();
    if (isset($userArr['atelier']) && is_array($userArr['atelier'])) {
        $userArr['atelier']['shop_features'] = $shopFields['shop_features'];
    }

    return response(array_merge($userArr, $shopFields), 200);
});

// Customer logout route - requires authentication
Route::middleware('auth:sanctum')->post('customer-register/logout', [\App\Http\Controllers\CustomerRegisterController::class, 'logout']);

// Cart routes - requires customer authentication
Route::middleware('auth:sanctum')->prefix('cart')->name('cart.')->group(function () {
    Route::get('/', [\App\Http\Controllers\CartController::class, 'show']);
    Route::post('/', [\App\Http\Controllers\CartController::class, 'store']);
    Route::put('/shipping-info', [\App\Http\Controllers\CartController::class, 'updateShippingInfo']);
    Route::post('/set-address', [\App\Http\Controllers\CartController::class, 'setAddress']);
    Route::get('/default-address', [\App\Http\Controllers\CartController::class, 'getDefaultAddress']);
    Route::post('/complete-order', [\App\Http\Controllers\CartController::class, 'completeOrder']);
    Route::delete('/', [\App\Http\Controllers\CartController::class, 'destroy']);
    
    // Customer orders routes (only their own orders)
    Route::get('/my-orders', [\App\Http\Controllers\CartController::class, 'myOrders']);
    Route::get('/my-orders/{cartId}', [\App\Http\Controllers\CartController::class, 'showOrder'])
        ->whereNumber('cartId');
});

// Customer Addresses routes - requires customer authentication
Route::middleware('auth:sanctum')->prefix('customer-addresses')->name('customer-addresses.')->group(function () {
    Route::get('/', [\App\Http\Controllers\CustomerAddressController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\CustomerAddressController::class, 'store']);
    Route::get('/{address}', [\App\Http\Controllers\CustomerAddressController::class, 'show']);
    Route::put('/{address}', [\App\Http\Controllers\CustomerAddressController::class, 'update']);
    Route::delete('/{address}', [\App\Http\Controllers\CustomerAddressController::class, 'destroy']);
    Route::post('/{address}/set-default', [\App\Http\Controllers\CustomerAddressController::class, 'setDefault']);
});

// Order routes - requires admin authentication (for managing online orders)
Route::middleware('auth:sanctum')->prefix('orders')->name('orders.')->group(function () {
    Route::get('/', [\App\Http\Controllers\OrderController::class, 'index']);
    Route::get('/count/completed', [\App\Http\Controllers\OrderController::class, 'completedOrdersCount']);
    Route::get('/{cart}', [\App\Http\Controllers\OrderController::class, 'show']);
    Route::put('/{cart}/status', [\App\Http\Controllers\OrderController::class, 'updateStatus']);
});

require __DIR__.'/marketing.php';

// ویترین آنلاین — api/{shop}/... (باید بعد از مسیرهای ثابت باشد)
require __DIR__.'/shop-storefront.php';
