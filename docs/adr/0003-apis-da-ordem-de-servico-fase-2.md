# ADR 0003 — APIs da Ordem de Serviço da Fase 2

**Status:** Proposto (validar com o grupo)

## Contexto
A Fase 2 pede cinco mudanças nas APIs da OS: abertura recebendo cliente, veículo, serviços e peças;
consulta de status; endpoint para notificações externas de aprovação/recusa do orçamento; listagem
priorizada sem as OS finalizadas e entregues; e atualização de status por uma ferramenta como e-mail.
A arquitetura hexagonal da Fase 1 já separava domínio, aplicação, infraestrutura e interfaces, então
as mudanças ficaram nos casos de uso, adaptadores e controllers, sem reescrever o agregado.

## Decisões

### 1. Abertura completa em uma transação — `POST /api/service-orders`
- Corpo: `customer` (`document`; `name` e `email` só para cliente novo), `vehicle` (placa; marca, modelo e
  ano só para veículo novo), `services` (ids do catálogo) e `parts` (`inventory_item_id`, `quantity`).
- Cliente e veículo novos são cadastrados pelos casos de uso dos próprios contextos (camada anticorrupção),
  com as mesmas validações. Cliente existente não é alterado pela abertura.
- Itens seguem as regras do diagnóstico: preço congelado, serviço inativo e peça sem saldo bloqueados.
  **Tudo ou nada**: qualquer falha desfaz cliente, veículo e OS. A reserva de estoque continua na aprovação.
- O campo `document` na raiz (Fase 1) continua aceito, para não quebrar clientes da API.

### 2. Consulta de status — `GET /api/service-orders/{id}/status`
Resposta enxuta: `status`, `status_label`, `since` (início do status atual) e `pending_approval`.
Mesma regra de acesso da consulta da OS (cliente só vê as próprias; outra OS = 404).

### 3. Notificação externa de aprovação — `POST /api/webhooks/budget-decisions`
- Sem JWT, porque quem chama é um sistema (assinatura eletrônica, WhatsApp, CRM), não um usuário.
- Autenticação por **HMAC-SHA256** do corpo cru com segredo compartilhado (`BUDGET_WEBHOOK_SECRET`):
  `X-Webhook-Timestamp` + `X-Webhook-Signature: sha256=<hex>` sobre `"<timestamp>.<corpo>"`.
  Tolerância de 5 min contra replay, comparação em tempo constante e **falha fechada** (sem segredo = 503).
- **Idempotente por `event_id`**: reentregas do provedor respondem 200 com `duplicate: true`, sem efeito.
- A decisão se aplica ao pedido pendente (orçamento inicial ou reparo adicional), decidido com a OS
  bloqueada (`SELECT ... FOR UPDATE`), o mesmo roteiro do painel e do job de 48 h.
- Para demonstrar sem um sistema externo: `php artisan service-orders:sign-budget-webhook {os} APROVADO`
  imprime a chamada assinada (curl e PowerShell).

### 4. Listagem — `GET /api/service-orders`
Ordem da **fila de trabalho**: Em execução > Aguardando aprovação > Em diagnóstico > Recebida e, no mesmo
status, mais antigas primeiro. A prioridade mora no domínio (`ServiceOrderStatus::workQueue()`) e o
repositório gera o `ORDER BY CASE` a partir dela (índice `status, opened_at` já existente).
Finalizada, Entregue e **Cancelada** (extensão do grupo, ver linguagem ubíqua) saem da listagem por
**exclusão lógica**: nada é apagado e o histórico aparece filtrando por `status`.

### 5. Atualização de status via e-mail
- **Saída**: o cliente recebe e-mail a cada mudança de status. Aguardando aprovação, Finalizada e Cancelada
  já tinham e-mail próprio; os demais (Recebida, Em diagnóstico, Em execução, Entregue) ganham o aviso
  "OS atualizada". Se a OS já mudou de novo antes do envio, o aviso antigo não sai (sem duplicidade).
- **Entrada**: o e-mail de orçamento traz links **assinados** para aprovar ou recusar, válidos até o fim do
  prazo de 48 h. O link abre uma página de confirmação (GET) e a decisão só acontece no botão (POST), para
  que antivírus e pré-visualização de e-mail não aprovem nada sozinhos. A assinatura é relativa
  (caminho + query), então funciona atrás de ingress ou port-forward.
- E-mails são enviados após o commit; falha no provedor só gera log e nunca desfaz a OS.

## Configuração nova
| Variável | Onde | Uso |
|---|---|---|
| `BUDGET_WEBHOOK_SECRET` | Secret (k8s) / `.env` | Segredo do HMAC do webhook. Gere com `openssl rand -hex 32`. Vazio desliga o endpoint. |
| `BUDGET_WEBHOOK_TOLERANCE` | ConfigMap / `.env` | Tolerância do timestamp em segundos (padrão 300). |
| `APP_URL` | ConfigMap / `.env` | Base dos links de aprovação enviados por e-mail. |

## Alternativas descartadas
- **Webhook com JWT de usuário**: obrigaria o sistema externo a ter login e renovar token; HMAC é o padrão
  de mercado para webhooks (Stripe, GitHub) e não expõe credencial no tráfego.
- **Link do e-mail que aprova direto no GET**: leitores de e-mail e antivírus abrem links automaticamente.
- **Exclusão física das OS encerradas**: perderia histórico, métricas de tempo de execução e auditoria.
