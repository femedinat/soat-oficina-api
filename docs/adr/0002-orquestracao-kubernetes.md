# ADR 0002 — Orquestração com Kubernetes, Escalabilidade (HPA) e CI/CD

**Status:** Aceito

## Contexto
Na Fase 2, com o crescimento do volume de ordens de serviço em horários de pico e a expansão para novas unidades da oficina, a aplicação precisa evoluir de uma execução em instância única (`docker-compose`) para uma infraestrutura resiliente, com alta disponibilidade, escalabilidade horizontal automática e entrega contínua automatizada.

## Decisão
Orquestrar a aplicação em **Kubernetes** (manifestos declarativos em [`k8s/`](../../k8s)) utilizando arquitetura **stateless nos Pods**, padrão **Sidecar** (PHP-FPM + Nginx), **Horizontal Pod Autoscaler (`autoscaling/v2`)** baseado em CPU e memória, **CronJob** nativo para rotinas agendadas e pipeline **CI/CD no GitHub Actions** publicando imagens imutáveis no **GitHub Container Registry (GHCR)**.

## Justificativa
- **Pods 100% Stateless para escalabilidade horizontal**:
  - Autenticação via **JWT** (`SESSION_DRIVER=array`), sem afinidade de sessão (*sticky sessions*).
  - `CACHE_STORE=database` centralizado no PostgreSQL garante que *rate limiting* (`throttle`) e bloqueios de concorrência (`withoutOverlapping`) funcionem de forma consistente entre todas as réplicas.
  - `LOG_CHANNEL=stderr` direciona os logs estruturados de todos os Pods para a saída padrão coletada pelo runtime do Kubernetes (`kubectl logs`).
- **Padrão Sidecar com imagem única da aplicação**:
  - O `Deployment` [`oficina-api`](../../k8s/deployment.yaml) combina o container `app` (stage `prod` de [`docker/php/Dockerfile`](../../docker/php/Dockerfile), `php-fpm` na porta `9000`) com um container sidecar `nginx:1.27-alpine` na porta não-privilegiada `8080` (`fastcgi_pass 127.0.0.1:9000`).
  - Um `initContainer` copia `/var/www/html/public` da própria imagem da aplicação para um volume `emptyDir` compartilhado em modo somente-leitura com o Nginx, eliminando a necessidade de construir e versionar uma segunda imagem Docker apenas para arquivos estáticos/`index.php`.
- **Alta disponibilidade e HPA (`autoscaling/v2`)**:
  - `RollingUpdate` com `maxUnavailable: 0` e `minReplicas: 2` evita indisponibilidade durante deploys.
  - Probes (`readinessProbe` e `livenessProbe`) consomem o endpoint nativo `/up` do Laravel.
  - O [`HorizontalPodAutoscaler`](../../k8s/hpa.yaml) monitora **CPU (70%)** e **Memória (80%)**, escalando automaticamente de `2` até `6` réplicas em picos de demanda e reduzindo gradualmente (`stabilizationWindowSeconds: 120`) após o pico.
- **Separação de responsabilidades operacionais (`Job` e `CronJob`)**:
  - Migrations rodam de forma isolada antes/durante o rollout via [`Job` (`oficina-migrate`)](../../k8s/job-migrate.yaml), evitando condição de corrida na inicialização de múltiplos Pods.
  - A política de negócio de expiração de orçamentos em 48h (`service-orders:expire-approvals`) roda via [`CronJob` (`oficina-scheduler`)](../../k8s/cronjob-scheduler.yaml) a cada 15 minutos com `concurrencyPolicy: Forbid`, substituindo um container ocioso em tempo integral.
- **Hardening de segurança (DevSecOps)**:
  - Todos os workloads rodam com `runAsNonRoot: true`, `readOnlyRootFilesystem: true`, `allowPrivilegeEscalation: false`, `capabilities.drop: ["ALL"]`, `automountServiceAccountToken: false` e `seccompProfile: RuntimeDefault`.
  - Configurações públicas residem em [`ConfigMap`](../../k8s/configmap.yaml), enquanto chaves criptográficas (`APP_KEY`, `JWT_SECRET`), senha do banco (`DB_PASSWORD`) e tokens de serviços externos de e-mail (`MAIL_*`, `RESEND_API_KEY`, `POSTMARK_API_KEY`) ficam isolados em `Secret`.
- **Entrega Contínua (CI/CD) com validação ponta a ponta**:
  - O workflow [`ci.yml`](../../.github/workflows/ci.yml) constrói o stage `prod`, escaneia a imagem com Trivy, publica no GHCR com `GITHUB_TOKEN` de menor privilégio e aplica os manifestos no cluster remoto (`KUBE_CONFIG`) ou valida o deploy completo em cluster efêmero (`kind`) com *smoke test* HTTP em `/up`.

## Alternativas descartadas
- **Nginx e PHP-FPM em Deployments separados**: exigiria manter uma segunda imagem Docker sincronizada a cada build ou volume `ReadWriteMany` (NFS/EFS) apenas para o `index.php`, além de escalar PHP e Nginx de forma desacoplada sem ganho prático para uma API JSON.
- **Executar `php artisan migrate` no entrypoint de cada Pod da API**: sob escalabilidade horizontal (HPA), múltiplos Pods iniciando simultaneamente disputariam o lock de migração e atrasariam o `readinessProbe`.
- **Container dedicado rodando `php artisan schedule:work` 24/7**: consome memória continuamente no cluster para uma tarefa que executa apenas a cada 15 minutos; o `CronJob` do Kubernetes libera os recursos imediatamente após cada execução.
