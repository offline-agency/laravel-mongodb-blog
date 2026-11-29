<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| These routes are loaded by bootstrap/app.php within a group which is
| assigned the "api" middleware group and the "api" URI prefix.
|
*/

// Only the public profile fields: never the password hash, the remember token or the API token.
Route::middleware('auth:api')->get('/user', function (Request $request) {
    return response()->json($request->user()->toPublicArray());
});
