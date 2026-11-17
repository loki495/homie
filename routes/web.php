<?php

declare(strict_types=1);

use App\Http\Middleware\EnsurePasskeysEnabled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('home');
})->name('home');

Route::get('/login', function () {
    return view('login');
})->middleware('guest')->name('login');

// Where the package's password.confirm middleware sends a user before a passkey is added or removed.
Route::get('/confirm-password', function () {
    return view('confirm-password');
})->name('password.confirm');

// Passkey management lives on its own page: the package keeps the registration challenge in the
// session, and the dashboard's lazy widgets and polling would overwrite it (database sessions don't lock).
Route::get('/security', function () {
    return view('security');
})->middleware(EnsurePasskeysEnabled::class)->name('security');

// Passkey endpoints discovery document for password managers: both point at the Security page.
Route::get('/.well-known/passkey-endpoints', fn () => response()->json([
    'enroll' => route('security'),
    'manage' => route('security'),
]))->middleware(EnsurePasskeysEnabled::class)->name('well-known.passkeys');

Route::post('/logout', function (Request $request) {
    Auth::guard('web')->logout();

    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->route('login');
})->name('logout');
