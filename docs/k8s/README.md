# Orquestração com Kubernetes e Pipeline CI/CD

Documentação técnica da infraestrutura de containers, orquestração Kubernetes ([`k8s/`](../../k8s)) e entrega contínua ([`.github/workflows/ci.yml`](../../.github/workflows/ci.yml)) da **Oficina API — Fase 2**.

> Decisões arquiteturais detalhadas em **[ADR 0002 — Orquestração com Kubernetes, Escalabilidade (HPA) e CI/CD](../adr/0002-orquestracao-kubernetes.md)**.

---

## 1. Arquitetura no Cluster Kubernetes

Todos os recursos são isolados no namespace `oficina`. Os Pods da API são **100% stateless** (JWT + `SESSION_DRIVER=array` + `CACHE_STORE=database` + `LOG_CHANNEL=stderr`), permitindo escalonamento horizontal imediato via HPA.

```mermaid
flowchart TB
    Client["Cliente / Front-end / Postman"] --> Ingress["Ingress (oficina.local)"]
    Ingress --> Service["Service ClusterIP (oficina-api:80)"]

    subgraph NS["Namespace: oficina"]
        Service --> Pod1["Pod oficina-api (Nginx :8080 + PHP-FPM :9000)"]
        Service --> Pod2["Pod oficina-api (Nginx :8080 + PHP-FPM :9000)"]
        Service -.-> PodN["Pod oficina-api (Réplicas 3..6 sob pico)"]

        HPA["HPA autoscaling/v2 (CPU 70% | Memória 80%)"] -. "Escala 2..6 Pods" .-> Pod1

        CronJob["CronJob oficina-scheduler (*/15 * * * *)"]
        JobMigrate["Job oficina-migrate (php artisan migrate --force)"]

        CM["ConfigMap (oficina-config + oficina-nginx-config)"]
        SEC["Secret (oficina-secret: JWT, DB, Tokens E-mail)"]

        DBSvc["Service (oficina-postgres:5432)"]
        DB["StatefulSet (PostgreSQL 17)"]
        PVC["PersistentVolumeClaim (2Gi)"]

        DBSvc --> DB --> PVC
    end

    ExtMail["Serviço Externo de E-mail (SMTP / Resend / Postmark)"]

    Pod1 --> DBSvc
    Pod2 --> DBSvc
    CronJob --> DBSvc
    JobMigrate --> DBSvc

    Pod1 -.-> CM
    Pod1 -.-> SEC
    CronJob -.-> CM
    CronJob -.-> SEC
    JobMigrate -.-> CM
    JobMigrate -.-> SEC

    Pod1 --> ExtMail
    CronJob --> ExtMail
```

---

## 2. Manifestos em `k8s/`

