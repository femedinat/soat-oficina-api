<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Interfaces\Http;

use App\Http\Controllers\Controller;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Oficina\ServiceOrder\Application\BudgetDecision;
use Oficina\ServiceOrder\Application\DecideBudget;
use Oficina\ServiceOrder\Application\FindServiceOrder;
use Oficina\ServiceOrder\Domain\ServiceOrderStatus;
use Oficina\Shared\Domain\Exception\DomainException;
use Oficina\Shared\Domain\Exception\NotFoundException;

/**
 * Aprovação/recusa pelo link do e-mail (atualização de status da OS via e-mail).
 *
 * O link é assinado (APP_KEY) e expira junto com o prazo de aprovação. GET só mostra a confirmação;
 * a decisão acontece no POST do botão, então leitores de e-mail que abrem links sozinhos não decidem nada.
 * Assinatura relativa (path + query): funciona atrás de ingress, port-forward ou outro host.
 *
 * @tags Acompanhamento público
 */
final class BudgetEmailLinkController extends Controller
{
    /**
     * Decidir orçamento pelo link do e-mail
     *
     * Página HTML (não JSON) aberta a partir do e-mail de "Orçamento aguardando aprovação".
     * `decision` é `aprovar` ou `recusar`. GET mostra a confirmação; POST registra a decisão.
     *
     * @unauthenticated
     */
    public function __invoke(string $order, string $decision, Request $request, FindServiceOrder $find, DecideBudget $decide): Response
    {
        if (! $request->hasValidRelativeSignature()) {
            return $this->page('Link inválido ou expirado', 'Este link não é mais válido. Fale com a oficina para receber um novo pedido de aprovação.', Response::HTTP_FORBIDDEN);
        }

        $choice = BudgetDecision::parse($decision);

        try {
            if ($request->isMethod('post')) {
                $view = $decide->decide($order, $choice);

                return $this->page(
                    $choice === BudgetDecision::APPROVED ? 'Aprovação registrada' : 'Recusa registrada',
                    sprintf('Obrigado! A OS %s agora está: %s.', $view->id, $view->statusLabel),
                );
            }

            $view = $find->execute($order);
        } catch (NotFoundException) {
            return $this->page('OS não encontrada', 'Não encontramos esta ordem de serviço.', Response::HTTP_NOT_FOUND);
        } catch (DomainException $exception) {
            return $this->page('Não foi possível registrar', $exception->getMessage(), Response::HTTP_CONFLICT);
        }

        if ($view->status !== ServiceOrderStatus::AWAITING_APPROVAL->value || $view->pendingApproval === null) {
            return $this->page('Pedido já respondido', sprintf('A OS %s não está aguardando aprovação (status atual: %s).', $view->id, $view->statusLabel), Response::HTTP_CONFLICT);
        }

        return $this->page(
            $choice === BudgetDecision::APPROVED ? 'Confirmar aprovação' : 'Confirmar recusa',
            sprintf(
                '%s de R$ %s da OS %s, com prazo até %s (UTC).',
                $view->pendingApproval['type'] === 'REPARO_ADICIONAL' ? 'Reparo adicional' : 'Orçamento',
                number_format((float) $view->pendingApproval['total'], 2, ',', '.'),
                $view->id,
                $view->pendingApproval['deadline'] === null ? '-' : (new DateTimeImmutable($view->pendingApproval['deadline']))->format('d/m/Y H:i'),
            ),
            Response::HTTP_OK,
            [
                'action' => $request->getRequestUri(),
                'label' => $choice === BudgetDecision::APPROVED ? 'Aprovar orçamento' : 'Recusar orçamento',
                'danger' => $choice === BudgetDecision::REJECTED,
            ],
        );
    }

    /** @param  array{action: string, label: string, danger: bool}|null  $form */
    private function page(string $title, string $message, int $status = Response::HTTP_OK, ?array $form = null): Response
    {
        return response()->view('service-orders.budget-decision', ['title' => $title, 'message' => $message, 'form' => $form], $status)
            // URL assinada não vaza por Referer nem fica em cache intermediário.
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
