<?php

declare(strict_types=1);

use App\Http\Middleware\EnsurePasskeysEnabled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('home');
});

Route::get('/login', function () {
    return view('login');
})->middleware('guest')->name('login');

// Where the package's password.confirm middleware sends a user before a passkey is added or removed.
Route::get('/confirm-password', function () {
    return view('confirm-password');
})->name('password.confirm');

// Passkey endpoints discovery document for password managers. Both URLs are the dashboard, whose
// Manage sidebar holds the Security tab.
Route::get('/.well-known/passkey-endpoints', fn () => response()->json([
    'enroll' => url('/'),
    'manage' => url('/'),
]))->middleware(EnsurePasskeysEnabled::class)->name('well-known.passkeys');

Route::post('/logout', function (Request $request) {
    Auth::guard('web')->logout();

    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->route('login');
})->name('logout');
