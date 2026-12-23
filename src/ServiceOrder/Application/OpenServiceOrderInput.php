<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Application;

/**
 * Abertura da OS em uma única chamada (Fase 2): cliente, veículo, serviços e peças/insumos.
 * Serviços e peças são opcionais: sem eles a OS nasce "Recebida" e o mecânico lança no diagnóstico.
 */
final readonly class OpenServiceOrderInput
{
    /**
     * @param  list<string>  $serviceIds  ids do catálogo de serviços
     * @param  list<array{inventory_item_id: string, quantity: string}>  $parts
     */
    public function __construct(
        public CustomerData $customer,
        public VehicleData $vehicle,
        public array $serviceIds = [],
        public array $parts = [],
    ) {}
}
