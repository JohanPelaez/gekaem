<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Billing\ApplyBillingTransactionAction;
use App\Models\BillingTransaction;
use App\Services\WompiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcilePendingTransactionsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'subscriptions:reconcile-pending';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Reconcilia transacciones de Wompi en estado PENDING consultando su estado final directamente en el API de Wompi.';

    /**
     * Execute the console command.
     */
    public function handle(
        WompiService $wompiService,
        ApplyBillingTransactionAction $applyTransactionAction
    ): int {
        $pendingTransactions = BillingTransaction::withoutGlobalScope('tenant')
            ->where('status', 'PENDING')
            ->whereNotNull('wompi_transaction_id')
            ->where('wompi_transaction_id', '!=', '')
            ->where('created_at', '<=', now()->subMinute())
            ->orderBy('id')
            ->get();

        if ($pendingTransactions->isEmpty()) {
            return self::SUCCESS;
        }

        $processedCount = 0;
        $resolvedCount = 0;
        $timedOutCount = 0;
        $stillPendingCount = 0;
        $errorCount = 0;
        $staleCutoff = now()->subHours(24);

        foreach ($pendingTransactions as $tx) {
            $processedCount++;

            try {
                $wompiData = $wompiService->getTransaction((string) $tx->wompi_transaction_id);
                $remoteStatus = is_array($wompiData)
                    ? strtoupper((string) ($wompiData['status'] ?? ''))
                    : '';

                if ($wompiData !== null && in_array($remoteStatus, ['APPROVED', 'DECLINED', 'VOIDED', 'ERROR'], true)) {
                    $applyTransactionAction->execute($tx, $wompiData);
                    $resolvedCount++;
                } elseif ($tx->created_at !== null && $tx->created_at->lte($staleCutoff)) {
                    $applyTransactionAction->execute($tx, [
                        'status' => 'ERROR',
                        'status_message' => 'Sin confirmación de Wompi tras 24 horas',
                    ]);
                    $timedOutCount++;
                } else {
                    $stillPendingCount++;
                }
            } catch (\Throwable $e) {
                $errorCount++;
                Log::error('Error reconciliando transacción PENDING de Wompi', [
                    'transaction_id' => $tx->id,
                    'wompi_transaction_id' => $tx->wompi_transaction_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('Reconciliación de transacciones PENDING de Wompi completada', [
            'processed' => $processedCount,
            'resolved' => $resolvedCount,
            'timed_out_24h' => $timedOutCount,
            'still_pending' => $stillPendingCount,
            'errors' => $errorCount,
        ]);

        $this->info(
            "Procesadas: {$processedCount} | Resueltas: {$resolvedCount} | Expiradas (>24h): {$timedOutCount} | Siguen PENDING: {$stillPendingCount} | Errores: {$errorCount}"
        );

        return self::SUCCESS;
    }
}
