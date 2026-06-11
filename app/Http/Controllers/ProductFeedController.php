<?php

namespace App\Http\Controllers;

use App\Services\ProductFeed;
use Illuminate\Http\JsonResponse;

class ProductFeedController extends Controller
{
    public function __invoke(ProductFeed $feed): JsonResponse
    {
        return response()->json($feed->all());
    }
}
