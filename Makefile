.DEFAULT_GOAL := help
DC        := docker compose
APP       := $(DC) exec app
K8S_IMAGE ?= ghcr.io/femedinat/soat-oficina-api:1.0.0

help: ## Lista os comandos
	@grep -E '^[a-zA-Z0-9_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-16s\033[0m %s\n", $$1, $$2}'

setup: ## 1ª execução após o clone: sobe tudo, instala deps, gera chaves e migra
	@test -f .env || cp .env.example .env
	$(DC) up -d --build
	$(APP) composer install --no-interaction
	$(APP) php artisan key:generate
	$(APP) php artisan jwt:secret --force || true
	$(APP) php artisan migrate --seed
	@echo "\n✅ API em http://localhost:$${APP_PORT:-8080} | Docs: http://localhost:$${APP_PORT:-8080}/docs/api"

up: ## Sobe os containers
	$(DC) up -d

down: ## Derruba os containers
	$(DC) down

sh: ## Shell dentro do container da aplicação
	$(APP) sh

migrate: ## Roda migrations
	$(APP) php artisan migrate

fresh: ## Recria o banco do zero com seeds
	$(APP) php artisan migrate:fresh --seed

test: ## Testes (unitários + integração)
	$(APP) php artisan test

coverage: ## Testes com gate de cobertura mínima de 80%
	$(APP) php artisan test --coverage --min=80

lint: ## Verifica code style (Pint)
	$(APP) ./vendor/bin/pint --test

fix: ## Corrige code style
	$(APP) ./vendor/bin/pint

stan: ## Análise estática (Larastan)
	$(APP) ./vendor/bin/phpstan analyse --memory-limit=1G

audit: ## Vulnerabilidades conhecidas nas dependências
	$(APP) composer audit

check: lint stan coverage audit ## Tudo que o CI roda (use antes de abrir PR)

k8s-build: ## Build da imagem Docker de produção para o Kubernetes local
	docker build --target prod -f docker/php/Dockerfile -t $(K8S_IMAGE) .

k8s-up: ## Faz deploy completo no cluster Kubernetes local (banco, migrations, API e HPA)
	kubectl apply -f k8s/namespace.yaml
	kubectl apply -f k8s/configmap.yaml
	@if [ -f k8s/secret.yaml ]; then \
		kubectl apply -f k8s/secret.yaml; \
	elif ! kubectl get secret oficina-secret -n oficina >/dev/null 2>&1; then \
		kubectl create secret generic oficina-secret -n oficina \
			--from-literal=APP_KEY="base64:$$(openssl rand -base64 32)" \
			--from-literal=JWT_SECRET="$$(openssl rand -hex 32)" \
			--from-literal=DB_USERNAME="oficina" \
			--from-literal=DB_PASSWORD="oficina-local-k8s" \
			--from-literal=MAIL_USERNAME="" \
			--from-literal=MAIL_PASSWORD="" \
			--from-literal=RESEND_API_KEY="" \
			--from-literal=POSTMARK_API_KEY=""; \
	fi
	kubectl apply -f k8s/postgres.yaml
	kubectl rollout status statefulset/oficina-postgres -n oficina --timeout=120s
	kubectl delete job oficina-migrate -n oficina --ignore-not-found=true
	kubectl apply -f k8s/job-migrate.yaml
	kubectl wait --for=condition=complete job/oficina-migrate -n oficina --timeout=120s
	kubectl apply -f k8s/deployment.yaml -f k8s/service.yaml -f k8s/hpa.yaml -f k8s/cronjob-scheduler.yaml -f k8s/ingress.yaml
	kubectl rollout status deployment/oficina-api -n oficina --timeout=180s
	@echo "\n✅ Deploy concluído! Exponha localmente com: kubectl port-forward svc/oficina-api 8080:80 -n oficina"

k8s-status: ## Exibe o status dos recursos e do HPA no namespace oficina
	kubectl get pods,svc,hpa,cronjob,pvc -n oficina

k8s-hpa-test: ## Gera carga HTTP temporária para demonstrar o HPA escalando os Pods
	kubectl run oficina-load-generator -n oficina --rm -i --tty --restart=Never --image=busybox:1.37 -- \
		sh -c "echo 'Gerando carga em http://oficina-api/up (Ctrl+C para encerrar)...'; for i in 1 2 3 4; do while true; do wget -q -O- http://oficina-api/up >/dev/null; done & done; wait"

k8s-down: ## Remove o namespace oficina e todos os recursos do cluster
	kubectl delete namespace oficina --ignore-not-found=true

.PHONY: help setup up down sh migrate fresh test coverage lint fix stan audit check k8s-build k8s-up k8s-status k8s-hpa-test k8s-down
