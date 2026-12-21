# Manual da IFW Fiscal API

> **Estado:** isolamento por projeto e credenciais escopadas estão implementados. Recuperação de operações fiscais ambíguas continua manual e a reconciliação por POST não pode contornar o controle durável. A suíte local não substitui homologação fiscal nem validação no MariaDB da implantação; consulte `PLANO-LOCK-FISCAL.md` e `PLANO-EVOLUCAO.md`.

A IFW é uma API Laravel independente para integrar documentos fiscais a qualquer aplicação. Este manual cobre a instalação, cada endpoint, os dados de entrada, a autenticação e as configurações operacionais. A base dos exemplos é `http://localhost:8000/api/v1`.

## Instalação

Requer PHP 8.3 ou superior compatível com o `composer.lock`, Composer 2 e as extensões verificadas por `composer check-platform-reqs --no-dev`: SOAP, cURL, DOM/XML, OpenSSL, BCMath, GD, Fileinfo, iconv, ZIP e o driver PDO do banco. A conversão de certificados PFX antigos usa o executável `openssl`. Não é necessário Node, npm ou build de frontend.

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Edite `.env` para usar um banco exclusivo desta aplicação. Para testes locais, `DB_CONNECTION=sqlite` usa `database/database.sqlite`. Para MariaDB/MySQL, configure `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` e `DB_PASSWORD`; crie previamente o banco vazio. O instalador aplica somente as migrations desta API no banco configurado.

```bash
php artisan fiscal:install
php artisan serve --host=127.0.0.1 --port=8000
```

Guarde a chave `ifw_...` impressa pelo instalador em um gerenciador de segredos. Apenas seu hash fica no banco. Executar novamente o instalador preserva a chave existente. Para substituí-la, inclusive se foi perdida:

```bash
php artisan fiscal:install --rotate-key
```

A rotação revoga todos os Bearer tokens anteriores. Se `fiscal:install` criar `.env` ou gerar a `APP_KEY`, ele encerra com uma orientação: configure o ambiente e execute novamente. Nunca substitua a `APP_KEY` de uma instalação com dados: ela protege senhas de certificados e os arquivos NSU arquivados.

Em produção, configure HTTPS e o document root do servidor em `public/`, `APP_ENV=production` e `APP_DEBUG=false`. O usuário do PHP precisa escrever em `storage/` e `bootstrap/cache/`. Certificados, XMLs e ZIPs ficam no disco privado; não publique `storage/app/private`. Mantenha backup conjunto do banco, storage e chave de criptografia.

## Autenticação

`POST /auth/token` é o único endpoint funcional sem Bearer token. Envie JSON:

```bash
curl -X POST http://localhost:8000/api/v1/auth/token \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"api_key":"ifw_SUA_CHAVE_DE_INSTALACAO"}'
```

Resposta `200`:

```json
{"token_type":"Bearer","access_token":"1|TOKEN","expires_at":"2026-11-28T04:00:00+00:00"}
```

Todos os outros endpoints exigem `Authorization: Bearer TOKEN`. O token expira e deve ser obtido novamente pelo mesmo endpoint; não há refresh token. `DELETE /auth/token` revoga o token usado naquela requisição. Chave inválida, token ausente, vencido ou revogado retornam `401`.

As credenciais de instalação são administrativas: podem gerenciar projetos e catálogos globais, mas não leem nem operam documentos fiscais. Cada aplicação deve receber uma credencial própria, vinculada a um projeto e limitada a `read` ou `write`. Usuários humanos ou de MCP também recebem permissões por projeto; a API revalida os vínculos a cada requisição, então a revogação de acesso tem efeito sobre tokens já emitidos.

Crie um usuário e um projeto, conceda acesso e emita uma chave de integração. A chave é exibida uma única vez; guarde-a em um gerenciador de segredos:

```bash
php artisan fiscal:user:create "Operador MCP" mcp@example.invalid
php artisan fiscal:project:create "ERP Vendas" erp-vendas
php artisan fiscal:project:grant-user 1 2 operator
php artisan fiscal:project:key 1 "ERP Vendas" --user=2 --permission=read --permission=write
```

Vincule um CNPJ existente ao projeto com `php artisan fiscal:project:link-company {projeto} {cedente}`. O mesmo CNPJ pode estar autorizado em mais de um projeto; certificados, NSU e configuração fiscal pertencem ao cadastro do CNPJ. Clientes, produtos e naturezas de operação são próprios de cada projeto. A sequência fiscal continua compartilhada por CNPJ, ambiente e série. Cada NF-e/NFS-e emitida registra o projeto de origem.

As operações de gravação inferem o projeto quando a credencial tem acesso de escrita a um único projeto. Se houver mais de um, informe `X-Project-ID` com o ID autorizado. Leituras podem agregar projetos autorizados quando o cabeçalho não é enviado; os registros retornados preservam `project_id`. As consultas de notas recebidas também respeitam os projetos autorizados para o CNPJ.

Revogue acessos com `php artisan fiscal:project:grant-user {projeto} {usuário} revoke`, credenciais com `php artisan fiscal:project:key --revoke={id}` ou suspenda o projeto com `php artisan fiscal:project:status {projeto} inativo`. Lotes já aceitos são trabalho confirmado: revogar uma credencial impede novas chamadas, mas não cancela uma transmissão já em andamento. Suspender o projeto impede o worker de iniciar os próximos itens; uma chamada fiscal externa já iniciada pode terminar. Para rotacionar/revogar a chave de um usuário, use `fiscal:user:key {usuário}` ou `--revoke`. Registros anteriores à implantação do escopo ficam sem projeto e não são atribuídos automaticamente; sua eventual classificação deve ser tratada caso a caso.

### Nota sobre escala multi-projeto

A arquitetura atual utiliza **isolamento lógico por `project_id`** no mesmo banco de dados e **travas duráveis (`FiscalGuard`) particionadas por `cedente:{id}`**, compartilhando a sequência fiscal por CNPJ. Essa abordagem cobre com segurança múltiplos projetos e CNPJs sem adicionar complexidade de infraestrutura (sem bancos separados por cliente, sem fila/lock distribuído externo).

**Quando revisitar esta decisão (gatilhos objetivos):**
- **Contenção no mesmo CNPJ:** se vários projetos emitirem simultaneamente em alto volume para o mesmo `cedente_id` e a serialização passar a gerar fila relevante (considerar particionar também por `modelo` ou série).
- **Isolamento físico/contratual:** se algum cliente exigir banco de dados ou credenciais fiscais fisicamente segregados (subir instalação dedicada por cliente).
- **Múltiplos hosts/instâncias:** validar backend de cache compartilhado (ex.: Redis) e política de monitoramento das travas em `fiscal_guards`.

## Requisições e respostas

Use JSON UTF-8, `Accept: application/json`, documentos e códigos sem pontuação e datas `YYYY-MM-DD`. IDs são os retornados pela própria API. Valores monetários são números na entrada e podem ser strings decimais na resposta. Os documentos fiscais individuais vêm em `data`. A consulta de um cadastro por ID retorna o objeto diretamente. A paginação segue o formato Laravel, com `data`, `current_page`, `last_page` e URLs de navegação.

