<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminBookingController;
use App\Http\Controllers\Admin\AdminContentController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminEnumController;
use App\Http\Controllers\Admin\AdminGuestController;
use App\Http\Controllers\Admin\AdminHotelController;
use App\Http\Controllers\Admin\AdminReportController;
use App\Http\Controllers\Admin\AdminReviewController;
use App\Http\Controllers\Admin\AdminRoomController;
use App\Http\Controllers\Admin\AdminRoomPeriodController;
use App\Http\Controllers\Admin\AdminSupportController;
use App\Http\Controllers\Admin\AdminRoomTransferController;
use App\Http\Controllers\Admin\AdminRateRuleController;
use App\Http\Controllers\Admin\AdminPeriodRateController;
use App\Http\Controllers\Admin\AdminServiceController;
use App\Http\Controllers\Admin\AdminBookingServiceController;
use App\Http\Controllers\Admin\AdminPaymentController;
use App\Http\Controllers\Admin\AdminRoomCategoryController;
use App\Http\Controllers\Admin\AdminBookingGroupController;
use Illuminate\Support\Facades\Route;

Route::get('/enums', [AdminEnumController::class, 'index']);
Route::post('/login', [AdminAuthController::class, 'login']);
Route::post('/register', [AdminAuthController::class, 'register']);

