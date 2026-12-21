# IFW Fiscal API

API REST em Laravel para integrar vendas e serviços de um ERP ou PDV à SEFAZ e à NFS-e Nacional. A aplicação mantém banco, certificados, numeração e arquivos próprios. O envio de mensagens e documentos pelo WhatsApp é opcional e usa uma instância do WuzAPI.

[Início rápido](#inicio) · [Arquitetura](#arquitetura) · [Contrato HTTP](#http) · [Cadastros e certificado](#cadastros) · [NF-e e NFC-e](#vendas) · [Conversão](#conversao) · [NFS-e](#servicos) · [Encargos](#encargos) · [IBS e CBS](#tributos) · [WhatsApp](#whatsapp) · [NSU](#nsu) · [Lotes](#lotes) · [Recuperação](#recuperacao) · [Operação](#operacao) · [Desenvolvimento](#desenvolvimento)

| Necessidade | Ponto de partida | Resultado da preparação |
| --- | --- | --- |
| Venda com NF-e modelo 55 | `POST /nfes` | Rascunho sem número |
| Venda presencial com NFC-e modelo 65 | `POST /nfces` | Rascunho com sequência própria |
| Cliente pediu NF-e para uma venda de balcão | `POST /nfces/{nfce}/converter-em-nfe` | Rascunho de modelo 55 vinculado à origem |
| Serviço com DPS 1.01 | `POST /nfses/1.01` | DPS numerada, assinada e validada |
| Serviço com DPS 1.02, NT 009 | `POST /nfses/1.02` | DPS numerada, assinada e validada |
| Consultar apuração de IBS e CBS | [Configuração e exemplos](docs/tributos.md) | Saldos informativos por empresa, tributo e competência |
| Entrega ao cliente | [WhatsApp via WuzAPI](#whatsapp) | Identificador da mensagem aceita pelo provedor |

**Preparação e transmissão são etapas distintas.** A resposta `201` identifica o documento local. Antes de concluir a venda, confira o estado fiscal retornado pela transmissão ou pela consulta. Uma resposta HTTP bem-sucedida pode conter uma rejeição fiscal.

**Referências do repositório** · [Contrato OpenAPI 3.1](docs/openapi.json) · [Manual de integração](docs/API.md) · [Rotas exportadas](docs/routes.json) · [Validações por catálogo](docs/catalogos.json) · [DANFSe de exemplo](output/pdf/danfse-nt008-exemplo.pdf)

<a id="inicio"></a>
## 1. Início rápido

### Pré-requisitos

- PHP 8.5 no ambiente de referência, Composer 2 e extensões compatíveis com o [arquivo de versões](composer.lock). Verifique o PHP da CLI e o do servidor web.
- PHP com PDO e o driver do banco escolhido, SOAP, cURL, OpenSSL, DOM, SimpleXML, BCMath, GD, ZIP, Fileinfo e iconv. O executável `openssl` também atende à conversão de alguns certificados legados.
- SQLite para desenvolvimento ou um banco MySQL/MariaDB exclusivo da instalação. O processo PHP precisa escrever em `storage/` e `bootstrap/cache/`.
- Bash, `curl` e `jq` para executar os exemplos de terminal. A API dispensa compilação de frontend.

### Instalação nova

Na raiz de uma cópia nova, execute os comandos abaixo. Em uma instalação existente, siga [Atualização e operação](#operacao) para preservar a chave de criptografia.

```bash
composer install
composer check-platform-reqs --no-dev
cp -n .env.example .env
php artisan key:generate --no-interaction
```

Revise o `.env` antes de iniciar a instalação. Com `DB_CONNECTION=sqlite`, o instalador cria o arquivo `database/database.sqlite` quando necessário. Para MySQL/MariaDB, crie o banco vazio, selecione `DB_CONNECTION=mysql` e preencha `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` e `DB_PASSWORD`.

```bash
php artisan fiscal:install --no-interaction
php artisan migrate:status --no-interaction
php artisan serve --host=127.0.0.1 --port=8000 --no-interaction
```

O instalador executa as migrações e exibe a chave `ifw_…` uma vez. Guarde-a em um gerenciador de segredos. O banco mantém o hash dessa chave. Se o comando precisou criar o `.env` ou gerar a `APP_KEY`, revise o ambiente e execute o instalador de novo.

Em outro terminal, confira a aplicação e obtenha um token. A leitura silenciosa evita gravar a chave no histórico do Bash.

```bash
BASE_URL=http://localhost:8000
API="$BASE_URL/api/v1"
curl -fsS "$BASE_URL/up" -o /dev/null && echo 'Aplicação disponível'
read -rs -p 'Chave da instalação: ' IFW_KEY
echo
TOKEN=$(printf '%s' "$IFW_KEY" | jq -Rs '{api_key: .}' |
  curl -fsS "$API/auth/token" -H 'Accept: application/json' \
    -H 'Content-Type: application/json' --data-binary @- |
  jq -er '.access_token')
unset IFW_KEY
curl -fsS "$API/catalogos/empresas" -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' | jq '.data'
```

Um array vazio é esperado em uma instalação nova. `GET /up` verifica a aplicação. A disponibilidade dos serviços fiscais e do WhatsApp deve ser verificada separadamente.

### Funções para os exemplos

Mantenha `API` e `TOKEN` no mesmo terminal. As funções mostram o corpo de erro mesmo quando o servidor responde com HTTP 4xx ou 5xx. Use um `curl` com suporte a `--fail-with-body`.

```bash
ifw_consultar() {
  curl --fail-with-body -sS "$API/$1" \
    -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
}

ifw_gravar() {
  curl --fail-with-body -sS -X "$1" "$API/$2" \
    -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
    -H 'Content-Type: application/json' -H "Idempotency-Key: $3" \
    --data-binary "$4"
}

ifw_baixar() {
  curl -fsS "$API/$1" -H "Authorization: Bearer $TOKEN" -o "$2"
}
```

Os exemplos usam dados fictícios. Troque IDs, valores, códigos e destinatários pelos dados da sua operação. Cada chave de idempotência ilustrativa representa uma única intenção. Os comandos de transmissão, cancelamento e WhatsApp acionam serviços externos se as credenciais estiverem configuradas.

<a id="arquitetura"></a>
## 2. Arquitetura e persistência

```mermaid
flowchart LR
    ERP["ERP ou PDV"] --> API["API /api/v1"]
    API --> Auth["Sanctum e limites"]
    Auth --> Leitura["Consultas locais"]
    Auth --> Escrita["Idempotência e trava"]
    Escrita --> Venda["NF-e e NFC-e"]
    Escrita --> Servico["DPS e NFS-e"]
    Escrita --> Fila["Lotes e PDFs"]
    Escrita --> Whats["WhatsApp"]
    Venda --> SEFAZ["SEFAZ via NFePHP"]
    Servico --> Nacional["SEFIN e ADN"]
    Whats --> Wuz["WuzAPI"]
    Venda --> Dados["Banco e disco privado"]
    Servico --> Dados
    Fila --> Dados
    Leitura --> Dados
```

| Componente | Responsabilidade |
| --- | --- |
| [Rotas](routes/api.php) e [controladores](app/Http/Controllers) | Autenticação, validação de entrada, serialização e downloads |
| [FiscalOperation](app/Http/Middleware/FiscalOperation.php) | Trava por instalação, chave de idempotência e registro da resposta |
| [NotaFiscal](app/NotaFiscal) | Venda, cálculo de ICMS, XML 4.00, assinatura, eventos e distribuição. O [gateway](app/NotaFiscal/Gateways/SpedNfeGateway.php) usa `nfephp-org/sped-nfe` e a impressão usa `sped-da`. |
| [SequenciaNfeService](app/Services/Fiscal/SequenciaNfeService.php) | Reserva transacional por empresa, ambiente, modelo e série |
| [NotaNacional](app/NotaNacional) | DPS, assinatura XMLDSig, [validação XSD](resources/nfse), integração nacional, eventos, distribuição e DANFSe |
| [WhatsAppController](app/Http/Controllers/WhatsAppController.php) e [WuzApiClient](app/Services/WuzApiClient.php) | Pareamento, mensagens e anexos gerados a partir das notas locais |
| [Jobs](app/Jobs) e [comandos](app/Console/Commands) | Lotes, geração de PDF, instalação, importação de municípios, NSU e recuperação administrativa |

O cadastro da empresa corresponde a `cedentes`. `fiscals` guarda os dados fiscais e a senha criptografada do A1. `nfe_configuracoes` define o ambiente, o CRT e a série de vendas. Os modelos 55 e 65 compartilham `nfes`, itens, pagamentos e eventos. A NFS-e usa `nfses` e sua própria sequência de DPS.

O disco `local` guarda certificados, XML de vendas, arquivos de eventos, PDFs em cache e ZIPs. A NFS-e guarda os XMLs no banco. A caixa de entrada `dfe_inbox` preserva o conteúdo recebido criptografado. Planeje a restauração conjunta do banco, do disco privado e da `APP_KEY`. Mais de uma instância ou worker precisa enxergar os mesmos arquivos, banco e cache de travas.

<a id="http"></a>
## 3. Contrato HTTP e autenticação

Todos os caminhos a seguir usam o prefixo `/api/v1`. Use JSON UTF-8 e `Accept: application/json`. O upload de certificado usa `multipart/form-data`. Preserve zeros à esquerda em documentos, CEP, NCM, NBS, CST e códigos de pagamento. Datas simples seguem `YYYY-MM-DD`. Valores monetários podem voltar como strings decimais.

| Método e caminho | Comportamento |
| --- | --- |
| `POST /auth/token` | Recebe `{"api_key":"ifw_…"}` e devolve `token_type`, `access_token` e `expires_at`. Limitado a 5 tentativas por minuto por IP. |
| `DELETE /auth/token` | Revoga o token apresentado. Para obter outro, autentique-se novamente. |
| `GET /operacoes` | Lista operações da instalação com `scope`, `key`, `state`, status HTTP e horários. Aceita `page`. |

Use `Authorization: Bearer <access_token>` em todas as rotas funcionais depois do login. A chave de instalação dá acesso a todas as empresas e à sessão WhatsApp da instalação. Se clientes diferentes precisarem de isolamento, separe banco, arquivos, chaves e instâncias.

Respostas de criação geralmente incluem `data.id`. Listas paginadas trazem `data`, `current_page` e `last_page`. A consulta de um cadastro por ID devolve o próprio objeto. PDF, XML e ZIP são enviados como conteúdo binário ou texto XML, conforme o endpoint.

### Idempotência e respostas ambíguas

Em todo `POST` ou `PUT` de negócio, inclusive consultas fiscais via POST, envie `Idempotency-Key` com 8 a 100 caracteres entre letras, números, ponto, sublinhado, dois-pontos e hífen. O login é a exceção. O escopo inclui usuário da instalação, método e caminho.

| Situação | Como agir |
| --- | --- |
| Falha de rede sem resposta | Consulte o documento e `GET /operacoes`. Use a mesma chave, rota e corpo ao repetir a mesma intenção. Preserve inclusive a ordem dos campos. |
| Resposta concluída já registrada | A API reproduz a resposta com `Idempotency-Replayed: true`. Isso também pode ocorrer com erros 4xx. |
| Mesma chave e corpo diferente | HTTP 409. Corrija a requisição e use uma chave distinta para uma nova operação. |
| Outra gravação em andamento | HTTP 409. Espere a liberação da trava antes de repetir. |
| Operação em `processing` após timeout | [Reconcilie o resultado](#recuperacao) antes de tentar nova emissão ou envio. |

**Não alterne entre rotas equivalentes para repetir uma tentativa.** `POST /nfces` e `POST /nfes` são caminhos diferentes para a idempotência. O mesmo vale para as três rotas de DPS.

| HTTP | Interpretação |
| --- | --- |
| 200 / 201 / 202 | Operação processada, registro criado ou lote aceito |
| 401 / 404 | Credencial inválida ou recurso indisponível |
| 409 | Estado incompatível, conflito, trava ou confirmação pendente |
| 422 | Confira `message`, `errors`, `pendencias` e o motivo fiscal conforme o retorno |
| 429 | Limite de chamadas atingido |
| 500 / 502 / 504 | Falha interna, provedor sem confirmação ou timeout. Investigue antes de repetir. |

<a id="cadastros"></a>
## 4. Cadastros, empresa e certificado

Comece por municípios e empresa. Configure os dados fiscais e o certificado antes de preparar uma nota. Para vendas, configure também NF-e, produtos, natureza de operação, clientes identificados e as alíquotas aplicáveis.

| Método e caminho | Uso |
| --- | --- |
| `GET /catalogos/{catalog}` | Lista paginada. Use `page` e `per_page` de 1 a 100. |
| `GET /catalogos/{catalog}/{id}` | Consulta um registro |
| `POST /catalogos/{catalog}` | Cria o cadastro e retorna `201` |
| `PUT /catalogos/{catalog}/{id}` | Atualiza o cadastro. Inclua todos os campos obrigatórios. |

Os seis catálogos são `municipios`, `empresas`, `clientes`, `produtos`, `naturezas-operacao` e `aliquotas-icms`. Veja [todos os campos, limites e enumerações](docs/catalogos.json) e os [exemplos de cada cadastro](docs/API.md#preparar-os-cadastros).

```bash
ifw_gravar POST catalogos/municipios municipio-sp-001 \
  '{"codigo_ibge":"3550308","nome":"São Paulo","uf":"SP"}'

EMPRESA=$(ifw_gravar POST catalogos/empresas empresa-demo-001 \
  '{"razao_social":"EMPRESA EXEMPLO LTDA","cnpj":"12345678000195","ie":"110042490114","im":"1234","endereco":"Rua Exemplo","endereco_numero":"10","bairro":"Centro","cidade":"São Paulo","uf":"SP","cep":"01001000","regime_tributario":1}' |
  jq -er '.data.id')

ifw_gravar PUT "empresas/$EMPRESA/fiscal" fiscal-demo-001 \
  '{"ambiente_nfse":"homologacao","codigo_municipio_ibge":"3550308","opSimpNac":"3","regApTribSN":"1","regEspTrib":"0"}'
```

A base municipal começa vazia. Para carga em lote, `php artisan fiscal:municipios /caminho/municipios.json --no-interaction` aceita um array de objetos com `codigo_ibge`, `nome` e `uf`. O código IBGE identifica o registro a criar ou atualizar.

| Método e caminho | Configuração |
| --- | --- |
| `GET /empresas/{empresa}/fiscal` | Dados de NFS-e e validade do certificado. A senha e o caminho são ocultos. |
| `PUT /empresas/{empresa}/fiscal` | Ambiente da NFS-e, município IBGE, `opSimpNac`, `regApTribSN` e `regEspTrib` |
| `POST /empresas/{empresa}/certificado` | A1 PFX/P12 de até 2 MiB e senha |
| `GET /empresas/{empresa}/nfe` | Configuração compartilhada por NF-e e NFC-e |
| `PUT /empresas/{empresa}/nfe` | Habilitação, ambiente, CRT, série de 1 a 999 e dados opcionais da venda |

A empresa usa `regime_tributario` 1 para Simples, 2 para Lucro Presumido e 3 para Lucro Real. O CRT de vendas é configurado separadamente. Os ambientes aceitos são `homologacao` e `producao`. Após iniciar a distribuição NSU de um tipo, a troca do respectivo ambiente fica bloqueada para aquela empresa.

### Instalação do certificado A1

Use um arquivo correspondente à empresa cadastrada. No exemplo, `curl` lê a senha de uma entrada de arquivo do Bash. Mantenha o histórico e os logs livres de credenciais.

```bash
PFX=/caminho/empresa.pfx
read -rs -p 'Senha do A1: ' PFX_SENHA
echo
curl --fail-with-body -sS "$API/empresas/$EMPRESA/certificado" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Idempotency-Key: certificado-demo-001' \
  -F "certificado=@$PFX" -F 'senha=<-' < <(printf '%s' "$PFX_SENHA")
unset PFX_SENHA
```

O servidor confere a leitura do arquivo, o par de chaves, a validade e o CNPJ. A opção `aceitar_cnpj_divergente=1` permite aceitar explicitamente um titular diferente ou não identificado. Use-a apenas após verificar a representação. A resposta inclui `titular` e `validade`.

<a id="vendas"></a>
## 5. NF-e e NFC-e

### Preparar uma venda

Em homologação, habilite a emissão e consulte as naturezas de operação. Os IDs dos exemplos devem existir no banco usado pela integração.

```bash
ifw_gravar PUT "empresas/$EMPRESA/nfe" vendas-config-001 \
  '{"nfe_habilitada":true,"ambiente_nfe":"homologacao","crt":1,"serie":1}'
ifw_consultar catalogos/naturezas-operacao | jq '.data[] | {id, nome}'
```

O CRT aceita 1 (Simples Nacional), 2 (Simples com excesso de sublimite), 3 (Regime Normal) e 4 (MEI). Para o cálculo de ICMS, o código do produto tem prioridade sobre o padrão da natureza. O módulo suporta CSOSN `102`, `103`, `300`, `400` e CST `00`. O Regime Normal depende do cadastro de alíquota por UF. Operações que exigem ST, IPI ou DIFAL fora do cálculo disponível são bloqueadas. A API não movimenta saldos de estoque.

**NF-e modelo 55** · `POST /nfes`

```json
{
  "empresa_id": 1,
  "cliente_id": 42,
  "natureza_operacao_id": 1,
  "itens": [
    {"produto_id": 7, "quantidade": 2, "valor_unitario": 50, "desconto": 5}
  ],
  "forma_pagamento": "17",
  "a_prazo": false,
  "valor_frete": 0,
  "modalidade_frete": 9
}
```

A venda aceita até 990 itens. Quantidade e preço unitário devem ser positivos. O desconto não pode superar o valor do item. Para vendas a prazo, informe `a_prazo: true` e `parcelas` com `vencimento` e `valor`. A soma precisa fechar o total. Para devoluções com referência, use `chave_referenciada` com 44 dígitos.

| Forma | Código | Forma | Código |
| --- | --- | --- | --- |
| Dinheiro | `01` | Cheque | `02` |
| Crédito | `03` | Débito | `04` |
| Boleto | `15` | PIX | `17` |
| Transferência | `18` | Sem pagamento | `90` |

**NFC-e modelo 65** · `POST /nfces` ou `POST /nfes` com `"modelo":65`

```json
{
  "empresa_id": 1,
  "serie_nfce": 8,
  "natureza_operacao_id": 1,
  "itens": [{"produto_id": 7, "quantidade": 1, "valor_unitario": 50}],
  "forma_pagamento": "04",
  "integracao": {"tpIntegra": 2}
}
```

A emissão de NFC-e é online, presencial, interna e à vista para consumidor final não contribuinte, sem frete ou documento referenciado. O `cliente_id` pode ser omitido nas vendas em que a identificação seja dispensada. A emissão usa QR Code v3. O projeto não emite CF-e/SAT ou MFE.

- Cartões exigem `integracao`. Para pagamento integrado, use `tpIntegra=1` com `CNPJ` da credenciadora e `cAut`. Para o não integrado, use `tpIntegra=2`. Os campos `tBand`, `CNPJReceb` e `idTermPag` são opcionais.
- Para PIX, o grupo é opcional. O módulo registra os dados do pagamento informado pelo PDV. A cobrança ocorre no sistema de pagamento.
- Sem `serie_nfce`, a NFC-e herda a série configurada na empresa. A sequência do modelo 65 permanece independente da sequência do modelo 55.

### Transmitir, consultar e obter arquivos

As duas modalidades usam `/nfes/{nfe}` depois da criação. Substitua `{nfe}` pelo ID retornado em `data.id`. No exemplo, `NOTA` identifica um rascunho já revisado em homologação.

```bash
NOTA=123
ifw_consultar "nfes/$NOTA" | jq '.data | {modelo, ambiente, status, valor_total}'
ifw_gravar POST "nfes/$NOTA/transmitir" venda-123-transmissao-01 '{}' |
  jq '.data | {status, numero, chave_acesso, protocolo, motivo_retorno}'
```

Baixe os arquivos depois de verificar `status=autorizada`. A rota de XML também pode conter apenas o documento assinado de uma tentativa anterior.

```bash
ifw_baixar "nfes/$NOTA/xml" "venda-$NOTA.xml"
ifw_baixar "nfes/$NOTA/danfe" "venda-$NOTA.pdf"
```

| Método e caminho | Entrada e efeito |
| --- | --- |
| `GET /nfes` | Lista com filtros opcionais `empresa_id` e `modelo` (55 ou 65) |
| `GET /nfes/{nfe}` | Nota, itens, pagamentos, parcelas e eventos |
| `PUT /nfes/{nfe}` | Reenvia o corpo de preparação em rascunho ou rejeição editável. Preserva empresa, ambiente, modelo, série e número. |
| `POST /nfes/{nfe}/transmitir` | `{}`. Reserva número, monta, assina, transmite e registra o retorno. |
| `POST /nfes/{nfe}/consultar-recibo` | `{}`. Consulta o recibo de processamento assíncrono. |
| `POST /nfes/{nfe}/reconciliar` | `{}`. Consulta a chave para recuperar uma autorização ou confirmar um cancelamento pendente. |
| `POST /empresas/{empresa}/nfe/consulta` | `{"ambiente":"homologacao","chave":"<44 dígitos>"}`. Consulta externa por chave sem criar nota local. |
| `POST /nfes/{nfe}/cancelar` | `justificativa` de 15 a 255 caracteres. Confirme a situação do evento. |
| `POST /nfes/{nfe}/carta-correcao` | Modelo 55. Campo `correcao` de 15 a 1.000 caracteres. A API calcula a sequência. |
| `GET /nfes/{nfe}/xml` | XML salvo |
| `GET /nfes/{nfe}/danfe` | DANFE do modelo 55 ou DANFCE do modelo 65 |

Os estados de venda são `rascunho`, `transmitindo`, `aguardando_retorno`, `autorizada`, `rejeitada`, `denegada`, `cancelada` e `convertida`. A aplicação verifica um prazo normal de 24 horas para NF-e e de 30 minutos para NFC-e. A SEFAZ decide o resultado do pedido. Um evento com código `136` permanece pendente de vínculo.

### Numeração e inutilização

Informe `modelo=65` para NFC-e. O padrão destas operações é `55`. Use a série e o ambiente efetivos da empresa.

| Método e caminho | Parâmetros |
| --- | --- |
| `GET /empresas/{empresa}/nfe/numeracao` | Query `serie`, `ambiente`, `modelo`. Retorna `proximo_numero` e `buracos`. |
| `PUT /empresas/{empresa}/nfe/numeracao` | `{"serie":1,"ambiente":"homologacao","modelo":55,"ultima_nota_emitida":4500}` define 4501 como próximo número. |
| `POST /empresas/{empresa}/nfe/inutilizacoes` | `serie`, `ambiente`, `modelo`, `numero_inicial`, `numero_final` e `justificativa` de 15 a 255 caracteres |

Se estiver migrando de outro emissor, ajuste a sequência antes da primeira transmissão. A aplicação impede o retrocesso da numeração e a inutilização de números vinculados a notas existentes. Verifique os intervalos antes de solicitar inutilização.

<a id="conversao"></a>
## 6. Conversão de NFC-e em NF-e

`POST /nfces/{nfce}/converter-em-nfe` prepara uma NF-e presencial a partir da venda. Use o **ID local da NFC-e** na rota. A resposta `201` contém um novo `data.id` e `data.nfce_origem_id`. O vínculo é interno, sem `refNFe` no XML. Veja a [orientação da Receita Estadual sobre a referência à NFC-e](https://atendimento.receita.rs.gov.br/como-deve-ser-escriturada-a-nf-e-que-acoberta-concomitantemente-operacoes-com-nfc-e).

| Situação da NFC-e | Corpo e comportamento |
| --- | --- |
| Rascunho sem tentativa de emissão | `{"cliente_id":42}`. A origem passa para `convertida` e não poderá ser transmitida. |
| Cancelamento confirmado pela SEFAZ | `{"cliente_id":42}`. O histórico da origem continua cancelado. |
| Autorizada, dentro do prazo e sem circulação | Exige consentimento explícito, conforme o exemplo a seguir. |
| Em processamento, pendente de confirmação ou incompatível | A conversão é bloqueada. Consulte a origem antes de prosseguir. |

Se a NFC-e já identificar o comprador, omita `cliente_id` ou informe o mesmo ID. O cliente precisa ter o cadastro completo. A API valida a venda, preserva os itens, preços, descontos e pagamento, recalcula a tributação e confere o total. Cada origem pode gerar uma única NF-e.

> **Cancelamento fiscal.** O corpo abaixo solicita o cancelamento real de uma NFC-e autorizada. Use-o somente se o cliente tiver solicitado a troca, a mercadoria ainda não tiver circulado e o cancelamento for permitido. Um cancelamento confirmado persiste mesmo se a preparação local seguinte falhar.

```json
{
  "cliente_id": 42,
  "cancelar_nfce": true,
  "sem_circulacao": true,
  "justificativa": "Cliente solicitou a NF-e antes da retirada da mercadoria."
}
```

Se a SEFAZ não confirmar, use `POST /nfes/{nfe}/reconciliar` com o ID **original**. Quando o estado for `cancelada`, retome a conversão com outra chave de idempotência e sem solicitar novo cancelamento. Para transmitir a NF-e, use `POST /nfes/{nfe}/transmitir` com o **novo ID**.

<a id="servicos"></a>
## 7. NFS-e Nacional e DANFSe

### Escolher o leiaute

| Método e caminho | DPS | SEFIN em produção |
| --- | --- | --- |
| `POST /nfses/1.01` | NT 004 e NT 007 | `/SefinNacional` |
| `POST /nfses/1.02` | NT 009 | `/v2` |
| `POST /nfses` | Compatibilidade. Por padrão, homologação 1.02 e produção 1.01. | Conforme a versão selecionada |

Prefira os caminhos explícitos em integrações novas. A versão gravada em `data.versao_schema` acompanha a edição, transmissão, consulta, substituição e cancelamento. As duas versões compartilham a sequência por empresa, ambiente e série de DPS. Em produção restrita, a configuração usa o endereço comum da SEFIN. Confira a disponibilidade nos [endpoints nacionais](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/apis-prod-restrita-e-producao).

A emissão implementada é pelo prestador. A API reserva a numeração, gera o XML, assina com o A1 e valida a estrutura local antes de devolver `201`. A cópia do [XSD 1.01](resources/nfse/1.01/tiposSimples_v1.01.xsd) adapta o padrão de série ao libxml para que `^` e `$` não sejam interpretados como caracteres literais. A série aceita pela API vai de 1 a 49999.

### Exemplo de DPS 1.02

Envie o JSON abaixo para `POST /nfses/1.02`. Ajuste competência, município, classificação, indicador e dados do tomador para o serviço efetivo.

```json
{
  "empresa_id": 1,
  "serie_dps": 1,
  "competencia": "2026-11-01",
  "tomador": {
    "documento": "12345678901",
    "nome": "CLIENTE EXEMPLO",
    "logradouro": "Rua Exemplo",
    "numero": "20",
    "bairro": "Centro",
    "codigo_municipio": "3550308",
    "cep": "01001000"
  },
  "servico": {
    "descricao": "Suporte técnico de sistemas",
    "codigo_tributacao_nacional": "010701",
    "codigo_tributacao_municipal": null,
    "codigo_nbs": "115061000",
    "codigo_municipio_prestacao": "3550308"
  },
  "valor_servico": 100,
  "iss_retido": false,
  "ibs_cbs": {
    "classificacao_tributaria": "000001",
    "situacao_tributaria": "000",
    "indicador_operacao": "100301"
  }
}
```

- O tomador admite `email`, `telefone` e `complemento`. Use número predial numérico, `SN` ou `S/N`. Se o destinatário for diferente, informe `destinatario` no mesmo formato. Na versão 1.01 isso exige IBS/CBS.
- O CST deve corresponder à classificação. Com IBS/CBS na versão 1.01, envie `indicador_operacao`. Em 1.02, o indicador e `gIBSCBS` dependem da exigência de tributação do CST. Para serviços comuns, a API permite omitir o grupo. Verifique a obrigação fiscal aplicável à competência e ao prestador.
- Para DPS 1.02, ME/EPP com `opSimpNac=3` precisa de `regApTribSN` no cadastro. Não optantes devem informar `tributos_aproximados` com `vTotTrib` ou `pTotTrib`.
- `GET /tabelas-fiscais/{tabela}` oferece `cst`, `classificacoes`, `indicadores-operacao`, `tributacao-nacional`, `nbs` e `ufs`. Municípios e alíquotas de ICMS ficam nos catálogos.

Os campos opcionais abaixo recebem as tags internas na grafia do [XSD da versão escolhida](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/). Grupos repetíveis usam listas. A API organiza a sequência das tags e rejeita campos desconhecidos nesses grupos.

| Campo da requisição | Conteúdo |
| --- | --- |
| `servico.tributacao_issqn` e `servico.pais_resultado` | `tribISSQN` (1, 3 ou 4) e `cPaisResult` |
| `servico.comercio_exterior`, `servico.obra`, `servico.evento` e `servico.informacoes_complementares` | `comExt`, `obra`, `atvEvento` e `infoCompl` |
| `descontos`, `tributos_federais` e `tributos_aproximados` | `vDescCondIncond`, `tribFed` e `totTrib` |
| `ajuste_base_calculo` | `vAjusteBC` na versão 1.02, inclusive documentos e ajuste de comércio exterior |
| `ibs_cbs.consumo_pessoal` e `ibs_cbs.tributacao` | `indFinal` e campos adicionais de `gIBSCBS` |
| `ibs_cbs.imovel`, `ibs_cbs.bens_moveis` e `ibs_cbs.condominios` | `imovel`, `bensMoveis` e `condominios` |

### Ciclo da NFS-e

| Método e caminho | Entrada e efeito |
| --- | --- |
| `GET /nfses` | Lista paginada com filtro opcional `empresa_id` |
| `GET /nfses/{nfse}` | Dados e eventos do documento |
| `PUT /nfses/{nfse}` | Corpo da preparação. Reprepara uma DPS pendente ou rejeitada com o mesmo número, empresa, série, ambiente e versão. |
| `POST /nfses/{nfse}/transmitir` | `{}`. Envia a DPS assinada à SEFIN. |
| `POST /nfses/{nfse}/consultar` | `{}`. Busca a nota pela chave ou tenta recuperar a chave pelo ID da DPS. |
| `POST /nfses/{nfse}/cancelar` | `codigo_motivo` em `1`, `2` ou `9` e `motivo` de 15 a 255 caracteres |
| `POST /nfses/{nfse}/substituir` | Corpo da nova DPS com `substituicao.codigo_motivo` e `substituicao.motivo` |
| `GET /nfses/{nfse}/xml` | Por padrão, XML autorizado. Use `?tipo=dps` ou `?tipo=assinado` para os demais XMLs. |
| `GET /nfses/{nfse}/danfse` | PDF local de nota autorizada, cancelada ou substituída |

Os estados são `pendente`, `processando`, `autorizada`, `rejeitada`, `cancelada` e `substituida`. Para substituir uma nota autorizada, use o mesmo emitente e ambiente. Os motivos aceitos são `01`, `02`, `03`, `04`, `05` e `99`, acompanhados de texto de 15 a 255 caracteres. **Transmita a substituta pelo ID novo.** A original passa para `substituida` quando a autorização da nova nota é confirmada.

### Impressão e operações especiais

O DANFSe é gerado localmente pelo [gerador de PDF](app/NotaNacional/Support/DanfsePdfGenerator.php) a partir do XML, com QR Code, indicação de homologação e marca de cancelamento ou substituição quando aplicável. A [NT 008](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc/nt-008-se-cgnfse-danfse-20261215-v-1-03-01.pdf/@@display-file/file) orienta os modelos padrão v2.1 e especial v1.0.

| Subitem | Dados da operação especial na DPS 1.02 |
| --- | --- |
| 99.02 | Bens imateriais. Informe o enquadramento de IBS/CBS. |
| 99.03 | Imóvel e `gLocacao`, indicador iniciado em 02. Verifique a participação, o valor da operação e os descontos proporcionais. |
| 99.04.01 | Lista `bens_moveis` com `cNCMBemMovel`, `xNCMBemMovel` e `qtdNCMBemMovel` |
| 99.05 | Imóvel e `condominios`. A soma das cobranças e os descontos devem corresponder aos valores declarados. |

Para esses subitens, informe IBS/CBS, omita a tributação municipal e use `iss_retido=false`. A impressão especial omite o bloco de ISSQN. Para usar Arial e Microsoft Sans Serif, disponibilize `arial.json`, `arialbd.json`, `micross.json` e os arquivos de fontes associados, compatíveis com FPDF, em `storage/app/private/nfse/fonts`. Sem esses arquivos, o PDF usa Helvetica.

<a id="encargos"></a>
## Juros e multa por atraso

O módulo de encargos separa o principal liquidado dos acréscimos recebidos e mantém o vínculo com a nota autorizada. Consulte o [contrato e os exemplos de integração](docs/API.md#encargos) e a [solicitação de implementação para o CronusMTV2.0](docs/cronusmtv2-encargos.md) ([PDF da versão inicial](output/pdf/cronusmtv2-encargos.pdf)).

| Método e caminho | Uso |
| --- | --- |
| `POST /encargos` | Registrar uma baixa com uma ou várias notas e distribuir juros e multa por item |
| `POST /encargos/lote` | Registrar até 100 recebimentos em uma transação |
| `GET /encargos` | Consultar baixas por empresa, referência externa, documento, ambiente, situação e mês |
| `GET /encargos/pendentes` | Listar ativos sem nota de débito vinculada |
| `GET /encargos/resumo` | Consolidar os valores por empresa, mês do recebimento, ambiente e tipo de origem |
| `GET /encargos/{encargo}` | Ver valores, rateio, nota vinculada e conciliação com a apuração local |
| `POST /encargos/{encargo}/estornar` | Registrar o estorno financeiro com motivo |
| `POST /encargos/{encargo}/renegociar` | Substituir uma baixa corrigida preservando a anterior |
| `POST /nfes/{nfe}/nota-debito` | Preparar NF-e 55 de débito tipo 04 com a tributação confirmada de cada item |
| `POST /nfses/{nfse}/nota-debito` | Retornar o bloqueio do leiaute nacional atual sem criar nova DPS |

A [especificação de rateio](docs/rateio-encargos-nfe.md) ([PDF](output/pdf/rateio-encargos-nfe.pdf)) detalha o tratamento de frete, seguro, despesas, descontos, devoluções, pagamentos parciais e classificações diferentes na mesma NF-e. Para o exemplo de R$ 30,00, os itens recebem R$ 17,40, R$ 9,30 e R$ 3,30.

Use o ID da venda para preparar e o ID do novo rascunho para transmitir. `GET /nfes?finalidade=venda` exclui ajustes de encargos. Use `finalidade=debito_encargo` para listar só os ajustes. O resultado sem filtro inclui ambos.

A transmissão em produção depende de habilitação explícita e validação fiscal prévia. O suporte a NF-e de débito não se estende à NFC-e ou à NFS-e. Os testes locais de assinatura e schema não comprovam autorização da SEFAZ.

<a id="tributos"></a>
## Apuração assistida de IBS e CBS

O [manual de consumo da IFW](docs/tributos.md) explica a instalação, o cadastro de credenciais da Receita, o agendamento, a importação de arquivos e os campos de resposta. Para começar sem acesso externo, use os [arquivos de demonstração em banco descartável](docs/tributos.md#exemplos). Consulte também o [guia de regras e integração](docs/creditos-ibs-cbs.md) e o [PDF](output/pdf/creditos-ibs-cbs.pdf).

A CBS permite consulta assíncrona em homologação ou produção beta. O IBS recebe JSON ou ZIP do CGIBS em homologação. A empresa precisa estar cadastrada. Cada PUT ou POST usa a autenticação e a chave de idempotência da IFW. Os GETs de consulta leem a base local.

| Método e caminho | Uso |
| --- | --- |
| `PUT /empresas/{empresa}/tributos/credenciais/cbs` | Salvar Client ID, Client Secret e identificação do consumidor por ambiente |
| `GET /empresas/{empresa}/tributos/status` | Ver configuração e cota local da CBS sem consultar a Receita |
| `POST /empresas/{empresa}/tributos/sincronizar` | Abrir uma coleta CBS. O corpo `{}` solicita créditos em homologação e retorna `202` com `data.id`. |
| `GET /empresas/{empresa}/tributos/coletas` | Listar coletas |
| `GET /empresas/{empresa}/tributos/coletas/{coleta}` | Ver situação, horários e erro do processamento |
| `POST /empresas/{empresa}/tributos/coletas/{coleta}/atualizar` | Acompanhar o mesmo tíquete manualmente. O agendador também acompanha coletas abertas a cada minuto. |
| `POST /empresas/{empresa}/tributos/importar` | Enviar arquivo CBS ou IBS por multipart |
| `GET /empresas/{empresa}/tributos/saldos` | Totais separados por tributo e recurso |
| `GET /empresas/{empresa}/tributos/creditos` | Posições de CBS e movimentos de crédito do IBS |
| `GET /empresas/{empresa}/tributos/debitos` | Débitos da CBS e movimentos de débito do IBS |
| `GET /empresas/{empresa}/tributos/pagamentos` | Composições de pagamentos CBS |
| `GET /empresas/{empresa}/tributos/recolhimentos` | Recolhimentos como adquirente da CBS |
| `GET /empresas/{empresa}/tributos/movimentos` | Lançamentos da conta corrente do IBS |
| `GET /empresas/{empresa}/tributos/conciliacao` | Correspondência por chave com os documentos recebidos da empresa |

Com as [funções do início rápido](#inicio) e uma coleta concluída, consulte os valores da seguinte forma.

```bash
ifw_consultar "empresas/$EMPRESA/tributos/saldos?tributo=cbs&competencia=2026-11" |
  jq '.data.tributos.cbs | {saldo_credor_observado, cobertura, ultima_atualizacao}'
```

O filtro de competência usa o período de apuração da CBS ou o mês de lançamento do IBS. O saldo observado de IBS representa a variação dos arquivos importados no filtro. A cobertura é parcial, e a API não efetua pagamentos nem libera compensações. Informe `ambiente=producao_beta` explicitamente para consultar a CBS beta.

<a id="whatsapp"></a>
## 8. WhatsApp via WuzAPI

A integração não oficial usa o [WuzAPI](https://github.com/asternic/wuzapi) para parear uma conta, consultar a conexão, enviar texto e compartilhar PDF ou XML autorizado. A emissão fiscal não dispara mensagens automaticamente. Esta versão cobre envios de saída, sem webhook de entrada, confirmação de leitura ou gestão de usuários do provedor.

### Configurar a instância

1. Disponibilize um servidor WuzAPI acessível pelo processo PHP. Crie um usuário no provedor e obtenha o token desse usuário.
2. Defina a URL base da instância e o token no `.env` da IFW. Para acesso remoto, use HTTPS e o endereço final, pois o cliente não segue redirecionamentos.
3. Se a configuração estiver em cache, atualize-a e reinicie os workers conforme a [rotina de atualização](#operacao).

```dotenv
WUZAPI_URL=https://whatsapp.example.com
WUZAPI_TOKEN=SUBSTITUA_PELO_TOKEN_DO_USUARIO
WUZAPI_TIMEOUT=30
```

O cliente de integração chama a IFW com o **Bearer token da IFW**. O servidor IFW adiciona o cabeçalho `token` do WuzAPI à chamada externa. Mantenha `WUZAPI_TOKEN` no servidor. Todas as empresas desta instalação compartilham a mesma conta de WhatsApp.

### Conectar e parear

| Rota IFW | Chamada ao WuzAPI | Resultado |
| --- | --- | --- |
| `GET /whatsapp/status` | `GET /session/status` | `data.conectado` e `data.autenticado` |
| `POST /whatsapp/conectar` | `POST /session/connect` | Corpo `{}`. Retorna `data.conexao_solicitada`. |
| `GET /whatsapp/qr` | `GET /session/qr` | `data.qr_code` para pareamento, com cache privado desativado |

Consulte o estado primeiro. Se ambos os indicadores forem verdadeiros, prossiga para o envio. Para iniciar uma sessão desconectada, execute a sequência abaixo com as funções do [início rápido](#inicio).

```bash
ifw_consultar whatsapp/status | jq '.data'
```

Se a instância estiver desconectada e precisar de pareamento, solicite a conexão e aguarde a geração do QR Code.

```bash
ifw_gravar POST whatsapp/conectar pareamento-loja-001 '{}'
ifw_consultar whatsapp/qr | jq -er '.data.qr_code'
```

O último comando retorna o conteúdo do QR. Quando o valor for uma URI de imagem em Base64, exiba-o em uma tela privada do integrador. No WhatsApp do titular, abra **Aparelhos conectados**, escolha **Conectar um aparelho** e leia o código. Não registre o QR em logs ou tickets. Consulte o estado novamente.

```bash
ifw_consultar whatsapp/status | jq -e '.data.conectado and .data.autenticado'
```

### Enviar texto e documentos fiscais

Informe o telefone como uma string com código do país, DDD e número, somente dígitos, entre 8 e 15 posições e sem zero inicial. Confirme o destinatário antes de compartilhar dados fiscais. Cada chamada abaixo envia uma mensagem distinta.

| Rota IFW | Corpo | Condição |
| --- | --- | --- |
| `POST /whatsapp/mensagens` | `telefone` e `mensagem` de até 4.096 caracteres | Sessão autenticada |
| `POST /nfes/{nfe}/whatsapp` | `telefone`, `formato` e `legenda` opcional | NF-e ou NFC-e autorizada com chave e arquivo XML disponível |
| `POST /nfses/{nfse}/whatsapp` | Mesmos campos do anexo de venda | NFS-e autorizada com chave e XML autorizado |

Use `pdf` ou `xml` em `formato`. A legenda aceita até 1.024 caracteres. Para enviar os dois arquivos, faça duas chamadas com chaves diferentes. Os exemplos pedem o número no terminal para evitar um envio acidental a um número de demonstração. Substitua os IDs pelos documentos que o cliente solicitou.

```bash
read -r -p 'Telefone confirmado com DDI e DDD: ' TELEFONE
VENDA_ID=123
SERVICO_ID=456

ifw_gravar POST whatsapp/mensagens pedido-123-texto-01 \
  "$(jq -nc --arg tel "$TELEFONE" '{telefone:$tel,mensagem:"Seu pedido está pronto."}')"

ifw_gravar POST "nfes/$VENDA_ID/whatsapp" venda-123-pdf-01 \
  "$(jq -nc --arg tel "$TELEFONE" '{telefone:$tel,formato:"pdf",legenda:"Documento da sua compra"}')"

ifw_gravar POST "nfses/$SERVICO_ID/whatsapp" servico-456-xml-01 \
  "$(jq -nc --arg tel "$TELEFONE" '{telefone:$tel,formato:"xml",legenda:"XML da nota de serviço"}')"
```

A IFW encaminha texto por `/chat/send/text` e anexos por `/chat/send/document`. O servidor lê o XML ou gera o PDF e envia o conteúdo em Base64, com nome de arquivo, MIME e legenda. O integrador não precisa expor uma URL pública do documento.

```json
{"data":{"id":"IDENTIFICADOR_RETORNADO_PELO_WUZAPI"}}
```

Esse ID confirma a aceitação pelo provedor. Para saber se houve entrega ou leitura, confira a conversa. O cliente usa timeout de conexão de 5 segundos, timeout total configurável de 1 a 60 segundos e não repete o envio automaticamente.

| Sintoma | Verificação |
| --- | --- |
| 422 ao conectar ou enviar | Confira a URL, o token de usuário, o telefone e os campos do corpo. |
| 409 ao obter QR | Consulte o status. A conta pode já estar autenticada ou o QR ainda estar indisponível. |
| 409 ao enviar anexo | Confira a autorização, a chave e a disponibilidade do XML da nota. |
| 502 ou 504 no envio | Confira a sessão, a conversa e `GET /operacoes`. Uma nova chave pode duplicar uma mensagem já entregue. |

<a id="nsu"></a>
## 9. Distribuição por NSU e documentos recebidos

Ative `nfe_nsu_habilitado` para NF-e ou `nsu_habilitado` para NFS-e no cadastro da empresa. Instale o A1 e conclua a configuração fiscal correspondente. O valor de `{tipo}` é `nfe` ou `nfse`. Na rota `GET /recebidas/{tipo}/{id}/{formato}`, substitua `{formato}` por `xml` ou `pdf` conforme o arquivo desejado.

| Método e caminho | Uso |
| --- | --- |
| `GET /empresas/{empresa}/nsu/{tipo}` | Cursor e próxima execução. Pode retornar `data: null` antes do primeiro ciclo. |
| `POST /empresas/{empresa}/nsu/{tipo}/sincronizar` | `{}`. Executa um ciclo respeitando o intervalo mínimo. |
| `GET /empresas/{empresa}/recebidas/{tipo}` | Notas recebidas, paginadas e ordenadas por NSU |
| `GET /recebidas/{tipo}/{id}` | Nota recebida e eventos relacionados |
| `GET /recebidas/{tipo}/{id}/xml` | XML recebido. A distribuição pode fornecer apenas um resumo. |
| `GET /recebidas/{tipo}/{id}/pdf` | DANFE ou DANFSe local. O DANFE exige XML completo. |
| `GET /empresas/{empresa}/dfe/{tipo}` | Lista paginada dos envelopes recebidos, inclusive eventos |
| `GET /dfe/{id}/conteudo` | Envelope da caixa de entrada. Para NF-e, XML. Para NFS-e, JSON com `ArquivoXml` compactado. |
| `POST /recebidas/nfe/{recebida}/manifestar` | Envia manifestação do destinatário. Exemplo de ciência em `{"tipo":"210210"}`. |

Os códigos de manifestação são `210200` (confirmação), `210210` (ciência), `210220` (desconhecimento) e `210240` (operação não realizada). O último exige `justificativa` de 15 a 255 caracteres. A aplicação bloqueia a troca de uma manifestação definitiva.

O cursor avança após o processamento da página. Se o processamento falhar, investigue o envelope arquivado antes de retomar o ciclo. O intervalo mínimo é de 60 minutos para NF-e e um minuto para NFS-e. Chamadas durante a espera devolvem o estado armazenado. O agendamento automático é opcional.

<a id="lotes"></a>
## 10. Lotes, fila e arquivos ZIP

`POST /lotes` enfileira até 100 IDs positivos e distintos. A resposta `202` contém `data.id`. Os IDs devem pertencer ao mesmo tipo de documento.

```json
{"tipo":"nfse","acao":"pdf","itens":[1,2,3]}
```

- `transmitir` aceita `nfe`, incluindo o modelo 65, ou `nfse`. Prepare os documentos antes de montar o lote.
- `pdf` aceita também `nfe_recebida` e `nfse_recebida`. O worker reúne os PDFs disponíveis em um ZIP privado.

| Método e caminho | Uso |
| --- | --- |
| `GET /lotes` | Lista paginada |
| `GET /lotes/{lote}` | Estado do lote e `data.resultados` por documento |
| `GET /lotes/{lote}/arquivo` | Download do ZIP em `concluido` ou `concluido_com_erros` |

Acompanhe `pendente`, `processando`, `concluido`, `concluido_com_erros` ou `falha`. Verifique também os estados individuais, pois uma rejeição fiscal pode aparecer como resultado do documento. Em caso de interrupção, confira quais itens já chegaram ao fisco antes de reprocessar.

<a id="recuperacao"></a>
## 11. Recuperação de falhas

Uma conexão interrompida pode deixar o resultado externo desconhecido. Recupere o ID local e consulte `GET /operacoes?page=1`. O estado `complete` descreve o processamento HTTP. A autorização deve ser confirmada no documento.

| Situação | Próxima ação |
| --- | --- |
| NF-e ou NFC-e com recibo | `POST /nfes/{nfe}/consultar-recibo` com `{}` |
| Venda com chave e retorno perdido | `POST /nfes/{nfe}/reconciliar` com `{}` para consultar a chave e recuperar o protocolo |
| Cancelamento de NFC-e pendente | Reconcilie a origem. Aguarde `cancelada` antes de converter. |
| DPS transmitida sem resposta ou sem chave | `POST /nfses/{nfse}/consultar` com `{}`. A API pode buscar a chave pelo identificador da DPS assinada. |
| Documento rejeitado | Confira o motivo, ajuste o cadastro ou a preparação e preserve o número já reservado. |
| Lote parado | Confira worker, fila, logs e resultados por ID. Evite reenviar todo o lote. |
| WhatsApp sem confirmação | Verifique o recebimento na conversa antes de iniciar outro envio. |

Se a operação continuar em `processing` **depois de confirmar o resultado externo**, o administrador pode registrar a resposta reconciliada. Use o ID de `api_operations`, que é diferente do ID da nota.

```bash
php artisan fiscal:resolver-operacao 15 /caminho/resultado-confirmado.json \
  --http=200 --no-interaction
```

O comando exige JSON válido e aceita status de 200 a 499. Ele finaliza o registro de idempotência e define a resposta para repetições futuras. A situação da nota permanece sob responsabilidade do fluxo fiscal.

<a id="operacao"></a>
## 12. Atualização e operação

### Configuração

Consulte [`.env.example`](.env.example), [configuração fiscal](config/fiscal.php), [NF-e](config/nfe.php), [NFS-e](config/nfse_nacional.php), [endereços dos provedores](config/integracoes.php) e [serviços externos](config/services.php).

| Variável | Padrão ou uso |
| --- | --- |
| `APP_URL`, `APP_ENV`, `APP_DEBUG` | URL pública, `production` e `false` no servidor de produção |
| `APP_KEY` | Preserve a chave da instalação para recuperar as senhas e os envelopes criptografados. |
| `DB_CONNECTION`, `CACHE_STORE`, `QUEUE_CONNECTION` | `sqlite`, `database` e `database` no exemplo local |
| `DB_QUEUE_RETRY_AFTER` | 660 segundos. Em outra conexão de fila, ajuste o parâmetro equivalente acima do timeout do worker. |
| `FISCAL_TOKEN_MINUTES` | 60, mínimo 1 |
| `FISCAL_REQUESTS_PER_MINUTE` | 120 por usuário da instalação |
| `FISCAL_LOCK_SECONDS` | 600, mínimo 600, para a trava das requisições fiscais |
| `FISCAL_NSU_SCHEDULE` | `false`. Com `true`, agenda uma sincronização por hora para empresas habilitadas. |
| `NFE_NSU_INTERVALO_MINUTOS` | 60, mínimo 60 |
| `NFE_NSU_MAX_PAGINAS` e `NFE_NSU_PAUSA_MS` | 10 páginas por ciclo e 1.000 ms entre páginas |
| `NFSE_NACIONAL_AMBIENTE` | `homologacao` como fallback. O ambiente da empresa ou do documento tem precedência. |
| `NFSE_NACIONAL_TIMEOUT` e `NFSE_NACIONAL_CONNECT_TIMEOUT` | 30 e 10 segundos. Limites de 1 a 60 e 1 a 30, respectivamente. |
| `NFSE_NACIONAL_RETRY` | 2, limitado a 0–2 para consultas. A emissão por POST não tem repetição automática de transporte. |
| `NFSE_NACIONAL_NSU_MAX_PAGINAS` e `NFSE_NACIONAL_NSU_INTERVALO_MS` | 10 páginas por ciclo e 1.000 ms entre páginas |
| `FISCAL_DEBITO_ENCARGOS_PRODUCAO` | `false` por padrão. Controla a transmissão de NF-e de débito de encargos em produção em toda a instalação. |
| `CBS_HOSTS_DOWNLOAD` | Hosts adicionais de armazenamento autorizados para URLs assinadas da Receita, separados por vírgula. Deixe vazio se desnecessário. |
| `WUZAPI_URL`, `WUZAPI_TOKEN`, `WUZAPI_TIMEOUT` | URL base, token de usuário e timeout de 30 segundos. Exigidos URL e token para usar o WhatsApp. |
| `LOG_CHANNEL` e `LOG_LEVEL` | Mantenha logs e diagnósticos fiscais em acesso restrito. |

Os dois limites de páginas aceitam 1 a 10. As pausas têm mínimo de 1.000 ms. O gateway SOAP de vendas configura timeout de 40 segundos. O fuso da aplicação está em [config/app.php](config/app.php). Respeite o deslocamento horário das datas recebidas.

### Servidor e atualização de uma instalação existente

1. Faça backup do banco, de `storage/app/private` e da `APP_KEY` em local protegido. Revise as migrações e teste o procedimento em homologação.
2. Configure HTTPS, raiz pública em `public/` e permissões de escrita do PHP em `storage/` e `bootstrap/cache/`. Mantenha `.env`, A1, XMLs, QR de pareamento e backups fora da área pública.
3. Com a nova versão instalada, execute os comandos a seguir. Preserve as variáveis e chaves existentes.

```bash
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
php artisan migrate --force --no-interaction
php artisan config:cache --no-interaction
php artisan queue:restart --no-interaction
php artisan migrate:status --no-interaction
```

As migrações de NFC-e atribuem modelo 55 aos registros anteriores e separam as sequências. A conversão cria um vínculo único de origem. As reversões são bloqueadas quando perderiam documentos ou vínculos. Verifique os dados antes de planejar um rollback.

### Workers e agendador

Mantenha um worker supervisionado para lotes e geração do DANFSe após autorização. O instalador não inicia esse processo.

```bash
php artisan queue:work --queue=default --tries=1 --timeout=300 --no-interaction
```

Configure o cron para executar o agendador no diretório da aplicação. Além da sincronização opcional, há limpeza diária de tokens expirados.

```cron
* * * * * cd /caminho/ifwapi && php artisan schedule:run --no-interaction >> /dev/null 2>&1
```

Para conferir os agendamentos ou consultar uma empresa habilitada manualmente, use os comandos abaixo. Sem `--empresa`, a sincronização percorre as empresas habilitadas.

```bash
php artisan schedule:list --no-interaction
php artisan fiscal:sincronizar-nsu --empresa=1 --no-interaction
```

### Rotação e revogação

`DELETE /auth/token` encerra a sessão autenticada da requisição. Se a chave da instalação for perdida ou exposta, `php artisan fiscal:install --rotate-key --no-interaction` cria outra e revoga os tokens da instalação. Atualize os consumidores da API. A chave de instalação, a `APP_KEY` e o token do WuzAPI têm finalidades independentes.

<a id="desenvolvimento"></a>
## 13. Desenvolvimento e verificação

O projeto usa Laravel 13, Sanctum 4 e PHPUnit 12. As versões exatas estão no `composer.lock`. A suíte usa SQLite em memória, certificados de teste e respostas simuladas. Para validar credenciamento e transmissão, execute testes de homologação com os serviços da empresa antes de habilitar produção.

```bash
composer show --direct
vendor/bin/phpunit
vendor/bin/phpunit --filter nfce_conversion
vendor/bin/phpunit --filter wuzapi
vendor/bin/phpunit --filter nt009
vendor/bin/phpunit tests/Feature/TributosApiTest.php
vendor/bin/pint --dirty --format agent
git diff --check
```

Após alterar rotas ou validações, revise o [gerador OpenAPI](scripts/build-openapi.py) e regenere os contratos com PHP e Python 3. O gerador combina a lista de rotas, as regras de catálogo e os esquemas de requisição definidos no script.

```bash
php artisan route:list --json --path=api --no-interaction > docs/routes.json
php scripts/export-contract.php > docs/catalogos.json
python3 scripts/build-openapi.py
git diff -- docs/
```

A [suíte de integração](tests/Feature/FiscalApiTest.php) contém exemplos de preparação e assinatura, cancelamento, reconciliação, lotes, distribuição e envio pelo WuzAPI. O [inventário de origem](docs/extracao.json) registra os arquivos usados na extração inicial do projeto.