| Arquivo | Recurso (`kind`) | Responsabilidade |
|---|---|---|
| [`k8s/namespace.yaml`](../../k8s/namespace.yaml) | `Namespace` | Cria o namespace isolado `oficina`. |
| [`k8s/configmap.yaml`](../../k8s/configmap.yaml) | `ConfigMap` | `oficina-config` (variáveis não sensíveis do Laravel) e `oficina-nginx-config` (`nginx.conf` não-privilegiado na porta `8080` com `fastcgi_pass 127.0.0.1:9000`). |
| [`k8s/secret.example.yaml`](../../k8s/secret.example.yaml) | `Secret` (modelo) | Template seguro para `oficina-secret` (`APP_KEY`, `JWT_SECRET`, `DB_USERNAME`, `DB_PASSWORD` e tokens de serviços externos de e-mail). |
| [`k8s/postgres.yaml`](../../k8s/postgres.yaml) | `PersistentVolumeClaim`, `StatefulSet`, `Service` | Banco PostgreSQL 17 com persistência em disco (`2Gi`), probes `pg_isready` e execução não-root (`UID 70`). |
| [`k8s/job-migrate.yaml`](../../k8s/job-migrate.yaml) | `Job` | Executa `php artisan migrate --force --no-interaction` de forma atômica no deploy. |
| [`k8s/deployment.yaml`](../../k8s/deployment.yaml) | `Deployment` | API com `RollingUpdate` (`maxUnavailable: 0`), `initContainer` de assets, `app` (`php-fpm` não-root `UID 82`) + sidecar `nginx` (`UID 101`), probes em `/up` e limites de CPU/memória. |
| [`k8s/service.yaml`](../../k8s/service.yaml) | `Service` | Expõe os Pods da API internamente na porta `80` (`targetPort: 8080`). |
| [`k8s/hpa.yaml`](../../k8s/hpa.yaml) | `HorizontalPodAutoscaler` | Escala `oficina-api` entre `2` e `6` réplicas quando CPU atinge `70%` ou Memória atinge `80%`. |
| [`k8s/cronjob-scheduler.yaml`](../../k8s/cronjob-scheduler.yaml) | `CronJob` | Executa `php artisan service-orders:expire-approvals` a cada 15 minutos (`concurrencyPolicy: Forbid`). |
| [`k8s/ingress.yaml`](../../k8s/ingress.yaml) | `Ingress` | Roteamento HTTP externo (`ingressClassName: nginx`, host `oficina.local`) para o `Service` `oficina-api`. |
| [`k8s/kustomization.yaml`](../../k8s/kustomization.yaml) | `Kustomization` | Índice declarativo para validação offline (`kubectl kustomize k8s`) e aplicação agregada (`kubectl apply -k k8s/`). |

---

## 3. ConfigMaps e Secrets

### Variáveis no `ConfigMap` (`oficina-config`)
- **Aplicação e Logs**: `APP_NAME`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, `APP_TIMEZONE=America/Sao_Paulo`, `LOG_CHANNEL=stderr`, `LOG_LEVEL=info`.
- **Banco e Estado**: `DB_CONNECTION=pgsql`, `DB_HOST=oficina-postgres`, `DB_PORT=5432`, `DB_DATABASE=oficina`, `SESSION_DRIVER=array`, `CACHE_STORE=database`, `QUEUE_CONNECTION=sync`.
- **JWT e E-mail (públicos)**: `JWT_TTL=60`, `JWT_REFRESH_TTL=20160`, `JWT_ALGO=HS256`, `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`.
- **Filesystem Somente-Leitura**: `VIEW_COMPILED_PATH=/tmp`, `APP_SERVICES_CACHE=/tmp/services.php`.

### Chaves Sensíveis no `Secret` (`oficina-secret`)
> `k8s/secret.yaml` está protegido no [`.gitignore`](../../.gitignore) para impedir vazamento de credenciais.

| Chave | Finalidade |
|---|---|
| `APP_KEY` | Chave de criptografia simétrica do Laravel (`base64:...`). |
| `JWT_SECRET` | Segredo de assinatura dos tokens JWT (`HS256`). |
| `DB_USERNAME` / `DB_PASSWORD` | Credenciais de autenticação no PostgreSQL. |
| `MAIL_USERNAME` / `MAIL_PASSWORD` | Credenciais SMTP para envio de notificações de status da OS. |
| `RESEND_API_KEY` / `POSTMARK_API_KEY` | Tokens de API de provedores externos de e-mail transacional. |

---

## 4. Deploy Local no Kubernetes (Passo a Passo)

Pré-requisitos:
- Cluster Kubernetes local ativo (**Docker Desktop Kubernetes**, **Minikube** ou **Kind**)
- `kubectl` instalado
- `metrics-server` ativo no cluster (necessário para o HPA coletar CPU/memória — veja a seção 5 abaixo)

