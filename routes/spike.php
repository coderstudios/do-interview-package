<?php

use CoderStudios\DoInterview\Http\Controllers\FeedbackController;
use CoderStudios\DoInterview\Http\Controllers\SessionEndedController;
use CoderStudios\DoInterview\Http\Controllers\SpikeController;
use CoderStudios\DoInterview\Http\Controllers\TranscriptTurnsController;
use Illuminate\Support\Facades\Route;

Route::middleware(config('do-interview.spike.middleware', ['web', 'auth']))
    ->prefix(config('do-interview.spike.prefix', 'interview-spike'))
    ->name('do-interview.spike.')
    ->group(function () {
        Route::get('/', [SpikeController::class, 'show'])->name('show');
        Route::post('/session', [SpikeController::class, 'start'])
            ->middleware('throttle:do-interview-spike')
            ->name('session');
        // The page reports that its session ended. The controller checks who owns the session.
        Route::post('/session/{session}/ended', SessionEndedController::class)
            ->whereUlid('session')
            ->name('ended');
        // The page posts the turns of the conversation as they are spoken.
        Route::post('/session/{session}/turns', TranscriptTurnsController::class)
            ->whereUlid('session')
            ->middleware('throttle:do-interview-transcript')
            ->name('turns');
        // The feedback on a session, and the address its page asks while the report is written.
        // The gate ability do-interview.view decides who may see them.
        Route::get('/session/{session}/feedback', [FeedbackController::class, 'show'])
            ->whereUlid('session')
            ->name('feedback');
        Route::get('/session/{session}/feedback/status', [FeedbackController::class, 'status'])
            ->whereUlid('session')
            ->name('feedback.status');
    });
