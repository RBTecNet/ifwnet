# Plano de evolução e validação da IFW Fiscal API

- Atualizado em: 2026-12-03
- Estado: retomado em 2026-12-03 para implementar isolamento por projeto e validar localmente; homologação e implantação dependem de ambiente e cenários definidos.
- Requisito atualizado: um ou vários CNPJs e projetos; projetos autorizados podem compartilhar o mesmo CNPJ e sua sequência fiscal, com origem da nota identificada por projeto.
- Diretriz informada: priorizar maturação e testes locais simulados; VPS, certificado real e amostra em sistema real ficam para etapa posterior.
Referência observada: branch `main`, commit `8b9eccc` — `feat: cria API fiscal independente com autenticacao e documentacao`.

## Objetivo e regra de acompanhamento

Preparar uma versão avaliável para uso fiscal controlado, com testes reproduzíveis, concorrência e recuperação verificadas, homologação dos cenários suportados e procedimentos operacionais comprovados. A aprovação é limitada aos cenários realmente demonstrados; uma suíte verde não comprova prontidão para produção.

- Use `[ ]` para pendente e `[x]` somente quando o critério estiver comprovado.
- Ao concluir cada item, acrescente data, comando ou referência à evidência e resultado; nunca marque como concluído por suposição.
- Antes de pausar, atualize a seção **Retomada** com situação, próximo passo exato, bloqueios e evidências. Preserve arquivos de trabalho e alterações preexistentes.
- Registre falhas, testes ignorados, decisões e limitações; não coloque credenciais, certificados ou dados fiscais sensíveis neste documento.

## Estado conhecido e evidências anteriores

- [x] Patch local criado para aguardar lock no job de lote e usar `fiscal.lock_seconds` também no job e na sincronização NSU; ainda requer revisão e testes de integração mais fortes.
- [x] Referência ao diretório inexistente `tests/Unit` removida de `phpunit.xml` para permitir execução da suíte.
- [x] Execução anterior: 22 testes e 109 asserções passaram com SQLite em memória e integrações fiscais simuladas; o Pint passou nos três arquivos PHP alterados e `git diff --check` passou. Os resultados correspondem ao estado observado naquela execução e devem ser refeitos após novas alterações.
- [x] Contenção reproduzida com worker Laravel e fila de banco em teste: antes do patch, o lote terminava em `falha`; depois, progrediu após liberação do lock. Uma exceção simulada resultou em falha do lote.
- [x] Confirmar cenário local de concorrência entre processos independentes e cache de banco compartilhado; outros backends e múltiplos hosts não foram verificados.
- [ ] Tratar ou aceitar formalmente o risco de expiração: o lock é finito e não é renovado automaticamente.
- Alterações locais observadas: `app/Console/Commands/InstallFiscal.php`, `app/Console/Commands/SyncNsu.php`, `app/Jobs/ProcessFiscalBatch.php`, `docs/API.md`, `phpunit.xml` e `tests/Feature/FiscalApiTest.php`. Arquivos não rastreados: `docker/`, este plano, `tests/Feature/FiscalBatchProcessTest.php`, `tests/Feature/FiscalBatchQueueTest.php` e `tests/Support/`. O `vendor/` foi instalado e um `.env` foi criado em execução anterior; não presumir que permaneçam inalterados.
- Ambiente real de implantação e banco externo: **desconhecidos**. Branch `main` não comprova o destino dos dados. Autenticação, credenciais, concorrência fiscal e operação externa são de risco alto.

### Verificação local de 2026-11-28