### Opção A — Linux, macOS ou Windows (WSL2) com `make`
```bash
# 1. Construir a imagem de produção (--target prod)
make k8s-build

# (Se estiver usando Kind ou Minikube, carregue a imagem local no cluster)
# kind load docker-image ghcr.io/femedinat/soat-oficina-api:1.0.0
# minikube image load ghcr.io/femedinat/soat-oficina-api:1.0.0

# 2. Subir Namespace, ConfigMap, Secret, PostgreSQL, Migrations, API, HPA e CronJob
make k8s-up

# 3. Verificar status dos Pods, Services e HPA
make k8s-status

# 4. Expor a API localmente em http://localhost:8080
kubectl port-forward svc/oficina-api 8080:80 -n oficina
```

### Opção B — Windows (PowerShell) puro com `kubectl`
```powershell
# 1. Construir a imagem Docker de produção
docker build --target prod -f docker/php/Dockerfile -t ghcr.io/femedinat/soat-oficina-api:1.0.0 .

# (Opcional — apenas se usar Kind ou Minikube em vez do Kubernetes do Docker Desktop)
# kind load docker-image ghcr.io/femedinat/soat-oficina-api:1.0.0
# minikube image load ghcr.io/femedinat/soat-oficina-api:1.0.0

# 2. Criar Namespace e ConfigMaps
kubectl apply -f k8s/namespace.yaml
kubectl apply -f k8s/configmap.yaml

# 3. Criar o Secret (substitua as chaves/senhas conforme desejar)
$appKey = "base64:" + [Convert]::ToBase64String((1..32 | ForEach-Object { Get-Random -Maximum 256 }))
$jwtSecret = -join ((1..64) | ForEach-Object { "{0:x}" -f (Get-Random -Maximum 16) })

kubectl create secret generic oficina-secret -n oficina `
  --from-literal=APP_KEY="$appKey" `
  --from-literal=JWT_SECRET="$jwtSecret" `
  --from-literal=DB_USERNAME="oficina" `
  --from-literal=DB_PASSWORD="oficina-local-k8s" `
  --from-literal=MAIL_USERNAME="" `
  --from-literal=MAIL_PASSWORD="" `
  --from-literal=RESEND_API_KEY="" `
  --from-literal=POSTMARK_API_KEY="" `
  --dry-run=client -o yaml | kubectl apply -f -

# 4. Subir o PostgreSQL e aguardar ficar pronto
kubectl apply -f k8s/postgres.yaml
kubectl rollout status statefulset/oficina-postgres -n oficina --timeout=120s

# 5. Executar o Job de Migrations
kubectl delete job oficina-migrate -n oficina --ignore-not-found=true
kubectl apply -f k8s/job-migrate.yaml
kubectl wait --for=condition=complete job/oficina-migrate -n oficina --timeout=120s

# 6. Aplicar Deployment, Service, HPA, CronJob e Ingress
kubectl apply -f k8s/deployment.yaml -f k8s/service.yaml -f k8s/hpa.yaml -f k8s/cronjob-scheduler.yaml -f k8s/ingress.yaml
kubectl rollout status deployment/oficina-api -n oficina --timeout=180s

