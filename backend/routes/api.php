<?php

use App\Enums\ConsentPurpose;
use App\Http\Controllers\Api\V1\AnalysisFeedbackController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\GuestTokenController;
use App\Http\Controllers\Api\V1\MagicLinkController;
use App\Http\Controllers\Api\V1\PrivacyController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::prefix('v1')->group(function () {
    Route::get('/health', function () {
        return response()->json([
            'status' => 'ok',
            'service' => 'bayanuk-api',
            'timestamp' => now()->toIso8601String(),
        ]);
    });

    // Guest Token Endpoint (Integration Contract Section 5)
    Route::post('/guest-token', [GuestTokenController::class, 'store']);

    // Document Routes (Integration Contract Sections 6, 7, 9, 13)
    Route::middleware('guest.token')->group(function () {
        Route::get('/documents', [DocumentController::class, 'index'])->middleware('auth:sanctum');
        Route::post('/documents', [DocumentController::class, 'store']);
        Route::get('/documents/{id}/status', [DocumentController::class, 'status'])->whereUuid('id')->name('documents.status');
        Route::get('/documents/{id}/file', [DocumentController::class, 'file'])->whereUuid('id');
        Route::get('/documents/{id}', [DocumentController::class, 'show'])->whereUuid('id');
        Route::delete('/documents/{id}', [DocumentController::class, 'destroy'])->whereUuid('id');

        // Ask Your Document (Integration Contract Sections 8 and 14)
        Route::get('/documents/{id}/chat', [ChatController::class, 'show'])->whereUuid('id');
        Route::post('/documents/{id}/chat', [ChatController::class, 'store'])->whereUuid('id');

        // Result Feedback (Integration Contract Section 13)
        Route::post('/analyses/{id}/feedback', [AnalysisFeedbackController::class, 'store'])->whereUuid('id');
    });

    // Authentication Routes
    Route::prefix('auth')->group(function () {
        Route::post('/google/redirect', [AuthController::class, 'googleRedirect'])->middleware('web');
        // Google sends the browser here, not the frontend, so Sanctum does not treat the request as
        // stateful. The `web` group makes sure the session starts and the session cookie is sent.
        Route::get('/google/callback', [AuthController::class, 'googleCallback'])->middleware('web');

        Route::post('/magic-link', [MagicLinkController::class, 'send']);
        Route::post('/magic-link/verify', [MagicLinkController::class, 'verify']);

        // Logout Endpoint (Protected by Sanctum)
        Route::middleware('auth:sanctum')->post('/logout', [AuthController::class, 'logout']);
    });

    // Authenticated User (/me) Routes (Protected by Sanctum)
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [UserController::class, 'show']);
        Route::patch('/me', [UserController::class, 'update']);
        Route::delete('/me', [UserController::class, 'destroy']);
        // COMPLIANCE: RGT-03. The code DELETE /me asks for (Integration Contract section 15).
        Route::post('/me/deletion-code', [UserController::class, 'sendDeletionCode']);

        // Consents and the copy of the user's data (Integration Contract section 15)
        Route::get('/me/consents', [PrivacyController::class, 'consents']);
        Route::put('/me/consents/{purpose}', [PrivacyController::class, 'updateConsent'])
            ->whereIn('purpose', array_column(ConsentPurpose::cases(), 'value'));
        Route::get('/me/export', [PrivacyController::class, 'export']);
    });

});
