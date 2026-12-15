<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
| Local development only. These routes exist in the bare app that `composer serve` runs
| (Testbench loads this file; see testbench.yaml). They are not part of the package and a host
| never gets them.
|
| The bare app has no login page, and the pipeline's pages need a signed-in user. So the route
| named `login`, where the `auth` middleware sends a guest, signs in a local test user and carries
| on to the page that was asked for.
*/
Route::middleware('web')->group(function () {
    Route::get('/login', function (Request $request) {
        abort_unless(app()->environment('local', 'testing', 'workbench'), 404);

        $model = config('auth.providers.users.model');
        $user = $model::query()->where('email', 'local@example.test')->first()
            ?? tap(new $model)->forceFill(['name' => 'Local Tester', 'email' => 'local@example.test', 'password' => bcrypt(Str::random(40))]);
        $user->save();

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended('/interviews/new');
    })->name('login');
});
