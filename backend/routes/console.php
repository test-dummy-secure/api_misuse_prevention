<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('app:version', function () {
    $this->info((string) config('app.name').' '.config('app.version'));
})->purpose('Display the application version');
