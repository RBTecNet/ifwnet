# Plano para impedir sobreposição de operações fiscais

- Estado: retomado em 2026-12-03; implementação parcial integrada aos três pontos de entrada, mas recuperação e reconciliação sob bloqueio ainda não estão completas.
- Data: 2026-11-28.
- Escopo: uma instalação da IFW Fiscal API, incluindo requisições HTTP, processamento de lotes e sincronização NSU.
- Requisito atualizado em 2026-12-03: uma ou várias empresas/CNPJs e projetos; sequência contínua por CNPJ, com projeto de origem e autorização explícitos.

## Problema comprovado

O teste `FiscalBatchProcessTest::test_worker_interrompido_durante_transmissao_simulada_nao_reenvia` antecipou a expiração do registro de lock em um SQLite temporário enquanto o worker ainda executava; outro proprietário adquiriu o mesmo lock. O teste usa transmissão simulada, não prova dano fiscal real e não testa todos os backends. O lock atual possui prazo finito e não é renovado automaticamente.

**Risco:** uma segunda operação pode começar antes de a primeira ter terminado, inclusive quando a primeira estiver esperando resposta de serviço fiscal. Aumentar o prazo reduz a frequência desse cenário, mas não estabelece exclusão para atrasos arbitrários.

## Objetivo e limites da garantia

Impedir que uma nova operação fiscal da mesma instalação seja admitida automaticamente enquanto uma operação anterior ainda puder estar em execução ou tiver resultado desconhecido. Na dúvida, bloquear novas operações e preservar evidências para reconciliação.

Não é possível garantir por software local que uma requisição já entregue ao fisco seja cancelada ou que o fisco rejeite uma segunda requisição: os serviços externos não são obrigados a aceitar um token de proteção da IFW. Uma transmissão com resposta desconhecida deve permanecer pendente até consulta fiscal. Nenhuma revisão isolada comprova ausência universal de duplicidade.

## Alternativas consideradas

| Alternativa | Vantagem | Limitação decisiva |
| --- | --- | --- |
| Aumentar o TTL | Mudança pequena | Uma pausa ou chamada mais longa ainda permite sobreposição. |
| Renovar o TTL automaticamente | Reduz expiração em operação saudável | Pausa, perda de conectividade ou atraso na renovação podem ocorrer durante uma chamada externa; o proprietário antigo pode continuar. |
| Lock de processo ou transação longa | Exclusão enquanto a sessão existe | Morte ou desconexão pode liberar o recurso com chamada externa ainda em andamento; transação longa também prende conexão e locks do banco. |
| Controle durável sem liberação automática | Prioriza segurança: falha deixa instalação bloqueada até recuperação | Reduz disponibilidade e exige procedimento operacional rigoroso; liberação manual insegura pode reintroduzir sobreposição. |

**Recomendação inicial para revisão:** controle durável sem expiração que autorize retomada automática, combinado com conferência de propriedade nos pontos de efeito e recuperação administrativa após comprovar que o executor anterior não pode continuar. A análise posterior em `ANALISE-CONCORRENCIA-FISCAL.md` propõe proteger por empresa e documento, com barreiras globais apenas para recursos compartilhados comprovados; a fronteira final ainda precisa ser validada. A renovação de lease pode servir para diagnóstico de saúde, mas nunca deve liberar a operação por si só. O cache atual pode continuar como otimização, mas não pode ser a fonte exclusiva da garantia.

**Observação de implementação:** no Laravel instalado neste projeto, `DatabaseLock` com duração zero usa timeout padrão de 86.400 segundos; portanto `Cache::lock(..., 0)` não é uma solução durável entre todos os drivers. Uma conferência antes do envio também não elimina a janela entre conferência e chamada externa.

## Invariantes para aprovação