# 7. Expor a API em http://localhost:8080
kubectl port-forward svc/oficina-api 8080:80 -n oficina
```

Com o `port-forward` ativo:
- **Healthcheck**: http://localhost:8080/up
- **Swagger UI (OpenAPI 3.1)**: http://localhost:8080/docs/api

> **Popular dados de demonstração (opcional, apenas ambiente de testes local):**
> Caso queira criar os usuários e itens de demonstração do `DatabaseSeeder` (que por segurança ignora `APP_ENV=production`), crie um usuário administrador via `tinker` ou rode o seeder explicitamente em ambiente de homologação.

---

## 5. Escalabilidade Automática (HPA) e Simulação de Carga

### Habilitando o `metrics-server` no cluster local
Se `kubectl get hpa -n oficina` exibir `<unknown>/70%`, o cluster local ainda não possui o `metrics-server` instalado:

- **Minikube**:
  ```bash
  minikube addons enable metrics-server
  ```
- **Docker Desktop / Kind**:
  ```bash
  kubectl apply -f https://github.com/kubernetes-sigs/metrics-server/releases/latest/download/components.yaml
  kubectl patch deployment metrics-server -n kube-system --type='json' \
    -p='[{"op":"add","path":"/spec/template/spec/containers/0/args/-","value":"--kubelet-insecure-tls"}]'
  ```

### Testando o HPA ao vivo (roteiro para o vídeo demonstrativo)
1. Em um **primeiro terminal**, acompanhe o HPA e os Pods em tempo real:
   ```bash
   kubectl get hpa oficina-api-hpa -n oficina -w
   ```
2. Em um **segundo terminal**, dispare o gerador de carga HTTP interno no cluster:
   ```bash
   # Com make:
   make k8s-hpa-test

   # Ou via PowerShell / kubectl direto:
   kubectl run oficina-load-generator -n oficina --rm -i --tty --restart=Never --image=busybox:1.37 -- sh -c "for i in 1 2 3 4; do while true; do wget -q -O- http://oficina-api/up >/dev/null; done & done; wait"
   ```
3. Observe no primeiro terminal a utilização de CPU ultrapassar `70%` e o campo `REPLICAS` escalar automaticamente de `2` até `6` Pods (`kubectl get pods -n oficina`).
4. Pressione `Ctrl+C` no gerador de carga: após a janela de estabilização (`120s`), o HPA reduzirá gradualmente as réplicas de volta para `2`.

---

## 6. Pipeline CI/CD (GitHub Actions)

O workflow [`.github/workflows/ci.yml`](../../.github/workflows/ci.yml) executa 5 estágios automatizados:

```mermaid
flowchart LR
    Q["1. quality (Pint + Larastan + composer audit)"] --> D["4. docker (Build prod + Trivy Image + Validação K8s + Push GHCR)"]
    T["2. tests (PHPUnit + PostgreSQL 17 + Cobertura >= 80%)"] --> D
    S["3. security (Trivy FS: vuln, secret, misconfig)"] --> D
    D --> CD["5. deploy (Namespace + Secret + Banco/Migrations + Manifestos K8s + Smoke Test /up)"]
```

### Secrets e Variáveis do GitHub Actions para o CD

| Nome | Tipo | Obrigatório? | Descrição |
|---|---|---|---|
| `GITHUB_TOKEN` | Automático | Sim (nativo) | Usado para publicar e baixar a imagem `ghcr.io/<owner>/soat-oficina-api:<sha>`. |
| `KUBE_CONFIG` | Secret | Opcional* | Conteúdo do `kubeconfig` do cluster remoto codificado em Base64 (`base64 -w0 ~/.kube/config`). *Se ausente, o job `deploy` sobe automaticamente um cluster `kind` efêmero e valida todo o deploy E2E.* |
| `APP_KEY` | Secret | Em cluster remoto | Chave `base64:...` da aplicação Laravel. |
| `JWT_SECRET` | Secret | Em cluster remoto | Segredo de assinatura JWT. |
| `DB_USERNAME` | Secret | Opcional | Usuário do PostgreSQL (padrão `oficina`). |
| `DB_PASSWORD` | Secret | Em cluster remoto | Senha do PostgreSQL. |
| `MAIL_USERNAME` / `MAIL_PASSWORD` | Secret | Opcional | Credenciais SMTP para envio de e-mails. |
| `RESEND_API_KEY` / `POSTMARK_API_KEY` | Secret | Opcional | Tokens de serviços externos de e-mail. |
| `USE_EXTERNAL_DB` | Variable (`vars`) | Opcional | Defina como `"true"` quando utilizar banco gerenciado externo (ex.: RDS/Cloud SQL via Terraform) para pular a aplicação do `k8s/postgres.yaml` e rodar apenas o `job-migrate.yaml`. |