- `php artisan test`, com `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `DB_URL` vazio, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, chave de teste e configuração local do OpenSSL: **PASS**, saída 0, 22 testes e 109 asserções. Integrações fiscais continuam simuladas; um teste configura fila de banco no SQLite em memória.
- `composer check-platform-reqs --no-dev`: **PASS**, saída 0 para os requisitos de plataforma informados.
- `vendor/bin/pint --test`: **FAIL**, saída 1; apontou formatação em `NsuController.php`, `CatalogController.php`, `NfeController.php`, `NfseController.php`, `FiscalApiTest.php` e `routes/api.php`. São problemas observados antes desta verificação; não foram corrigidos aqui.
- `git diff --check`: **PASS**, saída 0 para o diff rastreado; arquivos não rastreados exigem verificação separada.
- Essas execuções não demonstram cache compartilhado entre processos, homologação fiscal ou prontidão operacional. O isolamento foi explicitado para os testes; o ambiente de implantação continua desconhecido.

### PHP corrigido para testes isolados

- A imagem local `ifwnet-php-test:8.4.28` foi construída a partir de `docker/php-test.Dockerfile`, com PHP 8.4.28 e extensões BCMath, GD, SOAP e ZIP. A imagem base está fixada por digest no Dockerfile.
- `php vendor/bin/phpunit --do-not-cache-result` na imagem, com rede desabilitada, projeto em montagem somente leitura, storage e cache temporários, SQLite em memória e chave de teste: **PASS**, saída 0, 22 testes e 109 asserções.
- O PHP CLI padrão do host continua sendo o Herd Lite 8.4.1; não foi atualizado. A imagem é somente para testes locais, não uma implantação de produção. Revise avisos de segurança e atualize o digest antes de uma implantação.
- A suíte dessa execução foi executada com o `.env` existente, montado somente para leitura, e variáveis de teste explícitas. A seção seguinte registra a execução posterior em cópia sem `.env`.

### Cópia temporária sem `.env`

- Em 2026-11-28, o teste de instalação falhou em cópia isolada sem `.env`: retornou código 1 após tentar criar o arquivo. O instalador verificava `base_path('.env')`, ignorando o diretório de ambiente configurado para o teste.
- O instalador passou a respeitar `environmentPath()`; o teste usa um diretório falso e restaura a configuração anterior. Na mesma cópia sem `.env`, com PHP 8.4.28, SQLite em memória e rede desabilitada, a suíte passou: **22 testes, 109 asserções**, saída 0; verificou-se ao final que `.env` não foi criado na raiz da cópia.
- Uma segunda execução excluiu `vendor/`, instalou as dependências do `composer.lock` com Composer 2.8.12 e `--no-scripts` em uma cópia temporária, validou requisitos de plataforma e executou a suíte: **22 testes, 109 asserções**, saída 0, sem criar `.env`. A instalação precisou de rede para baixar pacotes; as respostas fiscais continuaram simuladas.
- O procedimento de teste sem rede, usando `vendor/` existente, está em `docker/TESTES.md`. A evidência posterior de cache compartilhado entre processos consta na seção seguinte.

### Worker e lock entre processos

- Em 2026-11-28, `tests/Feature/FiscalBatchProcessTest.php` criou um banco SQLite temporário exclusivo, aplicou suas migrations e utilizou tabelas de fila e cache de banco compartilhadas. Um processo segurou o lock da instalação enquanto outro executou `queue:work --once`: o lote permaneceu pendente e o job voltou à fila. Uma chamada HTTP recebeu 409 e o comando NSU em outro processo informou contenção. Após liberar o lock, outro worker processou o lote; não houve job com falha.
- A suíte completa no contêiner PHP 8.4.28, sem rede e em cópia temporária sem `.env`, passou: **23 testes, 124 asserções**, saída 0. Pint passou no novo arquivo antes das últimas asserções.
- Escopo da evidência: processos independentes no mesmo contêiner, SQLite e cache de banco; o item do lote usa um ID inexistente e termina em `concluido_com_erros`. Não houve transmissão fiscal, múltiplos hosts, teste de expiração ou interrupção abrupta de worker.

### Recuperação e riscos operacionais

- Em execução posterior, `FiscalBatchQueueTest` confirmou que um lote já em `processando` não é executado novamente, e que um lock de cache em memória pode ser adquirido por outro proprietário após expirar; o proprietário antigo não libera o novo lock. Isso simula estados e passagem do tempo, não uma queda real de worker.
- `FiscalApiTest` confirmou replay e conflito de idempotência e, com exceção simulada, que uma resposta 500 mantém a operação em `processing` e a mesma chave recebe 409 sem repetir o controlador. O teste não prova que houve envio externo nem seu resultado.
- Suíte em contêiner PHP 8.4.28, SQLite em memória e rede desabilitada: **26 testes, 139 asserções**, saída 0. `composer audit --locked --no-interaction`: saída 0, nenhum aviso de segurança encontrado no banco consultado; não avalia o PHP, SO ou todas as possíveis vulnerabilidades.
- Observado em `config/queue.php`: Redis e Beanstalkd têm `retry_after=90` por padrão, inferior ao timeout de 300 segundos do job de lote; a documentação orienta configurar valores adequados. O backend de implantação é desconhecido e essa configuração não foi alterada automaticamente.
- Pint geral permanece com falhas de formatação preexistentes em seis arquivos. A expiração do lock pode permitir sobreposição após seu prazo; sua mitigação definitiva continua pendente.

### Interrupção real do worker com transmissão simulada

- `FiscalBatchProcessTest::test_worker_interrompido_durante_transmissao_simulada_nao_reenvia` iniciou um worker separado em banco SQLite temporário. Uma ação substituta, sem acesso a rede, registrou a tentativa simulada e aguardou; o teste encerrou o próprio worker com sinal 9 e confirmou que o lote permaneceu `processando` e a nota `transmitindo`.
- Para não esperar o prazo real de `retry_after`, o teste ajustou `reserved_at` somente no banco temporário. Outro worker consumiu o job e a nota permaneceu com uma tentativa. Isso demonstra comportamento de retomada do estado local, não o resultado de uma transmissão fiscal real nem uma queda em todos os pontos possíveis.
- A suíte completa em contêiner sem rede e sem `.env`: **27 testes, 150 asserções**, saída 0. O fixture de worker exige ambiente de teste e banco temporário com prefixo específico.
- Em verificação posterior, o mesmo teste também encerrou um worker logo após reservar o job e antes do processamento: lote ficou `pendente`, com zero tentativas; após antecipar o prazo no banco de teste, outro worker prosseguiu até a transmissão simulada. Um teste separado confirmou que resultados parciais permanecem e que um job de lote concluído não chama novamente a ação simulada. Não comprova o resultado fiscal externo nem a recuperação automática de um lote interrompido.
- Suíte posterior: **28 testes, 161 asserções**, saída 0 em PHP 8.4.28 isolado; após formatação do fixture, os dois testes de processo passaram novamente com 30 asserções. Pint passou nos arquivos de teste selecionados.

### Lote parcialmente processado e expiração do lock

- Em execução posterior, o teste de processo simulou dois itens: o primeiro retornou autorização simulada e teve resultado persistido; durante o segundo, o worker foi encerrado. A reapresentação do job preservou o resultado e não incrementou as tentativas de nenhum item. O lote permaneceu em `processando`; não há aqui prova de recuperação operacional completa ou de autorização fiscal externa.
- No mesmo teste, enquanto o worker estava ativo, a expiração do lock foi antecipada **somente no banco SQLite temporário**. Outro proprietário adquiriu o lock com o worker ainda em execução. O risco de sobreposição após o vencimento está demonstrado; o teste não prova sua mitigação.
- Suíte no contêiner PHP 8.4.28, sem rede e sem `.env`: **28 testes, 168 asserções**, saída 0. Pint passou nos três arquivos de teste selecionados; `git diff --check` passou para os arquivos rastreados.

## Escopo

### Fazer

- [ ] Revisar o patch existente e estabelecer linha de base.
- [ ] Tornar os testes reproduzíveis e isolados.
- [ ] Verificar concorrência, interrupção, idempotência, recuperação e operação.
- [ ] Planejar e executar homologação fiscal somente com alvo e cenários autorizados.
- [ ] Avaliar segurança, adequação do produto e limites fiscais com evidências.

### Não fazer sem definição e autorização específicas

- [ ] Não usar bancos, filas, certificados ou serviços fiscais reais como ambiente de teste por suposição.
- [ ] Não executar ações destrutivas, rotação de credenciais, implantação ou transmissão fiscal sem identificar alvo, impacto e autorização aplicável.
- [ ] Não implementar multitenancy, novos documentos fiscais ou ampliação tributária sem requisitos e validação fiscal próprios.
- [ ] Não descartar alterações existentes, trocar branch ou promover release automaticamente.

## Situação por fase

| Fase | Situação em 2026-11-28 | Ponto principal pendente |
| --- | --- | --- |
| 0 — Linha de base | Parcial | Revisão integral do diff e mapeamento dos invariantes. |
| 1 — Testes reproduzíveis | Parcial | Resolver dependência de OpenSSL do host, CI e falhas de estilo preexistentes. |
| 2 — Concorrência | Parcial; risco confirmado | Revisar `docs/ANALISE-CONCORRENCIA-FISCAL.md` e `docs/PLANO-LOCK-FISCAL.md`; decidir tratamento da expiração, espera prolongada e backend definitivo. |
| 3 — Recuperação | Parcial | Comprovar recuperação de lote interrompido após conclusão de alguns itens e simular resposta externa ausente. |
| 4 — Homologação fiscal | Não iniciada | Definir empresa, ambiente, certificado, credenciamento e cenários fiscais. |
| 5 — Operação | Parcial | Definir infraestrutura, monitoramento e executar restauração de backup. |
| 6 — Segurança e produto | Parcial | Revisar autorização e decidir isolamento por cliente e cenários fiscais. |
| 7 — Decisão final | Não iniciada | Consolidar evidências e avaliar cada critério após as fases anteriores. |

## Fase 0 — Consolidar o ponto de partida

- [ ] Revisar todo o diff, incluindo arquivos não rastreados e alterações anteriores.
- [ ] Registrar commit, branch, versões pertinentes e arquivos envolvidos, sem expor segredos.
- [ ] Comprovar isolamento de banco, cache, fila e storage para cada teste que altere estado.
- [ ] Mapear invariantes de numeração, transmissão, idempotência, reconciliação, lotes e NSU.
- [ ] Separar verificações locais, de infraestrutura compartilhada e de homologação externa.

**Aceite:** linha de base e riscos registrados; nenhum destino de dados presumido; alterações existentes preservadas.

## Fase 1 — Testes reproduzíveis

- [ ] Investigar e remover a dependência implícita de configuração pessoal do OpenSSL na geração de certificados de teste.
- [x] Isolar o teste de instalação para não criar nem modificar o `.env` de trabalho. Evidência: cópia temporária sem `.env`, execução completa de 2026-11-28 e teste de ausência do arquivo ao final.
- [ ] Definir explicitamente chave de teste, banco, cache, fila e storage isolados.
- [x] Executar a suíte em cópia temporária sem `.env` e sem `vendor/` inicial, instalando dependências do `composer.lock`: 22 testes e 109 asserções em 2026-11-28, com scripts do Composer desabilitados.
- [ ] Documentar e executar verificadores de estilo e requisitos de plataforma.
- [ ] Avaliar CI existente e propor ou implementar a configuração mínima apropriada ao projeto, se aprovada.

**Aceite:** suíte reproduzível sem configuração pessoal ou alteração de dados da instalação; comandos e resultados registrados.

## Fase 2 — Concorrência e patch atual

- [ ] Preparar banco e cache isolados compatíveis com a implantação pretendida.
- [x] Executar workers independentes compartilhando fila e cache de banco em SQLite temporário: cenário de contenção e retomada comprovado em 2026-11-28; outros backends e hosts continuam pendentes.
- [x] Testar lote, comando NSU e requisição HTTP sob lock mantido no cache de banco: retorno de contenção observado em 2026-11-28, em processos locais e SQLite temporário.
- [ ] Comprovar exclusão mútua durante a validade do lock e progresso do lote após liberação.
- [ ] Testar duração configurada, expiração e interrupção do processo.
- [ ] Avaliar espera prolongada, tentativas ilimitadas, limites práticos da fila e monitoramento.
- [ ] Verificar relação entre lock, timeout do job e `retry_after`.
- [ ] Realizar revisão crítica de duplicidade, retransmissão e efeitos do patch.
- [ ] Se o prazo fixo for insuficiente, comparar renovação, divisão de tarefas ou outra abordagem; documentar decisão e testes antes da mudança.

**Aceite:** cenários independentes comprovam a coordenação durante a validade do lock; contenção normal não falha o lote; limitações e política de espera prolongada estão explícitas.

## Fase 3 — Interrupção e recuperação

- [x] Testar interrupção de worker antes do processamento do item: worker encerrado após reserva do job, com lote pendente e zero tentativas; continuação simulada comprovada no teste de processo.
- [x] Testar interrupção durante transmissão simulada e registrar estado local: worker encerrado com sinal 9 no teste indicado acima; serviços externos não foram acionados.
- [ ] Simular ausência de resposta após envio e validar necessidade de consulta ou reconciliação.
- [x] Confirmar replay com mesma chave e corpo e conflito com corpo diferente: `FiscalApiTest::test_idempotency_replays_and_rejects_different_payload`, suíte de 26 testes.
- [ ] Confirmar recuperação operacional de lote interrompido parcialmente concluído sem reenviar itens bem-sucedidos. O teste comprovou persistência do primeiro resultado e ausência de reenvio automático após interrupção do segundo; o lote permanece em `processando` e sua recuperação operacional completa ainda não foi demonstrada.
- [ ] Testar os efeitos de expiração do lock e aplicar a decisão da Fase 2.
- [x] Documentar procedimento para distinguir rejeição confirmada de resultado externo desconhecido: `docs/API.md`, seção de operações pendentes e recuperação; ainda não foi exercitado em homologação.

**Aceite:** estados e próximos passos são observáveis; nenhuma retransmissão insegura é presumida; pendências sem recuperação segura são registradas.

## Fase 4 — Homologação fiscal controlada

**Pré-requisitos:** ambiente externo e CNPJ identificados, certificado apropriado, credenciamento e conectividade verificados, cenários aprovados por responsável fiscal e autorização para as operações.

- [ ] Definir matriz fiscal e dados de teste, sem incluir segredos neste plano.
- [ ] NF-e: preparar, transmitir, consultar, obter XML e DANFE, testar rejeição e reconciliação.
- [ ] NF-e: validar cancelamento, carta de correção e inutilização quando aplicáveis e autorizados.
- [ ] NFS-e Nacional: preparar DPS, transmitir, consultar, obter XML e DANFSe e testar rejeição.
- [ ] NFS-e: validar cancelamento e substituição quando aplicáveis e autorizados.
- [ ] Testar sincronização NSU e consulta dos tipos de documentos recebidos habilitados.
- [ ] Testar lote pequeno e conferir resultados individuais e recuperação.
- [ ] Registrar HTTP, estado local e retorno fiscal relevante para cada cenário, sem dados sensíveis.

**Aceite:** cada resultado é comprovado por cenário; rejeições esperadas são distinguidas de falhas técnicas; divergências permanecem explícitas.

## Fase 5 — Preparação operacional

- [ ] Definir banco, storage privado, cache compartilhado, fila, workers e scheduler conforme implantação.
- [ ] Definir alertas para lotes parados, falhas de jobs, operações pendentes, NSU atrasado, vencimento de certificado, disco e backup.
- [ ] Documentar dimensionamento de `FISCAL_LOCK_SECONDS`, timeout e `retry_after`.
- [ ] Documentar backup conjunto de banco, storage e chave de criptografia.
- [ ] Restaurar backup em ambiente isolado e verificar dados e arquivos necessários.
- [ ] Documentar atualização, recuperação, rotação de credenciais e rollback, com responsáveis.

**Aceite:** restauração comprovada, alertas com responsáveis e procedimento de recuperação sem presumir resultado fiscal.

## Fase 6 — Segurança e adequação do produto

- [ ] Decidir se uma instalação por cliente atende ao produto ou se é necessário multitenancy.
- [ ] Revisar autorização, acesso a lotes e arquivos, auditoria e gestão de credenciais conforme o modelo escolhido.
- [ ] Avaliar limites de chamadas, exposição de dados em logs e armazenamento privado.
- [ ] Comparar cenários tributários necessários com os limites atuais do motor e validar com responsável fiscal.
- [ ] Classificar riscos com evidência, impacto, prioridade e decisão; impedir liberação do uso afetado quando houver risco crítico não resolvido.

**Aceite:** modelo de acesso definido e riscos tratados ou explicitamente pendentes; expansões fiscais têm requisitos próprios.

## Fase 7 — Revisão final e decisão

- [ ] Registrar evidência de suíte e qualidade em ambiente limpo.
- [ ] Registrar evidência de concorrência com processos independentes e cache compartilhado.
- [ ] Registrar evidência de recuperação de interrupções.
- [ ] Registrar resultado de cada cenário de homologação efetivamente executado.
- [ ] Registrar prova de monitoramento e restauração.
- [ ] Revisar segurança, diff, limitações e procedimentos de implantação e rollback.
- [ ] Emitir decisão fundamentada: pronto para homologação ampliada, pronto para uso controlado ou ainda não pronto.

**Aceite:** cada critério possui resultado e evidência; aprovações são restritas ao que foi realmente validado.

## Retomada

- **Retomada em 2026-12-03:** isolamento por projeto foi implementado nas credenciais, dados de catálogo e documentos fiscais, lotes, NSU e histórico de operações. Foram adicionados comandos de provisionamento e revogação e documentação de uso. O worker revalida projeto ativo antes de cada item do lote; lotes sem projeto não executam ações fiscais. NF-e/NFS-e legadas continuam sem atribuição automática. Testes com SQLite em memória: **52 testes, 289 asserções, PASS**. MariaDB 10.11.18 local em contêiner descartável: **52 testes, 289 asserções, PASS**. A imagem de teste recebeu `pdo_mysql` para suportar esta validação. Os dois resultados usam integrações fiscais simuladas.
- **Limitação preservada:** reconciliação automática após operação ambígua não contorna o `FiscalGuard`; quiescência e fencing de gravação tardia ainda não estão comprovados. A recuperação continua operacional/manual, conforme `PLANO-LOCK-FISCAL.md`.
- **Revogação e filas:** uma credencial revogada não inicia novas chamadas, mas um lote já aceito pode continuar. Desativar o projeto bloqueia o início do próximo item; uma chamada fiscal externa já iniciada não pode ser cancelada pelo motor.
- **Stack local em Docker:** `compose.local.yaml` sobe API, MariaDB 10.11 e worker com fila/cache MariaDB; migrations executadas com sucesso. Smoke tests: `/up` 200, endpoint fiscal sem token 401, credencial de projeto listou NFS-e com 200, cache compartilhado API-worker e job de fila consumido pelo worker. Stack fica em `127.0.0.1:18000`; não contata serviço fiscal real e não é configuração de produção.
- **Pendências antes de uso externo:** verificar topologia Docker da VPS, cache/fila compartilhados, backups e restore; rodar migrações na versão exata de MariaDB escolhida para implantação; validar concorrência e interrupção nesse backend; homologar cenários com ambiente fiscal e responsável definidos.
- **Próximo passo:** executar verificação final de qualidade e revisão de segurança do diff; então decidir se a reconciliação permanece manual ou se requisitos de quiescência permitem implementar fluxo automático.

- **Última atividade:** interrupção real de lote parcialmente processado e expiração do lock com worker ainda ativo foram testadas; suíte passou com 28 testes e 168 asserções. Os prazos foram antecipados artificialmente no banco temporário.
- **Implementação posterior:** fundação isolada `FiscalGuard` e migração aditiva criadas; teste de dois processos independentes e falha de banco simulada adicionados; suíte em contêiner passou com 31 testes e 183 asserções. Os fluxos fiscais ainda usam a trava antiga e o risco permanece, conforme `PLANO-LOCK-FISCAL.md`.
- **Integração local posterior:** HTTP, lotes e NSU passaram a consultar a proteção durável além da trava antiga; suíte passou com 35 testes e 206 asserções. Ainda não existe caminho seguro de recuperação nem reconciliação via POST enquanto o controle estiver ocupado; não implantar esta versão até concluir e validar esses caminhos.
- **Recuperação administrativa parcial:** inspeção, comparação de identificador e liberação auditada com declarações do operador implementadas e testadas; impedida para alguns estados fiscais pendentes. Suíte posterior passou com 38 testes e 223 asserções. Reconciliação sob bloqueio e verificação automática de quiescência continuam pendentes; a versão segue inadequada para implantação.
- **Próximo passo ao retomar:** conferir `git status --short` e o diff; revisar `docs/PLANO-LOCK-FISCAL.md`; implementar e testar reconciliação sob bloqueio e verificação de quiescência antes da liberação administrativa, usando somente dados simulados e infraestrutura local isolada.
- **Decisões pendentes:** infraestrutura e backend definitivos; política de espera prolongada e expiração de lock; alvo e cenários de homologação; modelo de implantação por cliente. A execução local do plano foi solicitada; operações fiscais externas continuam condicionadas à identificação dos alvos e cenários autorizados.
- **Arquivos de referência:** `docs/API.md`, `routes/api.php`, `app/Jobs/ProcessFiscalBatch.php`, `app/Console/Commands/SyncNsu.php`, `app/Http/Middleware/FiscalOperation.php`, `tests/Feature/FiscalBatchQueueTest.php`, `tests/Feature/FiscalBatchProcessTest.php`, `tests/Support/InterruptionWorker.php`, `docker/TESTES.md` e `phpunit.xml`.
- **Ao retomar:** confira o Git e o conteúdo real dos arquivos; as evidências acima são históricas e podem ter mudado. Atualize este documento após cada etapa ou pausa.
- **Persistência:** alterações e arquivos novos estão no workspace local e não foram incluídos em commit. Não presumir que estão salvos no repositório remoto.
- **Retomada em 2026-11-30:** suíte isolada repetida em PHP 8.4.28, rede desabilitada, SQLite em memória e projeto somente para leitura: **38 testes, 223 asserções, saída 0**; `git diff --check` passou. O `.env` local informa somente o ambiente deste workspace (SQLite, cache e fila no banco), sem evidência da infraestrutura de produção.
- **Revisão adversarial:** reconciliação sob trava exige proteção contra concorrência e contra resposta/gravação tardia; liberar a trava exige comprovar quiescência dos processos. Essas garantias ainda não existem. Banco, topologia de execução e procedimento para drenar todos os processos seguem pendentes; nenhuma mudança de código de reconciliação foi feita nesta retomada.

## Requisito definido: CNPJ e projeto de origem

- O CNPJ/empresa é a unidade fiscal: série, ambiente e sequência pertencem ao CNPJ e continuam compartilhados entre aplicações que emitem em nome dele.
- O projeto identifica qual aplicação originou cada nota; não cria uma sequência fiscal independente.
- Cada aplicação deve autenticar-se como integração própria, vinculada no servidor ao projeto autorizado. O projeto da nota não pode ser escolhido livremente no corpo da requisição.
- Consultas e mutações de notas devem respeitar o projeto de origem; operações administrativas podem ter acesso transversal auditado.
- Um CNPJ pode ser usado por vários projetos e uma instalação pode conter vários CNPJs. A coordenação fiscal deve preservar a sequência do CNPJ mesmo quando projetos distintos emitem ao mesmo tempo.
- **Estado atual do schema:** existem colunas `tenant_id` com valor padrão `1` em várias tabelas, mas não foi encontrada uma tabela/modelo de tenant nem vínculo da identidade autenticada a esses valores. Essas colunas não constituem isolamento por projeto comprovado. Antes de migrar, mapear relações, constraints e todas as rotas de leitura e escrita.
