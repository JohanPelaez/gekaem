<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class WompiService
{
    public const MIN_AMOUNT_COP = 1500;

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
     * Return the configured minimum transaction amount in COP allowed by Wompi.
     */
    public static function minAmountCop(): int
    {
        $configured = (int) config('services.wompi.min_amount_cop', self::MIN_AMOUNT_COP);

        return $configured > 0 ? $configured : self::MIN_AMOUNT_COP;
    }

    /**
     * Validate that a COP amount meets the Wompi minimum transaction requirement.
     */
    protected function assertMinimumAmountCop(int $amountCop): void
    {
        $minAmountCop = self::minAmountCop();
        if ($amountCop < $minAmountCop) {
            $formattedMin = number_format($minAmountCop, 0, ',', '.');
            throw new RuntimeException("El monto mínimo de transacción permitido por Wompi es de \${$formattedMin} COP.");
        }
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

        $this->assertMinimumAmountCop($amountCop);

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
     * Fetch the list of active PSE financial institutions from Wompi (cached 6 hours).
     *
     * @return list<array{code: string, name: string}>
     */
    public function getPseFinancialInstitutions(): array
    {
        if ($this->publicKey === '') {
            throw new RuntimeException('La llave pública de Wompi (WOMPI_PUBLIC_KEY) no está configurada.');
        }

        $cacheKey = 'wompi_pse_banks_' . config('services.wompi.mode', 'sandbox');

        /** @var list<array{code: string, name: string}> $banks */
        $banks = Cache::remember($cacheKey, now()->addHours(6), function (): array {
            $response = Http::timeout(20)
                ->acceptJson()
                ->withToken($this->publicKey)
                ->get("{$this->baseUrl}/pse/financial_institutions");

            if (!$response->successful()) {
                $reason = $this->extractErrorMessage(
                    $response->json(),
                    'No fue posible consultar la lista de bancos PSE en Wompi.'
                );
                throw new RuntimeException($reason);
            }

            $rawList = data_get($response->json(), 'data', []);
            if (!is_array($rawList) || $rawList === []) {
                throw new RuntimeException('Wompi no retornó bancos disponibles para PSE en este momento.');
            }

            $mapped = [];
            foreach ($rawList as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $code = isset($item['financial_institution_code']) ? (string) $item['financial_institution_code'] : '';
                $name = isset($item['financial_institution_name']) ? trim((string) $item['financial_institution_name']) : '';
                if ($code !== '' && $name !== '') {
                    $mapped[] = [
                        'code' => $code,
                        'name' => $name,
                    ];
                }
            }

            if ($mapped === []) {
                throw new RuntimeException('Wompi no retornó entidades financieras válidas para PSE.');
            }

            return $mapped;
        });

        return $banks;
    }

    /**
     * Create a PSE transaction in Wompi API v1.
     *
     * @param array{
     *     acceptance_token: string,
     *     accept_personal_auth: string,
     *     amount_cop: int,
     *     customer_email: string,
     *     reference: string,
     *     redirect_url: string,
     *     user_type: int|string,
     *     user_legal_id_type: string,
     *     user_legal_id: string,
     *     financial_institution_code: string,
     *     payment_description: string,
     *     phone_number?: string,
     *     full_name: string
     * } $params
     * @return array<string, mixed>
     */
    public function createPseTransaction(array $params): array
    {
        if ($this->privateKey === '') {
            throw new RuntimeException('La llave privada de Wompi (WOMPI_PRIVATE_KEY) no está configurada.');
        }

        $amountCop = (int) $params['amount_cop'];
        $this->assertMinimumAmountCop($amountCop);

        $amountInCents = $amountCop * 100;
        $reference = (string) $params['reference'];
        $signature = $this->generateIntegritySignature($reference, $amountInCents, 'COP');

        $asciiDesc = Str::ascii((string) ($params['payment_description'] ?? 'Pago gipPyme'));
        $cleanDescription = trim((string) preg_replace('/[^A-Za-z0-9 \-]/', '', $asciiDesc));
        $cleanDescription = trim((string) preg_replace('/\s+/', ' ', $cleanDescription));
        if ($cleanDescription === '') {
            $cleanDescription = 'Pago gipPyme';
        }
        $cleanDescription = substr($cleanDescription, 0, 50);

        $response = Http::timeout(25)
            ->acceptJson()
            ->withToken($this->privateKey)
            ->post("{$this->baseUrl}/transactions", [
                'acceptance_token' => (string) $params['acceptance_token'],
                'accept_personal_auth' => (string) $params['accept_personal_auth'],
                'amount_in_cents' => $amountInCents,
                'currency' => 'COP',
                'signature' => $signature,
                'customer_email' => (string) $params['customer_email'],
                'reference' => $reference,
                'redirect_url' => (string) $params['redirect_url'],
                'payment_method' => [
                    'type' => 'PSE',
                    'user_type' => (int) $params['user_type'],
                    'user_legal_id_type' => (string) $params['user_legal_id_type'],
                    'user_legal_id' => (string) preg_replace('/[^0-9A-Za-z]/', '', (string) $params['user_legal_id']),
                    'financial_institution_code' => (string) $params['financial_institution_code'],
                    'payment_description' => $cleanDescription,
                ],
                'customer_data' => [
                    'phone_number' => (string) preg_replace('/\D/', '', (string) ($params['phone_number'] ?? '')),
                    'full_name' => trim((string) $params['full_name']),
                ],
            ]);

        if (!$response->successful()) {
            $reason = $this->extractErrorMessage($response->json(), 'No fue posible iniciar la transacción PSE en Wompi.');
            throw new RuntimeException($reason);
        }

        $data = data_get($response->json(), 'data', []);

        if (!is_array($data) || empty($data['id'])) {
            throw new RuntimeException('Wompi no retornó el identificador de la transacción PSE.');
        }

        return $data;
    }

    /**
     * Resolve the asynchronous ACH redirect URL for a newly created PSE transaction.
     *
     * @param array<string, mixed>|null $initialData
     */
    public function resolvePseAsyncPaymentUrl(
        string $wompiTransactionId,
        ?array $initialData = null,
        int $maxAttempts = 8
    ): ?string {
        $initialUrl = data_get($initialData, 'payment_method.extra.async_payment_url');
        if (is_string($initialUrl) && trim($initialUrl) !== '') {
            return trim($initialUrl);
        }

        $initialStatus = strtoupper((string) data_get($initialData, 'status', ''));
        if (in_array($initialStatus, ['ERROR', 'DECLINED', 'VOIDED'], true)) {
            return null;
        }

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            usleep(800_000);

            $txData = $this->getTransaction($wompiTransactionId);
            if ($txData === null) {
                continue;
            }

            $asyncUrl = data_get($txData, 'payment_method.extra.async_payment_url');
            if (is_string($asyncUrl) && trim($asyncUrl) !== '') {
                return trim($asyncUrl);
            }

            $status = strtoupper((string) ($txData['status'] ?? ''));
            if (in_array($status, ['ERROR', 'DECLINED', 'VOIDED'], true)) {
                return null;
            }
        }

        return null;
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
