<?php

use Illuminate\Support\Facades\Route;

Route::get('/ping', fn () => response()->json(['ok' => true]));
Route::get('/_test/error', fn () => abort(404));
