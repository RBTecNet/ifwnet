# Concorrência fiscal sem bloquear operações independentes

- Data: 2026-11-29.
- Estado: análise e proposta para revisão; ainda não implementada nem homologada.
- Objetivo: proteger documentos e recursos compartilhados sem bloquear empresas e atividades independentes por padrão.

## Premissa informada pelo responsável

O requisito admite um ou vários CNPJs e vários projetos integradores, inclusive projetos diferentes emitindo para o mesmo CNPJ. Cada nota deve guardar o projeto de origem; a sequência fiscal permanece compartilhada pelo CNPJ/cedente, ambiente e série. O sistema atual ainda não implementa essa fronteira de projeto. O destino inicial informado é uma VPS dedicada com Docker; volume e taxa de concorrência ainda não foram medidos.

Várias requisições, jobs ou novas tentativas podem coexistir. Uma operação ativa deverá impedir efeitos conflitantes; consultas, leitura e reconciliação precisam ter caminhos próprios. Para documentos diferentes, o avanço durante uma pendência fiscal depende de demonstrar que o executor anterior está encerrado e que sequências, configurações e demais recursos envolvidos não conflitam. Sem essa prova, manter o bloqueio conservador e visível, sem liberação automática por timeout.

## Evidência observada

1. `FiscalOperation` usa `fiscal-installation-{user_id}` para todos os POST/PUT de negócio, incluindo consultas fiscais que usam POST. Sob a chave padrão única de instalação, isso serializa grande parte das gravações independentemente de empresa. O nome da chave inclui o usuário; não prova exclusão entre usuários diferentes que eventualmente sejam criados.
2. O worker de lote usa a mesma chave do usuário e processa os itens em sequência. Um lote pode conter documentos de empresas distintas, pois `BatchController::store` valida tipo e existência de IDs, sem exigir uma única empresa.
3. O comando NSU adquire uma única trava antes de percorrer todas as empresas e ambos os tipos habilitados. Uma sincronização lenta mantém essa trava até terminar ou expirar.
4. A sequência NF-e é identificada por `cedente_id`, série e ambiente, com restrição única e leitura sob transação em `SequenciaNfeService`. A primeira criação faz leitura de ausência seguida de inserção: o comportamento sob criação concorrente depende do banco e deve ser testado; a constraint, sozinha, não prova sucesso das duas requisições.
5. A sequência de DPS usa empresa, ambiente e série; `NfseController` usa `insertOrIgnore` e `lockForUpdate`. A preparação inclui geração e assinatura dentro da transação. Isso é um ponto a medir e revisar, não prova de segurança com múltiplos processos em todos os bancos.
6. A emissão NFS-e em `EnviarDpsAction` verifica o estado do objeto e depois o atualiza para `processando`; essa sequência não demonstra aquisição atômica por si só. A trava ampla atual contribui para serializar caminhos usuais.
7. Inutilização NF-e verifica existência de notas na faixa e depois cria o registro e chama o serviço externo. Ao retirar a trava ampla, a disputa entre essa verificação e a reserva de números precisa ser protegida e testada como um único problema.
8. Carta de correção calcula a sequência pelo maior evento registrado e cria evento pendente antes da chamada externa; dois eventos sobre a mesma nota ou um retorno desconhecido exigem coordenação própria.
9. A sincronização NF-e lê e atualiza cursor e intervalo por empresa. A atualização do cursor, registro dos envelopes e falhas precisam ser revisados juntos antes de permitir concorrência sobre o mesmo cursor.

Essas observações são estáticas, exceto os testes de lock, idempotência e interrupção já descritos em `PLANO-EVOLUCAO.md`. A matriz abaixo é proposta de comportamento, não garantia existente.

## Princípio de projeto

Separar três questões que hoje se encontram sob a mesma trava:

1. **Execução:** quem pode alterar um mesmo recurso enquanto outra operação está ativa?
2. **Incerteza fiscal:** qual documento, evento ou faixa não pode receber um novo efeito enquanto não houver reconciliação?
3. **Disponibilidade:** quais operações não relacionadas podem prosseguir com segurança?

### Fronteira fiscal e origem por projeto

