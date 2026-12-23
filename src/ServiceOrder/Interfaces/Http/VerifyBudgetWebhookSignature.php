<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Interfaces\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autenticação do webhook de decisão de orçamento (sistema externo -> API), sem JWT:
 *
 *   X-Webhook-Timestamp: <unix epoch em segundos>
 *   X-Webhook-Signature: sha256=<hex de HMAC-SHA256(segredo, "<timestamp>.<corpo cru>")>
 *
 * - corpo cru assinado: qualquer alteração no JSON invalida a assinatura;
 * - timestamp dentro da tolerância (padrão 5 min) barra reenvio de requisição capturada (replay);
 * - comparação em tempo constante (hash_equals);
 * - sem segredo configurado, 503: a integração fica desligada em vez de aberta.
 */
final class VerifyBudgetWebhookSignature
{
    public const string TIMESTAMP_HEADER = 'X-Webhook-Timestamp';

    public const string SIGNATURE_HEADER = 'X-Webhook-Signature';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.budget_webhook.secret');

        if ($secret === '') {
            return new JsonResponse(['message' => 'Integração de aprovação externa não configurada.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $timestamp = (string) $request->header(self::TIMESTAMP_HEADER, '');
        $signature = (string) $request->header(self::SIGNATURE_HEADER, '');
        $tolerance = max(1, (int) config('services.budget_webhook.tolerance_seconds', 300));

        if (preg_match('/^\d{1,12}$/', $timestamp) !== 1 || abs(now()->getTimestamp() - (int) $timestamp) > $tolerance) {
            return self::unauthorized();
        }

        $expected = 'sha256='.self::sign($secret, $timestamp, $request->getContent());

        if (! hash_equals($expected, strtolower($signature))) {
            return self::unauthorized();
        }

        return $next($request);
    }

    /** Mesma conta que o sistema externo faz (exposta para testes e para o comando de simulação). */
    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    private static function unauthorized(): JsonResponse
    {
        // Mensagem única: não diz se falhou o horário ou a assinatura.
        return new JsonResponse(['message' => 'Assinatura do webhook inválida ou expirada.'], Response::HTTP_UNAUTHORIZED);
    }
}
