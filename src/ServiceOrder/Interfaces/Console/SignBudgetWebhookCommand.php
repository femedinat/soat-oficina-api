<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Interfaces\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Oficina\ServiceOrder\Application\BudgetDecision;
use Oficina\ServiceOrder\Interfaces\Http\VerifyBudgetWebhookSignature;

/**
 * Simula o sistema externo de aprovação: monta o corpo do webhook, assina com BUDGET_WEBHOOK_SECRET e
 * imprime o curl pronto (demonstração e testes manuais). Não envia nada nem mostra o segredo.
 */
final class SignBudgetWebhookCommand extends Command
{
    protected $signature = 'service-orders:sign-budget-webhook
        {order : Número (UUID) da OS}
        {decision : APROVADO ou RECUSADO}
        {--url= : Base da API (padrão: APP_URL)}';

    protected $description = 'Gera uma chamada assinada (HMAC) do webhook de decisão de orçamento, como faria o sistema externo.';

    public function handle(): int
    {
        $secret = (string) config('services.budget_webhook.secret');

        if ($secret === '') {
            $this->error('BUDGET_WEBHOOK_SECRET não configurado.');

            return self::FAILURE;
        }

        if (! Str::isUuid((string) $this->argument('order'))) {
            $this->error('Número da OS inválido.');

            return self::FAILURE;
        }

        $body = (string) json_encode([
            'event_id' => 'evt_'.Str::lower((string) Str::ulid()),
            'service_order_id' => (string) $this->argument('order'),
            'decision' => BudgetDecision::parse((string) $this->argument('decision'))->value,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) now()->getTimestamp();
        $signature = 'sha256='.VerifyBudgetWebhookSignature::sign($secret, $timestamp, $body);
        $url = rtrim((string) ($this->option('url') ?: config('app.url')), '/').'/api/webhooks/budget-decisions';

        $this->line('Corpo:      '.$body);
        $this->line(VerifyBudgetWebhookSignature::TIMESTAMP_HEADER.': '.$timestamp);
        $this->line(VerifyBudgetWebhookSignature::SIGNATURE_HEADER.': '.$signature);
        $this->newLine();
        $this->line(sprintf(
            "curl -X POST '%s' -H 'Content-Type: application/json' -H 'Accept: application/json' -H '%s: %s' -H '%s: %s' --data-raw '%s'",
            $url,
            VerifyBudgetWebhookSignature::TIMESTAMP_HEADER,
            $timestamp,
            VerifyBudgetWebhookSignature::SIGNATURE_HEADER,
            $signature,
            $body,
        ));
        $this->newLine();
        $this->line('PowerShell:');
        $this->line(sprintf(
            "Invoke-RestMethod -Method Post -Uri '%s' -ContentType 'application/json' -Headers @{ Accept = 'application/json'; '%s' = '%s'; '%s' = '%s' } -Body '%s'",
            $url,
            VerifyBudgetWebhookSignature::TIMESTAMP_HEADER,
            $timestamp,
            VerifyBudgetWebhookSignature::SIGNATURE_HEADER,
            $signature,
            $body,
        ));
        $this->comment(sprintf('Válido por %d segundos.', (int) config('services.budget_webhook.tolerance_seconds', 300)));

        return self::SUCCESS;
    }
}
