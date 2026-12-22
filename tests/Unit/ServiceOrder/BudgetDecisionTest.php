<?php

declare(strict_types=1);

namespace Tests\Unit\ServiceOrder;

use Oficina\ServiceOrder\Application\BudgetDecision;
use Oficina\Shared\Domain\Exception\InvalidValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BudgetDecisionTest extends TestCase
{
    #[DataProvider('accepted')]
    public function test_parses_portuguese_and_english_terms(string $raw, BudgetDecision $expected): void
    {
        self::assertSame($expected, BudgetDecision::parse($raw));
    }

    /** @return array<string, array{string, BudgetDecision}> */
    public static function accepted(): array
    {
        return [
            'APROVADO' => ['APROVADO', BudgetDecision::APPROVED],
            'approved com espaço' => [' approved ', BudgetDecision::APPROVED],
            'aprovar (link do e-mail)' => ['aprovar', BudgetDecision::APPROVED],
            'RECUSADO' => ['RECUSADO', BudgetDecision::REJECTED],
            'rejected' => ['rejected', BudgetDecision::REJECTED],
            'recusar (link do e-mail)' => ['recusar', BudgetDecision::REJECTED],
        ];
    }

    public function test_rejects_unknown_decision(): void
    {
        $this->expectException(InvalidValueException::class);

        BudgetDecision::parse('talvez');
    }
}
