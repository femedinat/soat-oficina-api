<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Application;

use Oficina\Shared\Domain\Exception\InvalidValueException;

/** Resposta do cliente a um pedido de aprovação (orçamento inicial ou reparo adicional), venha de onde vier. */
enum BudgetDecision: string
{
    case APPROVED = 'APROVADO';
    case REJECTED = 'RECUSADO';

    /** Aceita os termos em português e em inglês (integrações externas costumam mandar approved/rejected). */
    public static function parse(string $value): self
    {
        return match (strtolower(trim($value))) {
            'aprovado', 'aprovar', 'approved', 'approve' => self::APPROVED,
            'recusado', 'recusar', 'rejeitado', 'rejeitar', 'rejected', 'reject' => self::REJECTED,
            default => throw new InvalidValueException('Decisão inválida: use APROVADO ou RECUSADO.'),
        };
    }
}
