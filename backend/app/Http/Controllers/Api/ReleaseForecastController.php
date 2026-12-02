<?php

namespace App\Http\Controllers\Api;

use App\Actions\ReleaseForecast;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReleaseForecastController extends Controller
{
    public function __invoke(Request $request, ReleaseForecast $forecast): JsonResponse
    {
        abort_unless($request->user()->hasPermission('reports.read'), 403);

        return response()->json(['data' => $forecast->current()]);
    }
}
