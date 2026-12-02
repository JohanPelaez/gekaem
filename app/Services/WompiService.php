<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class WompiService
{
    protected string $baseUrl;
    protected string $publicKey;
    protected string $privateKey;
    protected string $eventsSecret;
    protected string $integritySecret;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.wompi.base_url', 'https://sandbox.wompi.co/v1'), '/');
        $this->publicKey = (string) config('services.wompi.public_key', '');
        $this->privateKey = (string) config('services.wompi.private_key', '');
        $this->eventsSecret = (string) config('services.wompi.events_secret', '');
        $this->integritySecret = (string) config('services.wompi.integrity_secret', '');
    }

    /**
     * Fetch presigned acceptance and personal data authorization tokens from Wompi.
     *
     * @return array{
     *     acceptance_token: string,
     *     acceptance_permalink: string,
     *     personal_auth_token: string,
     *     personal_auth_permalink: string
     * }
     */
    public function getMerchantAcceptanceTokens(): array
    {
        if ($this->publicKey === '') {
            throw new RuntimeException('La llave pública de Wompi (WOMPI_PUBLIC_KEY) no está configurada.');
        }

        $response = Http::timeout(20)
            ->acceptJson()
            ->withHeaders([
                'x-merchant-public-key' => $this->publicKey,
            ])
            ->get("{$this->baseUrl}/merchants/info");

        if (!$response->successful()) {
            $errorMsg = (string) data_get($response->json(), 'error.reason', $response->body());
            throw new RuntimeException("No fue posible consultar los términos de aceptación en Wompi: {$errorMsg}");
        }

        $json = $response->json();

        $acceptanceToken = (string) data_get($json, 'data.presigned_acceptance.acceptance_token', '');
        $acceptancePermalink = (string) data_get($json, 'data.presigned_acceptance.permalink', '');
        $personalAuthToken = (string) data_get($json, 'data.presigned_personal_data_auth.acceptance_token', '');
        $personalAuthPermalink = (string) data_get($json, 'data.presigned_personal_data_auth.permalink', '');

        if ($acceptanceToken === '' || $personalAuthToken === '') {
            throw new RuntimeException('Wompi no retornó los tokens de aceptación requeridos.');
        }

        return [
            'acceptance_token' => $acceptanceToken,
            'acceptance_permalink' => $acceptancePermalink,
            'personal_auth_token' => $personalAuthToken,
            'personal_auth_permalink' => $personalAuthPermalink,
        ];
    }

    /**
     * Create a reusable CARD payment source in Wompi from a browser-generated card token.
     *
     * @return array{id: int|string, status: string, data: array<string, mixed>}
     */
    public function createPaymentSource(
        string $cardToken,
        string $customerEmail,
        string $acceptanceToken,
        string $acceptPersonalAuth
    ): array {
        if ($this->privateKey === '') {
            throw new RuntimeException('La llave privada de Wompi (WOMPI_PRIVATE_KEY) no está configurada.');
        }

        $response = Http::timeout(20)
            ->acceptJson()
            ->withToken($this->privateKey)
            ->post("{$this->baseUrl}/payment_sources", [
                'type' => 'CARD',
                'token' => $cardToken,
                'customer_email' => $customerEmail,
                'acceptance_token' => $acceptanceToken,
                'accept_personal_auth' => $acceptPersonalAuth,
            ]);

        if (!$response->successful()) {
            $reason = $this->extractErrorMessage($response->json(), 'No fue posible registrar la fuente de pago en Wompi.');
            throw new RuntimeException($reason);
        }

        $data = (array) data_get($response->json(), 'data', []);
        $id = $data['id'] ?? null;
        $status = strtoupper((string) ($data['status'] ?? ''));

        if ($id === null || !in_array($status, ['AVAILABLE', 'PENDING'], true)) {
            throw new RuntimeException('Wompi no confirmó una fuente de pago válida (estado recibido: ' . ($status ?: 'desconocido') . ').');
        }

        return [
            'id' => $id,
            'status' => $status,
            'data' => $data,
        ];
    }

    /**
     * Generate the SHA-256 integrity signature required by Wompi transactions API.
     */
    public function generateIntegritySignature(string $reference, int $amountInCents, string $currency = 'COP'): string
    {
        return hash('sha256', "{$reference}{$amountInCents}{$currency}{$this->integritySecret}");
    }

    /**
     * Charge an existing Wompi payment source.
     *
     * @return array<string, mixed>
     */
    public function chargePaymentSource(
        int|string $paymentSourceId,
        int $amountCop,
        string $reference,
        string $customerEmail,
        bool $recurrent = true
    ): array {
        if ($this->privateKey === '') {
            throw new RuntimeException('La llave privada de Wompi (WOMPI_PRIVATE_KEY) no está configurada.');
        }

        $amountInCents = $amountCop * 100;
        $signature = $this->generateIntegritySignature($reference, $amountInCents, 'COP');

        $response = Http::timeout(20)
            ->acceptJson()
            ->withToken($this->privateKey)
            ->post("{$this->baseUrl}/transactions", [
                'amount_in_cents' => $amountInCents,
                'currency' => 'COP',
                'customer_email' => $customerEmail,
                'reference' => $reference,
                'payment_source_id' => (int) $paymentSourceId,
                'recurrent' => $recurrent,
                'signature' => $signature,
                'payment_method' => [
                    'installments' => 1,
                ],
            ]);

        if (!$response->successful()) {
            $reason = $this->extractErrorMessage($response->json(), 'No fue posible procesar el cobro en Wompi.');
            throw new RuntimeException($reason);
        }

        return (array) data_get($response->json(), 'data', []);
    }

    /**
     * Retrieve the current real status of a Wompi transaction.
     *
     * @return array<string, mixed>|null
     */
    public function getTransaction(string $wompiTransactionId): ?array
    {
        if ($wompiTransactionId === '' || $this->privateKey === '') {
            return null;
        }

        $response = Http::timeout(20)
            ->acceptJson()
            ->withToken($this->privateKey)
            ->get("{$this->baseUrl}/transactions/{$wompiTransactionId}");

        if (!$response->successful()) {
            return null;
        }

        $data = data_get($response->json(), 'data');

        return is_array($data) ? $data : null;
    }

    /**
     * Validate an incoming Wompi webhook event using dynamic signature.properties checksum.
     *
     * @param array<string, mixed> $payload
     */
    public function validateWebhookEvent(array $payload, ?string $headerChecksum = null): bool
    {
        $eventsSecret = (string) config('services.wompi.events_secret', $this->eventsSecret);
        if ($eventsSecret === '') {
            return false;
        }

        $properties = data_get($payload, 'signature.properties');
        $timestamp = data_get($payload, 'timestamp');
        $received = $headerChecksum ?: data_get($payload, 'signature.checksum');
        $data = data_get($payload, 'data');

        if (
            !is_array($properties)
            || $properties === []
            || $timestamp === null
            || !is_string($received)
            || $received === ''
            || !is_array($data)
        ) {
            return false;
        }

        $concatenated = '';
        foreach ($properties as $prop) {
            $value = data_get($data, (string) $prop);
            $concatenated .= is_scalar($value) ? (string) $value : '';
        }

        $concatenated .= (string) $timestamp . $eventsSecret;
        $expected = hash('sha256', $concatenated);

        return hash_equals(strtolower($expected), strtolower($received));
    }

    /**
     * Extract a readable error message from a Wompi API error response.
     *
     * @param mixed $json
     */
    protected function extractErrorMessage(mixed $json, string $fallback): string
    {
        if (!is_array($json)) {
            return $fallback;
        }

        $reason = data_get($json, 'error.reason');
        if (is_string($reason) && $reason !== '') {
            return $reason;
        }

        $messages = data_get($json, 'error.messages');
        if (is_array($messages)) {
            $flat = [];
            foreach ($messages as $field => $errs) {
                $errText = is_array($errs) ? implode(', ', $errs) : (string) $errs;
                $flat[] = "{$field}: {$errText}";
            }
            if ($flat !== []) {
                return implode(' | ', $flat);
            }
        }

        return $fallback;
    }
}
