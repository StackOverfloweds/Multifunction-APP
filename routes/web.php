<?php


use Illuminate\Support\Facades\Route;

// Tampilannya ada di repo Multifunction-APP-FR.
Route::get('/', fn () => response()->json(['name' => config('app.name'), 'status' => 'ok']));