1. Apenas uma operação conflitante ativa ou pendente de reconciliação pode deter a permissão de cada recurso protegido; a fronteira por empresa, documento ou recurso compartilhado será definida e verificada conforme `ANALISE-CONCORRENCIA-FISCAL.md`. A aquisição é atômica no banco compartilhado e falha fechada se o banco estiver indisponível.
2. A permissão contém identificador único do proprietário e geração monotônica; finalização e alterações protegidas dependem desses valores. Um executor antigo não deve conseguir finalizar ou substituir o registro de um executor posterior.
3. Prazo vencido, ausência de heartbeat, timeout ou morte aparente não liberam automaticamente a permissão. A operação passa a exigir investigação e reconciliação.
4. O HTTP preserva resposta de conflito apropriada; um lote em contenção permanece pendente; NSU não executa simultaneamente com outra operação. O tratamento de indisponibilidade deve ser explícito e testado.
5. Não manter transação de banco aberta durante chamadas fiscais. Registrar intenção e estado de forma durável antes de efeitos externos; registrar resposta ou resultado desconhecido depois.
6. Antes de liberar uma operação ambígua, confirmar que todos os processos antigos foram encerrados ou isolados de forma comprovável, inclusive instâncias remotas e requisições em andamento, e reconciliar os documentos com o fisco. Ausência de heartbeat não prova encerramento.
7. Liberação administrativa exige identificação do operador, justificativa e evidência de conferência; deve usar compare-and-swap da geração observada, ser auditável e não reenviar documentos.
8. Uma liberação manual não torna impossível uma resposta externa tardia; protocolo de reconciliação deve prever esse caso. Se não for possível comprovar quiescência ou situação fiscal, manter bloqueio.
9. Não guardar certificado, senha, token ou XML sensível no registro de coordenação nem em logs.

## Etapa 1 — Projeto executável e decisão de infraestrutura

- [ ] Configurar MariaDB para a primeira implantação, alinhado ao suporte já documentado pela API; escolher versão e validar migrations, locks, concorrência e fila nesse backend. VPS Docker dedicada foi informada; definir os serviços exatos e comprovar o procedimento para parar todos os executores.
- [ ] Mapear todos os caminhos que causam efeitos fiscais, alterações de numeração, processamento de lotes e sincronização; incluir comandos e jobs, além das rotas HTTP.
- [ ] Definir ciclo de estados explícito, por exemplo `livre`, `ocupada` e `reconciliacao_pendente`, incluindo transições de falha e descarte; validar transições reais antes de implementar.
- [ ] Especificar tabela durável, constraint de exclusividade, aquisição atômica, versão/geração, propriedade, auditoria, política de retenção e comportamento em indisponibilidade; comparar com estrutura existente antes de criar schema.
- [ ] Definir quais alterações locais exigem condicionamento pela geração, seus limites e como tratar operações externas já iniciadas. Evitar prometer fencing no serviço fiscal quando ele não o suporta.
- [ ] Definir identificação e interrupção segura de processos em cada topologia, ações diante de partições e procedimento para requisições externas ainda em trânsito.
- [ ] Especificar contrato HTTP, estados do lote, logs e consultas administrativas, compatibilidade retroativa e política para operações de leitura.
- [ ] Apresentar desenho final, mudança de schema e plano de retorno para revisão humana antes de alterar a concorrência crítica.

**Aceite:** invariantes rastreados a pontos de código e desenho sem liberação automática apenas por prazo. Permanecem explícitos os limites dos serviços externos e de uma intervenção manual incorreta.

## Etapa 2 — Testes que demonstram a falha

- [ ] Preservar o teste existente de expiração com processo ainda ativo como evidência do comportamento anterior.
- [ ] Criar testes com dois processos independentes que tentam adquirir a permissão simultaneamente; somente um deve ser admitido.
- [ ] Simular operação A pausada além do prazo anterior e tentativa B; B permanece bloqueada mesmo depois da expiração do cache.
- [ ] Simular queda de A antes do envio, durante transmissão simulada e após resposta; verificar estado persistente e que B não retoma automaticamente.
- [ ] Simular banco indisponível, perda de conexão, reinício, duplicidade de job e atualização concorrente; não permitir operação sem coordenação.
- [ ] Verificar que geração antiga não altera estado ou libera uma geração nova, incluindo tentativa de recuperação por operador com visão desatualizada.
- [ ] Testar requisições HTTP, worker, CLI NSU e interações entre eles usando o mesmo mecanismo.
- [ ] Testar chamada externa atrasada, inclusive resposta posterior à decisão de recuperação; garantir tratamento conservador sem alegar cancelamento do lado externo.
- [ ] Executar em SQLite para rapidez e no banco/backends realmente escolhidos para implantação; incluir múltiplos processos e, se aplicável, hosts.

**Aceite:** testes falham pelo mecanismo atual quando aplicável, passam após o patch e registram saídas, contagens, ambiente e limitações.

## Etapa 3 — Implementação mínima e migração

