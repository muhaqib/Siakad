<?php

use App\Http\Controllers\OnlineLearningController;
use App\Http\Controllers\ZoomWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/zoom/webhook', ZoomWebhookController::class)->middleware('throttle:600,1')->name('zoom.webhook');
Route::middleware(['auth', 'verified'])->prefix('online')->name('online.')->controller(OnlineLearningController::class)->group(function () {
    Route::get('/kelas/{kelas}', 'kelas')->name('kelas');
    Route::post('/kelas/{kelas}/peserta', 'enroll')->name('enroll');
    Route::post('/peserta/{enrollment}/end', 'end')->name('end');
    Route::post('/pertemuan/{pertemuan}', 'session')->name('session');
    Route::post('/sessions/{session}/resolve', 'resolve')->name('resolve');
    Route::post('/sessions/{session}/sync', 'sync')->name('sync');
    Route::post('/sessions/{session}/cancel', 'cancel')->name('cancel');
    Route::post('/sessions/{session}/host', 'host')->name('host');
    Route::get('/sessions/{session}/consent', 'consent')->name('consent');
    Route::post('/sessions/{session}/join', 'join')->name('join');
    Route::post('/participants/{participant}/correct', 'correct')->name('correct');
    Route::post('/participants/{participant}/verify', 'verify')->name('verify');
});
