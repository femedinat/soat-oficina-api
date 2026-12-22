# 🔧 Oficina API — Sistema Integrado de Atendimento e Execução de Serviços

> Tech Challenge — **SOAT (Software Architecture) · Fase 2**

![CI/CD](https://github.com/femedinat/soat-oficina-api/actions/workflows/ci.yml/badge.svg)

## Objetivo
Evoluir o sistema de gestão de oficina mecânica (**ordens de serviço**, **clientes**, **veículos**, **serviços** e **peças/insumos com controle de estoque**) para garantir **alta disponibilidade**, **resiliência**, **escalabilidade horizontal automática** em horários de pico e **automação completa de build e deploy**, preservando a qualidade arquitetural e a cobertura de testes.

## Solução
API RESTful construída em **PHP 8.4** e **Laravel 13** utilizando arquitetura limpa em camadas orientada a **Domain-Driven Design (DDD)**, containerizada com **Docker** (multi-stage build não-root), orquestrada em **Kubernetes** com **Horizontal Pod Autoscaler (HPA)** por CPU e memória, e entregue continuamente via **GitHub Actions + GitHub Container Registry (GHCR)**.

O sistema separa estritamente as regras de negócio puras (`Domain`) da orquestração de casos de uso (`Application`), persistência transacional em PostgreSQL (`Infrastructure`) e exposição HTTP/OpenAPI (`Interfaces`), mantendo Pods 100% *stateless* (autenticação JWT, `CACHE_STORE=database` e `LOG_CHANNEL=stderr`).

## Arquitetura

### 1. Componentes da Aplicação (DDD & Clean Architecture)
Monólito modular em camadas orientado a **Domain-Driven Design**:

```
Interfaces (HTTP) → Application (casos de uso) → Domain (regras) ← Infrastructure (Eloquent/PostgreSQL)
```

Cada Bounded Context vive em `src/<Contexto>` com as quatro camadas. O domínio é PHP puro,
sem dependência do Laravel. Detalhes em [docs/ddd](docs/ddd/README.md).

### 2. Infraestrutura Kubernetes e Fluxo de Deploy (CI/CD)
Detalhes completos dos manifestos e decisões arquiteturais em [`docs/k8s/README.md`](docs/k8s/README.md) e [`ADR 0002`](docs/adr/0002-orquestracao-kubernetes.md).

```mermaid
flowchart LR
    subgraph CICD["Pipeline CI/CD (GitHub Actions)"]
        Git["Push / PR"] --> Checks["Lint + Larastan + PHPUnit (>=80%) + Trivy FS"]
        Checks --> Build["Docker Build (prod) + Trivy Image + Push GHCR"]
        Build --> Deploy["Deploy K8s (Secret + DB/Migrate + Manifestos + Smoke Test)"]
    end

    subgraph K8S["Cluster Kubernetes (Namespace: oficina)"]
        Ingress["Ingress / Service (:80)"] --> API["Deployment oficina-api (Nginx :8080 + PHP-FPM :9000)"]
        HPA["HPA (CPU 70% | Mem 80% | 2..6 Pods)"] -.-> API
        Cron["CronJob (expire-approvals 15m)"]
        Migrate["Job (artisan migrate)"]
        Cfg["ConfigMap & Secret (JWT, DB, Tokens E-mail)"]
        PG["PostgreSQL 17 (StatefulSet + PVC / Cloud DB)"]

        API --> PG
        Cron --> PG
        Migrate --> PG
        API -.-> Cfg
    end

    Client["Clientes / Oficina"] --> Ingress
    Deploy ==> K8S
```

## Tecnologias
| | |
|---|---|
| Linguagem | PHP 8.4 |
| Framework | Laravel 13 |
| Banco | PostgreSQL 17 |
| Autenticação | JWT (`php-open-source-saver/jwt-auth`) |
| Documentação da API | OpenAPI 3.1 gerado por Scramble |
| Testes | PHPUnit + PCOV (gate mínimo de 80%) |
| Qualidade | Laravel Pint, Larastan (nível 6) |
| Segurança | Trivy (deps, segredos, misconfig e imagem Docker), `composer audit`, Dependabot |
| Containers & Orquestração | Docker, Docker Compose, Nginx, Kubernetes (Deployments, Services, ConfigMap, Secret, HPA, CronJob, Job, Ingress) |
| CI/CD & Registry | GitHub Actions, GitHub Container Registry (GHCR) |

## Pré-requisitos
- **Docker 24+** e **Docker Compose v2**
- Para Kubernetes local: **kubectl** + cluster local (**Docker Desktop Kubernetes**, **Minikube** ou **Kind**) com `metrics-server`
- Opcional: `make` (nativo no Linux/macOS ou via **WSL2** no Windows)
- Opcional (para rodar fora do container): **PHP 8.4+** (com extensão `pdo_pgsql`) e **Composer 2+** (ex.: Laravel Herd)

## Execução local (Passo a Passo)

### Opção 1 — Linux, macOS ou Windows (WSL2) com `make`
```bash
git clone https://github.com/femedinat/soat-oficina-api.git && cd soat-oficina-api
make setup      # copia .env, sobe containers, instala deps, gera chaves, migra e popula o banco
```
API: http://localhost:8080 · `make help` lista todos os comandos disponíveis.

### Opção 2 — Windows (PowerShell) com Docker Compose (sem `make`)
```powershell
# 1. Criar o arquivo .env a partir do exemplo
Copy-Item .env.example .env

# 2. Construir e subir os containers (app, web e db)
docker compose up -d --build

# 3. Instalar dependências, gerar chaves e rodar as migrations
docker compose exec app composer install --no-interaction
docker compose exec app php artisan key:generate
docker compose exec app php artisan jwt:secret --force
docker compose exec app php artisan migrate --seed
```
API disponível em: http://localhost:8080

### Opção 3 — PHP Local (ex.: Laravel Herd) + PostgreSQL no Docker
Se preferir rodar comandos `php artisan` diretamente no terminal do sistema operacional usando apenas o banco de dados no Docker:

1. Copie o `.env.example` para `.env` e ajuste o `DB_HOST` de `db` para `127.0.0.1`:
   ```env
   DB_CONNECTION=pgsql
   DB_HOST=127.0.0.1
   DB_PORT=5432
   DB_DATABASE=oficina
   DB_USERNAME=oficina
   DB_PASSWORD=oficina
   ```
2. Suba o container do PostgreSQL (ele já cria automaticamente os bancos `oficina` e `oficina_test`):
   ```powershell
   docker compose up -d db
   ```
3. Instale as dependências, gere as chaves e execute as migrations localmente:
   ```powershell
   composer install
   php artisan key:generate
   php artisan jwt:secret --force
   php artisan migrate --seed
   ```
4. Suba o servidor local:
   ```powershell
   php artisan serve --port=8080
   ```

## Deploy em Kubernetes (Passo a Passo)

Os manifestos declarativos estão em [`k8s/`](k8s/) e o guia completo (incluindo `metrics-server`, variáveis de `Secret` e configuração do CI/CD) está em **[`docs/k8s/README.md`](docs/k8s/README.md)**.

### Opção 1 — Com `make` (Linux/macOS/WSL2)
```bash
make k8s-build      # constrói a imagem de produção (--target prod)
make k8s-up         # aplica Namespace, ConfigMap, Secret, Postgres, Migrations, API, HPA e CronJob
make k8s-status     # exibe Pods, Services, HPA, CronJob e PVC
kubectl port-forward svc/oficina-api 8080:80 -n oficina
```

### Opção 2 — Com `kubectl` / PowerShell (Windows)
```powershell
docker build --target prod -f docker/php/Dockerfile -t ghcr.io/femedinat/soat-oficina-api:1.0.0 .

kubectl apply -f k8s/namespace.yaml -f k8s/configmap.yaml
# Crie o Secret local (veja o modelo em k8s/secret.example.yaml ou o comando em docs/k8s/README.md)
kubectl apply -f k8s/postgres.yaml
kubectl rollout status statefulset/oficina-postgres -n oficina --timeout=120s

kubectl apply -f k8s/job-migrate.yaml
kubectl wait --for=condition=complete job/oficina-migrate -n oficina --timeout=120s

kubectl apply -f k8s/deployment.yaml -f k8s/service.yaml -f k8s/hpa.yaml -f k8s/cronjob-scheduler.yaml -f k8s/ingress.yaml
kubectl rollout status deployment/oficina-api -n oficina --timeout=180s

kubectl port-forward svc/oficina-api 8080:80 -n oficina
```

### Simulação de carga para validar o HPA
```bash
# Terminal 1: acompanhar escalonamento automático (2 -> 6 Pods)
kubectl get hpa oficina-api-hpa -n oficina -w

# Terminal 2: gerar carga HTTP
make k8s-hpa-test
```

## Testes e Qualidade de Código

### Com `make` (Linux/macOS/WSL2)
```bash
make test       # unitários + integração + feature
make coverage   # com gate de cobertura mínima de 80% sobre src/
make check      # tudo que o CI roda (lint + stan + coverage + audit)
```

### Sem `make` (Docker Compose / PowerShell)
```powershell
# Rodar suíte de testes
docker compose exec app php artisan test

# Rodar testes com cobertura mínima de 80% (via PCOV no container)
docker compose exec app php artisan test --coverage --min=80

# Verificar estilo de código (Laravel Pint) e análise estática (Larastan)
docker compose exec app ./vendor/bin/pint --test
docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=1G
```

### Com PHP Local (com `DB_HOST=127.0.0.1` no `.env` e container `db` rodando)
```powershell
php artisan test
./vendor/bin/pint --test
./vendor/bin/phpstan analyse --memory-limit=1G
```

## Documentação da API
- Swagger UI: http://localhost:8080/docs/api
- OpenAPI JSON: http://localhost:8080/docs/api.json

### Endpoints — Veículos (`/api/vehicles`)
| Método | Rota | Descrição |
|---|---|---|
| `GET` | `/api/vehicles` | Lista veículos (filtros opcionais: `customer_id`, `only_active`) |
| `POST` | `/api/vehicles` | Cadastra um novo veículo (valida placa antiga/Mercosul e unicidade) |
| `GET` | `/api/vehicles/{id}` | Consulta veículo por UUID |
| `GET` | `/api/vehicles/plate/{plate}` | Consulta veículo por placa |
| `PUT` | `/api/vehicles/{id}` | Atualiza dados cadastrais do veículo |
| `PATCH` | `/api/vehicles/{id}/mileage` | Registra evolução de quilometragem do veículo |
| `PATCH` | `/api/vehicles/{id}/transfer` | Transfere propriedade do veículo para outro cliente |
| `PATCH` | `/api/vehicles/{id}/activate` | Reativa um veículo inativo |
| `DELETE` | `/api/vehicles/{id}` | Inativa um veículo preservando seu histórico |

### Endpoints — Peças e insumos (`/api/parts`)
| Método | Rota | Descrição | Perfis |
|---|---|---|---|
| `GET` | `/api/parts` | Lista o catálogo com saldo físico, reservado e disponível | Admin, Mecânico |
| `GET` | `/api/parts/restock` | Itens no estoque mínimo ou abaixo | Admin, Mecânico |
| `GET` | `/api/parts/{id}` | Consulta peça/insumo | Admin, Mecânico |
| `POST` | `/api/parts` | Cadastra com estoque inicial | Admin |
| `PUT` | `/api/parts/{id}` | Atualiza dados | Admin |
| `PATCH` | `/api/parts/{id}/price` | Altera o preço de venda | Admin |
| `POST` | `/api/parts/{id}/receipts` | Registra entrada de estoque | Admin |
| `POST` | `/api/parts/{id}/adjustments` | Ajusta o estoque (inventário) | Admin |
| `GET` | `/api/parts/{id}/movements` | Extrato de movimentações | Admin |
| `DELETE` / `PATCH` | `/api/parts/{id}` / `/api/parts/{id}/activate` | Inativa / reativa | Admin |

### Endpoints — Serviços (`/api/services`)
| Método | Rota | Descrição | Perfis |
|---|---|---|---|
| `GET` | `/api/services` | Catálogo (busca `search`, filtro `category`, `include_inactive`) | Todos |
| `GET` | `/api/services/{id}` | Consulta serviço | Todos |
| `POST` | `/api/services` | Cadastra (código e nome únicos) | Admin |
| `PUT` | `/api/services/{id}` | Atualiza nome, descrição e categoria | Admin |
| `PATCH` | `/api/services/{id}/price` | Altera o preço da mão de obra (OS já orçadas mantêm o preço) | Admin |
| `PATCH` | `/api/services/{id}/estimated-time` | Ajusta o tempo estimado | Admin |
| `PUT` | `/api/services/{id}/standard-parts` | Vincula peça padrão (ou atualiza a quantidade) | Admin |
| `DELETE` | `/api/services/{id}/standard-parts/{partId}` | Desvincula peça padrão | Admin |
| `DELETE` / `PATCH` | `/api/services/{id}` / `/api/services/{id}/activate` | Inativa / reativa | Admin |

### Endpoints — Ordens de Serviço (`/api/service-orders`)
| Método | Rota | Descrição | Perfis |
|---|---|---|---|
| `POST` | `/api/service-orders` | Abre a OS pelo CPF/CNPJ e placa (cadastra o veículo se for novo) | Admin |
| `GET` | `/api/service-orders` | Lista (filtros `status`, `customer_id`, `vehicle_id`) | Admin, Mecânico, Cliente (só as dele) |
| `GET` | `/api/service-orders/{id}` | Detalhe com itens, orçamento e histórico | Admin, Mecânico, Cliente (só as dele) |
| `POST` | `/api/service-orders/{id}/services` | Adiciona serviço e sugere as peças padrão | Admin, Mecânico |
| `POST` | `/api/service-orders/{id}/parts` | Adiciona peça/insumo (bloqueia sem estoque) | Admin, Mecânico |
| `DELETE` | `/api/service-orders/{id}/services/{linha}` e `/parts/{linha}` | Remove item no diagnóstico | Admin, Mecânico |
| `POST` | `/api/service-orders/{id}/budget/send` | Envia o orçamento (prazo de 48 h, e-mail ao cliente) | Admin, Mecânico |
| `POST` | `/api/service-orders/{id}/budget/return-to-diagnosis` | Devolve o orçamento ao diagnóstico | Admin, Mecânico |
| `POST` | `/api/service-orders/{id}/budget/approve` | Aprova (reserva estoque e inicia a execução) | Cliente (dono), Admin |
| `POST` | `/api/service-orders/{id}/budget/reject` | Rejeita (OS cancelada) | Cliente (dono), Admin |
| `POST` | `/api/service-orders/{id}/additional-repairs` | Solicita reparo adicional durante a execução | Admin, Mecânico |
| `POST` | `/api/service-orders/{id}/additional-repairs/authorize` | Autoriza o reparo (reserva as peças extras) | Cliente (dono), Admin |
| `POST` | `/api/service-orders/{id}/additional-repairs/refuse` | Recusa o reparo (mantém o escopo) | Cliente (dono), Admin |
| `POST` | `/api/service-orders/{id}/finish` | Finaliza a execução (baixa do estoque, e-mail de retirada) | Admin, Mecânico |
| `POST` | `/api/service-orders/{id}/deliver` | Registra a entrega | Admin |
| `POST` | `/api/service-orders/{id}/cancel` | Cancela até a finalização (libera a reserva) | Admin |
| `GET` | `/api/service-orders/metrics/execution-time` | Tempo médio de execução, geral e por serviço (`from`, `to`) | Admin |
| `GET` | `/api/public/service-orders/{id}?document=CPF/CNPJ` | Acompanhamento sem login (20 req/min por IP) | Público |

Status da OS: `RECEBIDA` → `EM_DIAGNOSTICO` → `AGUARDANDO_APROVACAO` → `EM_EXECUCAO` → `FINALIZADA` → `ENTREGUE`, mais `CANCELADA`
(orçamento rejeitado, 48 h sem resposta ou desistência). Justificativa em [`docs/ddd/linguagem-ubiqua.md`](docs/ddd/linguagem-ubiqua.md).
O prazo de 48 h é tratado pelo comando `php artisan service-orders:expire-approvals`, agendado a cada 15 minutos
(em produção, rode `php artisan schedule:work` ou um cron com `schedule:run`).

## Banco de dados: por que PostgreSQL
Domínio transacional com reserva/baixa de estoque concorrente → ACID, `SELECT ... FOR UPDATE`,
CHECK constraints e integridade referencial. Decisão completa: [ADR 0001](docs/adr/0001-banco-de-dados-postgresql.md).

## Autenticação e usuários de demonstração
| Perfil | E-mail | Senha |
|---|---|---|
| Administrador | `admin@oficina.local` | `admin-local-123` |
| Mecânico | `mecanico@oficina.local` | `admin-local-123` |
| Cliente (CPF `529.982.247-25`) | `cliente@oficina.local` | `admin-local-123` |

Criados por `php artisan db:seed` só fora de produção; a senha dos três vem de `ADMIN_SEED_PASSWORD` no `.env`.
O seeder também cadastra duas peças (`OLEO-5W30`, `FILTRO-OLEO`) e dois serviços (`TROCA-OLEO`, com peças padrão, e `ALINHAMENTO`)
para demonstrar o fluxo da OS sem cadastro manual, e uma OS do cliente demo (Gol placa `BRA2E19`, troca de óleo com
óleo e filtro) já com orçamento enviado, em **Aguardando aprovação**. Como o prazo de aprovação é de 48h, rode
`php artisan migrate:fresh --seed` de novo se ela já tiver sido cancelada por expiração.

```bash
curl -X POST http://localhost:8080/api/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@oficina.local","password":"admin-local-123"}'
# use o token retornado: Authorization: Bearer <token>
```
O cliente acompanha a OS logado (usuário com perfil Cliente, só as próprias OS) ou sem login, pelo número da OS + CPF/CNPJ em `GET /api/public/service-orders/{id}?document=...`.

## Estrutura de diretórios
```
├── app/                    # Bootstrap do Laravel (providers, exceptions handler)
├── src/                    # ⭐ Código de domínio (namespace Oficina\)
│   ├── Shared/             # Shared Kernel: Value Objects comuns
│   ├── ServiceOrder/       # Contexto: Ordem de Serviço
│   ├── Customer/           # Contexto: Clientes e Veículos
│   ├── Inventory/          # Contexto: Peças, insumos e estoque
│   ├── Catalog/            # Contexto: Serviços
│   └── Identity/           # Contexto: Autenticação
├── tests/{Unit,Integration,Feature}
├── docker/                 # Dockerfile (multi-stage), nginx, init do Postgres
├── k8s/                    # Manifestos Kubernetes (Deployment, Service, ConfigMap, Secret, HPA, CronJob, Job, Ingress)
├── docs/
│   ├── ddd/                # Event Storming, diagramas, linguagem ubíqua
│   ├── k8s/                # Arquitetura Kubernetes, guia de deploy, HPA e CI/CD
│   ├── security/           # Evidências de segurança, OWASP Top 10 e hardening K8s
│   └── adr/                # Architecture Decision Records (0001 PostgreSQL, 0002 Kubernetes)
└── .github/                # Pipeline CI/CD (build, testes, Trivy, GHCR e deploy K8s), Dependabot, templates
```

## Análise de vulnerabilidades
Executada em todo PR pelo job **Análise de vulnerabilidades** (Trivy + `composer audit`).
O relatório fica disponível como artefato `security-report` na execução do workflow.
Evidência da versão entregue: [`docs/security/`](docs/security/README.md).

## Links da entrega
- 📐 Documentação DDD (Miro): https://miro.com/app/board/uXjVHoBO75I=/?share_link_id=397912521593
- 🎥 Vídeo: https://www.youtube.com/watch?v=_P1rjuHCJGQ
- 🏷️ Versão avaliada: branch `main`, tag `v1.0.0-fase1` (o hash do commit está no PDF de entrega)

## Integrantes
| Nome | RM | Discord |
|---|---|---|
| Felipe Medina Tavares | RM378608 | `medinavlr` |
| Lucas Pereira da Cruz | RM377318 | `.xylucas` |
| Raniery Amaral Dutra | RM378896 | `ranierydutra` |
