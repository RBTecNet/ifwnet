# Testes isolados com PHP 8.4.28

A imagem é destinada a testes locais. Ela inclui `pdo_mysql` para validar também migrations e consultas no MariaDB. Não substitui o PHP do host e não constitui uma imagem validada para produção. Verifique os avisos de segurança e atualize a base antes de usá-la em outro contexto.

Na raiz do projeto, construa a imagem:

```bash
docker build -f docker/php-test.Dockerfile -t ifwnet-php-test:8.4.28 .
```

## Stack HTTP local

`compose.local.yaml` sobe MariaDB, a API Laravel e um worker de fila. É um ambiente de desenvolvimento, não a configuração de produção: usa `artisan serve --no-reload`, credenciais fictícias e uma `APP_KEY` pública exclusiva de teste. O banco não publica porta no host; a API escuta somente em `127.0.0.1:18000`. O arquivo neutro `docker/local.env` impede que o container carregue o `.env` do host. Integrações fiscais não são chamadas pelos smoke tests. Se a sub-rede `10.216.0.0/24` estiver ocupada na máquina, defina `IFW_LOCAL_COMPOSE_SUBNET` para uma faixa RFC1918 livre.

```bash
docker compose -f compose.local.yaml up --build -d
docker compose -f compose.local.yaml ps
curl -fsS http://127.0.0.1:18000/up
curl -sS -o /dev/null -w '%{http_code}\n' -H 'Accept: application/json' http://127.0.0.1:18000/api/v1/nfses
docker compose -f compose.local.yaml logs --tail=50 api worker
```

O health endpoint deve responder com sucesso e a rota protegida deve retornar `401` sem token. `docker compose ... ps` deve mostrar `db` saudável, `api` saudável e `worker` em execução. A API aplica migrations automaticamente ao iniciar. Um token de projeto deve conseguir listar `/api/v1/nfses` com `200`; use os comandos de provisionamento na seção Autenticação de `docs/API.md`. Para parar e manter os dados locais, use `docker compose -f compose.local.yaml down`; para apagar também o banco, arquivos e caches do ambiente local, acrescente `-v`.

O código e `vendor/` são montados somente para leitura. Dados e cache graváveis ficam em volumes Docker separados. O ambiente não altera o `.env` do host e não deve ser adaptado para produção copiando as credenciais de teste.

Com as dependências já instaladas em `vendor/`, execute a suíte em uma cópia temporária sem `.env`, sem rede e com o projeto montado somente para leitura:

```bash
docker run --rm --network none --user "$(id -u):$(id -g)" \
  --mount "type=bind,source=$(pwd),target=/src,readonly" \
  --tmpfs "/work:uid=$(id -u),gid=$(id -g),exec" -w /work \
  -e APP_ENV=testing -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: \
  -e DB_URL= -e CACHE_STORE=array -e QUEUE_CONNECTION=sync \
  -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
  ifwnet-php-test:8.4.28 sh -c '
    tar -C /src --exclude=./.env --exclude=./.env.* --exclude=./.git --exclude=./storage -cf - . | tar -xf - &&
    mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs &&
    php vendor/bin/phpunit --do-not-cache-result && test ! -e .env
  '
```

A chave acima é pública e serve exclusivamente aos testes temporários. A suíte utiliza respostas fiscais simuladas. Os testes entre processos, a homologação fiscal e a instalação de dependências em uma cópia limpa são verificações distintas. Não use dados ou certificados reais nessa cópia.

Para validar no MariaDB, suba uma instância descartável em porta local e execute a cópia de teste com `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` e `DB_PASSWORD` apontados para ela. A imagem de PHP inclui `pdo_mysql`; a suíte pode levar alguns segundos a mais que no SQLite. Remova o contêiner ao terminar. A evidência atual usa MariaDB 10.11.18 e credenciais exclusivas de teste.
