<?php

use App\Http\Controllers\ProductFeedController;
use Illuminate\Support\Facades\Route;

Route::get('/api/products', ProductFeedController::class);

Route::view('/', 'app');
