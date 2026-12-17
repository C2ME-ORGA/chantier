<?php

namespace App\Domains\Clients\Data;

/**
 * Controlled reason explaining why an INSEE company search did not return a usable suggestion.
 */
enum InseeCompanyLookupReason: string
{
    case InvalidIdentifier = 'invalid_identifier';
    case NotConfigured = 'not_configured';
    case ConnectionError = 'connection_error';
    case HttpError = 'http_error';
    case UnexpectedResponse = 'unexpected_response';
    case UnexpectedError = 'unexpected_error';
    case InsufficientData = 'insufficient_data';
    case InconsistentIdentifiers = 'inconsistent_identifiers';
}
