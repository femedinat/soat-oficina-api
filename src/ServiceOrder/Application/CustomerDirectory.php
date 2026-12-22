<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Application;

use Oficina\Shared\Domain\Exception\NotFoundException;

/** Porta para o contexto Clientes (camada anticorrupção na Infraestrutura). */
interface CustomerDirectory
{
    /** @throws NotFoundException */
    public function findByDocument(string $document): CustomerSnapshot;

    /**
     * Identifica o cliente pelo CPF/CNPJ. Se não existir e vierem nome e e-mail, cadastra pelo caso de uso
     * do contexto Clientes (mesmas validações e unicidade do documento); sem esses dados, NotFoundException.
     *
     * @throws NotFoundException
     */
    public function identifyOrRegister(CustomerData $data): CustomerSnapshot;

    public function findById(string $customerId): ?CustomerSnapshot;
}
