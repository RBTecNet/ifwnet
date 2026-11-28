# IFW Fiscal API

Produto Laravel independente para NF-e modelo 55 e NFS-e Nacional. Sem frontend, sem dependência do Cronus em execução e sem acesso ao banco do ERP. O código fiscal extraído foi adaptado para cadastros e autenticação próprios.

Inclui emissão, consulta, reconciliação, XML, DANFE e DANFSe, cancelamento, substituição de NFS-e, carta de correção, inutilização, distribuição por NSU, manifestação do destinatário, tabelas fiscais, arquivos de eventos e processamento em lote.

- [Instalação, configurações e consumo de todos os endpoints](docs/API.md)
- [Contrato OpenAPI](docs/openapi.json)
- [Campos dos cadastros e suas regras de validação](docs/catalogos.json)
- [Rastreabilidade do código extraído](docs/extracao.json)

```bash
composer install
cp .env.example .env
php artisan key:generate
# Configure um banco exclusivo no .env antes da instalação.
php artisan fiscal:install
php artisan serve
```

A instalação imprime a chave de API uma única vez. `POST /api/v1/auth/token` recebe essa chave e retorna um Bearer token com validade configurável. Uma instalação já existente preserva a chave; `php artisan fiscal:install --rotate-key` gera outra e revoga os tokens anteriores.

```bash
php artisan test
vendor/bin/pint --test
composer check-platform-reqs --no-dev
```

A suíte usa certificado de teste gerado localmente e respostas fiscais simuladas. A emissão real depende de certificado, credenciamento e aceitação dos serviços fiscais. O motor extraído mantém os limites de cálculo descritos no manual.