- **CNPJ/cedente** é o dono da série e da sequência fiscal.
- **Projeto de integração** identifica a aplicação que originou a nota e restringe seu acesso. Dois projetos autorizados para o mesmo CNPJ compartilham a sequência daquele CNPJ; projeto não entra na chave de numeração.
- Um projeto pode emitir por um ou mais CNPJs autorizados, e um CNPJ pode aceitar emissão de vários projetos. A identidade autenticada define o projeto; o cliente não escolhe ou troca essa identidade por campo de requisição.
- Usuários recebem tokens associados a permissões explícitas de projeto. O MCP pode consultar notas de vários projetos quando a autorização do usuário permitir, mas cada resultado mantém seu projeto de origem e as consultas por ID, downloads, lotes e ações seguem a mesma autorização.
- A autorização por projeto precisa abranger consultas por ID, downloads, lotes e resultados assíncronos; gravar `project_id` somente na nota não basta. A revisão adversarial encontrou credenciais atualmente válidas para a instalação inteira, leituras sem escopo de projeto e ausência de proveniência em operações, lotes e dados de NSU/eventos.
- O fluxo inicial não depende de notas legadas nos projetos. Se surgir necessidade de buscá-las, tratar o acesso caso a caso; não criar agora migração, atribuição automática ou processo permanente para legado.
- Recomendação adotada para o desenho inicial: eventos, NSU, documentos recebidos e certificados pertencem ao CNPJ; projetos autorizados podem consultá-los conforme permissão, sem duplicar esses dados. Chaves de idempotência ficam isoladas por projeto. Essas regras ainda precisam virar código e testes.
- O lock global atual continua conservador para o corte inicial. Um futuro lock por CNPJ pode permitir operações entre empresas em paralelo, mantendo serialização entre projetos que compartilham o mesmo CNPJ; só adotar após testes de todos os recursos compartilhados.

### Recomendações para fechar o desenho inicial

- **Dados fiscais:** notas emitidas pertencem ao CNPJ e guardam um único projeto de origem. Eventos, NSU e documentos recebidos pertencem ao CNPJ; projetos com autorização ativa para aquele CNPJ podem consultá-los, conforme permissão de leitura. Não duplicar dados por projeto. O MCP pode agregar projetos autorizados, mas cada item e ação mantém o CNPJ e o projeto de origem quando houver.
- **Certificados:** o certificado pertence ao CNPJ e fica apenas no serviço fiscal. Operações autorizadas podem usá-lo internamente; material privado, senha e chave não são retornados por API ou MCP. Alteração/rotação do certificado é ação administrativa restrita.
- **Credenciais:** credencial de integração fica vinculada a um projeto no servidor; `project_id` enviado pelo cliente não concede identidade. Usuários humanos usam token revogável e permissões de projeto verificadas no servidor em cada chamada, para que revogações tenham efeito sem esperar expiração do token. Uma credencial de projeto não ganha acesso aos demais projetos.
- **Idempotência:** chave única por projeto e operação/endpoint. Mesmo CNPJ em projetos distintos não compartilha chave; replay dentro do projeto exige hash do mesmo corpo. Isso separa consumidores sem alterar a sequência fiscal do CNPJ.
- **Banco:** usar MariaDB como banco de produção inicial, alinhado ao caminho MySQL/MariaDB já documentado pela API. SQLite permanece para testes rápidos; antes de homologar, executar testes de concorrência, constraints e migrations na versão MariaDB definida para VPS. Não introduzir PostgreSQL sem requisito medido que justifique troca.
- **Concorrência:** manter inicialmente o controle global existente, que serializa operações fiscais e reduz o risco na primeira implantação. Aceitar a contenção entre CNPJs como custo temporário. Só particionar lock por CNPJ quando métricas mostrarem espera relevante e os testes cobrirem sequência, NSU, lotes, configuração e recuperação; nunca particionar por projeto a sequência fiscal.
- **Recuperação:** timeout deixa operação em estado incerto e não autoriza reenvio. Reconciliação consulta o estado remoto sem provocar novo efeito fiscal e só atualiza a operação original usando sua identidade/versão. Se consulta, executor ou resposta tardia forem inconclusivos, preservar pendência; liberação administrativa exige evidência fiscal e comparação da operação observada.
- **Legado:** fora do fluxo inicial, sem migração ou atribuição automática. Busca futura é caso a caso, com autorização explícita e sem misturar o registro legado com a propriedade de notas novas.

Essas são recomendações de desenho para a primeira versão, ainda não fatos do código. Os testes de aceite abaixo deverão provar cada fronteira antes de habilitar integração externa.

O bloqueio de um documento com resultado desconhecido deve ser durável e específico ao conflito comprovado, não uma paralisação automática de toda a instalação. A primeira implementação deve ser conservadora dentro da empresa; paralelismo mais fino só é liberado depois de testes nos recursos compartilhados e no banco efetivo.

## Matriz inicial de conflitos

