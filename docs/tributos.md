# Consulta de IBS e CBS pela IFW Fiscal API

Use este guia para integrar um ERP, PDV ou sistema contábil à apuração assistida. O caminho mais curto para validar o cliente é [importar os exemplos](#exemplos). Para consultar a Receita, siga a [configuração da CBS](#receita).

**Referência em 20/12/2026.** Este módulo é de leitura e conciliação. A API não transmite ajustes, não gera DARF, não compensa tributos e não solicita ressarcimento. Os saldos são informativos e parciais. Para interpretar as regras fiscais, consulte o [guia independente de IBS e CBS](creditos-ibs-cbs.md) ou a [versão em PDF](../output/pdf/creditos-ibs-cbs.pdf).

| Fonte | O que já é possível fazer | Requisitos externos |
| --- | --- | --- |
| CBS pela Receita | Solicitar e acompanhar créditos, débitos, pagamentos e recolhimentos do adquirente. Download e importação após a conclusão. | Credencial Receita Integra autorizada para a matriz, saída HTTPS e endereço de armazenamento autorizado. |
| CBS por arquivo | Importar o JSON de retorno da API v2, inclusive em um ZIP com um JSON. | Arquivo do recurso correto. A importação local dispensa OAuth. |
| IBS por arquivo | Importar lançamentos da conta corrente do CGIBS, inclusive arquivos divididos em partes. | Arquivos do portal ou da homologação no leiaute do MOC v1.10. Ambiente local `homologacao`. |

O [manual do CGIBS](https://cgibs.gov.br/apuracao-assistida-do-ibs) descreve o arquivo, mas não confirma uma rota de download em produção no contrato consultado. A IFW ainda não solicita arquivos de IBS ao CGIBS automaticamente. As credenciais da Receita são usadas apenas para CBS.

## 1. Preparar o servidor

1. Instale as dependências do `composer.lock`. A aplicação utiliza cURL, JSON, BCMath, OpenSSL e ZIP. Confira as extensões no PHP da CLI e do servidor HTTP.
2. Preserve a `APP_KEY` da instalação. Ela protege credenciais e arquivos brutos gravados no banco. Os dados normalizados são consultáveis, portanto restrinja e proteja o banco e os backups.
3. Aplique as migrations em um banco próprio. Elas criam `tributo_credenciais`, `tributo_coletas` e `tributo_registros`. Em ambiente novo, siga o [início rápido](../README.md#inicio).
4. Use cache compartilhado entre os processos. Configure o [agendador](#agendador) ou acompanhe os tíquetes manualmente.
5. Publique a API com HTTPS e `APP_DEBUG=false`. Não registre corpos que contenham credenciais ou dados de contribuintes.

```bash
composer install --no-interaction
composer check-platform-reqs --no-dev
php artisan migrate --no-interaction
php artisan route:list --path=tributos --no-interaction
php artisan schedule:list --no-interaction
```

### Limites para arquivos

A IFW aceita até **8 MiB** por envio e até 8 MiB de conteúdo descompactado no total. O download automático da CBS também tem limite de 8 MiB. O servidor pode impor limites menores. Para receber o máximo pelo HTTP, verifique `upload_max_filesize=8M`, `post_max_size=12M` ou superior e o limite do proxy. Dimensione a memória e os tempos de execução para leitura, validação, criptografia e persistência dos JSONs. As importações manuais são síncronas.

### Dependências de rede

A coleta da CBS usa `api.receitafederal.gov.br` na porta 443. Libere também a saída HTTPS para os hosts oficiais de armazenamento usados no seu ambiente. A IFW recusa redirecionamentos, URLs com usuário, esquemas diferentes de HTTPS e portas diferentes de 443. O download recebe uma URL assinada e não leva o Bearer da Receita.

Subdomínios de `receitafederal.gov.br` e `serpro.gov.br` já são aceitos para o download. Se a Receita utilizar outro domínio, a coleta indica o host bloqueado sem expor o link assinado. Confirme a procedência fora da IFW antes de adicionar o nome exato em minúsculas ao `.env`. Não use caminhos, protocolos, IPs internos ou curingas. Vários hosts podem ser separados por vírgula.

```dotenv
CBS_HOSTS_DOWNLOAD=
```

Com configuração em cache, execute `php artisan config:cache --no-interaction` após a alteração. Retome o mesmo tíquete com `POST /coletas/{coleta}/atualizar`. Este módulo não depende de webhook público, worker de fila, WuzAPI, certificado A1 de emissão ou cadastro NSU para ler os créditos. Para conciliação por chave, as notas recebidas precisam já estar no banco.

## 2. Identificar a empresa e autenticar o cliente

Todas as rotas exigem o token **da IFW**. Obtenha-o em `POST /api/v1/auth/token` conforme o [README](../README.md#inicio). A chave da instalação dá acesso às empresas da instalação. Use ambientes e instalações separados quando precisar de isolamento entre clientes.

- `EMPRESA` é o ID local devolvido pelo cadastro. Consulte `GET /api/v1/catalogos/empresas`. Não envie o CNPJ no lugar do ID.
- O CNPJ da empresa deve ter 14 dígitos. A IFW usa os oito primeiros para identificar a raiz. Configure a coleta uma vez por raiz, preferencialmente pelo cadastro da matriz. Não some resultados de matriz e filial para a mesma raiz.
- A IFW guarda resultados por cadastro, raiz e ambiente. Trocar a raiz cadastrada não move o histórico. A aplicação impede coletas remotas simultâneas do mesmo recurso na mesma raiz e ambiente.
- `homologacao` é o padrão. Para CBS beta, informe `producao_beta` tanto na configuração quanto na sincronização e nos filtros de leitura. O ambiente dos documentos emitidos pela empresa é independente.
- Todo POST e PUT de negócio precisa de `Idempotency-Key`, entre 8 e 100 caracteres. Uma repetição da mesma intenção usa a mesma chave, caminho e conteúdo. Para uma nova consulta manual de situação, use uma chave nova. Repetir uma chave concluída devolve a resposta gravada.

Os exemplos usam Bash, curl e jq na raiz do repositório. Defina `TOKEN` conforme o início rápido ou cole o Bearer da IFW ao executar o bloco. Ajuste a base local ao endereço do servidor.

```bash
API=http://localhost:8000/api/v1
read -rs -p 'Bearer da IFW: ' TOKEN
echo
EMPRESA=1
BASE="$API/empresas/$EMPRESA/tributos"
AMBIENTE=homologacao

tributos_get() {
  curl --fail-with-body -sS -H "Authorization: Bearer $TOKEN" \
    -H 'Accept: application/json' "$BASE/$1"
}

tributos_json() {
  curl --fail-with-body -sS -X "$1" "$BASE/$2" \
    -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
    -H 'Content-Type: application/json' -H "Idempotency-Key: $3" \
    --data-binary @-
}

tributos_get "status?ambiente=$AMBIENTE" | jq '.data'
```

<a id="exemplos"></a>
## 3. Testar sem chamadas externas

**Use um banco de desenvolvimento descartável.** Os dois exemplos contêm dados sintéticos de raiz `12345678`. A importação grava registros reais na instalação escolhida. Não carregue esses arquivos em um ambiente com dados fiscais oficiais.

Crie ou selecione, na instalação descartável, uma empresa com CNPJ `12345678000195`. O [exemplo de cadastro](../README.md#cadastros) usa esse número. Ajuste `EMPRESA` e `BASE` no bloco anterior. Execute este teste antes de cadastrar credenciais externas ou com o mesmo `ni_consumidor` fictício do JSON.

```bash
curl --fail-with-body -sS "$BASE/importar" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Idempotency-Key: exemplo-cbs-001' \
  -F 'tributo=cbs' -F 'recurso=creditos' -F 'ambiente=homologacao' \
  -F 'arquivo=@tests/Fixtures/cbs-creditos.json'

curl --fail-with-body -sS "$BASE/importar" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Idempotency-Key: exemplo-ibs-001' \
  -F 'tributo=ibs' -F 'partes=1' -F 'ambiente=homologacao' \
  -F 'arquivo=@tests/Fixtures/ibs-movimentos.json'

tributos_get 'saldos?tributo=cbs&competencia=2026-11' |
  jq '.data.tributos.cbs.saldo_credor_observado'
tributos_get 'saldos?tributo=ibs&competencia=2026-12' |
  jq '.data.tributos.ibs.saldo_credor_observado'
```

Em banco vazio, cada consulta retorna `"450.00"`. A [CBS](../tests/Fixtures/cbs-creditos.json) traz uma posição com R$ 450 disponíveis na simulação. O [IBS](../tests/Fixtures/ibs-movimentos.json) traz três lançamentos, dos quais R$ 750 passam a não utilizados e R$ 300 são consumidos. **São dois tributos diferentes.** A IFW não os compensa entre si.

<a id="receita"></a>
## 4. CBS com a Receita Federal

### Obter e guardar credenciais por empresa

No [Portal de Serviços da Receita](https://servicos.receitafederal.gov.br/), selecione o contribuinte ou a representação autorizada para a matriz. Acesse **Negócios → Controle de Acesso → Gerar Credencial de Acesso para API**. Na área de chaves secretas, gere a credencial, informe identificação e validade e guarde o Client ID e o Client Secret. Confira as [orientações do Receita Integra](https://docs-integrarfb.estaleiro.serpro.gov.br/gerando_credenciais/) e a [autorização do procurador](https://www.gov.br/receitafederal/pt-br/assuntos/noticias/2026/novembro/receita-federal-libera-acesso-as-novas-apis-de-apuracao-da-cbs).

| Campo no PUT | Como preencher |
| --- | --- |
| `ambiente` | `homologacao` ou `producao_beta`. Cada ambiente possui configuração própria. |
| `client_id` | Identificador OAuth da Receita, até 512 caracteres |
| `client_secret` | Segredo OAuth da Receita, até 2.048 caracteres |
| `ni_consumidor` | CPF de 11 ou CNPJ de 14 dígitos, em string, do titular da credencial. Deve corresponder ao campo `niConsumidor` do arquivo, inclusive quando há procurador. |

O exemplo abaixo lê os campos sem eco e envia o JSON pela entrada padrão. Desative o rastreamento de comandos do terminal. As credenciais da Receita ficam no servidor IFW. Não as inclua no aplicativo de PDV.

```bash
read -rs -p 'Client ID: ' RFB_ID
echo
read -rs -p 'Client Secret: ' RFB_SECRET
echo
read -rs -p 'CPF ou CNPJ do titular: ' RFB_NI
echo
printf '%s\n' "$RFB_ID" "$RFB_SECRET" "$RFB_NI" |
  jq -Rn --arg ambiente "$AMBIENTE" \
    '{ambiente:$ambiente,client_id:input,client_secret:input,ni_consumidor:input}' |
  tributos_json PUT credenciais/cbs cbs-config-001
unset RFB_ID RFB_SECRET RFB_NI
tributos_get "status?ambiente=$AMBIENTE" | jq '.data'
```

`configurada=true` confirma o cadastro local. A primeira sincronização testa a credencial na Receita. O status não consome cota nem revela os segredos. Para renovar, envie um novo PUT completo com outra chave. Finalize coletas em andamento antes de trocar o Client ID.

### Solicitar uma coleta

```bash
COLETA=$(jq -nc --arg ambiente "$AMBIENTE" \
  '{ambiente:$ambiente,tributo:"cbs",recurso:"creditos"}' |
  tributos_json POST sincronizar cbs-creditos-001 | jq -er '.data.id')

tributos_get "coletas/$COLETA" | jq '.data'
```

Uma abertura aceita retorna HTTP **202** e o ID local. A IFW obtém o token em `https://api.receitafederal.gov.br/token` pelo fluxo OAuth 2.0 Client Credentials. Ela abre o recurso da raiz com `urlRetorno` vazia, acompanha a situação, solicita a URL temporária e importa o arquivo validado. O cliente não precisa manipular tíquetes, URLs assinadas ou tokens do provedor.

| Campo `recurso` | Resultado |
| --- | --- |
| `creditos` | Posições de créditos, padrão quando o corpo é `{}` |
| `debitos` | Posições de débitos e saldo devedor |
| `pagamentos` | Itens da composição de DARF registrados como pagamentos |
| `recolhimentos` | Itens de recolhimentos na condição de adquirente |

Abra uma coleta por recurso desejado, com chaves diferentes. O POST não aceita seleção de período histórico na Receita. A competência é filtro das leituras locais.

<a id="agendador"></a>
### Acompanhar o processamento

O agendador consulta os tíquetes pendentes a cada minuto quando o horário de `proxima_consulta` chega. Ele acompanha até 25 por execução. Não abre pedidos novos por conta própria. A integração consumidora decide quando solicitar uma nova janela.

Em desenvolvimento, use `php artisan schedule:work --no-interaction`. Em produção, se o cron do Laravel já estiver configurado, basta conferir `php artisan schedule:list --no-interaction`. Caso contrário, agende uma única execução por minuto.

```cron
* * * * * cd /caminho/ifwapi && php artisan schedule:run --no-interaction >> /dev/null 2>&1
```

Para processar os pedidos vencidos no agendamento, execute `php artisan fiscal:atualizar-apuracoes --no-interaction`. Para antecipar a consulta de um tíquete específico ou retomar uma falha de download, use a rota abaixo. O POST atualiza o tíquete existente e não abre outra coleta.

```bash
printf '{}' | tributos_json POST "coletas/$COLETA/atualizar" "atualiza-$COLETA-01"
tributos_get "coletas/$COLETA" | jq '.data | {status, registros, erro, proxima_consulta}'
```

### Janela e cota

- A IFW contabiliza localmente até quatro aberturas por Client ID e recurso por dia, somando cadastros e ambientes com a mesma credencial. O contador local muda à meia-noite de São Paulo e inclui tentativas de abertura. O provedor também aplica seus limites e pode contabilizar outros sistemas. Use `GET /status` para ver `aberturas_restantes`.
- A Receita pode levar até quatro horas para processar. O arquivo fica disponível por até 48 horas após a conclusão, respeitada a validade da URL. A IFW consulta novamente após dois minutos durante o processamento e após cinco minutos em falhas temporárias. Após quatro horas sem conclusão local, confira `falha_download` e retome manualmente.
- Quando existe consulta concluída nos últimos três meses, o retorno é incremental, limitado aos últimos oito dias. Caso contrário, começa no primeiro dia do mês corrente. Para reduzir lacunas, solicite os recursos necessários diariamente e monitore a última coleta concluída.
- Um retorno vazio mantém as posições anteriores. Se um arquivo se perder, a próxima janela pode não repor os registros. Recupere o tíquete ou importe o arquivo original quando disponível.

Fontes oficiais da CBS: [fluxo assíncrono](https://docs.receitafederal.gov.br/apuracao-cbs/guiaapiassincrona.html), [créditos](https://docs.receitafederal.gov.br/apuracao-cbs/credito.html), [situação](https://docs.receitafederal.gov.br/apuracao-cbs/situacao-solicitacao.html), [download](https://docs.receitafederal.gov.br/apuracao-cbs/download.html) e [limites](https://docs.receitafederal.gov.br/apuracao-cbs/faq.html).

## 5. Importação manual e formato do IBS

Use `POST /importar` com `multipart/form-data` e `Idempotency-Key`. O campo de arquivo é `arquivo`. Informe `tributo=cbs` ou `tributo=ibs`. O retorno HTTP 201 representa uma importação local concluída. `data.registros` indica quantos registros foram inseridos ou atualizados, sem contar duplicatas e revisões antigas.

**CBS.** Use o arquivo de retorno da API v2 compatível com o [esquema do recurso](../resources/apuracao/). Envie `recurso` igual a `creditos`, `debitos`, `pagamentos` ou `recolhimentos`. Não envie `partes`. A raiz deve corresponder à empresa. Se houver credencial cadastrada nesse ambiente, o titular também precisa coincidir. Na coleta automática, a IFW verifica ainda o tíquete. A tabela e o exemplo oficiais de pagamento RAD usam data simples no vencimento, enquanto o schema prevê data e hora. O leitor aceita as duas formas.

**IBS.** Entre no [Portal do CGIBS](https://cgibs.gov.br/portal-de-servicos) com a autorização apropriada e selecione o contribuinte. Obtenha os extratos da conta corrente da operação disponíveis para sua habilitação. O contrato adotado é o dos anexos do [MOC de integração v1.10](https://cgibs.gov.br/upload/arquivos/202609/23171119-moc-api-apuracao-assistida-ibs-v1-10-23092026.pdf).

- Envie `ambiente=homologacao`, `tributo=ibs` e `partes` entre 1 e 100. O recurso implícito do IBS é `movimentos`.
- Para um único JSON, informe `partes=1`. Para um conjunto, reúna todos os JSONs da solicitação em um único ZIP, sem ZIPs aninhados, diretórios ou arquivos auxiliares. Informe em `partes` o total esperado conforme o aviso do CGIBS. A IFW compara o total declarado com as entradas recebidas e depende do operador para informar a quantidade correta.
- Verifique os nomes distintos em `header.nomearquivo` e a quantidade em `header.parametrosgeracao.qtdoperacoes`. Cada operação em `header.operacoes` precisa identificar a raiz cadastrada como fornecedora ou adquirente. O arquivo de exemplo usa raízes de oito dígitos.
- Cada lançamento de `extrato_cc.lista` precisa de ID, `MOV`, `DTH_LANCTO` com fuso e sete valores monetários, inclusive os zerados. A [amostra do IBS](../tests/Fixtures/ibs-movimentos.json) mostra a grafia de todos os campos. Preserve valores negativos.
- A mesma operação pode estar em várias partes. A IFW identifica cada movimento por operação e lançamento. Um conflito entre registros de mesma identidade interrompe a importação inteira. O sistema não valida o hash acumulado externo do CGIBS.

```bash
curl --fail-with-body -sS "$BASE/importar" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Idempotency-Key: ibs-remessa-742-01' \
  -F 'tributo=ibs' -F 'ambiente=homologacao' -F 'partes=2' \
  -F 'arquivo=@/caminho/remessa-742.zip'
```

Importe somente arquivos provenientes de canal confiável. O módulo confere estrutura e vínculo cadastral, mas não comprova que um arquivo enviado manualmente foi emitido pelo órgão. Arquivos e downloads da mesma empresa, ambiente e recurso alimentam a mesma base. Use `fonte` e `coleta_id` para rastrear a última alteração aplicada.

## 6. Consultar os resultados

Todos os caminhos abaixo são relativos a `/api/v1/empresas/{empresa}/tributos`. Use GET para leitura local. As listagens retornam a paginação padrão do Laravel com `data`, `current_page`, `last_page` e `total`.

| Caminho | Retorno |
| --- | --- |
| `/status` | Configuração e cota local de CBS por ambiente |
| `/coletas` | Histórico por empresa e ambiente. Filtro opcional `tributo` e páginas de 20 registros. |
| `/coletas/{coleta}` | Estado, fonte, recurso, horários e eventual erro do ID local, inclusive beta |
| `/creditos` | Posições CBS e lançamentos do IBS que alteram créditos |
| `/debitos` | Posições CBS e lançamentos do IBS que alteram débitos |
| `/pagamentos` | Composição de pagamentos CBS por DARF e sequência |
| `/recolhimentos` | Composição dos recolhimentos CBS como adquirente |
| `/movimentos` | Todos os lançamentos do IBS, inclusive recursos financeiros |
| `/saldos` | Totais separados por tributo e recurso em `data.tributos` |
| `/conciliacao` | Créditos e correspondência da chave com NF-e ou NFS-e recebida da empresa |

### Filtros e unidades

Para as sete consultas de dados, use `ambiente`, `tributo`, `competencia=AAAA-MM` e `chave`. A chave é textual, com até 100 caracteres. As listagens de dados também aceitam `page` e `per_page` de 1 a 100 itens por página, com padrão 20. O resumo considera todos os registros filtrados, independentemente da paginação.

```bash
tributos_get "saldos?ambiente=$AMBIENTE&tributo=cbs&competencia=2026-11" |
  jq '.data.tributos.cbs'
tributos_get "creditos?ambiente=$AMBIENTE&tributo=cbs&per_page=20&page=1" |
  jq '.data[] | {chave, competencia, valores, coleta_id}'
tributos_get 'movimentos?tributo=ibs&competencia=2026-12' |
  jq '.data[] | {chave, detalhes, valores}'
tributos_get 'conciliacao?tributo=cbs&chave=35261112345678000199550010000000011000000010' |
  jq '.data[] | {documento_localizado, nfe_recebida_id, nfse_recebida_id}'
```

A conciliação verifica a existência de uma chave no cadastro de recebidas daquela empresa. Uma NF-e resumida também pode ter chave. O resultado não compara valores do XML, regime de tributação, autorizações ou eventos posteriores. Os modelos de recebidas não trazem ambiente por registro. Verifique se a origem dos documentos é compatível com a coleta antes de considerar o vínculo válido. Uma ausência pode indicar atraso no NSU, outra filial ou outra espécie de documento.

### Como interpretar o saldo

Exemplo reduzido de `data.tributos.cbs` para o arquivo de demonstração.

```json
{
  "tipo": "posicoes",
  "cobertura": "parcial",
  "registros": 1,
  "ultima_atualizacao": "2026-12-03T17:00:00.000000Z",
  "saldo_credor_observado": "450.00",
  "saldo_liberado_para_uso": null,
  "totais": {
    "creditos": {
      "apurado": "1000.00",
      "aApropriar": "250.00",
      "apropriado": "750.00",
      "utilizado": "300.00",
      "saldoCredor": "450.00"
    }
  }
}
```

- **CBS.** Use `saldoCredor` informado pelo provedor. A IFW preserva a posição mais recente por competência, origem, tipo e chave. Não desconte novamente o que foi utilizado ou objeto de pedido de ressarcimento. A competência vem de `pa`, inclusive na composição dos DARFs.
- **IBS.** Os itens são variações com sinal. A competência é o mês local de `DTH_LANCTO`. Com filtro mensal, `saldo_credor_observado` é a variação de `CREDITO_NAO_UTILIZADO` no mês. Sem filtro, é a soma dos movimentos importados. Um histórico incompleto pode produzir valor negativo. Confirme o saldo inicial e os demais períodos antes de comparar com o portal.
- **Precisão.** Valores monetários são strings em reais com ponto decimal. Use decimal exato. `null` indica falta de posição para o cálculo ou ausência de determinação fiscal. `"0.00"` representa um valor observado igual a zero.
- **Cobertura.** `sem_dados` indica ausência de registros no filtro. `parcial` indica que existem dados, sem garantia de cobertura integral. `ultima_atualizacao` é o instante mais recente da fonte, em UTC. Consulte `concluida_em` na coleta para saber quando a IFW importou o arquivo.
- **Utilização.** `saldo_liberado_para_uso` permanece `null`. O resumo não decide a elegibilidade de créditos nem o valor a pagar. Não some IBS e CBS para compensação e não subtraia pagamentos de um saldo devedor já atualizado.

## 7. Diagnóstico e recuperação

| Estado ou resposta | Próxima ação |
| --- | --- |
| `abrindo` | A solicitação foi preparada localmente. Aguarde a resposta da Receita. O agendador marca aberturas interrompidas há mais de dez minutos como `incerta`. |
| `pendente` | Consulte `proxima_consulta` e `erro`. Deixe o cron atuar ou use o POST de atualização. |
| `concluida` | Consulte saldos e detalhes. Zero registros novos pode representar uma janela vazia, uma cópia ou uma revisão antiga. |
| `falha_download` | Verifique o host, a credencial, o titular, o esquema e o tamanho. Atualize o mesmo ID após a correção. |
| `erro` ou `expirada` | O provedor rejeitou a abertura ou encerrou o processamento. Revise a causa e a cota antes de abrir um novo pedido. |
| `incerta` | Verifique a situação no provedor e em `GET /api/v1/operacoes` antes de usar uma nova chave. Não há repetição automática do POST de abertura. |
| HTTP 401 / 404 | Valide o Bearer da IFW, a empresa e o ID da coleta. Uma empresa não consulta coletas de outra. |
| HTTP 409 / 429 | Confira a chave de idempotência, eventuais coletas em andamento e a cota do recurso. |
| HTTP 413 / 422 | Verifique o tamanho no proxy e no PHP, os campos, as credenciais, o ambiente, o CNPJ e o arquivo. |
| HTTP 502 / 504 | Verifique conectividade e credenciais. Consulte as coletas e as operações antes de reenviar. |

Um HTTP 200 no acompanhamento indica que a IFW respondeu. Confira sempre `data.status`. Se a operação HTTP ficou em `processing`, siga o [procedimento administrativo](../README.md#recuperacao) após reconciliar o resultado.

### Validação da instalação

```bash
vendor/bin/phpunit tests/Feature/TributosApiTest.php
php artisan migrate:status --no-interaction
php artisan schedule:list --no-interaction
```

A suíte local simula a Receita. Antes de integrar dados reais, valide uma coleta em produção restrita com uma credencial autorizada, compare o saldo com o portal e teste o reprocessamento de um arquivo. O contrato importável está em [OpenAPI](openapi.json), grupo **Apuração IBS e CBS**.