- [ ] Criar a persistência e constraints necessárias com migração aditiva, compatível com o banco escolhido; não modificar ou remover dados fiscais existentes.
- [ ] Substituir os três pontos de entrada pelo mesmo controle durável e garantir que o caminho de liberação verifique propriedade e geração.
- [ ] Preservar comportamento de idempotência, sequência fiscal e estados dos lotes; nenhuma falha de coordenação pode ser convertida em sucesso.
- [ ] Implementar identificação de operações abandonadas sem desbloqueio automático e registrar falhas com informações úteis, sem segredos.
- [ ] Criar mecanismo administrativo de inspeção e recuperação somente após definir evidência obrigatória, verificação de quiescência e autorização; não usar `forceRelease` como recuperação automática.
- [ ] Definir e testar a implantação de forma que versões antigas e novas não processem operações simultaneamente: parar entrada e workers, comprovar ausência de operações em andamento, aplicar migração aditiva e iniciar apenas a versão nova. Não presumir coordenação entre protocolos diferentes.
- [ ] Definir rollback seguro: suspender operações, preservar e reconciliar registros em aberto, verificar quiescência e só então voltar à versão anterior. Migração aditiva não autoriza apagar registros ou liberar operações pendentes.

**Aceite:** diff mínimo revisável, sem mudança silenciosa do contrato; operação incerta continua bloqueada; nenhum deploy ou migração em ambiente real sem autorização específica e procedimento compatível com o alvo.

## Etapa 4 — Revisão e validação

- [ ] Reexecutar teste de falha original e todos os novos testes críticos; confirmar que nenhum foi ignorado.
- [ ] Executar suíte completa, requisitos de plataforma, estilo aplicável e revisão do diff; investigar falhas sem reduzir asserções.
- [ ] Fazer revisão adversarial do caminho completo de cada efeito, do código antigo em execução, da recuperação manual e de falhas do próprio banco.
- [ ] Validar atomicidade, constraints e concorrência no banco real de implantação e simular falhas do backend; registrar o que não foi testado.
- [ ] Ensaiar instalação, atualização, rollback e recuperação em ambiente isolado com dados sintéticos.
- [ ] Documentar monitoramento de operação bloqueada, responsáveis, passos de reconciliação e situação de indisponibilidade prolongada.
- [ ] Produzir matriz de aceite: aprovado, pendente ou reprovado por invariante, com evidência e alcance.

## Critérios para avançar

- [ ] Nenhuma retomada automática somente por TTL ou heartbeat vencido nos cenários de teste.
- [ ] Propriedade e geração impedem liberação e gravação protegida por executor antigo após troca de proprietário.
- [ ] Reenvio fiscal nunca é decidido apenas por ausência de resposta local.
- [ ] Retorno manual depende de quiescência verificável e reconciliação; cenários não verificáveis continuam bloqueados.
- [ ] Transição entre versões antiga e nova e rollback foram ensaiados sem operações fiscais em paralelo.
- [ ] Backend real, limites de concorrência e falhas foram verificados; homologação fiscal tem seus próprios critérios e autorização.

## Retomada

