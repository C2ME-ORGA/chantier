<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\InseeVerificationResult;
use App\Domains\Clients\Normalizers\SirenNormalizer;
use App\Domains\Clients\Normalizers\SiretNormalizer;
use App\Domains\Clients\Rules\SirenRule;
use App\Domains\Clients\Rules\SiretRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class InseeSireneVerifier
{
    private const MAX_ESTABLISHMENTS_PER_PAGE = 1000;

    public function verifySiren(string $siren): InseeVerificationResult
    {
        $siren = (new SirenNormalizer)->normalize($siren);
        Validator::make(['siren' => $siren], ['siren' => [new SirenRule]])->validate();

        return $this->verify('siren', $siren, 'uniteLegale');
    }

    public function verifySiret(string $siret, ?string $siren = null): InseeVerificationResult
    {
        $siret = (new SiretNormalizer)->normalize($siret);
        $normalizedSiren = $siren === null ? null : (new SirenNormalizer)->normalize($siren);

        if ($normalizedSiren !== null) {
            Validator::make(
                ['siren' => $normalizedSiren],
                ['siren' => [new SirenRule]],
            )->validate();
        }

        Validator::make(
            ['siret' => $siret],
            ['siret' => [new SiretRule($normalizedSiren)]],
        )->validate();

        return $this->verify('siret', $siret, 'etablissement');
    }

    /**
     * Search establishments attached to a SIREN using the Sirene multicriteria endpoint.
     *
     * Returns a verified result whose data contains `etablissements` (raw records
     * kept inside the domain) and `total` (total count reported by the API, or null
     * when the response header does not provide a usable pagination total).
     */
    public function searchEstablishmentsBySiren(string $siren, int $limit = 100): InseeVerificationResult
    {
        $siren = (new SirenNormalizer)->normalize($siren);
        Validator::make(['siren' => $siren], ['siren' => [new SirenRule]])->validate();

        $apiKey = $this->configuredApiKey();

        if ($apiKey === null) {
            return InseeVerificationResult::unavailable($siren, 'not_configured');
        }

        $limit = max(1, min(self::MAX_ESTABLISHMENTS_PER_PAGE, $limit));

        try {
            $response = $this->httpClient($apiKey)->get($this->baseUrl().'/siret', [
                'q' => 'siren:'.$siren,
                'nombre' => $limit,
                'debut' => 0,
            ]);

            if ($response->status() === 404) {
                return InseeVerificationResult::notFound($siren);
            }

            if (! $response->successful()) {
                return InseeVerificationResult::unavailable($siren, 'http_'.$response->status());
            }

            $payload = $response->json();
            $establishments = is_array($payload) ? ($payload['etablissements'] ?? null) : null;

            if (! is_array($establishments)) {
                return InseeVerificationResult::unavailable($siren, 'unexpected_response');
            }

            $records = [];

            foreach ($establishments as $establishment) {
                if (! is_array($establishment)) {
                    return InseeVerificationResult::unavailable($siren, 'unexpected_response');
                }

                $records[] = $establishment;
            }

            $header = $payload['header'] ?? null;
            $total = is_array($header) ? ($header['total'] ?? null) : null;

            return InseeVerificationResult::verified($siren, [
                'etablissements' => $records,
                'total' => is_int($total) && $total >= 0 ? $total : null,
            ]);
        } catch (ConnectionException) {
            return InseeVerificationResult::unavailable($siren, 'connection_error');
        } catch (Throwable) {
            return InseeVerificationResult::unavailable($siren, 'unexpected_error');
        }
    }

    private function verify(string $resource, string $identifier, string $responseKey): InseeVerificationResult
    {
        $apiKey = $this->configuredApiKey();

        if ($apiKey === null) {
            return InseeVerificationResult::unavailable($identifier, 'not_configured');
        }

        try {
            $response = $this->httpClient($apiKey)->get($this->baseUrl().'/'.$resource.'/'.$identifier);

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

    private function configuredApiKey(): ?string
    {
        $apiKey = config('services.insee.sirene_api_key');

        return is_string($apiKey) && trim($apiKey) !== '' ? $apiKey : null;
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.insee.sirene_base_url'), '/');
    }

    private function httpClient(string $apiKey): PendingRequest
    {
        return Http::acceptJson()
            ->withHeaders(['X-INSEE-Api-Key-Integration' => $apiKey])
            ->connectTimeout((int) config('services.insee.connect_timeout', 2))
            ->timeout((int) config('services.insee.timeout', 5));
    }
}
