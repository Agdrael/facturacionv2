<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Schedule::call(function (): void {
    $disk = Storage::disk('reports');
    foreach ($disk->files() as $file) {
        if ($disk->lastModified($file) < now()->subDays(2)->timestamp) {
            $disk->delete($file);
        }
    }
})->name('prune-generated-reports')->daily()->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