Route::middleware(['auth:sanctum', 'admin'])->group(function () {
    Route::post('/logout', [AdminAuthController::class, 'logout']);
    Route::get('/me', [AdminAuthController::class, 'me']);
    Route::get('/dashboard', [AdminDashboardController::class, 'index']);
    Route::get('/notifications', [AdminDashboardController::class, 'notifications']);
    Route::patch('/notifications/read-all', [AdminDashboardController::class, 'markAllRead']);
    Route::patch('/notifications/{id}/read', [AdminDashboardController::class, 'markRead']);
    Route::get('/bookings/calendar', [AdminBookingController::class, 'calendar']);
    // Должен идти до apiResource('/bookings'), иначе 'price-preview' попадёт в /bookings/{booking}
    Route::get('/bookings/price-preview', [AdminBookingController::class, 'pricePreview']);
    Route::apiResource('/bookings', AdminBookingController::class);
    Route::get('/bookings/{id}/room-transfers', [AdminRoomTransferController::class, 'index']);
    Route::post('/bookings/{id}/room-transfers', [AdminRoomTransferController::class, 'store']);
    
    // Тарифные правила (расчётные часы / полусутки / ранний заезд / поздний выезд)
    Route::get('/rate-rules', [AdminRateRuleController::class, 'index']);
    Route::post('/rate-rules', [AdminRateRuleController::class, 'store']);
    Route::patch('/rate-rules/{id}', [AdminRateRuleController::class, 'update']);
    Route::delete('/rate-rules/{id}', [AdminRateRuleController::class, 'destroy']);
    Route::post('/rate-rules/{id}/restore', [AdminRateRuleController::class, 'restore']);

    // Тарифы на период по датам («с 1 декабря по 15 января — 25 000 за ночь»), один тариф — на несколько номеров
    Route::get('/period-rates', [AdminPeriodRateController::class, 'index']);
    Route::post('/period-rates', [AdminPeriodRateController::class, 'store']);
    Route::get('/period-rates/{id}', [AdminPeriodRateController::class, 'show']);
    Route::patch('/period-rates/{id}', [AdminPeriodRateController::class, 'update']);
    Route::delete('/period-rates/{id}', [AdminPeriodRateController::class, 'destroy']);
    Route::post('/period-rates/{id}/restore', [AdminPeriodRateController::class, 'restore']);

    // Справочник дополнительных услуг отеля
    Route::get('/services', [AdminServiceController::class, 'index']);
    Route::post('/services', [AdminServiceController::class, 'store']);
    Route::patch('/services/{id}', [AdminServiceController::class, 'update']);
    Route::delete('/services/{id}', [AdminServiceController::class, 'destroy']);
    
    // Услуги, добавленные в конкретную бронь
    Route::get('/bookings/{id}/services', [AdminBookingServiceController::class, 'index']);
    Route::post('/bookings/{id}/services', [AdminBookingServiceController::class, 'store']);
    Route::patch('/bookings/{bookingId}/services/{id}', [AdminBookingServiceController::class, 'update']);
    Route::delete('/bookings/{bookingId}/services/{id}', [AdminBookingServiceController::class, 'destroy']);
    
    // Оплаты по брони (частичные оплаты, возвраты)
    Route::get('/bookings/{id}/payments', [AdminPaymentController::class, 'index']);
    Route::post('/bookings/{id}/payments', [AdminPaymentController::class, 'store']);
    Route::patch('/bookings/{bookingId}/payments/{id}', [AdminPaymentController::class, 'update']);

    // Групповые брони
    Route::post('/booking-groups/price-preview', [AdminBookingGroupController::class, 'pricePreview']);
    Route::post('/booking-groups', [AdminBookingGroupController::class, 'store']);
    Route::get('/booking-groups/{id}', [AdminBookingGroupController::class, 'show']);
    Route::patch('/booking-groups/{id}', [AdminBookingGroupController::class, 'update']);
    Route::post('/booking-groups/{id}/cancel', [AdminBookingGroupController::class, 'cancel']);
    Route::post('/booking-groups/{id}/check-in', [AdminBookingGroupController::class, 'checkIn']);
    Route::post('/booking-groups/{id}/check-out', [AdminBookingGroupController::class, 'checkOut']);
    Route::get('/booking-groups/{id}/payments', [AdminBookingGroupController::class, 'payments']);
    Route::post('/booking-groups/{id}/payments', [AdminBookingGroupController::class, 'storePayment']);
    Route::patch('/booking-groups/{id}/payments/{paymentId}', [AdminBookingGroupController::class, 'updatePayment']);

    Route::get('/my-hotel', [AdminHotelController::class, 'show']);
    Route::patch('/my-hotel', [AdminHotelController::class, 'update']);
    Route::post('/my-hotel/images', [AdminHotelController::class, 'uploadImages']);
    Route::delete('/my-hotel/images/{imageId}', [AdminHotelController::class, 'deleteImage']);
    Route::patch('/my-hotel/nearby', [AdminHotelController::class, 'updateNearby']);
    Route::patch('/my-hotel/discount', [AdminHotelController::class, 'updateDiscount']);
    // Категории номеров
    Route::get('/room-categories', [AdminRoomCategoryController::class, 'index']);
    Route::post('/room-categories', [AdminRoomCategoryController::class, 'store']);
    Route::patch('/room-categories/{id}', [AdminRoomCategoryController::class, 'update']);
    Route::delete('/room-categories/{id}', [AdminRoomCategoryController::class, 'destroy']);
    Route::post('/room-categories/{id}/rooms', [AdminRoomCategoryController::class, 'attachRooms']);
    Route::delete('/room-categories/{id}/rooms/{roomId}', [AdminRoomCategoryController::class, 'detachRoom']);

    // Должен идти до apiResource('/rooms'), иначе 'available' попадёт в /rooms/{room}
    Route::get('/rooms/available', [AdminRoomController::class, 'available']);
    Route::apiResource('/rooms', AdminRoomController::class);
    Route::post('/rooms/{id}/images', [AdminRoomController::class, 'uploadImages']);
    Route::delete('/rooms/{roomId}/images/{imageId}', [AdminRoomController::class, 'deleteImage']);
    Route::get('/rooms/{roomId}/periods', [AdminRoomPeriodController::class, 'index']);
    Route::post('/rooms/{roomId}/periods', [AdminRoomPeriodController::class, 'store']);
    Route::patch('/rooms/{roomId}/periods/{id}', [AdminRoomPeriodController::class, 'update']);
    Route::delete('/rooms/{roomId}/periods/{id}', [AdminRoomPeriodController::class, 'destroy']);
    Route::prefix('/reports')->group(function () {
        Route::get('/revenue', [AdminReportController::class, 'revenue']);
        Route::get('/occupancy', [AdminReportController::class, 'occupancy']);
        Route::get('/bookings-by-source', [AdminReportController::class, 'bySource']);
        Route::get('/room-statuses', [AdminReportController::class, 'roomStatuses']);
        Route::get('/sources-summary', [AdminReportController::class, 'sourcesSummary']);
        Route::get('/reviews', [AdminReportController::class, 'reviews']);
    });
    Route::get('/guests', [AdminGuestController::class, 'index']);
    Route::get('/guests/{id}', [AdminGuestController::class, 'show']);
    Route::patch('/guests/{id}/block', [AdminGuestController::class, 'toggleBlock']);
    Route::get('/reviews', [AdminReviewController::class, 'index']);
    Route::delete('/reviews/{id}', [AdminReviewController::class, 'destroy']);
    Route::get('/support-chats', [AdminSupportController::class, 'index']);
    Route::get('/support-chats/{id}', [AdminSupportController::class, 'show']);
    Route::post('/support-chats/{id}/messages', [AdminSupportController::class, 'reply']);
    Route::get('/booking-chats', [AdminSupportController::class, 'bookingChats']);
    Route::get('/booking-chats/{id}', [AdminSupportController::class, 'showBookingChat']);
    Route::post('/booking-chats/{id}/messages', [AdminSupportController::class, 'replyBookingChat']);
    Route::get('/cities', [AdminContentController::class, 'cities']);
    Route::post('/cities', [AdminContentController::class, 'storeCity']);
    Route::post('/cities/{id}', [AdminContentController::class, 'updateCity']);
    Route::delete('/cities/{id}', [AdminContentController::class, 'destroyCity']);
    Route::get('/countries', [AdminContentController::class, 'countries']);
    Route::post('/countries', [AdminContentController::class, 'storeCountry']);
    Route::patch('/countries/{id}', [AdminContentController::class, 'updateCountry']);
    Route::delete('/countries/{id}', [AdminContentController::class, 'destroyCountry']);
    Route::get('/amenities', [AdminContentController::class, 'amenities']);
    Route::post('/amenities', [AdminContentController::class, 'storeAmenity']);
    Route::patch('/amenities/{id}', [AdminContentController::class, 'updateAmenity']);
    Route::delete('/amenities/{id}', [AdminContentController::class, 'destroyAmenity']);
    Route::get('/city-attractions', [AdminContentController::class, 'attractions']);
    Route::post('/city-attractions', [AdminContentController::class, 'storeAttraction']);
    Route::delete('/city-attractions/{id}', [AdminContentController::class, 'destroyAttraction']);
});