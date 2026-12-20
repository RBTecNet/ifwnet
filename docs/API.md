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

## Requisições e respostas

Use JSON UTF-8, `Accept: application/json`, documentos e códigos sem pontuação e datas `YYYY-MM-DD`. IDs são os retornados pela própria API. Valores monetários são números na entrada e podem ser strings decimais na resposta. Um documento individual vem em `data`; paginação segue o formato Laravel, com `data`, `current_page`, `last_page` e URLs de navegação.

Todas as gravações de negócio, inclusive consultas fiscais via POST, exigem `Idempotency-Key` com 8 a 100 caracteres: letras, números, `_`, `.`, `:` ou `-`. Autenticação e revogação do token não exigem esse cabeçalho. Use uma chave nova por operação lógica e repita a mesma chave e o mesmo corpo ao repetir a chamada.

```bash
curl -X POST http://localhost:8000/api/v1/nfes/1/transmitir \
  -H 'Authorization: Bearer TOKEN' -H 'Content-Type: application/json' \
  -H 'Accept: application/json' -H 'Idempotency-Key: transmitir-nfe-0001' -d '{}'
```

A repetição concluída devolve o resultado gravado e `Idempotency-Replayed: true`. Corpo diferente com a mesma chave retorna `409`. A chave é isolada por projeto, operação e rota. Falha de comunicação ambígua conserva a operação pendente e impede repetição automática. A rota `POST /nfes/{nfe}/reconciliar` não substitui a recuperação do lock durável; quando uma operação ambígua mantém o lock, a consulta automática permanece bloqueada para evitar um segundo escritor concorrendo com uma resposta atrasada. Siga o procedimento operacional de `PLANO-LOCK-FISCAL.md`. Chamadas fiscais continuam serializadas por lock compartilhado.

Códigos HTTP: `200` sucesso, `201` cadastro/preparação, `202` lote aceito, `401` autenticação, `404` recurso/arquivo ausente, `409` conflito ou pendência, `422` validação/rejeição fiscal, `429` limite de chamadas, `502` falha HTTP do serviço fiscal e `500` falha inesperada. Rejeição fiscal não é autorização: examine também `status`, `codigo_retorno`, `motivo_retorno` ou `mensagens_erro` do documento. Erros de validação incluem `message` e `errors`.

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

Unidades: `UN`, `KG`, `G`, `L`, `ML`, `CX`, `PCT`, `M`, `M2`, `M3`, `PAR`, `PÇ`, `PC`. Origem aceita os códigos de mercadoria `0` a `8`. `cest` e `ean` são opcionais. `cst_csosn` do produto têm prioridade sobre o padrão da natureza. Alíquota interna do ICMS vem do catálogo por UF, não do produto.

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

`ambiente_nfse`: `homologacao` ou `producao`. `opSimpNac`: `1` não optante, `2` MEI, `3` optante. `regApTribSN` admite `1`, `2`, `3` e é opcional; só é escrito no XML quando aplicável. `regEspTrib` admite `0` a `6`. Município precisa existir no catálogo. Senha e caminho do certificado não são retornados.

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

Estados: `rascunho`, `transmitindo`, `aguardando_retorno`, `autorizada`, `rejeitada`, `denegada`, `cancelada`. Após timeout, consulte/recupere a nota existente; não crie outro documento para substituir uma autorização ainda desconhecida. XML assinado e chave são salvos antes do envio; repetição confirmada conserva o documento e a numeração.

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

## NFS-e Nacional

`POST /nfses` prepara e assina uma DPS, reservando sua numeração própria. Retorna `201` sem transmitir:

```json
{
 "empresa_id":1,"serie_dps":1,"competencia":"2026-11-01",
 "tomador":{"documento":"12345678901","nome":"CLIENTE EXEMPLO","logradouro":"Rua Exemplo","numero":"20","bairro":"Centro","codigo_municipio":"3550308","cep":"01001000"},
 "servico":{"descricao":"Serviço prestado","codigo_tributacao_nacional":"010701","codigo_tributacao_municipal":null,"codigo_nbs":"115061000","codigo_municipio_prestacao":"3550308"},
 "valor_servico":100,"iss_retido":false
}
```

Tomador admite `email`, `telefone`, `complemento`. Endereço não é substituído por um município ou CEP de demonstração. `numero` aceita número ou `S/N`/`SN`. Série de DPS de 1 a 49999. A numeração da DPS é automática por empresa, ambiente e série.

O grupo opcional de IBS/CBS recebe classificação, situação e indicador da operação:

```json
{"ibs_cbs":{"classificacao_tributaria":"CODIGO_DE_6_DIGITOS","situacao_tributaria":"CST_DE_3_DIGITOS","indicador_operacao":"CODIGO_DE_6_DIGITOS"}}
```

Substitua os marcadores pelos códigos das tabelas fiscais do endpoint abaixo. O motor declara os códigos e o serviço nacional calcula os valores. O grupo precisa corresponder ao enquadramento fiscal da operação. Homologação usa o adaptador `nt009_20261124`, com `indDest` na raiz; produção mantém `v1.01`. A atualização desses adaptadores é feita no código/configuração da versão do produto.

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
| Timeout SEFAZ | 60 segundos no gateway NF-e |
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
