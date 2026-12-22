<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Interfaces\Http;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Oficina\ServiceOrder\Application\BudgetDecision;
use Oficina\ServiceOrder\Application\DecideBudget;
use Oficina\ServiceOrder\Application\FindServiceOrder;

/**
 * Notificações externas de aprovação ou recusa do orçamento (ex.: plataforma de assinatura, WhatsApp, CRM).
 *
 * @tags Integrações
 */
final class BudgetWebhookController extends Controller
{
    /** Por quanto tempo um event_id já processado é lembrado (reentregas do provedor viram 200 sem efeito). */
    private const int DEDUP_TTL_SECONDS = 86_400;

    /**
     * Receber decisão do orçamento (webhook)
     *
     * Aplica a decisão do cliente ao pedido pendente da OS: orçamento inicial (aprovar reserva o estoque
     * e inicia a execução; recusar cancela a OS) ou reparo adicional (autoriza ou recusa).
     *
     * Sem JWT: autenticado por HMAC-SHA256. Envie `X-Webhook-Timestamp` (epoch em segundos) e
     * `X-Webhook-Signature: sha256=<hex>`, com o HMAC calculado sobre `"<timestamp>.<corpo cru>"` usando o
     * segredo `BUDGET_WEBHOOK_SECRET`. Assinatura inválida ou horário fora da tolerância = 401.
     * Idempotente por `event_id`: reentrega do mesmo evento responde 200 com `duplicate: true`.
     *
     * @unauthenticated
     *
     * @response array{data: array{id: string, status: string, status_label: string}, duplicate: bool}
     */
    public function __invoke(Request $request, DecideBudget $decide, FindServiceOrder $find, Cache $cache): JsonResponse
    {
        $validated = $request->validate([
            /** Id único do evento no sistema de origem (idempotência). @example evt_01HZX3K9 */
            'event_id' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\-]+$/'],
            'service_order_id' => ['required', 'uuid'],
            /** APROVADO ou RECUSADO (também aceita approved/rejected). @example APROVADO */
            'decision' => ['required', 'string', 'max:20'],
        ]);

        $orderId = (string) $validated['service_order_id'];
        $dedupKey = 'budget-webhook:'.hash('sha256', (string) $validated['event_id']);

        $processedFor = $cache->get($dedupKey);
        if (is_string($processedFor)) {
            $current = $find->execute($processedFor);

            return self::respond($current->id, $current->status, $current->statusLabel, true);
        }

        $view = $decide->decide($orderId, BudgetDecision::parse((string) $validated['decision']));
        $cache->put($dedupKey, $orderId, self::DEDUP_TTL_SECONDS);

        return self::respond($view->id, $view->status, $view->statusLabel, false);
    }

    private static function respond(string $id, string $status, string $label, bool $duplicate): JsonResponse
    {
        return response()->json([
            'data' => ['id' => $id, 'status' => $status, 'status_label' => $label],
            'duplicate' => $duplicate,
        ]);
    }
}