- **Situação:** foi criada a tabela aditiva `fiscal_guards` e o serviço `FiscalGuard` como fundação isolada. Em SQLite de teste, um registro continua ocupado após dois dias e apenas o proprietário registrado consegue removê-lo. Dois processos independentes disputaram o controle: um adquiriu e o outro encontrou o recurso ocupado. Uma falha de banco simulada propagou erro. A suíte completa passou com 31 testes e 183 asserções em contêiner isolado. O teste inicial falhou porque o serviço ainda não existia.
- **Evolução posterior:** HTTP, lotes e NSU consultam o controle durável, mantendo também o lock anterior durante a transição. A disputa e a expiração artificial do lock antigo foram testadas localmente com SQLite e processos independentes. Erro inesperado conserva o controle; lote de transmissão interrompe após erro ambíguo. A resposta renderizada a partir de exceção inesperada permanece pendente mesmo quando usa HTTP 422; a rejeição NFS-e comprovadamente persistida tem tratamento específico. Suíte: 35 testes e 206 asserções, em contêiner local sem rede.
- **Recuperação parcial:** comandos locais de inspeção e liberação exigem identificador observado, operador, motivo, referência e declarações de executor parado e situação fiscal conferida; liberação e auditoria são transacionais. Rejeitam alguns estados pendentes. As declarações não são verificação automática de quiescência, identidade ou situação fiscal. Testes em SQLite verificaram recusa sem declarações, rejeição de identificador antigo, preservação diante de operação pendente e auditoria da liberação. Suíte em contêiner isolado: **38 testes, 223 asserções**; Pint passou nos arquivos desta etapa.
- **Limites importantes:** o controle é global para a instalação e sua integração ainda é parcial: endpoints de reconciliação via POST também ficam bloqueados após falha, e a liberação é impedida para estados pendentes sem fluxo completo para resolvê-los. Faltam estado e contexto por documento, caminho de reconciliação, geração monotônica, verificação efetiva de quiescência, testes no banco de implantação, revisão adversarial independente e ensaio de migração/rollback. Não implantar esta versão em homologação ou produção.
- **Próximo passo:** implementar e testar inspeção e reconciliação sem permitir dois executores conflitantes; definir procedimento verificável de encerramento do executor anterior e liberação auditada. Validar atomicidade e erros de inserção no banco escolhido.
- **Pausa e escopo:** não executar implantação, transmissão fiscal, rotação de credenciais ou migração em banco real nesta pausa. Na retomada, trabalhar primeiro em cópia de teste isolada; preservar todo o diff existente. As alterações ainda não foram commitadas.
- **Fontes locais:** `app/Http/Middleware/FiscalOperation.php`, `app/Jobs/ProcessFiscalBatch.php`, `app/Console/Commands/SyncNsu.php`, `config/fiscal.php`, `config/queue.php`, `tests/Feature/FiscalBatchProcessTest.php` e `docs/PLANO-EVOLUCAO.md`.
- **Retomada em 2026-11-30:** a revisão confirmou que a rota de reconciliação e as consultas fiscais via POST passam pelo middleware que exige a trava durável. Remover essa exigência sem proteção por documento e sem impedir gravações tardias não é seguro. A revisão independente confirmou que UUID de proprietário e `lockForUpdate` não comprovam o encerramento do executor.
- **Linha de base desta retomada:** suíte completa em `ifwnet-php-test:8.4.28`, cópia temporária, `--network none`, SQLite em memória e mount do projeto somente para leitura: **38 testes, 223 asserções, saída 0**. `git diff --check` passou. A configuração local observada usa SQLite, cache de banco e fila de banco; isso não identifica o banco nem a topologia de implantação.
- **Gate pendente:** não foi possível identificar como a implantação interrompe e comprova a parada de todos os processos HTTP e workers. Até essa informação e a estratégia de fencing serem definidas, não habilitar reconciliação sob trava nem liberação administrativa baseada em TTL, heartbeat ou declaração não verificável.
- **Atualização em 2026-12-03:** o usuário definiu como destino uma VPS dedicada, com o motor fiscal em contêiner separado dos aplicativos clientes; a instalação poderá administrar um ou vários CNPJs, e vários projetos poderão emitir pelo mesmo CNPJ. O CNPJ mantém a numeração contínua; cada nota deve registrar seu projeto de origem. Para comprovar quiescência, a proposta operacional deve enumerar e parar todos os serviços API/worker do projeto Docker antes da reconciliação. O banco e a definição concreta dos serviços Docker ainda não foram escolhidos; não assumir que a configuração local SQLite represente produção.
- **Regra de escopo atual:** manter o lock global conservador enquanto se conclui a reconciliação segura. Lock por CNPJ e identificação/isolamento de projeto são decisões relacionadas, mas não serão simuladas por usar `tenant_id` padrão `1`; exigir modelagem e testes próprios.
- **Revisão adversarial de projeto/CNPJ:** o código atual não atende isolamento entre projetos: a credencial autentica a instalação, tokens recebem `*`, endpoints de leitura/download e lotes não validam projeto, e notas, operações, lotes e fluxos assíncronos não carregam proveniência de projeto. Não habilitar integração de múltiplos projetos sob a alegação de isolamento até cobrir esses caminhos.
- **Recomendações para primeira versão:** dados recebidos e certificados pertencem ao CNPJ e são acessíveis a projetos autorizados conforme permissão; o material privado do certificado nunca sai do motor fiscal. Idempotência usa projeto + operação + chave. Credencial de integração é vinculada a um projeto e tokens de usuário são verificados contra permissões revogáveis no servidor. MariaDB é o backend recomendado, com teste na versão escolhida antes de homologar. Manter lock global no primeiro corte; medir contenção e só então considerar lock por CNPJ. Notas legadas ficam fora do fluxo inicial e necessidade futura é caso a caso.
- **Autorização do MCP:** usuário opera com token de acesso limitado aos projetos autorizados. Consultas multi-projeto são permitidas somente quando a autorização cobrir esses projetos; cada nota retornada deve preservar sua identificação de projeto e os mesmos limites devem valer para leitura por ID, download, lote e ações. Essas recomendações são decisões de desenho e ainda não estão implementadas.
- **Limite operacional:** VPS dedicada e Docker são o destino informado, não evidência de que todos os executores estão no mesmo Compose nem de que uma resposta já enviada ao fisco não chegará tardiamente. Interromper serviços conhecidos pode compor o procedimento, mas a liberação continua vedada quando processos externos ou o estado fiscal forem inconclusivos.
