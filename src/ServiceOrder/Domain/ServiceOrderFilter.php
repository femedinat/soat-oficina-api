<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Domain;

final readonly class ServiceOrderFilter
{
    /**
     * @param  list<ServiceOrderStatus>  $statuses  restringe a um conjunto de status (ex.: a fila de trabalho); vazio = todos
     */
    public function __construct(
        public ?ServiceOrderStatus $status = null,
        public ?string $customerId = null,
        public ?string $vehicleId = null,
        public array $statuses = [],
    ) {}
}
