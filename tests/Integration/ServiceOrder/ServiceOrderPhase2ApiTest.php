<?php

declare(strict_types=1);

namespace Tests\Integration\ServiceOrder;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Oficina\Inventory\Infrastructure\InventoryItemModel;
use Oficina\ServiceOrder\Infrastructure\ServiceOrderModel;
use Oficina\ServiceOrder\Interfaces\Http\VerifyBudgetWebhookSignature;
use Oficina\Shared\Application\Clock;
use Symfony\Component\Mime\Email;
use Tests\Integration\ApiActors;
use Tests\Support\FrozenClock;
use Tests\TestCase;

/** APIs da OS pedidas na Fase 2: abertura completa, status, listagem priorizada, webhook e e-mail. */
final class ServiceOrderPhase2ApiTest extends TestCase
{
    use ApiActors;
    use RefreshDatabase;

    private const string CPF = '52998224725';

    private const string NEW_CPF = '39053344705';

    private const string SECRET = 'segredo-de-teste-do-webhook';

    private FrozenClock $clock;

    private string $customerId;

    private string $oilChange;

    private string $alignment;

    private string $oil;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new FrozenClock;
        $this->app->instance(Clock::class, $this->clock);
        Carbon::setTestNow($this->clock->now());
        config(['services.budget_webhook.secret' => self::SECRET, 'app.url' => 'https://oficina.test']);

        $this->customerId = $this->createCustomer(self::CPF);
        $this->oil = $this->createPart('OLEO-5W30', '42.00', '100', 'L');
        $this->oilChange = $this->createService('TROCA-OLEO', 'Troca de óleo', '120.00', 60);
        $this->alignment = $this->createService('ALINHAMENTO', 'Alinhamento', '80.00', 30);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function advance(string $modifier): void
    {
        $this->clock->advance($modifier);
        Carbon::setTestNow($this->clock->now());
    }

    /** OS aberta já com troca de óleo + 4,5 L de óleo e orçamento enviado. */
    private function awaitingApproval(string $plate = 'ABC1D23'): string
    {
        $id = (string) $this->postJson('/api/service-orders', [
            'customer' => ['document' => self::CPF],
            'vehicle' => ['license_plate' => $plate, 'brand' => 'Fiat', 'model' => 'Argo', 'year' => 2022],
            'services' => [$this->oilChange],
            'parts' => [['inventory_item_id' => $this->oil, 'quantity' => '4.5']],
        ], $this->admin())->assertCreated()->json('data.id');
        $this->postJson("/api/service-orders/$id/budget/send", [], $this->mechanic())->assertOk();

        return $id;
    }

    /** @return list<Email> */
    private function sentEmails(): array
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        self::assertInstanceOf(ArrayTransport::class, $transport);

        $emails = [];
        foreach ($transport->messages() as $message) {
            $original = $message->getOriginalMessage();
            self::assertInstanceOf(Email::class, $original);
            $emails[] = $original;
        }

