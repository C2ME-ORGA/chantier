<?php

use App\Domains\Documents\Actions\SendDueDocumentAlerts;
use App\Domains\Documents\Console\Commands\DispatchDocumentAlerts;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentAlertEmission;
use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Notifications\DocumentExpirationAlertNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

it('garde la commande et la notification sans accès direct aux modèles, à la base ou au stockage', function (): void {
    expect(DispatchDocumentAlerts::class)
        ->toUse(SendDueDocumentAlerts::class)
        ->not->toUse([
            Document::class,
            DocumentVersion::class,
            DocumentAlertEmission::class,
            DB::class,
            Storage::class,
        ]);

    expect(DocumentExpirationAlertNotification::class)
        ->not->toUse([
            Document::class,
            DocumentVersion::class,
            DocumentAlertEmission::class,
            DB::class,
            Storage::class,
        ]);
});
