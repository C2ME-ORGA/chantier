<?php

namespace App\Domains\Clients\Data;

/**
 * Nature of a finding reported by the merge preflight.
 */
enum ClientMergeConflictType: string
{
    case SameClient = 'same_client';
    case SourceArchived = 'source_archived';
    case TargetArchived = 'target_archived';
    case SourceMerged = 'source_merged';
    case TargetMerged = 'target_merged';
    case TypeMismatch = 'type_mismatch';
    case SirenMismatch = 'siren_mismatch';
    case SiretMismatch = 'siret_mismatch';
    case MissingTargetDetails = 'missing_target_details';
    case PrimaryContact = 'primary_contact';
    case PrimaryAddressType = 'primary_address_type';
    case PrimaryContactFunction = 'primary_contact_function';
    case MissingDecision = 'missing_decision';
    case StaleDecision = 'stale_decision';
    case InvalidDecision = 'invalid_decision';
    case DataChanged = 'data_changed';
    case IdentifierRetainedOnSource = 'identifier_retained_on_source';
    case IdentifierDivergence = 'identifier_divergence';
    case RequiredCustomFieldMissing = 'required_custom_field_missing';
}
