<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Infrastructure;

use Oficina\Customer\Application\CustomerInput;
use Oficina\Customer\Application\CustomerView;
use Oficina\Customer\Application\FindCustomer;
use Oficina\Customer\Application\FindCustomerByDocument;
use Oficina\Customer\Application\RegisterCustomer;
use Oficina\Customer\Domain\Exception\CustomerNotFoundException;
use Oficina\ServiceOrder\Application\CustomerData;
use Oficina\ServiceOrder\Application\CustomerDirectory;
use Oficina\ServiceOrder\Application\CustomerSnapshot;
use Oficina\Shared\Domain\Exception\InvalidValueException;
use Oficina\Shared\Domain\Exception\NotFoundException;

/** Camada anticorrupção: traduz o contexto Clientes para o que a OS precisa, via casos de uso públicos. */
final readonly class CustomerContextDirectory implements CustomerDirectory
{
    public function __construct(
        private FindCustomerByDocument $findByDocument,
        private FindCustomer $findById,
        private RegisterCustomer $register,
    ) {}

    public function findByDocument(string $document): CustomerSnapshot
    {
        return self::snapshot($this->findByDocument->execute($document));
    }

    public function identifyOrRegister(CustomerData $data): CustomerSnapshot
    {
        try {
            return $this->findByDocument($data->document);
        } catch (CustomerNotFoundException $notFound) {
            if (! $data->canRegister()) {
                throw new NotFoundException('Cliente não cadastrado: informe nome e e-mail para cadastrá-lo na abertura da OS.', previous: $notFound);
            }
        }

        return self::snapshot($this->register->execute(new CustomerInput(
            (string) $data->name,
            $data->document,
            (string) $data->email,
            $data->phone,
        )));
    }

    public function findById(string $customerId): ?CustomerSnapshot
    {
        try {
            return self::snapshot($this->findById->execute($customerId));
        } catch (CustomerNotFoundException|InvalidValueException) {
            return null;
        }
    }

    private static function snapshot(CustomerView $view): CustomerSnapshot
    {
        return new CustomerSnapshot($view->id, $view->name, $view->document, $view->email, $view->active);
    }
}
