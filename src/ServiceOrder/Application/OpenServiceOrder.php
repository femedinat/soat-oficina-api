<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Application;

use Oficina\Catalog\Application\Contract\ServiceCatalog;
use Oficina\ServiceOrder\Domain\ServiceLine;
use Oficina\ServiceOrder\Domain\ServiceOrder;
use Oficina\ServiceOrder\Domain\ServiceOrderRepository;
use Oficina\Shared\Application\Clock;
use Oficina\Shared\Application\EventPublisher;
use Oficina\Shared\Application\TransactionManager;
use Oficina\Shared\Domain\Exception\DomainException;
use Oficina\Shared\Domain\ValueObject\Money;

/**
 * Caso de uso (Fase 2 — Abertura completa): identificar ou cadastrar o cliente (CPF/CNPJ), identificar ou
 * cadastrar o veículo (placa), abrir a OS e já lançar serviços e peças/insumos, tudo em UMA transação:
 * qualquer falha (serviço inativo, peça sem estoque, veículo de outro cliente...) desfaz a abertura inteira.
 *
 * As regras dos itens são as mesmas do diagnóstico (o primeiro item coloca a OS "Em diagnóstico",
 * preço congelado do catálogo, peça sem saldo bloqueada). A reserva de estoque continua na aprovação.
 */
final readonly class OpenServiceOrder
{
    public function __construct(
        private CustomerDirectory $customers,
        private VehicleRegistry $vehicles,
        private ServiceOrderRepository $orders,
        private ServiceCatalog $catalog,
        private PartQuoter $parts,
        private TransactionManager $transaction,
        private EventPublisher $events,
        private Clock $clock,
    ) {}

    public function execute(OpenServiceOrderInput $input): ServiceOrderView
    {
        return $this->transaction->run(function () use ($input): ServiceOrderView {
            $customer = $this->customers->identifyOrRegister($input->customer);

            if (! $customer->active) {
                throw new DomainException('Cliente inativo: reative o cadastro antes de abrir uma OS.');
            }

            $vehicle = $this->vehicles->identifyOrRegister($customer->id, $input->vehicle);
            $now = $this->clock->now();
            $order = ServiceOrder::open($customer->id, $vehicle->id, $now);

            foreach ($input->serviceIds as $serviceId) {
                $quote = $this->catalog->quote($serviceId);
                $order->addService(
                    ServiceLine::quote($quote->serviceId, $quote->code, $quote->name, Money::fromCents($quote->laborPriceCents), $quote->estimatedMinutes),
                    $now,
                );
            }

            foreach ($this->parts->quote($input->parts) as $line) {
                $order->addPart($line, $now);
            }

            $this->orders->save($order);
            $this->events->publish(...$order->pullEvents());

            return ServiceOrderView::fromEntity($order);
        });
    }
}
