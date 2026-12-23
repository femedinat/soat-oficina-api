<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Application;

use Oficina\ServiceOrder\Domain\CancellationReason;
use Oficina\ServiceOrder\Domain\Event\AdditionalRepairAuthorized;
use Oficina\ServiceOrder\Domain\Event\AdditionalRepairRefused;
use Oficina\ServiceOrder\Domain\Event\BudgetApproved;
use Oficina\ServiceOrder\Domain\Event\BudgetReturnedToDiagnosis;
use Oficina\ServiceOrder\Domain\Event\BudgetSent;
use Oficina\ServiceOrder\Domain\Event\DiagnosisStarted;
use Oficina\ServiceOrder\Domain\Event\ServiceOrderCanceled;
use Oficina\ServiceOrder\Domain\Event\ServiceOrderOpened;
use Oficina\ServiceOrder\Domain\Event\ServicesFinished;
use Oficina\ServiceOrder\Domain\Event\VehicleDelivered;
use Oficina\ServiceOrder\Domain\ServiceOrderId;
use Oficina\ServiceOrder\Domain\ServiceOrderRepository;
use Oficina\ServiceOrder\Domain\ServiceOrderStatus;
use Oficina\Shared\Domain\ValueObject\Money;

/**
 * Políticas de notificação do Event Storming (executadas após o commit):
 *  - Orçamento Enviado -> e-mail pedindo aprovação (inicial ou reparo adicional);
 *  - Serviços Finalizados -> e-mail "OS pronta para retirada";
 *  - OS Cancelada -> e-mail informando o motivo;
 *  - demais mudanças de status (Recebida, Em diagnóstico, Em execução, Entregue) -> e-mail "status atualizado".
 *
 * O e-mail de status só sai se a OS ainda estiver no status que o evento indica: na abertura com itens,
 * "OS Aberta" e "Diagnóstico Iniciado" acontecem juntos e o cliente recebe um único aviso (Em diagnóstico).
 */
final readonly class CustomerNotificationPolicy
{
    public function __construct(
        private CustomerDirectory $customers,
        private ServiceOrderNotifier $notifier,
        private ServiceOrderRepository $orders,
    ) {}

    public function onBudgetSent(BudgetSent $event): void
    {
        $customer = $this->customers->findById($event->customerId);

        if ($customer !== null) {
            $this->notifier->budgetAwaitingApproval($customer, $event->orderId, Money::fromCents($event->totalCents)->toDecimal(), $event->additional, $event->approvalDeadline);
        }
    }

    public function onServicesFinished(ServicesFinished $event): void
    {
        $customer = $this->customers->findById($event->customerId);

        if ($customer !== null) {
            $this->notifier->readyForPickup($customer, $event->orderId);
        }
    }

    public function onCanceled(ServiceOrderCanceled $event): void
    {
        $customer = $this->customers->findById($event->customerId);

        if ($customer !== null) {
            $this->notifier->canceled($customer, $event->orderId, CancellationReason::from($event->reason)->label());
        }
    }

    public function onStatusChanged(ServiceOrderOpened|DiagnosisStarted|BudgetReturnedToDiagnosis|BudgetApproved|AdditionalRepairAuthorized|AdditionalRepairRefused|VehicleDelivered $event): void
    {
        $expected = match (true) {
            $event instanceof ServiceOrderOpened => ServiceOrderStatus::RECEIVED,
            $event instanceof DiagnosisStarted, $event instanceof BudgetReturnedToDiagnosis => ServiceOrderStatus::IN_DIAGNOSIS,
            $event instanceof VehicleDelivered => ServiceOrderStatus::DELIVERED,
            default => ServiceOrderStatus::IN_PROGRESS,
        };

        $order = $this->orders->findById(ServiceOrderId::from($event->orderId));

        if ($order === null || $order->status() !== $expected) {
            return;
        }

        $customer = $this->customers->findById($order->customerId);

        if ($customer !== null) {
            $this->notifier->statusChanged($customer, $order->id->value, $expected->label());
        }
    }
}
