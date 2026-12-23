<?php

declare(strict_types=1);

namespace Tests\Unit\ServiceOrder;

use Oficina\ServiceOrder\Domain\ServiceOrderStatus as S;
use Oficina\Shared\Domain\Exception\DomainException;
use Oficina\Shared\Domain\Exception\InvalidValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServiceOrderStatusTest extends TestCase
{
    public function test_happy_path_flow(): void
    {
        $status = S::RECEIVED
            ->transitionTo(S::IN_DIAGNOSIS)
            ->transitionTo(S::AWAITING_APPROVAL)
            ->transitionTo(S::IN_PROGRESS)
            ->transitionTo(S::COMPLETED)
            ->transitionTo(S::DELIVERED);

        self::assertSame(S::DELIVERED, $status);
        self::assertTrue($status->isFinal());
    }

    public function test_additional_repair_requires_new_approval(): void
    {
        self::assertSame(S::AWAITING_APPROVAL, S::IN_PROGRESS->transitionTo(S::AWAITING_APPROVAL));
    }

    public function test_rejected_or_expired_budget_cancels_without_execution(): void
    {
        self::assertSame(S::CANCELED, S::AWAITING_APPROVAL->transitionTo(S::CANCELED));
        self::assertFalse(S::AWAITING_APPROVAL->canTransitionTo(S::COMPLETED));
    }

    public function test_cancel_is_possible_until_services_are_finished(): void
    {
        foreach ([S::RECEIVED, S::IN_DIAGNOSIS, S::AWAITING_APPROVAL, S::IN_PROGRESS] as $status) {
            self::assertTrue($status->canTransitionTo(S::CANCELED), $status->label());
        }

        self::assertFalse(S::COMPLETED->canTransitionTo(S::CANCELED));
        self::assertFalse(S::DELIVERED->canTransitionTo(S::CANCELED));
    }

    public function test_parses_status_from_api_input(): void
    {
        self::assertSame(S::CANCELED, S::parse(' cancelada '));

        $this->expectException(InvalidValueException::class);
        S::parse('PAGA');
    }

    #[DataProvider('invalidTransitions')]
    public function test_blocks_invalid_transitions(S $from, S $to): void
    {
        self::assertFalse($from->canTransitionTo($to));
        $this->expectException(DomainException::class);
        $from->transitionTo($to);
    }

    /** @return array<string, array{S, S}> */
    public static function invalidTransitions(): array
    {
        return [
            'pular diagnóstico' => [S::RECEIVED, S::IN_PROGRESS],
            'executar sem aprovação' => [S::IN_DIAGNOSIS, S::IN_PROGRESS],
            'entregar sem finalizar' => [S::IN_PROGRESS, S::DELIVERED],
            'reabrir entregue' => [S::DELIVERED, S::RECEIVED],
            'voltar para recebida' => [S::IN_DIAGNOSIS, S::RECEIVED],
            'finalizar sem aprovação' => [S::AWAITING_APPROVAL, S::COMPLETED],
            'reabrir cancelada' => [S::CANCELED, S::IN_DIAGNOSIS],
        ];
    }

    public function test_every_status_has_label(): void
    {
        foreach (S::cases() as $case) {
            self::assertNotSame('', $case->label());
        }
    }

    public function test_only_delivered_and_canceled_are_final(): void
    {
        $finals = array_filter(S::cases(), static fn (S $s): bool => $s->isFinal());
        self::assertSame([S::DELIVERED, S::CANCELED], array_values($finals));
    }

    public function test_work_queue_follows_the_phase_two_priority(): void
    {
        self::assertSame([S::IN_PROGRESS, S::AWAITING_APPROVAL, S::IN_DIAGNOSIS, S::RECEIVED], S::workQueue());
        self::assertSame(0, S::IN_PROGRESS->queuePriority());
        self::assertSame(3, S::RECEIVED->queuePriority());
    }

    public function test_finished_delivered_and_canceled_leave_the_work_queue(): void
    {
        foreach ([S::COMPLETED, S::DELIVERED, S::CANCELED] as $closed) {
            self::assertNull($closed->queuePriority());
            self::assertNotContains($closed, S::workQueue());
        }
    }
}
