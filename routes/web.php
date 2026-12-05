<?php

use App\Http\Controllers\CnamioSessionController;
use App\Http\Controllers\CnamioWebhookController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SettingsController::class, 'show']);

Route::post('/api/cnamio/session', [CnamioSessionController::class, 'store']);
Route::get('/api/domains', [DomainController::class, 'index']);
Route::post('/api/domains/job', [DomainController::class, 'job']);

// Register https://<your app>/webhooks/cnamio as the webhook URL in the Cnamio dashboard (no CSRF: see bootstrap/app.php).
Route::post('/webhooks/cnamio', CnamioWebhookController::class);