Todas as gravações de negócio, inclusive consultas fiscais via POST, exigem `Idempotency-Key` com 8 a 100 caracteres: letras, números, `_`, `.`, `:` ou `-`. Autenticação e revogação do token não exigem esse cabeçalho. Use uma chave nova por operação lógica e repita a mesma chave e o mesmo corpo ao repetir a chamada.

```bash
curl -X POST http://localhost:8000/api/v1/nfes/1/transmitir \
  -H 'Authorization: Bearer TOKEN' -H 'Content-Type: application/json' \
  -H 'Accept: application/json' -H 'Idempotency-Key: transmitir-nfe-0001' -d '{}'
```

A repetição concluída devolve o resultado gravado e `Idempotency-Replayed: true`. Corpo diferente com a mesma chave retorna `409`. A chave é isolada por projeto, operação e rota. Falha de comunicação ambígua conserva a operação pendente e impede repetição automática. A rota `POST /nfes/{nfe}/reconciliar` não substitui a recuperação do lock durável; quando uma operação ambígua mantém o lock, a consulta automática permanece bloqueada para evitar um segundo escritor concorrendo com uma resposta atrasada. Siga o procedimento operacional de `PLANO-LOCK-FISCAL.md`. Chamadas fiscais continuam serializadas por lock compartilhado.

Códigos HTTP: `200` sucesso, `201` cadastro/preparação, `202` lote aceito, `401` autenticação, `404` recurso/arquivo ausente, `409` conflito ou pendência, `422` validação/rejeição fiscal, `429` limite de chamadas, `502` falha HTTP do serviço fiscal, `504` timeout do WuzAPI e `500` falha inesperada. Rejeição fiscal não é autorização: examine também `status`, `codigo_retorno`, `motivo_retorno` ou `mensagens_erro` do documento. Erros de validação incluem `message` e `errors`.

## Preparar os cadastros

A sequência usual é: cadastrar municípios, empresa, configuração fiscal, certificado A1 e, para NF-e, configuração NF-e, alíquotas, cliente, produtos e natureza de operação. NF-e e NFS-e têm ambientes independentes por empresa.

Os catálogos aceitos em `/catalogos/{catalog}` são `municipios`, `empresas`, `clientes`, `produtos`, `naturezas-operacao` e `aliquotas-icms`.

| Método e caminho | Uso |
| --- | --- |
| `GET /catalogos/{catalog}` | Lista paginada; query `page` e `per_page` de 1 a 100 |
| `GET /catalogos/{catalog}/{id}` | Consulta um cadastro |
| `POST /catalogos/{catalog}` | Cria e retorna `201`, com `data.id` |
| `PUT /catalogos/{catalog}/{id}` | Substitui os campos editáveis; envie todos os campos obrigatórios |

O arquivo [catalogos.json](catalogos.json) lista cada campo e sua regra de validação. Campos não previstos são ignorados. Os cadastros não têm exclusão pela API, para preservar referências fiscais.

Município:

```json
{"codigo_ibge":"3550308","nome":"São Paulo","uf":"SP"}
```

Também é possível importar vários municípios de um JSON local contendo um array desses objetos:

```bash
php artisan fiscal:municipios /caminho/municipios.json
```

A tabela municipal começa vazia. Preencha com a referência IBGE da sua operação; a preparação fiscal valida a existência dos códigos cadastrados.

Empresa:

```json
{"razao_social":"EMPRESA EXEMPLO LTDA","cnpj":"12345678000195","ie":"110042490114","im":"1234","endereco":"Rua Exemplo","endereco_numero":"10","bairro":"Centro","cidade":"São Paulo","uf":"SP","cep":"01001000","regime_tributario":1,"nsu_habilitado":false,"nfe_nsu_habilitado":false}
```

`regime_tributario` do cadastro da empresa: `1` Simples, `2` Lucro Presumido, `3` Lucro Real. Esse campo é do motor de NFS-e e não substitui o CRT próprio da NF-e. `nsu_habilitado` habilita NFS-e; `nfe_nsu_habilitado` habilita NF-e. Ambas começam desabilitadas.

Cliente:

```json
{"razao_social":"CLIENTE EXEMPLO","cpf":"12345678901","indicador_ie":9,"logradouro":"Rua Exemplo","numero":"20","bairro":"Centro","cidade":"São Paulo","uf":"SP","cep":"01001000","codigo_municipio":"3550308"}
```

Use `cnpj` ou `cpf`. `indicador_ie`: `1` contribuinte, `2` isento, `9` não contribuinte. Contribuinte precisa de inscrição estadual compatível com a operação.

Produto:

```json
{"nome":"Produto exemplo","codigo_interno":"P001","ncm":"84713012","unidade":"UN","origem":0,"cst_csosn":"102","ativo":true}
```

Unidades: `UN`, `KG`, `G`, `L`, `ML`, `CX`, `PCT`, `M`, `M2`, `M3`, `PAR`, `PÇ`, `PC`. Origem aceita os códigos de mercadoria `0` a `8`. `cest` e `ean` são opcionais. `cst_csosn` do produto tem prioridade sobre o padrão da natureza. Alíquota interna do ICMS vem do catálogo por UF, não do produto.

Natureza de operação:

```json
{"nome":"Venda de mercadoria","cfop_dentro_estado":"5102","cfop_fora_estado":"6102","csosn_padrao":"102","cst_padrao":"00","movimenta_estoque":false,"exige_nota_referenciada":false,"exige_substituicao_tributaria":false,"exige_ipi":false,"ativo":true}
```

A instalação inclui cinco naturezas do motor original. Consulte os IDs via GET antes de usá-las. A flag `movimenta_estoque` é metadado fiscal; a API não mantém saldo nem lança movimentos no estoque de outra aplicação.

Alíquota interna:

```json
{"uf":"SP","aliquota_interna":18.00}
```

Este número é um exemplo de entrada. Configure o percentual aplicável à operação com o responsável fiscal. Não há alíquotas internas pré-carregadas. Regime Normal sem alíquota da UF bloqueia a preparação.

## Configuração fiscal e certificado

`GET /empresas/{empresa}/fiscal` consulta. `PUT` no mesmo caminho recebe:

```json
{"ambiente_nfse":"homologacao","codigo_municipio_ibge":"3550308","opSimpNac":"3","regApTribSN":"1","regEspTrib":"0"}
```

`ambiente_nfse`: `homologacao` ou `producao`. `opSimpNac`: `1` não optante, `2` MEI, `3` optante. `regApTribSN` admite `1`, `2`, `3` e é exigido na preparação da DPS 1.02 para ME/EPP. `regEspTrib` admite `0` a `6`. Município precisa existir no catálogo. Senha e caminho do certificado não são retornados.

`POST /empresas/{empresa}/certificado` recebe multipart, com `certificado` PFX/P12 até 2 MB e `senha`:

```bash
curl -X POST http://localhost:8000/api/v1/empresas/1/certificado \
  -H 'Authorization: Bearer TOKEN' -H 'Accept: application/json' \
  -H 'Idempotency-Key: certificado-empresa1-001' \
  -F 'certificado=@/caminho/certificado.pfx' -F 'senha=SENHA_DO_PFX'
```

