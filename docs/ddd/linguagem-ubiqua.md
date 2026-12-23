# Linguagem Ubíqua e Glossário do Domínio

Este documento consolida a **Linguagem Ubíqua** utilizada pela equipe e pelos especialistas de domínio no **Sistema Integrado de Atendimento e Execução de Serviços**, bem como a relação direta entre os termos do negócio e sua implementação no código-fonte.

---

## 1. Glossário de Termos do Domínio

Conforme mapeado na documentação DDD do projeto (Página 8 de [`event-storming.pdf`](event-storming.pdf)):

| # | Termo | Definição do Negócio (Glossário) | Contexto Delimitado (Bounded Context) | Representação no Código (`Oficina\`) |
|---|---|---|---|---|
| 1 | **Ordem de Serviço (OS)** | Documento central que acompanha todo o ciclo de vida do atendimento, registrando o veículo, o cliente, os itens adicionados e o orçamento gerado. | Contexto de Atendimento (*Core Domain*) | [`ServiceOrder`](../../src/ServiceOrder/Domain/ServiceOrder.php) |
| 2 | **Cliente (`Customer`)** | Pessoa física ou jurídica que contrata os serviços, identificada unicamente e validada pelo seu CPF ou CNPJ. | Contexto Administrativo (*Generic Domain*) | [`Customer`](../../src/Customer/Domain/Customer.php) + VO [`Document`](../../src/Shared/Domain/ValueObject/Document.php) |
| 3 | **Veículo (`Vehicle`)** | O automóvel do cliente que passará pela manutenção, identificado unicamente por sua placa, marca, modelo e ano. | Contexto Administrativo (*Generic Domain*) | [`Vehicle`](../../src/Customer/Domain/Entity/Vehicle.php) + VO [`LicensePlate`](../../src/Shared/Domain/ValueObject/LicensePlate.php) |
| 4 | **Serviço** | Procedimento técnico/mecânico (ex: troca de óleo, alinhamento) solicitado para inclusão na OS. | Contexto Administrativo (Catálogo) / Atendimento | [`Service`](../../src/Catalog/Domain/Service.php) |
| 5 | **Peça / Insumo** | Material físico necessário para a execução da OS, que possui quantidade controlada para baixa no estoque. | Contexto de Estoque (*Support Domain*) | [`InventoryItem`](../../src/Inventory/Domain/InventoryItem.php) |
| 6 | **Orçamento** | Cálculo de valores gerado automaticamente pelo sistema, somando os preços das peças e serviços atrelados à OS. | Contexto de Atendimento (*Core Domain*) | [`Budget`](../../src/ServiceOrder/Domain/Budget.php) |
| 7 | **Status da OS** | Estado atual da Ordem de Serviço que dita em que fase o veículo está. Transita entre: *Recebida*, *Em diagnóstico*, *Aguardando aprovação*, *Em execução*, *Finalizada*, *Entregue* (e *Cancelada*). | Contexto de Atendimento (*Core Domain*) | [`ServiceOrderStatus`](../../src/ServiceOrder/Domain/ServiceOrderStatus.php) |
| 8 | **Mecânico** | Pessoa física ou jurídica que executará os serviços contratados pelo Cliente, realizando comandos operacionais no sistema. | Contexto de Atendimento (*Core Domain*) | Ator autenticado (`Oficina\Identity\...`) |
| 9 | **Administrador** | Usuário interno da oficina com acesso total às APIs administrativas. | Identidade | [`Role::ADMINISTRATOR`](../../src/Identity/Domain/Role.php) |
| 10 | **Usuário do Sistema (`SystemUser`)** | Conta de acesso que se autentica por credenciais na API. | Identidade | [`SystemUser`](../../src/Identity/Domain/SystemUser.php) |
| 11 | **Perfil de Acesso (`Role`)** | Nível de permissão do usuário: `Administrador`, `Mecânico` ou `Cliente`. | Identidade | [`Role`](../../src/Identity/Domain/Role.php) |
| 12 | **Vínculo Usuário-Cliente** | Relação de um para um (1:1) que associa uma conta de usuário com perfil `Cliente` ao seu cadastro de `Cliente`. | Identidade / Clientes | `SystemUser::$customerId` |
| 13 | **Token de Acesso (JWT)** | Credencial temporária (TTL de 60 min), enviada como `Authorization: Bearer`. | Identidade | `JwtTokenIssuer` |
| 14 | **Documento (`Document`)** | CPF (pessoa física) ou CNPJ (pessoa jurídica, inclusive alfanumérico). É obrigatório e válido, e identifica o cliente. | Shared Kernel | [`Document`](../../src/Shared/Domain/ValueObject/Document.php) |
| 15 | **E-mail (`Email`)** | Endereço de contato normalizado em minúsculas. | Shared Kernel | [`Email`](../../src/Shared/Domain/ValueObject/Email.php) |
| 16 | **Telefone (`Phone`)** | Telefone de contato com DDD válido (10 ou 11 dígitos). É opcional. | Clientes | [`Phone`](../../src/Customer/Domain/Phone.php) |
| 17 | **Cancelada** | Status final da OS encerrada sem execução: orçamento rejeitado, 48 h sem resposta ou desistência antes da finalização. | Contexto de Atendimento (*Core Domain*) | [`ServiceOrderStatus::CANCELED`](../../src/ServiceOrder/Domain/ServiceOrderStatus.php) + [`CancellationReason`](../../src/ServiceOrder/Domain/CancellationReason.php) |
| 18 | **Prazo de Aprovação** | Janela de 48 h, aberta no envio do orçamento, para o cliente aprovar ou rejeitar. | Contexto de Atendimento (*Core Domain*) | `ServiceOrder::APPROVAL_WINDOW_HOURS` |
| 19 | **Reparo Adicional** | Serviço ou peça encontrado durante a execução, que precisa de nova aprovação do cliente antes de ser feito. | Contexto de Atendimento (*Core Domain*) | `ServiceOrder::requestAdditionalRepair()` |
| 20 | **Preço Congelado** | Cópia do preço do catálogo/estoque feita quando o item entra no orçamento. Mudanças futuras de preço não alteram a OS. | Atendimento | [`ServiceLine`](../../src/ServiceOrder/Domain/ServiceLine.php) / [`PartLine`](../../src/ServiceOrder/Domain/PartLine.php) |
| 21 | **Peça Padrão** | Peça/insumo normalmente usada num serviço, sugerida quando o serviço entra na OS. | Catálogo | [`StandardPart`](../../src/Catalog/Domain/StandardPart.php) |
| 22 | **Reserva de Estoque** | Separação das peças de uma OS na aprovação do orçamento (tudo ou nada); vira baixa nos Serviços Finalizados ou é liberada se a OS for cancelada. | Estoque | [`StockReservation`](../../src/Inventory/Domain/StockReservation.php) |
| 23 | **Tempo de Execução** | Tempo entre a aprovação do orçamento e os Serviços Finalizados. A média por serviço é comparada ao tempo estimado do catálogo. | Atendimento | [`GetExecutionTimeReport`](../../src/ServiceOrder/Application/GetExecutionTimeReport.php) |
| 24 | **Fila de Trabalho** | Ordem em que a oficina enxerga as OS abertas: *Em execução* > *Aguardando aprovação* > *Em diagnóstico* > *Recebida* e, no mesmo status, as mais antigas primeiro. *Finalizada*, *Entregue* e *Cancelada* saem da fila (exclusão lógica: continuam gravadas). | Atendimento | [`ServiceOrderStatus::workQueue()`](../../src/ServiceOrder/Domain/ServiceOrderStatus.php) |
| 25 | **Decisão do Orçamento** | Resposta do cliente (*Aprovado* ou *Recusado*) a um pedido de aprovação, venha do painel, do link do e-mail ou de um sistema externo (webhook). Vale para o orçamento inicial ou para o reparo adicional pendente. | Atendimento | [`BudgetDecision`](../../src/ServiceOrder/Application/BudgetDecision.php) + `DecideBudget::decide()` |
| 26 | **Abertura Completa** | Abertura da OS em uma única operação com cliente, veículo, serviços e peças; cliente ou veículo novos são cadastrados na hora. Tudo ou nada. | Atendimento | [`OpenServiceOrder`](../../src/ServiceOrder/Application/OpenServiceOrder.php) |
