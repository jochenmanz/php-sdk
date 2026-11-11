
export GITHUB_SHA=latest
export DAPR_VERSION=1.19.0

.PHONY: generate-grpc
generate-grpc:
	./generate-grpc.sh

.PHONY: integration-tests
integration-tests:
	docker compose -f .devcontainer/docker-compose.yml up -d --build
	sleep 10
	docker compose -f .devcontainer/docker-compose.yml exec -T -e DAPR_TEST_BASE_URL=http://localhost:80 app vendor/bin/phpunit -c tests/integration/phpunit.xml
	docker compose -f .devcontainer/docker-compose.yml down -v

.PHONY: integration-tests-all
integration-tests-all:
	docker compose -f .devcontainer/docker-compose.yml up -d --build
	sleep 10
	curl --silent --output /tmp/test-results.json --write-out "%{http_code}" http://localhost:9502/do_tests
	docker compose -f .devcontainer/docker-compose.yml down -v
	cat /tmp/test-results.json | jq .

.PHONY: stop
	docker compose -f .devcontainer/docker-compose.yml down -v

composer.lock: composer.json
	composer update

vendor/autoload.php: composer.lock
	composer install
	touch vendor/autoload.php
