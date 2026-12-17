<?php

use App\Domains\Documents\Data\DocumentExpirationState;
use App\Filament\Pages\Documents\DocumentClientPresenter;
use App\Filament\Pages\Documents\DocumentExpirationPresenter;
use App\Filament\Pages\Documents\DocumentFilePresenter;
use App\Filament\Pages\Documents\DocumentStatusPresenter;
use App\Filament\Pages\Documents\DocumentTypePresenter;
use Illuminate\Support\Number;

test('DocumentStatusPresenter centralise les libellés français, couleurs et options de filtre', function (): void {
    expect(DocumentStatusPresenter::label('draft'))->toBe('Brouillon')
        ->and(DocumentStatusPresenter::label('active'))->toBe('Actif')
        ->and(DocumentStatusPresenter::label('archived'))->toBe('Archivé')
        ->and(DocumentStatusPresenter::label('inconnu'))->toBe('Statut inconnu')
        ->and(DocumentStatusPresenter::color('draft'))->toBe('gray')
        ->and(DocumentStatusPresenter::color('active'))->toBe('success')
        ->and(DocumentStatusPresenter::color('archived'))->toBe('warning')
        ->and(DocumentStatusPresenter::badgeColor('draft'))->toBe('neutral')
        ->and(DocumentStatusPresenter::badgeColor('active'))->toBe('success')
        ->and(DocumentStatusPresenter::badgeColor('archived'))->toBe('warning')
        ->and(DocumentStatusPresenter::options())->toBe([
            'draft' => 'Brouillon',
            'active' => 'Actif',
            'archived' => 'Archivé',
        ]);
});

test('DocumentTypePresenter traduit les catégories connues sans exposer la valeur brute', function (): void {
    expect(DocumentTypePresenter::label('plan'))->toBe('Plan')
        ->and(DocumentTypePresenter::label('contrat'))->toBe('Contrat')
        ->and(DocumentTypePresenter::label('commande'))->toBe('Commande')
        ->and(DocumentTypePresenter::label('certificat'))->toBe('Certificat')
        ->and(DocumentTypePresenter::label('PLAN'))->toBe('Plan')
        ->and(DocumentTypePresenter::label(null))->toBe('Non catégorisé')
        ->and(DocumentTypePresenter::label('   '))->toBe('Non catégorisé')
        ->and(DocumentTypePresenter::label('suivi_chantier'))->toBe('Suivi Chantier')
        ->and(DocumentTypePresenter::color('plan'))->toBe('primary')
        ->and(DocumentTypePresenter::color(''))->toBe('gray')
        ->and(DocumentTypePresenter::badgeColor('plan'))->toBe('primary')
        ->and(DocumentTypePresenter::badgeColor(null))->toBe('neutral');
});

test('DocumentFilePresenter présente les types et tailles sans exposer le MIME brut', function (): void {
    expect(DocumentFilePresenter::typeLabel('application/pdf'))->toBe('PDF')
        ->and(DocumentFilePresenter::typeLabel('image/jpeg'))->toBe('Image JPEG')
        ->and(DocumentFilePresenter::typeLabel('image/png'))->toBe('Image PNG')
        ->and(DocumentFilePresenter::typeLabel('application/vnd.openxmlformats-officedocument.wordprocessingml.document'))->toBe('Document Word (DOCX)')
        ->and(DocumentFilePresenter::typeLabel('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'))->toBe('Classeur Excel (XLSX)')
        ->and(DocumentFilePresenter::typeLabel('application/octet-stream'))->toBe('Fichier')
        ->and(DocumentFilePresenter::typeLabel(null))->toBe('Non renseigné')
        ->and(DocumentFilePresenter::sizeLabel(2048))->toBe(Number::fileSize(2048, precision: 1, maxPrecision: 1))
        ->and(DocumentFilePresenter::sizeLabel(null))->toBe('Non renseignée');
});

test('DocumentClientPresenter traduit le type de client', function (): void {
    expect(DocumentClientPresenter::typeLabel('company'))->toBe('Entreprise')
        ->and(DocumentClientPresenter::typeLabel('individual'))->toBe('Particulier')
        ->and(DocumentClientPresenter::typeLabel(null))->toBe('Non renseigné');
});

test('DocumentExpirationPresenter centralise les libellés, couleurs et filtres d échéance', function (): void {
    expect(DocumentExpirationPresenter::label(DocumentExpirationState::None))->toBe('Sans échéance')
        ->and(DocumentExpirationPresenter::label(DocumentExpirationState::Valid))->toBe('Valide')
        ->and(DocumentExpirationPresenter::label(DocumentExpirationState::DueSoon))->toBe('Arrive à échéance')
        ->and(DocumentExpirationPresenter::label(DocumentExpirationState::Expired))->toBe('Expiré')
        ->and(DocumentExpirationPresenter::color(DocumentExpirationState::None))->toBe('gray')
        ->and(DocumentExpirationPresenter::color(DocumentExpirationState::Valid))->toBe('success')
        ->and(DocumentExpirationPresenter::color(DocumentExpirationState::DueSoon))->toBe('warning')
        ->and(DocumentExpirationPresenter::color(DocumentExpirationState::Expired))->toBe('danger')
        ->and(DocumentExpirationPresenter::badgeColor(DocumentExpirationState::None))->toBe('neutral')
        ->and(DocumentExpirationPresenter::options())->toBe([
            'all' => 'Tous',
            'expired' => 'Expirés',
            'due_soon' => 'Arrivent à échéance',
            'valid' => 'Valides',
            'without_expiration' => 'Sans échéance',
        ]);
});
