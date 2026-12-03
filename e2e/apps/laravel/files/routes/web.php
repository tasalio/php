<?php

use App\Jobs\E2eJob;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tasalio\Laravel\Tasalio;

Route::get('/e2e/users/{id}', function (string $id) {
    Auth::setUser(new GenericUser(['id' => 42]));
    Tasalio::track('e2e_viewed', ['id' => $id]);
    Log::info('e2e log line', ['id' => $id]);
    DB::select('select 1 as one where 1 = ?', [1]);
    Http::get(env('E2E_DOWNSTREAM'));
    E2eJob::dispatch($id);

    return 'ok';
});

Route::get('/e2e/boom', function () {
    Auth::setUser(new GenericUser(['id' => 42]));

    throw new RuntimeException('e2e boom');
});
