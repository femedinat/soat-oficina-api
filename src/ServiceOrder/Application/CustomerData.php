<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Application;

/**
 * Dados do cliente informados na abertura da OS. O CPF/CNPJ identifica o cliente; nome e e-mail
 * (e telefone, opcional) só são usados para cadastrá-lo quando o documento ainda não existe.
 * Cliente já cadastrado não é alterado por aqui: atualização de contato tem caso de uso próprio.
 */
final readonly class CustomerData
{
    public function __construct(
        public string $document,
        public ?string $name = null,
        public ?string $email = null,
        public ?string $phone = null,
    ) {}

    public function canRegister(): bool
    {
        return $this->name !== null && trim($this->name) !== '' && $this->email !== null && trim($this->email) !== '';
    }
}