Valida leitura, correspondência da chave privada e validade. Certificados antigos podem ser convertidos localmente para formato compatível com OpenSSL moderno. O CNPJ é extraído do certificado; se for diferente ou não identificado, o upload é bloqueado. Para aceitar conscientemente esse caso, repita com nova chave de idempotência e `-F 'aceitar_cnpj_divergente=1'`. O retorno mostra titular e validade; senha fica criptografada e o arquivo privado recebe permissão restrita.

`GET /empresas/{empresa}/nfe` consulta a configuração NF-e. `PUT` recebe:

```json
{"nfe_habilitada":true,"ambiente_nfe":"homologacao","crt":1,"serie":1,"natureza_operacao_padrao_id":1,"informacoes_complementares":"Texto opcional"}
```

CRT: `1` Simples Nacional, `2` Simples acima do sublimite, `3` Regime Normal, `4` MEI. Série de `1` a `999`. O ambiente NF-e não depende do ambiente NFS-e. Após iniciar NSU, a API bloqueia a troca do ambiente daquele tipo no cadastro, preservando a continuidade do cursor. Use instalações separadas para manter NSU de homologação e produção do mesmo CNPJ.

## NF-e

`POST /nfes` prepara um rascunho e retorna `201`. Não transmite e não consome número:

```json
{"empresa_id":1,"cliente_id":1,"natureza_operacao_id":1,"itens":[{"produto_id":1,"quantidade":2,"valor_unitario":50,"desconto":0}],"forma_pagamento":"17","a_prazo":false,"valor_frete":0,"modalidade_frete":9}
```

Itens: até 990; quantidade e unitário positivos, desconto não maior que o bruto do item. Para devolução, envie `chave_referenciada` com 44 dígitos quando exigida pela natureza. Formas de pagamento: `01` dinheiro, `02` cheque, `03` crédito, `04` débito, `15` boleto, `17` PIX, `18` transferência, `90` sem pagamento. Em venda a prazo, envie `a_prazo=true` e `parcelas:[{"vencimento":"2026-12-20","valor":100}]`; a soma deve fechar o total. Frete: modalidades `0`, `1`, `2`, `3`, `4`, `9`.

| Método e caminho | Entrada e resultado |
| --- | --- |
| `GET /nfes` | Lista paginada; `page`, filtro opcional `empresa_id` |
| `GET /nfes/{nfe}` | Documento, itens, pagamentos, parcelas e eventos |
| `PUT /nfes/{nfe}` | Mesmo corpo da criação; edita rascunho ou rejeição confirmada sem recibo/protocolo; preserva número, série e empresa |
| `POST /nfes/{nfe}/transmitir` | Corpo `{}`; reserva número, assina, transmite e persiste retorno |
| `POST /nfes/{nfe}/consultar-recibo` | Corpo `{}`; atualiza retorno assíncrono pelo recibo já salvo |
| `POST /nfes/{nfe}/reconciliar` | Corpo `{}`; consulta chave salva. Uma operação ambígua que mantém a trava durável pode bloquear esta rota; siga o procedimento de recuperação antes de reconciliar |
| `POST /nfes/{nfe}/cancelar` | `{"justificativa":"Motivo com pelo menos quinze caracteres"}`; retorna evento |
| `POST /nfes/{nfe}/carta-correcao` | `{"correcao":"Texto de correção com pelo menos quinze caracteres"}`; até 1000 caracteres, sequência calculada pelo motor |
| `GET /nfes/{nfe}/xml` | XML salvo, `application/xml` |
| `GET /nfes/{nfe}/danfe` | PDF derivado do XML salvo, `application/pdf` |
| `POST /empresas/{empresa}/nfe/consulta` | `{"chave":"44_DIGITOS","ambiente":"homologacao"}`; consulta remota sem criar nota local |

Estados: `rascunho`, `convertida`, `transmitindo`, `aguardando_retorno`, `autorizada`, `rejeitada`, `denegada`, `cancelada`. Após timeout, consulte/recupere a nota existente; não crie outro documento para substituir uma autorização ainda desconhecida. XML assinado e chave são salvos antes do envio; repetição confirmada conserva o documento e a numeração.

O cancelamento normal aplica a regra de 24 horas do motor e valida a autorização; o fisco decide a aceitação. Carta de correção não altera valores, impostos, partes ou data. As respostas incluem o código e o motivo reais do serviço. O motor extraído aceita CSOSN 102, 103, 300 e 400 e CST 00. Bloqueia os demais códigos e os cenários de ST, IPI e DIFAL não calculados; não implementa todos os cenários tributários de NF-e, NFC-e, CT-e ou MDF-e.

## Numeração e inutilização

`GET /empresas/{empresa}/nfe/numeracao?serie=1&ambiente=homologacao` retorna `proximo_numero` e `buracos`.

`PUT /empresas/{empresa}/nfe/numeracao` recebe:

```json
{"serie":1,"ambiente":"homologacao","ultima_nota_emitida":4500}
```

O próximo número passa a 4501. A sequência não retrocede sobre números usados ou reservados. Ajuste antes da primeira transmissão se a empresa já emitiu em outro sistema.

`POST /empresas/{empresa}/nfe/inutilizacoes` recebe:

```json
{"serie":1,"ambiente":"homologacao","numero_inicial":4501,"numero_final":4502,"justificativa":"Faixa sem utilização por falha operacional"}
```

Retorna o registro com status, protocolo e retorno fiscal. Números vinculados a notas existentes não podem ser inutilizados por esse endpoint.

## NFC-e modelo 65

Use `POST /nfces` ou `POST /nfes` com `"modelo":65`. A venda deve ser presencial, interna, à vista, a consumidor final não contribuinte, sem frete e sem referência a outra nota. O campo `cliente_id` é opcional para venda sem identificação quando permitida. A empresa usa o certificado, o CRT e o ambiente da configuração de NF-e. A série pode ser definida em `serie_nfce` ou herdada da configuração.

```json
{"empresa_id":1,"serie_nfce":1,"natureza_operacao_id":1,"itens":[{"produto_id":1,"quantidade":1,"valor_unitario":50}],"forma_pagamento":"01"}
```

Para cartões, envie `integracao` com `tpIntegra` igual a 1 (integrado) ou 2 (não integrado). Para PIX, o grupo é opcional. Exemplo de pagamento integrado com dados fictícios

```json
{"forma_pagamento":"03","integracao":{"tpIntegra":1,"CNPJ":"12345678000195","tBand":"01","cAut":"ABC123"}}
```

Use o ID retornado em `POST /nfes/{nfe}/transmitir`, `GET /nfes/{nfe}/xml` e `GET /nfes/{nfe}/danfe`. A impressão usa o DANFCE e o QR Code v3. A edição preserva o modelo. A janela local de cancelamento da NFC-e é de 30 minutos e a carta de correção é bloqueada. O fluxo contempla emissão normal online.

A numeração é independente por modelo, série, empresa e ambiente. Informe `modelo=65` na consulta de numeração, atualização e inutilização. O padrão desses endpoints é 55. A listagem `GET /nfes?modelo=65` filtra as NFC-e. Nos lotes, use `tipo` igual a `nfe` para os dois modelos.

