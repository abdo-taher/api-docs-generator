<?php

use Illuminate\Support\Facades\Route;
use YourName\ApiDocsGenerator\Http\Controllers\DocsController;

Route::get('/openapi.json', [DocsController::class, 'openapi']);
Route::get('/docs/swagger', [DocsController::class, 'swagger']);