| Recurso / fluxo | Exclusão ou proteção proposta | Pode avançar em paralelo? | Condição / pendência |
| --- | --- | --- | --- |
| Duas empresas distintas | Escopo primário por empresa estável, não por usuário ou chave de API | **Proposto:** sim | Comprovar dependências comuns, cadastros compartilhados, banco e limites dos serviços; falha de coordenação global deve continuar fechada. |
| Mesmo documento fiscal | Exclusão por documento para transmissão e mutações de estado/eventos conflitantes | Operações em outros documentos: apenas após validação | Estado deve ser verificado e alterado atomicamente; resultado incerto impede novo efeito sobre o mesmo documento. |
| NF-e, mesma empresa/ambiente/série | Reserva atômica por sequência, protegida também contra ajuste e inutilização conflitantes | Documentos diferentes: futuro, condicionado | Testar primeira criação da sequência, reserva concorrente e sobreposição com inutilização; não presumir que a constraint resolve toda a corrida. |
| NFS-e, mesma empresa/ambiente/série | Reserva DPS e estado da nota com proteção atômica própria | Documentos diferentes: futuro, condicionado | Testar criação da sequência, transmissão simultânea e substituição concorrente. |
| Cancelamento, correção, substituição e manifestação | Exclusão no documento/evento e registro durável de resultado incerto | Documentos distintos: condicionado | Definir regras de conflito por evento, sequência e reconciliação. Não repetir evento apenas por timeout. |
| NSU | Exclusão por empresa, tipo e cursor aplicável | Outra empresa/tipo: condicionado | Preservar monotonicidade, cooldown e arquivo de envelopes; confirmar limites dos serviços e proteção de ambiente. |
| Configuração fiscal ou certificado | Proteger configuração compartilhada por empresa e versões usadas pela operação | Outras empresas: condicionado | Definir snapshot ou impedir troca concorrente com assinatura/chamada que usa essa configuração. |
| Catálogos compartilhados | Proteger o registro e seus consumidores ou snapshot dos dados necessários | Cadastros não relacionados: condicionado | Municípios, produtos, clientes, naturezas e alíquotas podem afetar mais de uma operação; mapear relações antes de liberar. |
| Lote | Processar item por item com proteção do recurso do item; lote guarda progresso | Itens independentes: inicialmente sequenciais | Pode conter várias empresas; evitar segurar trava de todas durante o lote e definir ordem de aquisição para evitar deadlock. |
| Consulta e reconciliação | Acesso deliberado de leitura/consulta mesmo com documento pendente | **Proposto:** sim | Não permitir que consulta concorrente altere estado incorretamente; limitar chamadas remotas e tratar respostas tardias. |
| XML/PDF já persistido | Leitura sem trava fiscal ampla, desde que arquivo e autorização sejam seguros | **Proposto:** sim | Conferir estados, acesso e consistência do arquivo; geração local não deve bloquear emissão de outra empresa. |

## Tratamento de operação incerta

1. Registrar antes do envio: empresa, tipo, ambiente, documento/operação, identificador fiscal disponível, estado e vínculo com requisição. Não registrar segredos.
2. Se houver retorno conclusivo, persistir resultado e liberar somente os recursos protegidos por aquela operação.
3. Se ocorrer timeout ou interrupção após possível envio, marcar o recurso afetado como `resultado desconhecido` e manter bloqueados apenas efeitos conflitantes naquele recurso; outras operações só seguem quando as dependências da matriz forem comprovadas.
4. Permitir consultar, exibir dados locais e executar reconciliação controlada. A ausência de documento em uma consulta não prova automaticamente que ele nunca será processado: validar semântica e prazo de cada serviço e não reemitir por suposição.
5. Se a consulta identificar autorização ou rejeição conclusiva, conciliar o documento local com evidências e liberar o bloqueio específico de forma atômica. Caso ainda não haja conclusão, manter pendência visível e agendar ou orientar nova consulta conforme limites aplicáveis.
6. Se processo antigo puder continuar, não admitir operação conflitante: heartbeat vencido ou TTL expirado não provam término. Encerramento administrativo exige verificar quiescência dos executores e tratar respostas externas tardias; token local não é fencing imposto pelo fisco.

Os rótulos acima descrevem estados desejados para o desenho; não afirmam que esses estados ou uma recuperação automática já existam na API.

## Ordem recomendada para evolução

### 1. Garantir segurança sem interromper outras empresas

- [ ] Definir e testar um controle durável por empresa para operações que podem conflitar, mais registro durável por documento/operação para resultados desconhecidos. Preservar coordenação global somente onde um recurso realmente for global ou o escopo não puder ser determinado com segurança.
- [ ] Permitir a reconciliação do documento pendente por caminho que não dependa da mesma trava bloqueada; o caminho deve ter sua própria proteção contra duas reconciliações e alteração concorrente.
- [ ] Manter inicialmente serialização conservadora dentro da empresa. Confirmar se configurações ou cadastros globais exigem barreira de leitura/escrita compartilhada.
- [ ] Processar NSU e lotes por empresa/item com barreiras equivalentes; tratar explicitamente lote misto e falha parcial sem reenvio de itens concluídos.
- [ ] Implementar migração e transição sem mistura de versão antiga e nova em execução: drenar e comprovar quiescência antes da troca; reconciliar pendências existentes. A migração não deve apagar dados.

