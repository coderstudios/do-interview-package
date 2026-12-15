<?php

use CoderStudios\DoInterview\Http\Controllers\FeedbackController;
use CoderStudios\DoInterview\Http\Controllers\InterviewController;
use CoderStudios\DoInterview\Http\Controllers\SessionController;
use CoderStudios\DoInterview\Http\Controllers\SessionEndedController;
use CoderStudios\DoInterview\Http\Controllers\TranscriptTurnsController;
use Illuminate\Support\Facades\Route;

// The real pipeline's pages. A host puts its own checks on this group as middleware (login, a
// parent's permission, its credit gate): see `do-interview.routes` in the config.
Route::middleware(config('do-interview.routes.middleware', ['web', 'auth']))
    ->prefix(config('do-interview.routes.prefix', 'interviews'))
    ->name('do-interview.')
    ->group(function () {
        Route::get('/new', [InterviewController::class, 'create'])->name('interviews.create');
        // Each interview leads to paid AI calls, so setting them up is rate limited per person.
        Route::post('/', [InterviewController::class, 'store'])
            ->middleware('throttle:do-interview-intake')
            ->name('interviews.store');
        Route::get('/{interview}', [InterviewController::class, 'show'])
            ->whereUlid('interview')
            ->name('interviews.show');
        // The interview's page asks this while its questions are being written.
        Route::get('/{interview}/status', [InterviewController::class, 'status'])
            ->whereUlid('interview')
            ->name('interviews.status');

        // How long the interview is kept: switch "saved" on or off, and delete its content now.
        // The gate ability do-interview.manage decides who may.
        Route::post('/{interview}/saved', [InterviewController::class, 'saved'])
            ->whereUlid('interview')
            ->name('interviews.saved');
        Route::delete('/{interview}', [InterviewController::class, 'destroy'])
            ->whereUlid('interview')
            ->name('interviews.destroy');

        // The interview itself: a page, and the address the page posts to when the person starts.
        // Every start opens a paid voice session, so starts are rate limited per person.
        Route::get('/{interview}/session', [SessionController::class, 'show'])
            ->whereUlid('interview')
            ->name('interviews.session');
        Route::post('/{interview}/session', [SessionController::class, 'start'])
            ->whereUlid('interview')
            ->middleware('throttle:do-interview-session')
            ->name('interviews.session.start');
        // The page reports that its session ended, and posts the turns of the conversation as
        // they are spoken. Each controller checks who owns the session.
        Route::post('/sessions/{session}/ended', SessionEndedController::class)
            ->whereUlid('session')
            ->name('sessions.ended');
        Route::post('/sessions/{session}/turns', TranscriptTurnsController::class)
            ->whereUlid('session')
            ->middleware('throttle:do-interview-transcript')
            ->name('sessions.turns');

        // The feedback on a session. The gate ability do-interview.view decides who may see it.
        Route::get('/sessions/{session}/feedback', [FeedbackController::class, 'show'])
            ->whereUlid('session')
            ->name('feedback');
        Route::get('/sessions/{session}/feedback/status', [FeedbackController::class, 'status'])
            ->whereUlid('session')
            ->name('feedback.status');
    });