### Converter uma venda de NFC-e para NF-e

Use `POST /nfces/{nfce}/converter-em-nfe` com o ID da NFC-e e o cabeçalho `Idempotency-Key`. A resposta `201` traz o rascunho da NF-e modelo 55 em `data`, com o vínculo interno `nfce_origem_id`. Transmita a nova nota por `POST /nfes/{id}/transmitir` após a conferência. A NF-e utiliza a série configurada para o modelo 55, a tributação recalculada e os produtos, quantidades, preços, descontos e pagamento da venda. A API verifica o total e o ambiente.

Para um rascunho de NFC-e sem tentativa de emissão ou uma NFC-e com cancelamento confirmado pela SEFAZ, envie `{"cliente_id":42}`. Se o cliente já estiver identificado, mantenha o mesmo ID ou envie `{}`. O rascunho original passa para `convertida` e fica indisponível para edição e transmissão. Uma NFC-e cancelada mantém o histórico fiscal.

Para uma NFC-e autorizada, use os dados abaixo somente se o cliente solicitar a troca antes da circulação da mercadoria e o cancelamento for permitido. O pedido pode **cancelar a NFC-e na SEFAZ**. A aplicação verifica o limite de 30 minutos e valida os dados da nova venda antes de solicitar o cancelamento.

```json
{
  "cliente_id": 42,
  "cancelar_nfce": true,
  "sem_circulacao": true,
  "justificativa": "Cliente solicitou a NF-e antes da retirada da mercadoria."
}
```

A API aguarda a confirmação do cancelamento para criar o rascunho. Se o retorno ficar pendente, consulte `POST /nfes/{id}/reconciliar` com o ID original. Após confirmar o estado `cancelada`, solicite a conversão com outra chave de idempotência e sem repetir o cancelamento. A mesma origem só pode gerar uma NF-e. Uma falha local posterior à confirmação da SEFAZ não desfaz o cancelamento.