        return $emails;
    }

    /** @return list<string> */
    private function sentSubjects(): array
    {
        return array_map(static fn (Email $email): string => (string) $email->getSubject(), $this->sentEmails());
    }

    /** @param  array<string, mixed>  $payload */
    private function webhook(array $payload, ?string $secret = self::SECRET, ?int $timestamp = null): TestResponse
    {
        $body = (string) json_encode($payload);
        $ts = (string) ($timestamp ?? Carbon::now()->getTimestamp());
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            VerifyBudgetWebhookSignature::TIMESTAMP_HEADER => $ts,
            VerifyBudgetWebhookSignature::SIGNATURE_HEADER => 'sha256='.VerifyBudgetWebhookSignature::sign((string) $secret, $ts, $body),
        ];

        $this->guest();

        return $this->call('POST', '/api/webhooks/budget-decisions', [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    /** Link "aprovar"/"recusar" do último e-mail de orçamento, relativo (sem o APP_URL). */
    private function emailLink(string $decision): string
    {
        $budgetEmails = array_values(array_filter($this->sentEmails(), static fn (Email $e): bool => str_contains((string) $e->getSubject(), 'aguardando aprovação')));
        self::assertNotSame([], $budgetEmails);
        $body = (string) end($budgetEmails)->getTextBody();
        $label = $decision === 'aprovar' ? 'Aprovar' : 'Recusar';
        self::assertSame(1, preg_match('#'.$label.': https://oficina\.test(\S+)#', $body, $match));

        return $match[1];
    }

    private function stock(string $itemId): InventoryItemModel
    {
        return InventoryItemModel::query()->findOrFail($itemId);
    }

    // --- Abertura completa ---------------------------------------------------------------------

    public function test_opens_order_with_new_customer_new_vehicle_services_and_parts_in_one_call(): void
    {
        $response = $this->postJson('/api/service-orders', [
            'customer' => ['document' => '390.533.447-05', 'name' => 'Ana Lima', 'email' => 'ana@example.com', 'phone' => '11987654321'],
            'vehicle' => ['license_plate' => 'NEW1A23', 'brand' => 'Honda', 'model' => 'Civic', 'year' => 2020],
            'services' => [$this->oilChange, $this->alignment],
            'parts' => [['inventory_item_id' => $this->oil, 'quantity' => '4.5']],
        ], $this->admin());

        $response->assertCreated()
            ->assertJsonPath('data.status', 'EM_DIAGNOSTICO')
            ->assertJsonCount(2, 'data.services')
            ->assertJsonPath('data.parts.0.quantity', '4.500')
            ->assertJsonPath('data.budget.total', '389.00');
        self::assertTrue(Str::isUuid((string) $response->json('data.id')));

        $this->assertDatabaseHas('customers', ['document' => self::NEW_CPF, 'name' => 'Ana Lima', 'email' => 'ana@example.com']);
        $this->assertDatabaseHas('vehicles', ['license_plate' => 'NEW1A23', 'customer_id' => $response->json('data.customer_id')]);
        // Reserva só na aprovação.
        self::assertSame('0.000', $this->stock($this->oil)->reserved_quantity);
        // Um único aviso de status: a OS já nasceu em diagnóstico.
        self::assertSame(['OS atualizada: Em diagnóstico'], $this->sentSubjects());
    }

    public function test_existing_customer_by_document_only_and_order_without_items_is_received(): void
    {
        $this->postJson('/api/service-orders', [
            'customer' => ['document' => '529.982.247-25', 'name' => 'Outro Nome', 'email' => 'outro@example.com'],
            'vehicle' => ['license_plate' => 'ABC1D23', 'brand' => 'Fiat', 'model' => 'Argo', 'year' => 2022],
        ], $this->admin())
            ->assertCreated()
            ->assertJsonPath('data.status', 'RECEBIDA')
            ->assertJsonPath('data.customer_id', $this->customerId);

        // Cliente existente não é alterado pela abertura.
        $this->assertDatabaseMissing('customers', ['name' => 'Outro Nome']);
        self::assertSame(['OS atualizada: Recebida'], $this->sentSubjects());
    }

    public function test_opening_is_all_or_nothing(): void
    {
        $payload = [
            'customer' => ['document' => self::NEW_CPF, 'name' => 'Ana Lima', 'email' => 'ana@example.com'],
            'vehicle' => ['license_plate' => 'NEW1A23', 'brand' => 'Honda', 'model' => 'Civic', 'year' => 2020],
            'services' => [$this->oilChange],
            'parts' => [['inventory_item_id' => $this->oil, 'quantity' => '500']],
        ];

        // Peça sem saldo: nada é criado (nem OS, nem cliente, nem veículo).
        $this->postJson('/api/service-orders', $payload, $this->admin())->assertUnprocessable();
        $this->assertDatabaseCount('service_orders', 0);
        $this->assertDatabaseMissing('customers', ['document' => self::NEW_CPF]);
        $this->assertDatabaseMissing('vehicles', ['license_plate' => 'NEW1A23']);

        // Serviço inativo também desfaz tudo.
        $this->deleteJson("/api/services/{$this->alignment}", [], $this->admin())->assertSuccessful();
        $payload['parts'] = [];
        $payload['services'] = [$this->oilChange, $this->alignment];
        $this->postJson('/api/service-orders', $payload, $this->admin())->assertUnprocessable();
        $this->assertDatabaseCount('service_orders', 0);
        $this->assertDatabaseMissing('customers', ['document' => self::NEW_CPF]);
    }

    public function test_opening_validates_payload(): void
    {
        // Cliente novo sem nome/e-mail.
        $this->postJson('/api/service-orders', [
            'customer' => ['document' => self::NEW_CPF],
            'vehicle' => ['license_plate' => 'NEW1A23', 'brand' => 'Honda', 'model' => 'Civic', 'year' => 2020],
        ], $this->admin())
            ->assertNotFound()
            ->assertJsonPath('message', 'Cliente não cadastrado: informe nome e e-mail para cadastrá-lo na abertura da OS.');

        $this->postJson('/api/service-orders', [
            'customer' => ['document' => self::CPF, 'email' => 'invalido'],
            'vehicle' => ['license_plate' => 'ABC1D23'],
            'services' => ['nao-e-uuid', $this->oilChange, $this->oilChange],
            'parts' => [['inventory_item_id' => $this->oil, 'quantity' => '0']],
        ], $this->admin())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer.email', 'services.0', 'services.1', 'parts.0.quantity']);

        $this->postJson('/api/service-orders', [
            'customer' => ['document' => self::CPF],
            'vehicle' => ['license_plate' => 'ABC1D23', 'brand' => 'Fiat', 'model' => 'Argo', 'year' => 2022],
            'services' => array_fill(0, 21, $this->oilChange),
        ], $this->admin())->assertUnprocessable()->assertJsonValidationErrors(['services']);
    }

    // --- Consulta de status --------------------------------------------------------------------

    public function test_status_endpoint_returns_current_situation(): void
    {
        $id = $this->awaitingApproval();
        $other = $this->createCustomer('11144477735', 'João Souza');

        $this->getJson("/api/service-orders/$id/status", $this->mechanic())
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $id,
                'status' => 'AGUARDANDO_APROVACAO',
                'status_label' => 'Aguardando aprovação',
                'since' => '2026-10-29T09:00:00+00:00',
                'pending_approval' => ['type' => 'ORCAMENTO_INICIAL', 'total' => '309.00', 'deadline' => '2026-10-31T09:00:00+00:00'],
            ]]);

        $this->getJson("/api/service-orders/$id/status", $this->customer($this->customerId))->assertOk()->assertJsonPath('data.status', 'AGUARDANDO_APROVACAO');
        $this->getJson("/api/service-orders/$id/status", $this->customer($other))->assertNotFound();
        $this->guest();
        $this->getJson("/api/service-orders/$id/status")->assertUnauthorized();
    }

    // --- Listagem ------------------------------------------------------------------------------

    public function test_listing_orders_by_status_priority_oldest_first_and_hides_closed_orders(): void
    {
        $plain = fn (string $plate): string => (string) $this->postJson('/api/service-orders', [
            'document' => self::CPF,
            'vehicle' => ['license_plate' => $plate, 'brand' => 'Fiat', 'model' => 'Argo', 'year' => 2022],
        ], $this->admin())->assertCreated()->json('data.id');

        $receivedOld = $plain('AAA1A11');
        $this->advance('+1 minute');
        $waitingOld = $this->awaitingApproval('BBB2B22');
        $this->advance('+1 minute');
        $inProgress = $this->awaitingApproval('CCC3C33');
        $this->postJson("/api/service-orders/$inProgress/budget/approve", [], $this->admin())->assertOk();
        $this->advance('+1 minute');
        $finished = $this->awaitingApproval('DDD4D44');
        $this->postJson("/api/service-orders/$finished/budget/approve", [], $this->admin())->assertOk();
        $this->postJson("/api/service-orders/$finished/finish", [], $this->mechanic())->assertOk();
        $this->advance('+1 minute');
        $delivered = $this->awaitingApproval('EEE5E55');
        $this->postJson("/api/service-orders/$delivered/budget/approve", [], $this->admin())->assertOk();
        $this->postJson("/api/service-orders/$delivered/finish", [], $this->mechanic())->assertOk();
        $this->postJson("/api/service-orders/$delivered/deliver", [], $this->admin())->assertOk();
        $this->advance('+1 minute');
        $canceled = $plain('FFF6F66');
        $this->postJson("/api/service-orders/$canceled/cancel", [], $this->admin())->assertOk();
        $this->advance('+1 minute');
        $diagnosis = (string) $this->postJson('/api/service-orders', [
            'document' => self::CPF,
            'vehicle' => ['license_plate' => 'GGG7G77', 'brand' => 'Fiat', 'model' => 'Argo', 'year' => 2022],
            'services' => [$this->alignment],
        ], $this->admin())->assertCreated()->json('data.id');
        $this->advance('+1 minute');
        $waitingNew = $this->awaitingApproval('HHH8H88');
        $receivedNew = $plain('III9I99');

        $list = $this->getJson('/api/service-orders', $this->mechanic())->assertOk();
        self::assertSame(
            [$inProgress, $waitingOld, $waitingNew, $diagnosis, $receivedOld, $receivedNew],
            array_column((array) $list->json('data'), 'id'),
        );
        $list->assertJsonPath('meta.total', 6);

        // Exclusão lógica: continuam gravadas e consultáveis por filtro explícito.
        $this->assertDatabaseHas('service_orders', ['id' => $delivered, 'status' => 'ENTREGUE']);
        self::assertSame([$finished], array_column((array) $this->getJson('/api/service-orders?status=FINALIZADA', $this->admin())->json('data'), 'id'));
        self::assertSame([$delivered], array_column((array) $this->getJson('/api/service-orders?status=entregue', $this->admin())->json('data'), 'id'));
        self::assertSame([$canceled], array_column((array) $this->getJson('/api/service-orders?status=CANCELADA', $this->admin())->json('data'), 'id'));
        self::assertSame(9, ServiceOrderModel::query()->count());
    }

    // --- Webhook de aprovação ------------------------------------------------------------------

    public function test_webhook_approves_budget_reserving_stock_and_is_idempotent(): void
    {
        $id = $this->awaitingApproval();
        $payload = ['event_id' => 'evt_123', 'service_order_id' => $id, 'decision' => 'APROVADO'];

        $this->webhook($payload)
            ->assertOk()
            ->assertExactJson(['data' => ['id' => $id, 'status' => 'EM_EXECUCAO', 'status_label' => 'Em execução'], 'duplicate' => false]);
        self::assertSame('4.500', $this->stock($this->oil)->reserved_quantity);
        self::assertContains('OS atualizada: Em execução', $this->sentSubjects());

        // Reentrega do mesmo evento: 200 sem efeito colateral.
        $this->webhook($payload)->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('data.status', 'EM_EXECUCAO');
        self::assertSame('4.500', $this->stock($this->oil)->reserved_quantity);

        // Evento novo para OS que não aguarda aprovação: regra de negócio recusa.
        $this->webhook(['event_id' => 'evt_456', 'service_order_id' => $id, 'decision' => 'approved'])->assertUnprocessable();
    }

    public function test_webhook_rejection_cancels_order_and_handles_additional_repair(): void
    {
        $rejected = $this->awaitingApproval();
        $this->webhook(['event_id' => 'evt_r1', 'service_order_id' => $rejected, 'decision' => 'rejected'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELADA');
        self::assertContains('Ordem de serviço cancelada', $this->sentSubjects());

        $additional = $this->awaitingApproval('DEF4G56');
        $this->webhook(['event_id' => 'evt_a1', 'service_order_id' => $additional, 'decision' => 'APROVADO'])->assertOk();
        $this->postJson("/api/service-orders/$additional/additional-repairs", ['services' => [$this->alignment]], $this->mechanic())->assertOk();
        $this->webhook(['event_id' => 'evt_a2', 'service_order_id' => $additional, 'decision' => 'APROVADO'])
            ->assertOk()
            ->assertJsonPath('data.status', 'EM_EXECUCAO');
        $this->getJson("/api/service-orders/$additional", $this->admin())->assertJsonCount(2, 'data.services');
    }

    public function test_webhook_rejects_unsigned_tampered_or_stale_requests(): void
    {
        $id = $this->awaitingApproval();
        $payload = ['event_id' => 'evt_1', 'service_order_id' => $id, 'decision' => 'APROVADO'];

        $this->webhook($payload, 'outro-segredo')->assertUnauthorized();
        $this->webhook($payload, timestamp: Carbon::now()->getTimestamp() - 301)->assertUnauthorized();
        $this->webhook($payload, timestamp: Carbon::now()->getTimestamp() + 301)->assertUnauthorized();

        $this->guest();
        $this->postJson('/api/webhooks/budget-decisions', $payload)->assertUnauthorized();
        // Corpo alterado depois de assinado.
        $ts = (string) Carbon::now()->getTimestamp();
        $signature = 'sha256='.VerifyBudgetWebhookSignature::sign(self::SECRET, $ts, (string) json_encode($payload));
        $this->postJson('/api/webhooks/budget-decisions', ['event_id' => 'evt_1', 'service_order_id' => $id, 'decision' => 'RECUSADO'], [
            VerifyBudgetWebhookSignature::TIMESTAMP_HEADER => $ts,
            VerifyBudgetWebhookSignature::SIGNATURE_HEADER => $signature,
        ])->assertUnauthorized();

        $this->getJson("/api/service-orders/$id/status", $this->admin())->assertJsonPath('data.status', 'AGUARDANDO_APROVACAO');

        // Payload assinado mas inválido.
        $this->webhook(['event_id' => 'evt 1', 'service_order_id' => 'x', 'decision' => 'TALVEZ'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['event_id', 'service_order_id']);
        $this->webhook(['event_id' => 'evt_2', 'service_order_id' => $id, 'decision' => 'TALVEZ'])->assertUnprocessable();

        // Sem segredo configurado, a integração fica desligada (falha fechada).
        config(['services.budget_webhook.secret' => null]);
        $this->webhook($payload, 'qualquer')->assertServiceUnavailable();
    }

    public function test_sign_command_prints_a_valid_signed_call(): void
    {
        $this->artisan('service-orders:sign-budget-webhook', ['order' => '2f6b8f4e-3b0e-4c1f-9d77-0a6f6f1f0c11', 'decision' => 'aprovado'])
            ->expectsOutputToContain('X-Webhook-Signature: sha256=')
            ->expectsOutputToContain('https://oficina.test/api/webhooks/budget-decisions')
            ->doesntExpectOutputToContain(self::SECRET)
            ->assertSuccessful();

        $this->artisan('service-orders:sign-budget-webhook', ['order' => 'abc', 'decision' => 'aprovado'])->assertFailed();
    }

    // --- Atualização de status via e-mail ------------------------------------------------------

    public function test_customer_approves_from_email_link_with_confirmation_step(): void
    {
        $id = $this->awaitingApproval();
        $approve = $this->emailLink('aprovar');
        self::assertStringStartsWith("/api/public/service-orders/$id/budget/aprovar?expires=", $approve);

        // GET (o que um leitor de e-mail faria sozinho) só mostra a confirmação.
        $this->guest();
        $this->get($approve)
            ->assertOk()
            ->assertSee('Confirmar aprovação')
            ->assertSee('R$ 309,00')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->getJson("/api/service-orders/$id/status", $this->admin())->assertJsonPath('data.status', 'AGUARDANDO_APROVACAO');

        $this->guest();
        $this->post($approve)->assertOk()->assertSee('Aprovação registrada')->assertSee('Em execução');
        $this->getJson("/api/service-orders/$id/status", $this->admin())->assertJsonPath('data.status', 'EM_EXECUCAO');
        self::assertSame('4.500', $this->stock($this->oil)->reserved_quantity);

        // Link reutilizado depois da decisão.
        $this->guest();
        $this->get($approve)->assertStatus(409)->assertSee('Pedido já respondido');
        $this->post($approve)->assertStatus(409);
    }

    public function test_customer_rejects_from_email_link(): void
    {
        $id = $this->awaitingApproval();
        $this->guest();

        $this->post($this->emailLink('recusar'))->assertOk()->assertSee('Recusa registrada')->assertSee('Cancelada');
        $this->getJson("/api/service-orders/$id/status", $this->admin())->assertJsonPath('data.status', 'CANCELADA');
    }

    public function test_email_link_cannot_be_tampered_or_used_after_deadline(): void
    {
        $id = $this->awaitingApproval();
        $other = $this->awaitingApproval('DEF4G56');
        $approve = $this->emailLink('aprovar');
        $this->guest();

        // Troca de decisão ou de OS invalida a assinatura.
        $this->post(str_replace('/aprovar?', '/recusar?', $approve))->assertForbidden()->assertSee('Link inválido ou expirado');
        $this->post(str_replace($other, $id, $approve))->assertForbidden();
        $this->get(explode('?', $approve)[0])->assertForbidden();

        // Prazo de 48 h vencido.
        $this->advance('+48 hours +1 second');
        $this->post($approve)->assertForbidden();
        $this->getJson("/api/service-orders/$other/status", $this->admin())->assertJsonPath('data.status', 'AGUARDANDO_APROVACAO');
    }

    public function test_every_status_change_reaches_the_customer_by_email(): void
    {
        $id = (string) $this->postJson('/api/service-orders', [
            'document' => self::CPF,
            'vehicle' => ['license_plate' => 'ABC1D23', 'brand' => 'Fiat', 'model' => 'Argo', 'year' => 2022],
        ], $this->admin())->assertCreated()->json('data.id');
        $this->postJson("/api/service-orders/$id/services", ['service_id' => $this->oilChange], $this->mechanic())->assertCreated();
        $this->postJson("/api/service-orders/$id/budget/send", [], $this->mechanic())->assertOk();
        $this->postJson("/api/service-orders/$id/budget/return-to-diagnosis", [], $this->mechanic())->assertOk();
        $this->postJson("/api/service-orders/$id/budget/send", [], $this->mechanic())->assertOk();
        $this->postJson("/api/service-orders/$id/budget/approve", [], $this->customer($this->customerId))->assertOk();
        $this->postJson("/api/service-orders/$id/finish", [], $this->mechanic())->assertOk();
        $this->postJson("/api/service-orders/$id/deliver", [], $this->admin())->assertOk();

        self::assertSame([
            'OS atualizada: Recebida',
            'OS atualizada: Em diagnóstico',
            'Orçamento aguardando aprovação',
            'OS atualizada: Em diagnóstico',
            'Orçamento aguardando aprovação',
            'OS atualizada: Em execução',
            'Veículo pronto para retirada',
            'OS atualizada: Entregue',
        ], $this->sentSubjects());
    }
}
