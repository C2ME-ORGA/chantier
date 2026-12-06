<?php

namespace App\Domains\Clients\Normalizers;

use App\Domains\Clients\Normalizers\Concerns\NormalizesComparisonText;

final class CompanyNameNormalizer
{
    use NormalizesComparisonText;

    /**
     * Long French legal forms, expressed in their normalized token form.
     *
     * @var list<string>
     */
    private const LEGAL_FORM_PHRASES = [
        'societe a responsabilite limitee',
        'societe par actions simplifiee',
        'societe anonyme',
        'societe civile immobiliere',
        'societe civile de moyens',
        'societe civile professionnelle',
        'societe en nom collectif',
        'societe en commandite simple',
        'societe en commandite par actions',
        'entreprise individuelle',
        'entreprise unipersonnelle a responsabilite limitee',
        'entreprise a responsabilite limitee',
        'micro entreprise',
        'auto entrepreneur',
        'societe d exercice liberal a responsabilite limitee',
        'societe d exercice liberal par actions simplifiee',
    ];

    /**
     * Short legal-form tokens removed only at a name boundary.
     *
     * @var list<string>
     */
    private const LEGAL_FORM_TOKENS = [
        'sarl',
        'eurl',
        'sas',
        'sasu',
        'sa',
        'snc',
        'sci',
        'scm',
        'scp',
        'sca',
        'scs',
        'selarl',
        'selas',
        'sela',
        'scop',
        'scic',
        'gie',
        'ei',
        'eirl',
    ];

    public function normalize(string $value): string
    {
        return $this->normalizeComparisonText($value);
    }

    public function normalizeWithoutLegalForm(string $value): string
    {
        $normalized = $this->normalize($value);

        if ($normalized === '') {
            return '';
        }

        $tokens = explode(' ', $normalized);
        $this->stripBoundaryLegalForms($tokens);

        if ($tokens === []) {
            return $normalized;
        }

        return implode(' ', $tokens);
    }

    /**
     * @param  list<string>  $tokens
     */
    private function stripBoundaryLegalForms(array &$tokens): void
    {
        $changed = true;

        while ($changed) {
            $changed = false;

            foreach (self::LEGAL_FORM_PHRASES as $phrase) {
                $phraseTokens = explode(' ', $phrase);
                $length = count($phraseTokens);

                if (count($tokens) < $length) {
                    continue;
                }

                if (array_slice($tokens, 0, $length) === $phraseTokens) {
                    $tokens = array_slice($tokens, $length);
                    $changed = true;

                    break;
                }

                if (array_slice($tokens, -$length) === $phraseTokens) {
                    $tokens = array_slice($tokens, 0, -$length);
                    $changed = true;

                    break;
                }
            }

            if ($changed) {
                continue;
            }

            if ($tokens !== [] && in_array($tokens[0], self::LEGAL_FORM_TOKENS, true)) {
                array_shift($tokens);
                $changed = true;

                continue;
            }

            if ($tokens !== [] && in_array($tokens[array_key_last($tokens)], self::LEGAL_FORM_TOKENS, true)) {
                array_pop($tokens);
                $changed = true;
            }
        }
    }
}