A chave da NFC-e fica fora do grupo `NFref` da nova venda. Consulte a [orientação da Receita Estadual sobre o Ajuste SINIEF 29/2026](https://atendimento.receita.rs.gov.br/como-deve-ser-escriturada-a-nf-e-que-acoberta-concomitantemente-operacoes-com-nfc-e).

## NFS-e Nacional

| Preparação | Leiaute |
| --- | --- |
| `POST /nfses/1.01` | 1.01, NT 004 e NT 007 |
| `POST /nfses/1.02` | 1.02, NT 009 |
| `POST /nfses` | Compatibilidade com os clientes existentes. Produção usa 1.01 e homologação usa 1.02. |

Cada rota prepara, assina e valida a DPS contra o XSD correspondente. A resposta `201` inclui `data.id` e `data.versao_schema`. A transmissão é separada. As versões compartilham a sequência de DPS. A versão da nota é preservada na edição, transmissão, consulta, substituição e cancelamento. Em produção, a versão 1.01 usa a SEFIN em `/SefinNacional` e a 1.02 em `/v2`. A produção restrita usa o endereço único publicado para testes. A disponibilidade de cada versão na SEFIN depende do ambiente.

Exemplo de preparação de DPS

```json
{
 "empresa_id":1,"serie_dps":1,"competencia":"2026-11-01",
 "tomador":{"documento":"12345678901","nome":"CLIENTE EXEMPLO","logradouro":"Rua Exemplo","numero":"20","bairro":"Centro","codigo_municipio":"3550308","cep":"01001000"},
 "servico":{"descricao":"Serviço prestado","codigo_tributacao_nacional":"010701","codigo_tributacao_municipal":null,"codigo_nbs":"115061000","codigo_municipio_prestacao":"3550308"},
 "valor_servico":100,"iss_retido":false
}
```

Tomador admite `email`, `telefone`, `complemento`. Endereço não é substituído por um município ou CEP de demonstração. `numero` aceita número ou `S/N`/`SN`. Série de DPS de 1 a 49999. A numeração da DPS é automática por empresa, ambiente e série.

O preenchimento de IBS/CBS depende do enquadramento fiscal da operação. A API aceita a omissão do grupo para serviços comuns. Confira a obrigatoriedade aplicável ao emitente e à competência antes da transmissão.

```json
{"ibs_cbs":{"classificacao_tributaria":"CODIGO_DE_6_DIGITOS","situacao_tributaria":"CST_DE_3_DIGITOS","indicador_operacao":"CODIGO_DE_6_DIGITOS"}}
```

Consulte `GET /tabelas-fiscais/indicadores-operacao` e `GET /tabelas-fiscais/classificacoes` para escolher os códigos. O CST deve corresponder à classificação. Em 1.01 envie o indicador de operação sempre que declarar IBS/CBS. Em 1.02 envie o indicador somente quando o CST exigir tributação. A API posiciona CST, classificação, finalidade e destinatário conforme a versão. Para destinatário diferente, envie `destinatario` com os mesmos campos do tomador. Em 1.01 essa identificação exige IBS/CBS.

Na versão 1.02, empresas não optantes precisam enviar os tributos aproximados em valores ou percentuais. Exemplo de estrutura com valores ilustrativos

```json
{"tributos_aproximados":{"pTotTrib":{"pTotTribFed":"9.25","pTotTribEst":"0.00","pTotTribMun":"2.00"}}}
```

A emissão pelo prestador usa os campos abaixo. Os grupos aninhados seguem os nomes e formatos das tags dos [esquemas nacionais](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/). Envie códigos com zeros à esquerda como strings e use listas nos grupos repetíveis.

| Campo JSON | Grupo ou tag da DPS |
| --- | --- |
| `servico.tributacao_issqn`, `servico.pais_resultado` | `tribISSQN` (1, 3 ou 4) e `cPaisResult` |
| `servico.comercio_exterior`, `servico.evento`, `servico.obra`, `servico.informacoes_complementares` | `comExt`, `atvEvento`, `obra`, `infoCompl` |
| `descontos`, `tributos_federais`, `tributos_aproximados` | `vDescCondIncond`, `tribFed`, `totTrib` |
| `ajuste_base_calculo` | `vAjusteBC` em 1.02, inclusive ajustes por documentos |
| `ibs_cbs.consumo_pessoal`, `ibs_cbs.tributacao` | `indFinal` e campos adicionais de `gIBSCBS` |
| `ibs_cbs.imovel`, `ibs_cbs.bens_moveis`, `ibs_cbs.condominios` | `imovel`, `bensMoveis`, `condominios` |

Em 1.02 os subitens 99.02 a 99.05 geram DANFSe Especial v1.0. Exigem IBS/CBS e não admitem retenção de ISSQN. Para 99.03, informe a locação em `imovel.gLocacao` e a participação no valor da operação. Em 99.04.01, envie uma lista como `"bens_moveis":[{"cNCMBemMovel":"84713012","xNCMBemMovel":"Computador","qtdNCMBemMovel":1}]`. Em 99.05, informe o imóvel e as cobranças em `condominios.gCobranca`. As demais notas usam DANFSe padrão v2.1. O gerador usa as fontes disponíveis em `storage/app/private/nfse/fonts` (`arial.json`, `arialbd.json`, `micross.json` e arquivos de fonte associados). Sem elas o FPDF usa a fonte interna equivalente.

| Método e caminho | Entrada e resultado |
| --- | --- |
| `GET /nfses` | Lista paginada; `page`, filtro opcional `empresa_id` |
| `GET /nfses/{nfse}` | Dados e eventos; XML é obtido separadamente |
| `PUT /nfses/{nfse}` | Mesmo corpo da criação; reprepara DPS pendente/rejeitada, mantendo número, série e ambiente |
| `POST /nfses/{nfse}/transmitir` | Corpo `{}`; envia a DPS assinada para a SEFIN do ambiente histórico |
| `POST /nfses/{nfse}/consultar` | Corpo `{}`; consulta nota; sem chave, busca primeiro o ID da DPS para reconciliação |
| `POST /nfses/{nfse}/cancelar` | `{"motivo":"Motivo com pelo menos quinze caracteres","codigo_motivo":"9"}`; códigos aceitos `1`, `2`, `9` |
| `POST /nfses/{nfse}/substituir` | Mesmo corpo de criação mais `substituicao`, prepara outra DPS vinculada à original |
| `GET /nfses/{nfse}/xml` | XML autorizado; query `tipo=dps` para DPS original ou `tipo=assinado` para DPS assinada |
| `GET /nfses/{nfse}/danfse` | PDF local, inclusive com tarja de cancelamento/substituição quando aplicável |

Para substituir, acrescente `"substituicao":{"codigo_motivo":"99","motivo":"Descrição do motivo com quinze caracteres ou mais"}`. Códigos de substituição: `01`, `02`, `03`, `04`, `05`, `99`. A original deve estar autorizada e ter a mesma empresa e ambiente. O endpoint apenas prepara a substituta: transmita seu ID. A original só é marcada substituída após confirmação de autorização da nova nota. Repreparar uma substituta exige novamente o grupo `substituicao`.

Estados: `pendente`, `processando`, `autorizada`, `rejeitada`, `cancelada`, `substituida`. Erros HTTP 400/422 da transmissão são interpretados e preservados como rejeição fiscal. Outras falhas não autorizam reemissão automática. A aplicação não oferece provedores municipais fora do padrão Nacional nem adaptações adicionais não existentes no motor extraído.

<a id="encargos"></a>
## Encargos de mora e NF-e de débito

Todos os caminhos usam a base `/api/v1`. Autentique com Bearer da IFW e use `Idempotency-Key` em cada POST. A [solicitação de integração do CronusMTV2.0](cronusmtv2-encargos.md) detalha o tratamento de recebimentos no ERP.

### Registrar uma baixa

Envie `POST /encargos` somente depois de identificar o recebimento efetivo. No exemplo, uma parcela de R$ 100,00 teve R$ 40,00 de principal quitados. Os R$ 3,01 restantes do pagamento são encargos.

```json
{
  "empresa_id": 1,
  "tipo_documento": "nfe",
  "documento_id": 125,
  "recebimento_id": "REC-2026-001",
  "data_recebimento": "2026-12-15",
  "valor_original": "100.00",
  "valor_principal": "40.00",
  "valor_juros": "1.01",
  "valor_multa": "2.00",
  "valor_recebido": "43.01"
}
```

- Informe empresa e ID da nota original na IFW. São aceitos `nfe` (vendas, inclusive modelo 65 para registro) e `nfse` (serviço). A origem deve estar autorizada, ter chave e pertencer à empresa. Devoluções e notas de débito não são origens válidas.
- Use `recebimento_id` imutável, único na empresa, com até 100 caracteres alfanuméricos ou `_.:-`. Não reutilize mesmo após estorno. Duplicidade com outra chave HTTP retorna 409. Para recuperar o ID, consulte `GET /encargos?empresa_id=1&recebimento_id=REC-2026-001`.
- `data_recebimento` não pode ser futura. Informe valores em reais com até duas casas decimais, preferencialmente em strings. O principal liquidado assume `valor_original` quando omitido. O principal pode ser zero em recebimento exclusivo de encargos. Pelo menos um dos campos `valor_multa` e `valor_juros` deve ser positivo. O recebido precisa ser a soma do principal liquidado, multa e juros.
- O valor original de referência e a soma dos principais ativos registrados não podem exceder o total da venda ou o valor do serviço. O ERP deve controlar pagamentos anteriores sem encargos, abatimentos e o saldo real de cada parcela.
- No rateio de NF-e, a IFW prioriza `vItem` do XML conciliado com a nota. Na ausência desse campo, considera produtos menos descontos, com frete, seguro e outras despesas faturadas. Usa os valores locais quando faltam detalhes no XML. Divergência no total impede o rateio. A NFS-e tem posição única.
- A IFW distribui principal, juros e multa separadamente em centavos, com sobras pelos maiores restos e desempate pela ordem dos itens. Cada linha em `data.rateio` contém `item`, `peso`, `principal`, `juros`, `multa` e `total` dos encargos. Linhas sem encargos não geram item de débito.
- A resposta 201 traz o recebimento em `data`, com ID, regime cadastral, ambiente de origem, valores, rateio e situação. O regime da NF-e vem do CRT gravado na venda. Na NFS-e, o registro captura o regime da empresa no momento da baixa. O enquadramento não implica decisão automática de incidência.

### Despesas e saldos na NF-e

No cadastro da venda (`POST /nfes` ou `PUT /nfes/{id}`), informe `valor_frete`, `valor_seguro` e `outras_despesas` com até duas casas decimais. Para cada componente, escolha o total global ou os valores por item. A IFW distribui um total global pelo valor dos produtos após desconto. Quando há detalhamento, omissões valem zero e o total informado deve conferir com a soma dos itens. Confira a modalidade de frete. Atualize rascunhos antigos com despesas divergentes antes da transmissão para recalcular os itens e os impostos.

Na baixa, para limitar os itens elegíveis, envie `"itens_origem":[1,3]` ou `"saldos_itens":[{"item":1,"valor":"25.00"},{"item":3,"valor":"15.00"}]`. Ambos usam o número original na NF-e e são mutuamente exclusivos. Itens omitidos ficam de fora. A IFW abate devoluções locais autorizadas ligadas à chave pela proporção da quantidade do produto e desconta o principal ativo já alocado. A soma dos saldos deve cobrir o principal liquidado. Nenhum saldo informado pode exceder o disponível na IFW.

Informe os saldos líquidos já conciliados pelo ERP para devoluções externas ou ambíguas, pagamentos externos, acordos que excluam frete ou baixas antigas sem alocação do principal. Para cobrança exclusiva de encargos (`valor_principal=0`), a IFW considera a composição após devoluções sem descontar quitações anteriores. Indique em `saldos_itens` a parcela que sofreu mora quando diferir dessa composição.

### Uma baixa com várias notas

Em `POST /encargos`, substitua os campos da nota individual por `documentos` com 1 a 100 origens distintas da mesma empresa e ambiente. Informe o principal positivo de cada origem. A soma deve coincidir com `valor_principal` da baixa. Cada origem admite `valor_original` opcional, que assume o principal da parte. Para NF-e, as seleções de itens ficam dentro da respectiva origem.

```json
{
  "empresa_id": 8, "recebimento_id": "T7-BAIXA-812", "data_recebimento": "2026-12-15",
  "valor_principal": "1000.00", "valor_juros": "10.00", "valor_multa": "20.00", "valor_recebido": "1030.00",
  "documentos": [
    {"tipo":"nfe","documento_id":125,"valor_principal":"700.00"},
    {"tipo":"nfse","documento_id":93,"valor_principal":"300.00"}
  ]
}
```

A IFW distribui os encargos pelos principais de cada origem e depois pelos itens. O exemplo gera R$ 21,00 na venda e R$ 9,00 no serviço. A resposta 201 contém uma lista em `data`. Salve todos os IDs. A primeira parte conserva o identificador externo e as demais recebem identificadores derivados. Todas carregam `recebimento_grupo` com o identificador externo. Consulte o grupo com `GET /encargos?empresa_id=8&recebimento_id=T7-BAIXA-812`. Uma falha desfaz o grupo inteiro. Estorno, renegociação e preparação fiscal são individuais por ID. Partes sem centavo de encargo mantêm o principal e ficam fora das pendências.

A [especificação de rateio](rateio-encargos-nfe.md) inclui o exemplo com três itens, frete desigual e CSTs diferentes.

### Várias baixas independentes

Para registro em lote, envie `POST /encargos/lote` com `itens` contendo de 1 a 100 objetos de uma única nota cada. A execução é síncrona e atômica. Uma falha impede a gravação do lote. A resposta 201 contém os registros em `data`.

### Consultar e corrigir

`GET /encargos` e `GET /encargos/pendentes` são paginados com 20 registros. Os filtros são `empresa_id`, `ambiente`, `competencia` (AAAA-MM do recebimento), `tipo_documento`, `documento_id`, `recebimento_id` e `situacao` (ativo, estornado ou renegociado). A rota de pendentes exibe somente ativos com encargos positivos sem nota vinculada. Confira também `status_nota` na lista geral para rascunhos e rejeições.

`GET /encargos/resumo` aceita os mesmos filtros e considera os ativos por padrão. Retorna quantidade, quantidade sem nota, principal e totais separados de multa, juros, encargos e recebido por empresa, competência, ambiente e tipo de origem.

`POST /encargos/{encargo}/estornar` recebe `{"motivo":"Baixa desfeita pelo operador"}`. Para corrigir uma baixa, use `POST /encargos/{encargo}/renegociar` com `motivo` e `novo` contendo o corpo completo da nova baixa, outra referência externa e a mesma origem. O motivo deve ter 15 a 255 caracteres. A operação registra usuário, horário e histórico. Se o novo registro falhar, o anterior continua ativo.

São permitidos estorno e renegociação sem ajuste existente, com rascunho sem número ou após cancelamento fiscal confirmado. A transmissão de um rascunho de encargo desfeito é bloqueada. Se já houve tentativa de transmissão, reconcilie o estado fiscal antes da correção. A API não cancela automaticamente a nota nem emite ajuste inverso.

### Preparar e transmitir

`POST /nfes/{nfe}/nota-debito` usa o ID da venda modelo 55 com cliente identificado. Envie `{"encargo_id":901,"confirmar_tributacao":true}` se o XML já tiver IBS/CBS. Para itens sem o grupo, informe alíquotas conferidas com o responsável fiscal. O exemplo abaixo é ilustrativo para uma baixa rateada em dois itens.

```json
{
  "encargo_id": 901,
  "confirmar_tributacao": true,
  "tributacao_itens": [
    {"item":1,"cst":"000","c_class_trib":"000001","ibs_uf":"0.10","ibs_mun":"0.00","cbs":"0.90"},
    {"item":2,"cst":"000","c_class_trib":"000001","ibs_uf":"0.10","ibs_mun":"0.00","cbs":"0.90"}
  ]
}
```

Informe apenas itens com encargos positivos e sem IBS/CBS no XML. Use percentuais nominais de 0 a 100, com até quatro casas decimais, conferidos pelo responsável fiscal. A IFW verifica a combinação de CST e classificação no [catálogo local](../resources/classificacoes-encargos-nfe.json), recorte da [tabela da SVRS](https://dfe-portal.svrs.rs.gov.br/CFF/ClassificacaoTributaria) consultada em 20/12/2026. Confira a vigência antes da implantação e atualize o catálogo e o OpenAPI juntos quando a tabela mudar.

| CST | Declaração em `tributacao_itens` se a origem não tiver o grupo |
| --- | --- |
| `000` | Informe `item`, `cst`, `c_class_trib`, `ibs_uf`, `ibs_mun` e `cbs`. |
| `200` | Informe os mesmos campos. A IFW aplica a redução da classificação por tributo, inclusive redução total. |
| `410` | Informe apenas `item`, `cst` e `c_class_trib`. A participação financeira permanece no débito. |
| `510` e `515` | Além dos campos de `000`, inclua os três percentuais em `"diferimento":{"ibs_uf":"50.00","ibs_mun":"50.00","cbs":"50.00"}`. Em `515` a redução precede o diferimento. |

O XML da origem prevalece. A IFW rejeita sobreposição manual, redução divergente e classificação ausente ou incompatível. Casos como CST 400 sem classe habilitada no recorte, monofásicos, compras governamentais ou grupos especiais sem suporte retornam 422. A baixa permanece registrada e a IFW não prepara um ajuste parcial para a nota.

A resposta 201 contém o novo rascunho de NF-e em `data`, com `encargo_id` e `dados_debito`. Só pode existir um ajuste por encargo. O XML usa `finNFe=6`, `tpNFDebito=04`, data do recebimento e referência à chave e ao item original. Até 2026, IBS/CBS não são somados a `vItem`. A partir de 2027, o valor do encargo informado é o total já recebido com tributos. A IFW calcula a base por item e exige que os tributos arredondados fechem o total. Se houver diferença de centavos, a preparação é recusada para conferência.

Use `POST /nfes/{novo_id}/transmitir` com `{}` só após revisar o rascunho. A numeração é reservada nessa etapa. A produção exige `FISCAL_DEBITO_ENCARGOS_PRODUCAO=true`, venda com XML de origem e empresa configurada em produção. O padrão é desativado. A variável vale para toda a instalação. Aplique o cache de configuração e reinicie os workers após alterar o ambiente. Antes de habilitar, valide o caso com a contabilidade e na SEFAZ de homologação. A [regra técnica da NF-e](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/RegrasDeValida%C3%A7%C3%A3o.html) não define sozinha a obrigatoriedade para cada empresa.

A rota `POST /nfses/{nfse}/nota-debito` recebe `encargo_id` e devolve 409 com código `NFSE_DEBITO_INDISPONIVEL` para um vínculo ativo válido. Os XSD nacionais instalados ainda aceitam apenas a NFS-e regular. Não há emissão nem reserva de DPS. O registro financeiro continua disponível.

### Acompanhar o débito

`GET /encargos/{encargo}` traz o ID da nota de débito, estado fiscal e conciliação local após autorização. A comparação usa empresa, chave do débito e mês do recebimento. A CBS usa o valor apurado dos débitos importados. O IBS soma as variações do débito aberto e extinto. A diferença é o observado menos o esperado no documento. Valores ausentes são nulos. O ambiente de produção é comparado à CBS beta e a homologação aos arquivos de teste. Os dados são parciais e informativos.

Use o ID do ajuste autorizado nas rotas normais de XML, DANFE e WhatsApp. Para separar vendas e ajustes na listagem, use `GET /nfes?finalidade=venda` ou `GET /nfes?finalidade=debito_encargo`.

## Apuração assistida de IBS e CBS

Consulte o [manual de endpoints e configuração](tributos.md) para usar `/empresas/{empresa}/tributos`. A CBS admite coleta assíncrona de créditos, débitos, pagamentos e recolhimentos. O IBS recebe extratos em JSON ou ZIP em homologação.

Para ler o resultado, consulte `GET /empresas/{empresa}/tributos/saldos?tributo=cbs&competencia=2026-11`. Para ver a origem, use `GET /empresas/{empresa}/tributos/creditos` com os mesmos filtros. O valor observado é informativo. Veja as [regras de apropriação e utilização](creditos-ibs-cbs.md).

## WhatsApp via WuzAPI

O [guia do WhatsApp no README](../README.md#whatsapp) inclui configuração, pareamento, exemplos de envio com curl e diagnóstico de falhas.

Cada instalação usa uma sessão de usuário do WuzAPI. Configure `WUZAPI_URL` com a base da instância e `WUZAPI_TOKEN` com o token de usuário. Use HTTPS para instâncias remotas. `WUZAPI_TIMEOUT` tem padrão de 30 segundos. O envio é manual e independente da autorização fiscal. Cada POST exige `Idempotency-Key` e todas as rotas exigem autenticação.

| Método e caminho | Uso |
| --- | --- |
| `POST /whatsapp/conectar` | Corpo `{}`. Inicia a conexão. |
| `GET /whatsapp/qr` | Obtém `data.qr_code` para pareamento. Mantenha o QR Code privado. |
| `GET /whatsapp/status` | Retorna `data.conectado` e `data.autenticado`. |
| `POST /whatsapp/mensagens` | `{"telefone":"5511999999999","mensagem":"Pedido pronto"}` |
| `POST /nfes/{nfe}/whatsapp` | Envia NF-e ou NFC-e autorizada. |
| `POST /nfses/{nfse}/whatsapp` | Envia NFS-e com XML autorizado. |

Para cada anexo, informe `{"telefone":"5511999999999","formato":"pdf","legenda":"Sua nota"}`. Use `xml` para enviar o XML. O telefone inclui o código do país e contém apenas dígitos. Confirme o destinatário antes de enviar dados fiscais. A confirmação do WuzAPI retorna `data.id`. Se houver timeout ou resposta inconclusiva, confira a conversa antes de iniciar outra operação.

## NSU, documentos recebidos e eventos

Habilite o tipo desejado no cadastro da empresa e instale seu certificado.

| Método e caminho | Entrada e resultado |
| --- | --- |
| `GET /empresas/{empresa}/nsu/{tipo}` | Cursor e situação; `tipo` é `nfe` ou `nfse`; `data:null` antes da primeira sincronização |
| `POST /empresas/{empresa}/nsu/{tipo}/sincronizar` | Corpo `{}`; executa um ciclo e devolve seu estado |
| `GET /empresas/{empresa}/recebidas/{tipo}` | Lista paginada das notas materializadas; query `page` |
| `GET /recebidas/{tipo}/{id}` | Nota recebida e eventos vinculados |
| `GET /recebidas/{tipo}/{id}/xml` | XML recebido; pode ser resumo, conforme disponibilidade no serviço |
| `GET /recebidas/{tipo}/{id}/pdf` | DANFE/DANFSe; resumo NF-e sem XML completo não gera DANFE |
| `POST /recebidas/nfe/{recebida}/manifestar` | `{"tipo":"210210","justificativa":"Texto opcional conforme o tipo"}` |
| `GET /empresas/{empresa}/dfe/{tipo}` | Lista paginada dos envelopes originais, incluindo eventos; query `page` |
| `GET /dfe/{id}/conteudo` | NF-e: XML; NFS-e: envelope JSON original com XML compactado em `ArquivoXml` |

Manifestação NF-e: `210200` confirmação, `210210` ciência, `210220` desconhecimento, `210240` operação não realizada. Esta última exige justificativa de 15 a 255 caracteres. O motor impede trocar uma manifestação definitiva.

O cursor só avança após processar a página. Envelopes são arquivados criptografados antes da interpretação; um envelope inválido continua disponível para diagnóstico e impede avançar a página. Eventos NF-e ficam também no arquivo DFe. NFS-e materializa eventos e atualiza a situação das recebidas.

NF-e respeita pelo menos 60 minutos entre ciclos, incluindo ausência de novos documentos; NFS-e respeita pelo menos um minuto entre chamadas de ciclo. Ambas limitam páginas e fazem pausas. Chamar o endpoint durante a espera devolve o estado atual sem consultar o fisco. Não há endpoint para retroceder cursor.

Consulta de nota e DPS da NFS-e usa SEFIN; distribuição NSU usa ADN/contribuintes. Os destinos são definidos em `config/integracoes.php`, sem URL arbitrária no payload.

## Tabelas fiscais

`GET /tabelas-fiscais/{tabela}` retorna `data` com os códigos da versão embarcada. Valores de `{tabela}`: `cst`, `classificacoes`, `indicadores-operacao`, `tributacao-nacional`, `nbs`, `ufs`. As chaves dos mapas são os códigos. Essas tabelas são atualizadas junto do produto. Municípios e alíquotas internas usam os catálogos configuráveis.

## Lotes

`POST /lotes` recebe:

```json
{"tipo":"nfse","acao":"transmitir","itens":[1,2,3]}
```

Tipos: `nfe`, `nfse`, `nfe_recebida`, `nfse_recebida`. Ação `transmitir` aceita apenas `nfe` e `nfse`, já preparadas. Ação `pdf` aceita os quatro tipos e gera um ZIP dos documentos. Até 100 IDs distintos. Retorna `202` com `data.id`.

| Método e caminho | Uso |
| --- | --- |
| `GET /lotes` | Lista paginada; query `page` |
| `GET /lotes/{lote}` | Estado e resultados por documento |
| `GET /lotes/{lote}/arquivo` | ZIP privado após conclusão de lote PDF |

Estados: `pendente`, `processando`, `concluido`, `concluido_com_erros`, `falha`. Resultados registram ID e estado; falhas registram a classe de referência. Consulte o documento individual para sua resposta fiscal. Não reenvie um lote inteiro porque um item falhou; consulte e reconcilie os itens afetados.

Configure um worker para processar a fila padrão, inclusive a geração de PDF disparada após NFS-e autorizada:

```bash
php artisan queue:work --queue=default --tries=1 --timeout=300
```

Configure `retry_after` da conexão de fila acima do timeout do worker, por exemplo 660 segundos. Enquanto outra operação mantém o lock, o lote permanece pendente e retorna à fila a cada 15 segundos; monitore lotes pendentes para detectar contenção prolongada. Uma exceção não tratada marca o lote como falha. Se um worker morrer durante um lote, o registro `processando` é intencional: exige conferência dos itens, sem retomada automática que possa retransmitir uma nota. Divida lotes demorados em grupos menores.

O timeout do job de lote é 300 segundos e pode prevalecer sobre a opção do worker. O padrão de 90 segundos para `REDIS_QUEUE_RETRY_AFTER` e `BEANSTALKD_QUEUE_RETRY_AFTER` é insuficiente para esse job: se usar uma dessas conexões, configure o respectivo valor acima do timeout efetivo, com margem. Para SQS, ajuste o prazo de visibilidade na própria fila. Confirme o comportamento no backend escolhido antes de colocá-lo em operação.

HTTP, lotes e sincronização NSU usam um controle durável no banco além do lock temporário de cache, configurado por `FISCAL_LOCK_SECONDS` (mínimo 600 segundos). O controle durável não expira automaticamente; falhas inesperadas e processos interrompidos podem mantê-lo ocupado. Em instalações com múltiplos processos ou servidores, todos devem compartilhar o banco e o armazenamento de cache compatível com locks atômicos. Não libere o controle por edição direta do banco: isso pode permitir sobreposição com processo ainda ativo ou transmissão já recebida pelo fisco.

## Operações pendentes e recuperação

`php artisan fiscal:inspecionar-trava` informa se existe trava, quando foi criada e seu identificador de conferência. A inspeção não comprova se o executor parou. O comando administrativo `fiscal:liberar-trava` exige esse identificador, operador, motivo, referência, `--executor-parado` e `--fisco-conferido`; ele verifica alguns estados pendentes, usa comparação da trava observada e registra auditoria na mesma transação da liberação. Essas opções são **declarações do operador**: o sistema não comprova automaticamente quiescência, identidade do operador nem resultado no fisco. Não as informe sem verificação real.

O comando não libera se encontrar operação de API, lote, nota ou determinados eventos ainda em processamento. As consultas de reconciliação via POST também permanecem bloqueadas pela trava: o fluxo de reconciliação com o controle ocupado não foi implementado. Não edite registros manualmente para contornar o bloqueio. Consulte o responsável fiscal e mantenha a versão fora de produção até o fluxo completo ser implementado e testado.

`GET /operacoes?page=1` lista ID, caminho, chave de idempotência, estado, HTTP e horários. Estados: `processing` e `complete`. Não retorna certificados, senhas ou corpos das operações.

Após timeout, consulte a nota por ID, recibo ou reconciliação. Com o resultado externo confirmado, o administrador pode finalizar o registro de idempotência:

Para um lote interrompido, consulte o lote e seus resultados já registrados, depois consulte individualmente cada documento e seu estado fiscal. Um lote em `processando` não é reexecutado automaticamente. Não conclua que um item não foi enviado apenas porque não há resultado local: confirme com o serviço fiscal antes de decidir qualquer nova transmissão. Investigue o worker e o lock antes de retomar operações; conserve os registros para auditoria.

```bash
php artisan fiscal:resolver-operacao 15 /caminho/resultado-confirmado.json --http=200
```

Esse comando apenas grava o JSON de resposta para futuras repetições da mesma chave. Não altera nem transmite documentos. Uma nova tentativa de negócio usa outra chave somente quando a situação fiscal estiver esclarecida.

## Configurações do servidor

| Item | Configuração |
| --- | --- |
| Nome e endereço do produto | `APP_NAME`, `APP_URL` |
| Ambiente e diagnóstico | `APP_ENV`, `APP_DEBUG=false` em produção |
| Criptografia | `APP_KEY` gerada por `key:generate`, preservada nos backups |
| Banco | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Cache e lock entre processos | `CACHE_STORE=database` por padrão; use banco/cache compartilhado entre todas as instâncias |
| Fila | `QUEUE_CONNECTION=database` por padrão, worker e `retry_after` em `config/queue.php` |
| Logs | `LOG_CHANNEL`, `LOG_LEVEL`; mantenha logs privados |
| Duração do Bearer token | `FISCAL_TOKEN_MINUTES=60`, mínimo 1 |
| Limite por instalação | `FISCAL_REQUESTS_PER_MINUTE=120`; login limitado a 5/minuto por IP |
| Duração do lock | `FISCAL_LOCK_SECONDS=600`, mínimo 600 |
| Agendamento NSU | `FISCAL_NSU_SCHEDULE=false`; `true` habilita ciclo por hora |
| Fallback de ambiente NFS-e | `NFSE_NACIONAL_AMBIENTE=homologacao`; documentos usam o ambiente salvo por empresa/nota |
| Timeout NFS-e | `NFSE_NACIONAL_TIMEOUT=30` de 1 a 60 segundos; conexão `NFSE_NACIONAL_CONNECT_TIMEOUT=10` de 1 a 30 |
| Retry NFS-e | `NFSE_NACIONAL_RETRY=2`, de 0 a 2; transporte limita repetição de chamadas não idempotentes |
| Páginas por ciclo NFS-e | `NFSE_NACIONAL_NSU_MAX_PAGINAS=10`, de 1 a 10 |
| Pausa NFS-e | `NFSE_NACIONAL_NSU_INTERVALO_MS=1000`, mínimo 1000 ms |
| Intervalo NF-e | `NFE_NSU_INTERVALO_MINUTOS=60`, mínimo 60 |
| Páginas NF-e | `NFE_NSU_MAX_PAGINAS=10`, de 1 a 10 |
| Pausa NF-e | `NFE_NSU_PAUSA_MS=1000`, mínimo 1000 ms |
| WhatsApp | `WUZAPI_URL`, `WUZAPI_TOKEN` e `WUZAPI_TIMEOUT=30` (1 a 60 segundos) |
| Timeout SEFAZ | 40 segundos no gateway SOAP da NF-e e NFC-e |
| Leiautes e destinos oficiais | `config/nfse_nacional.php`, `config/integracoes.php` e biblioteca NFePHP; não são campos livres da API |

Após editar variáveis de ambiente em produção, execute `php artisan config:cache` e reinicie os workers com `php artisan queue:restart`. O timezone da aplicação segue `config/app.php`; datas/hora JSON usam o offset indicado no valor.

Para sincronizar NSU manualmente:

```bash
php artisan fiscal:sincronizar-nsu
php artisan fiscal:sincronizar-nsu --empresa=1
```

Para executar os agendamentos, configure o cron do usuário da aplicação:

```cron
* * * * * cd /caminho/ifwapi && php artisan schedule:run >> /dev/null 2>&1
```

O scheduler também remove tokens expirados diariamente. `GET /up` é o health check público do Laravel e fica fora do prefixo `/api/v1`.

## Contrato e validação

[openapi.json](openapi.json) relaciona os métodos, parâmetros, exemplos e autenticação para importação em ferramentas de API. [routes.json](routes.json) é a relação exportada das rotas implementadas. [catalogos.json](catalogos.json) contém as regras completas dos campos cadastrais.

A suíte automatizada usa banco SQLite descartável, certificado gerado em teste e respostas fiscais simuladas. Ela não comprova credenciamento nem autorização real dos serviços. Antes de usar produção, valide suas operações no ambiente de homologação com dados e certificado da instalação.
