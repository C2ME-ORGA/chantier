<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\InseeVerificationResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

final class InseeSireneVerifier
{
    public function verifySiren(string $siren): InseeVerificationResult
    {
        return $this->verify('siren', $siren, 'uniteLegale');
    }

    public function verifySiret(string $siret): InseeVerificationResult
    {
        return $this->verify('siret', $siret, 'etablissement');
    }

    private function verify(string $resource, string $identifier, string $responseKey): InseeVerificationResult
    {
        $apiKey = config('services.insee.sirene_api_key');

        if (! is_string($apiKey) || trim($apiKey) === '') {
            return InseeVerificationResult::unavailable($identifier, 'not_configured');
        }

        $baseUrl = rtrim((string) config('services.insee.sirene_base_url'), '/');

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-INSEE-Api-Key-Integration' => $apiKey])
                ->connectTimeout((int) config('services.insee.connect_timeout', 2))
                ->timeout((int) config('services.insee.timeout', 5))
                ->get($baseUrl.'/'.$resource.'/'.$identifier);

            if ($response->status() === 404) {
                return InseeVerificationResult::notFound($identifier);
            }

            if (! $response->successful()) {
                return InseeVerificationResult::unavailable(
                    $identifier,
                    'http_'.$response->status(),
                );
            }

            $payload = $response->json();
            $record = is_array($payload) ? ($payload[$responseKey] ?? null) : null;

            if (! is_array($record)) {
                return InseeVerificationResult::unavailable($identifier, 'unexpected_response');
            }

            return InseeVerificationResult::verified($identifier, $record);
        } catch (ConnectionException) {
            return InseeVerificationResult::unavailable($identifier, 'connection_error');
        } catch (Throwable) {
            return InseeVerificationResult::unavailable($identifier, 'unexpected_error');
        }
    }
}