### 2. Ampliar paralelismo somente com prova

- [ ] Testar concorrência real no banco da implantação para reserva e criação inicial de sequências NF-e e DPS, incluindo transação revertida e número reservado.
- [ ] Testar inutilização concorrente com reserva, ajuste de sequência, cancelamento e evento; garantir que a verificação e a reserva da faixa não tenham janela insegura.
- [ ] Testar duas transmissões da mesma NFS-e, duas substituições da mesma original e eventos concorrentes sobre a mesma NF-e.
- [ ] Testar edição de certificado/configuração/cadastros durante preparação, assinatura e envio; escolher snapshot ou exclusão onde necessário.
- [ ] Testar sincronizações NSU concorrentes, rate limits, cursor e falhas; habilitar paralelismo apenas onde estiver comprovado.
- [ ] Definir ordem determinística de aquisição dos recursos, recuperação de deadlocks e limites de concorrência para evitar contenção ou sobrecarga do fisco.

### 3. Operar e recuperar sem improviso

- [ ] Expor pendências com empresa, documento, motivo, instante, estágio e próxima ação, sem credenciais ou dados sensíveis desnecessários.
- [ ] Criar procedimento administrativo auditável para inspeção, reconciliação e liberação específica, com justificativa, geração esperada e comprovação de quiescência quando aplicável.
- [ ] Para lote interrompido, mostrar itens concluídos, incertos e não iniciados; permitir retomada somente dos itens que forem elegíveis após reconciliação, com critérios verificados por teste. Não reexecutar o lote inteiro por padrão.
- [ ] Monitorar bloqueios antigos, falha de worker, fila, expiração/saúde e falha de consulta; definir responsável e prazo operacional acordado, sem apagar bloqueios automaticamente.

## Testes de aceite obrigatórios

| Cenário | Critério |
| --- | --- |
| CNPJ A com resposta desconhecida | Operação de A permanece protegida. Na primeira versão, o lock global também serializa B; permitir B em paralelo só após adotar e provar lock por CNPJ. |
| Duas emissões do mesmo documento | No máximo uma admite efeito; a outra retorna conflito ou aguarda conforme contrato. |
| Duas notas da mesma sequência | Numeração distinta e persistente, inclusive na primeira criação; nenhum conflito silencioso. |
| Inutilização versus reserva | Nunca autorizar reserva e inutilização conflitantes para o mesmo número. |
| Consulta de documento pendente | Consulta/reconciliação é possível sem destravar reenvio; resposta tardia não sobrescreve estado mais novo indevidamente. |
| Processo pausado além do TTL | Recurso conflitante permanece protegido; expiração do cache não libera execução automática. |
| Troca de configuração ou certificado | Operação usa dados consistentes ou a alteração aguarda; outro cliente não é afetado sem conflito. |
| Lote misto interrompido | Resultados concluídos persistem; item incerto não é reenviado; outra empresa segue quando independente. |
| Banco/cache indisponível | Não executar efeito sem comprovar coordenação; falha informada e operação preservada. |
| Operação anterior ainda ativa durante recuperação | Liberação administrativa é impedida até quiescência verificável; se não puder ser verificada, manter bloqueio. |

## Decisão de revisão

O desenho recomendado preserva a sequência compartilhada por CNPJ e a proveniência/autorização por projeto. A revisão adversarial considera coerente não particionar a sequência por projeto, mas o isolamento ainda não está implementado: autenticação, consultas, arquivos, lotes e fluxos assíncronos precisam impor a identidade do projeto. Notas legadas ficam fora do fluxo inicial e serão avaliadas caso a caso. Recomenda-se que dados fiscais recebidos e certificados sejam propriedade do CNPJ, que projetos autorizados tenham permissões explícitas de leitura, que a idempotência seja escopada por projeto e que a primeira versão use MariaDB e lock global. A escala ainda deve ser medida durante operação; não bloqueia a primeira versão conservadora. A VPS com Docker não comprova por si só quiescência de todos os processos ou ausência de respostas fiscais tardias.

O documento `PLANO-LOCK-FISCAL.md` continua válido para invariantes de propriedade, geração, falhas e implantação, mas sua recomendação anterior de bloquear toda a instalação deve ser lida como alternativa conservadora inicial, não como decisão definitiva para o novo desenho por empresa. Nenhuma implementação é aprovada apenas por este documento.
