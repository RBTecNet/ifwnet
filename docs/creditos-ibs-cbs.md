# Créditos de IBS e CBS

**Guia técnico de integração, conciliação e utilização**

Versão 1.0 · Referência em 20/12/2026 · Brasil

Para equipes fiscais, de engenharia, produto e testes. Os exemplos usam HTTP, JSON e pseudocódigo. Nenhum deles depende de um ERP, linguagem, banco de dados ou framework específico.

> A pergunta central é quanto a empresa ainda pode utilizar, por tributo e data de corte. A resposta depende do regime, da confirmação fiscal e da cobertura dos dados. Uma nota recebida, isoladamente, não responde a essa pergunta.

## 01. Como aplicar este guia

**Resultado esperado.** Uma consulta por contribuinte e período deve mostrar a origem documental, o crédito em análise, o valor já utilizado, o saldo observado, a data da última atualização e eventuais lacunas. A geração de guia, o pagamento, o pedido de ressarcimento e a transmissão de ajustes ficam fora do escopo.

### Mapa de leitura

| Seções | Decisão que a equipe precisa tomar |
| --- | --- |
| 02 a 04 | Quem pode aproveitar crédito, em que ordem e com qual regra de transição? |
| 05 a 07 | Como consultar a CBS, buscar o arquivo e interpretar cada posição? |
| 08 e 09 | Como receber o extrato de IBS e recompor as operações sem duplicar lançamentos? |
| 10 a 12 | Como persistir, conciliar e expor dados a sistemas consumidores? |
| 13 e 14 | Como operar o serviço, tratar falhas e homologar os cálculos? |
| 15 | Onde conferir a legislação, os contratos externos e suas versões? |

### Convenções

- **Regra fiscal** identifica uma condição legal ou regulamentar. Registre a norma e a vigência aplicadas em cada decisão.
- **Contrato externo** identifica uma especificação publicada pelo órgão. Confirme a etapa de implantação e as credenciais do ambiente antes de chamar o serviço.
- **Projeto sugerido** identifica escolhas de engenharia reutilizáveis. Os nomes de tabelas, estados locais e rotas internas podem ser adaptados.

Os exemplos são fictícios. Os marcadores [F1] a [F10] remetem às fontes da seção 15. Ao importar este arquivo para outro repositório, mantenha a data de referência e os links para poder revisar as regras.

## 02. Fontes, responsabilidades e limites

### O que cada integração entrega

| Aspecto | CBS · Receita Federal | IBS · Comitê Gestor do IBS |
| --- | --- | --- |
| Fonte | Apuração assistida da CBS | Conta corrente fiscal por operação |
| Acesso documentado | OAuth 2.0, fluxo Client Credentials | Credenciais próprias do Portal do Contribuinte |
| Unidade recebida | Posição de crédito associada a período, origem e documento | Lançamentos de operação distribuídos em arquivos |
| Estratégia local | Guardar revisões e selecionar a posição vigente | Reunir as partes e aplicar cada movimento uma vez |
| Situação na data de referência | Produção restrita e produção beta [F4] | Etapa 1 em homologação no manual v1.10. Produção ainda indicada como futura [F9] |

A CBS é a Contribuição sobre Bens e Serviços. O IBS é o Imposto sobre Bens e Serviços. As credenciais, as respostas e os saldos são separados. O acesso a documentos fiscais por NSU não concede, por si, acesso à apuração assistida.

### Fluxo recomendado

1. **Identificar.** Resolva a empresa, o contribuinte fiscal, os estabelecimentos, o ambiente e a autorização do operador. Preserve o identificador como texto.
2. **Coletar.** Use um adaptador por provedor. Registre solicitações e notificações em armazenamento durável antes de iniciar o processamento em segundo plano.
3. **Conferir.** Arquive o original protegido. Valide versão, contribuinte, período, tipos, partes e totais de controle.
4. **Conciliar.** Compare a posição oficial com os documentos e eventos locais. Mantenha separado o que foi observado, o que foi calculado e o que permanece incerto.
5. **Publicar.** Disponibilize resultados de leitura com origem, cobertura, versão e horário. Encaminhe exceções para revisão fiscal.

> Em 2026, se cumpridas as obrigações acessórias previstas, a apuração tem caráter informativo e não produz efeitos tributários [F2]. Marque esse contexto explicitamente. Não transforme uma simulação em crédito financeiro de abertura de 2027.

## 03. Quando uma aquisição gera crédito

**Regra fiscal · LC 214/2025, arts. 27, 41, 47 a 52 e 57 [F1].** Registre o regime do adquirente e do fornecedor na data da operação. Um cadastro atualizado hoje pode divergir do enquadramento aplicável à aquisição.

| Situação | Tratamento de referência |
| --- | --- |
| Adquirente no regime regular | Verificar documento fiscal eletrônico idôneo, elegibilidade da aquisição e extinção do débito correspondente, ressalvadas exceções legais. |
| Adquirente paga IBS/CBS pelo Simples Nacional | Sem apropriação própria desses créditos na sistemática do DAS. |
| Optante pelo Simples com IBS/CBS no regime regular | Aplicar as regras do regime regular durante a vigência da opção. |
| Adquirente regular compra de fornecedor que recolhe pelo Simples | Observar o limite do montante devido pelo fornecedor nesse regime e os demais requisitos legais. Não estimar pela alíquota cheia. |
| Uso ou consumo pessoal e demais vedações | Impedir liberação automática. Verificar a destinação e as hipóteses legais aplicáveis ao caso. |
| Crédito presumido ou regime específico | Exigir fundamento próprio, base, limite e destinação permitida. Pode haver restrições ao ressarcimento. |

### Verificação por operação

O débito pode ser extinto por compensação, pagamento do contribuinte, recolhimento na liquidação financeira, recolhimento pelo adquirente ou pagamento do responsável legal. A quitação comercial da fatura, isoladamente, não comprova a extinção tributária.

O art. 48 dispensa a exigência de extinção quando nenhuma das duas modalidades nele indicadas tiver sido implementada, observados os valores corretamente destacados. As modalidades são o recolhimento na liquidação financeira e o recolhimento pelo adquirente. Aplique a exceção conforme a vigência e a regulamentação, sem presumir que ela se estende a toda operação.

### Eventos posteriores

Cancelamento, devolução, deterioração, perda e outros eventos podem alterar a posição. Reavalie o crédito conforme a hipótese legal, inclusive ajustes parciais. Preserve a situação anterior, o evento que motivou a mudança e a evidência da posição posterior. Se faltar informação essencial, apresente **em revisão**.

## 04. Ordem de utilização e transição de 2027

**Regra fiscal · arts. 53 a 55 [F1].** Separe os tributos desde a origem. Um saldo de CBS não quita IBS. A mesma vedação se aplica no sentido inverso. A transferência para outro titular é, em regra, vedada, com exceções legais como determinadas sucessões societárias.

### Ordem geral de compensação

1. Saldos do mesmo tributo de períodos anteriores já vencidos, ainda abertos e fora da dívida ativa, com os acréscimos legais.
2. Débitos do próprio período, observada a sequência cronológica fiscal.
3. Débitos de períodos posteriores em ordem cronológica ou, quando cabível, pedido de ressarcimento em lugar desse aproveitamento futuro.

O direito de utilização tem prazo geral de cinco anos a partir do primeiro dia do período seguinte à apropriação. Para apropriação mensal em março de 2027, a contagem começa em 01/04/2027. Guarde a data da apropriação, inclusive em situações de sucessão. A emissão da nota pode ocorrer em outra data.

### Exceção temporária · Ato Conjunto RFB/CGIBS 15/2026 [F3]

Nas apurações de janeiro a outubro de 2027, admite-se também compensar débito ainda não vencido de período anterior com crédito apropriado do mesmo tributo. A regra exclui a importação de bens materiais. Não atribua uma prioridade nova à exceção sem base regulamentar.

| Tributo e competência | Estimativa | Saldo definitivo |
| --- | --- | --- |
| IBS · jan a mar/2027 | Regra própria do art. 2º | Último dia útil de abril/2027 |
| CBS · jan a mai e IBS · abr a mai/2027 | Último dia útil do mês seguinte | Último dia útil do segundo mês seguinte |
| CBS e IBS · jun a out/2027 | Último dia útil do mês seguinte | Dia 15 do segundo mês seguinte |

Antecipe vencimentos sem expediente para o dia útil anterior, conforme o ato. Observe a dispensa da estimativa em caso de quitação integral no prazo aplicável e a regra dos arranjos de pagamento. Se oferecida, a apuração assistida da estimativa é obrigatória.

**Exemplo.** Restam R$ 900 de CBS de março após pagamentos e ajustes. Um crédito elegível de abril de R$ 350 pode reduzir o saldo ainda não vencido para R$ 550. Se os R$ 900 já tiverem sido quitados, não há esse débito para abater. Registre a estimativa paga uma única vez.

## 05. CBS · credenciais e abertura de consulta

**Contrato externo · Receita Federal, API v2 [F4–F6].** O contribuinte ou procurador autorizado gera credenciais para a matriz no serviço “Gerar Credencial de Acesso”. Obtenha o token OAuth 2.0 por Client Credentials conforme o manual Receita Integra da credencial. Mantenha a URL de autenticação configurável e valide a autorização para cada raiz.

### Bases de serviço

```text
Produção restrita
https://api.receitafederal.gov.br/prr-apuracao-cbs/v2

Produção beta
https://api.receitafederal.gov.br/apuracao-cbs/v2
```

| Recurso relativo à base | Conteúdo |
| --- | --- |
| `POST /creditos/{cnpj}` | Posições de crédito incluídas ou alteradas |
| `POST /debitos/{cnpj}` | Débitos para conciliar com as operações |
| `POST /pagamentos/{cnpj}` | Pagamentos registrados |
| `POST /recolhimentos/{cnpj}` | Recolhimentos na condição de adquirente |

Substitua `{cnpj}` pelos oito dígitos da raiz. Os quatro recursos têm contratos de retorno próprios. O exemplo a seguir usa produção restrita e dispensa webhook.

```http
POST /prr-apuracao-cbs/v2/creditos/12345678 HTTP/1.1
Host: api.receitafederal.gov.br
Authorization: Bearer <TOKEN_RFB>
Content-Type: application/json

{"urlRetorno":""}
```

Em uma abertura aceita, espere HTTP **201** e persista o corpo antes de agendar outra ação.

```json
{"tiqueteSolicitacao":"TQ-EXEMPLO-001","tEASegundos":120}
```

`tEASegundos` é uma previsão. O valor `-1` indica ausência de estimativa. Trate o tíquete como texto opaco. Uma abertura aceita comprova apenas que a Receita recebeu a solicitação.

## 06. CBS · acompanhamento e janela de dados

### Sequência de processamento [F5–F7]

1. **Notificação opcional.** Com webhook, informe `urlRetorno` pública em HTTPS. A Receita testa a URL com HEAD e notifica por POST. Sem webhook, envie a string vazia e consulte a situação pelo tíquete.
2. **Confirmação.** Faça `GET /situacao/{tiqueteSolicitacao}` na mesma base com o Bearer da Receita. Use o tíquete mesmo se o webhook não chegar.
3. **Link temporário.** Após `CONCLUIDA`, chame `GET /download/{tiqueteSolicitacao}` com Bearer. Leia `urlAssinada` e, quando presente, `urlAssinadaExpiraEm`.
4. **Arquivo.** Faça GET na URL assinada com um cliente separado, sem Bearer, cookies ou cabeçalhos de autenticação adicionais. Valide o JSON UTF-8, a identidade do consumidor e a raiz. Descarte o link após o uso.

| Situação externa | Próxima ação sugerida |
| --- | --- |
| `PENDENTE` ou `EM_PROCESSAMENTO` | Reconsultar o mesmo tíquete com intervalo crescente e variação aleatória. |
| `CONCLUIDA` | Obter o link e baixar o arquivo. Só concluir localmente depois da importação. |
| `ERRO` ou `EXPIRADA` | Registrar `codigoErro` e `mensagemErro` saneada. Investigar antes de reabrir. |

### Limites que afetam o agendamento

- São até **quatro aberturas por API, por dia e por credencial**, com reinício à meia-noite. Compartilhe a contagem entre processos. Uma mesma credencial pode atender várias raízes.
- O processamento pode durar até **240 minutos**. O arquivo fica disponível por até **48 horas** após a conclusão. Respeite também o vencimento informado para a URL.
- Com consulta concluída nos últimos três meses, o provedor retorna mudanças desde a última conclusão bem-sucedida, limitadas aos últimos oito dias. Sem conclusão nesse intervalo, parte do primeiro dia do mês corrente.

> A conclusão no provedor pode anteceder a gravação local. Um arquivo perdido não reaparece necessariamente na próxima consulta. Preserve o tíquete, recupere o arquivo enquanto válido e sinalize lacunas para conferência no portal. Não interprete a primeira consulta como histórico completo.

## 07. CBS · leitura do arquivo de créditos

**Contrato externo [F6 e F8].** Exemplo fictício de arquivo da consulta de créditos. Cada elemento de `apuracao` corresponde a um período no formato MM/AAAA.

```json
{
  "tiqueteSolicitacao": "TQ-EXEMPLO-001",
  "ni": "12345678",
  "niConsumidor": "12345678000199",
  "geradoEm": "2026-12-04T10:00:00-03:00",
  "apuracao": [{
    "pa": "11/2026",
    "creditos": [{
      "origem": 0,
      "documento": 55,
      "chave": "35261112345678000199550010000000011000000010",
      "emissao": "2026-11-12T08:00:00-03:00",
      "registro": "2026-11-12T09:00:00-03:00",
      "atualizacao": "2026-12-03T14:00:00-03:00",
      "cbs": {
        "apurado": 1000.00,
        "apropriacao": {
          "aApropriar": 250.00,
          "apropriado": 750.00,
          "utilizacao": {
            "utilizado": 300.00,
            "naoUtilizado": {"saldoCredor": 450.00}
          }
        }
      }
    }]
  }]
}
```

**Leitura.** Dos R$ 1.000 apurados, R$ 250 ainda aguardam apropriação. Dos R$ 750 apropriados, R$ 300 já foram usados. A posição informa R$ 450 de saldo. É um exemplo informativo de 2026.

Use `cbs.apropriacao.utilizacao.naoUtilizado.saldoCredor` como saldo observado por posição. Não subtraia outra vez `utilizado` ou `pedidoRessarcimento`. Guarde também os valores suspensos, prescritos, inapropriáveis, inutilizáveis, restabelecidos e excedentes.

O contrato exige `apurado` e `saldoCredor`, mesmo com valor zero. A ausência de valores opcionais que o contrato omite quando zerados pode ser normalizada para zero. Um grupo obrigatório ausente invalida o registro. `apuracao: []` informa uma janela sem alterações e preserva o histórico anterior.

## 08. IBS · habilitação e entrega por arquivos

**Contrato externo · CGIBS, MOC v1.10 [F9].** A primeira etapa descreve habilitação, notificação e obtenção de arquivos em homologação. O cronograma do manual não confirma produção definitiva. A consulta direta de saldo está prevista em etapa posterior. Confira a versão vigente no portal antes da implantação.

### Acesso e habilitação

Selecione no Portal do Contribuinte o contribuinte para o qual possui autorização. Gere Client ID e Client Secret e armazene-os no cofre de segredos. O manual indica que a geração de novo par invalida o anterior. Planeje a atualização coordenada de todos os consumidores.

A rota relativa abaixo é a proposta publicada na seção 5.1 do manual. Substitua o host pela base oficial habilitada. Confirme a grafia dos campos com o contrato de homologação. O endereço de notificação é obrigatório para essa habilitação e o token do contribuinte é opcional.

```http
POST /v1/aassist/habilitar HTTP/1.1
Host: <HOST_CGIBS_DO_AMBIENTE>
ClientID: <IDENTIFICADOR_CGIBS>
ClientSecret: <SEGREDO_CGIBS>
Content-Type: application/json

{
  "queroHabilitar": "HAB",
  "webhookUrl": "https://integrador.example/avisos/ibs",
  "tokenContrib": "<SEGREDO_EXCLUSIVO_DO_WEBHOOK>"
}
```

### Do aviso ao conjunto completo

1. Receba o aviso do processamento diário ou da solicitação manual. Valide `tokenContrib` quando configurado e confira o contribuinte esperado.
2. Registre `idSolic`, tipo, situação, intervalo, validade, quantidade de arquivos e identificadores das partes. Use a validade concreta do aviso.
3. Baixe cada parte pelo mecanismo “Obter Arquivo” autorizado pelo CGIBS. O anexo do manual descreve o conteúdo. Não deduza uma URL de download a partir do nome ou ID do arquivo.
4. Se o acesso por API ainda não estiver habilitado, permita importar arquivos obtidos no portal com as mesmas verificações de integridade e procedência.

Um arquivo diferencial contém mudanças. O arquivo manual pode cobrir um intervalo já importado. Nenhum dos dois deve gerar duplicação.

## 09. IBS · reconstrução da conta corrente

**Contrato externo [F9].** A conta corrente descreve movimentos com sinal. Cada operação possui identificador próprio e pode aparecer em mais de uma parte. Aplique as variações de cada lançamento exatamente uma vez.

| Caminho no arquivo | Verificação |
| --- | --- |
| `header.parametrosgeracao` | Conferir `datainicial`, `datafinal` e `qtdoperacoes` em cada arquivo. |
| `header.operacoes[]` | Preservar `ID`, `CHAVE_ACESSO`, emissão, autorização e identificação das partes. |
| `extrato_cc.lista[]` | Guardar o ID do lançamento, `DTH_LANCTO`, `MOV` e as variações monetárias. |
| `extrato_cc.hash` | Preservar como metadado acumulado. O manual ainda prevê definições técnicas futuras. |

### Exemplo de uma operação entregue em duas partes

Valores em reais. As colunas representam as variações recebidas. O saldo inicial do exemplo é zero e todo o histórico da operação está presente.

| Parte e evento | A apropriar | Não utilizado | Utilizado |
| --- | ---: | ---: | ---: |
| 1 · Aquisição | +1.000,00 | 0,00 | 0,00 |
| 1 · Apropriação | −750,00 | +750,00 | 0,00 |
| 2 · Compensação | 0,00 | −300,00 | +300,00 |
| **Posição reconstruída** | **250,00** | **450,00** | **300,00** |

No MOC v1.10, as três colunas correspondem a `CREDITO_A_PROPRIAR`, `CREDITO_NAO_UTILIZADO` e `CREDITO_UTILIZADO`. Preserve a grafia de `CREDITO_A_PROPRIAR`. Armazene também os movimentos de débito e recursos financeiros. Não derive valores a partir do texto livre de `MOV`.

**Critério de fechamento.** Verifique todas as partes, confira os dados repetidos da operação, elimine duplicatas por ID e processe os lançamentos na ordem de negócio. Se a parte 2 chegar sozinha, o movimento de −300 não demonstra saldo devedor. A cobertura é parcial até recuperar a parte 1 ou um saldo inicial conciliado.

A posição calculada pelo sistema deve ser identificada como **reconstruída** até a conciliação com o demonstrativo oficial da competência.

## 10. Persistência e rastreabilidade

**Projeto sugerido.** Modele separadamente a coleta, o arquivo original, a posição de crédito, o lançamento e a decisão fiscal. Um armazenamento relacional é conveniente, mas as invariantes abaixo também se aplicam a outros bancos.

| Entidade | Campos principais e restrições |
| --- | --- |
| `contribuinte` | ID interno, organização, raiz, estabelecimentos e regime com datas de início e fim. |
| `conexao` | Contribuinte, provedor, ambiente, referência ao segredo, escopo autorizado e versão do contrato. |
| `coleta` | ID local, conexão, recurso, chave de idempotência, tíquete externo, estado, datas, cobertura e tentativas. |
| `arquivo` | Coleta, ID externo da parte, local privado, tamanho, impressão digital local, versão do esquema e data de validação. |
| `posicao_cbs` | Contribuinte, período, origem, tipo, chave textual, atualização da fonte, valores, arquivo e revisão local. |
| `movimento_ibs` | Contribuinte, ID da operação, ID do lançamento, instante, tipo e valores com sinal. Preserve a origem de cada parte. |
| `conciliacao` | Tributo, documento, período, valores local e oficial, diferença, motivo, responsável, evidências e data de resolução. |
| `decisao` | Contribuinte, tributo, regra e versão, referência da posição, valor, destino, data de corte e aprovação. |

### Identidade e precisão

- Inclua organização, contribuinte, ambiente e provedor em todas as restrições de unicidade relevantes. Mantenha homologação, beta e produção segregadas.
- Preserve CNPJ, chaves, tíquetes e códigos como texto. A CBS admite chave de até 100 caracteres. O tipo de documento não se restringe a NF-e. O código 91, por exemplo, representa NFS-e [F6].
- Use decimal exato, como `DECIMAL(18,2)` para os valores monetários da CBS, e precisão suficiente para somatórios. Converta os números do JSON sem passar por ponto flutuante binário.
- Mantenha o período fiscal, a data de emissão, a atualização da fonte e a ingestão local em campos distintos. Preserve o fuso recebido. Documente como interpretar horários sem deslocamento explícito.

O armazenamento das revisões deve permitir reconstruir a posição conhecida em uma data passada e identificar o arquivo que a sustentou.

## 11. Importação e conciliação

### Algoritmo independente de tecnologia

```text
receber(arquivo, coleta):
  conferir origem, ambiente, contribuinte e esquema
  guardar original em armazenamento privado
  se parte já aplicada com conteúdo idêntico: devolver recibo
  se mesmo identificador com conteúdo diferente: abrir divergência

  iniciar transação ou publicação atômica equivalente
    se CBS:
      para cada posição no arquivo:
        guardar revisão e comparar atualização da fonte
        publicar só a revisão vigente de identidade inequívoca
    se IBS:
      para cada lançamento ainda não processado:
        gravar movimento com seu sinal e vínculo de origem
      se todas as partes e saldo inicial estiverem conciliados:
        recompor a posição na data de corte
    guardar recibo, contagens e cobertura da importação
  confirmar transação
  conciliar documentos e eventos afetados
```

**CBS.** Como ponto de partida, combine raiz, período, origem, código de documento e chave. Confirme em homologação se a combinação distingue posições legítimas. Havendo ambiguidade, preserve as linhas e suspenda a consolidação. Uma revisão com data mais antiga não substitui a atual. Mesma data com conteúdo conflitante exige revisão.

**IBS.** Combine a operação com o ID do lançamento dentro do escopo da conexão. A repetição da operação em outra parte é esperada. Movimentos novos integram o histórico mesmo quando remetem a um período já encerrado. Recalcule as datas afetadas e registre a retificação.

### Divergências que exigem ação

| Observação | Ação sugerida |
| --- | --- |
| XML recebido sem posição correspondente | Verificar atraso, período, raiz e elegibilidade. Manter em análise. |
| Crédito oficial sem XML local | Recuperar o documento ou justificar a origem, inclusive crédito presumido. |
| Divergência de valor | Comparar o mesmo conceito e corte temporal. Separar destaque, apropriação, utilização e estorno. |
| Parte faltante ou consulta perdida | Bloquear o fechamento automático. Repor o intervalo ou registrar a exceção. |

## 12. Contrato interno de leitura

**Projeto sugerido.** As rotas a seguir pertencem ao sistema consumidor. Cada projeto escolhe seu prefixo e mecanismo de autenticação. O cliente de negócio não recebe as credenciais do fisco.

| Método e caminho relativo | Comportamento sugerido |
| --- | --- |
| `POST /v1/empresas/{id}/coletas` | Aceitar tributo, ambiente e recurso. Exigir idempotência. Devolver 202 e ID local. |
| `GET /v1/coletas/{id}` | Consultar andamento, datas e falhas saneadas. |
| `GET /v1/empresas/{id}/creditos` | Filtrar por tributo, período, documento e atualização. Paginar por cursor estável. |
| `GET /v1/empresas/{id}/saldos` | Exibir posição, cobertura e origem de cada tributo na data de corte. |
| `GET /v1/empresas/{id}/divergencias` | Recuperar pendências e referências para auditoria. |

### Exemplo de resposta para uma simulação

```json
{
  "empresaId": "org-17",
  "tributo": "CBS",
  "ambiente": "producao_beta",
  "competencia": "2026-11",
  "corte": "2026-12-04T10:00:00-03:00",
  "cobertura": "parcial",
  "natureza": "informativa",
  "moeda": "BRL",
  "apurado": "1000.00",
  "aApropriar": "250.00",
  "apropriado": "750.00",
  "utilizado": "300.00",
  "saldoObservado": "450.00",
  "saldoLiberadoParaUso": null,
  "coletaId": "col-407"
}
```

A API interna usa valores decimais em strings. `null` significa que o sistema não determinou um saldo elegível para uso. O valor `"0.00"` representa uma posição conhecida de zero. Um documento isolado pode ter saldo positivo sem comprovar o saldo global do contribuinte.

Restrinja todo acesso, inclusive por ID de coleta, à organização autorizada. Uma reabertura com a mesma chave e o mesmo corpo deve devolver o ID existente. Corpo divergente com a mesma chave deve gerar conflito.

## 13. Operação segura e recuperação

### Política sugerida para falhas

| Evento | Ação do integrador |
| --- | --- |
| 400 ou rejeição do corpo | Validar raiz, campos, ambiente e resposta ao HEAD. Corrigir antes de criar outra solicitação. |
| 401 ou 403 | Verificar autorização da matriz, escopo e validade da credencial. Reautenticar de forma controlada. |
| 404 no download | Conferir tíquete, ambiente e validade do arquivo. Solicitar reposição assistida se a janela não puder ser recuperada. |
| 429 | Suspender novas aberturas na cota afetada e reagendar. Evitar laços de tentativas. |
| Timeout após POST | Marcar resultado desconhecido. Investigar se houve aceite antes de repetir. A idempotência local não garante a do órgão. |
| Timeout em GET | Limitar tentativas, aumentar intervalos e interromper antes da expiração. |
| Arquivo inválido ou versão inesperada | Isolar o arquivo e preservar a última posição íntegra. Registrar incompatibilidade sem expor dados fiscais. |

### Proteção das notificações

O webhook da CBS não dispõe de assinatura ou autenticação de origem adicional no contrato consultado [F7]. Receba o aviso como sinal de processamento. Só avance após consultar a API autenticada com um tíquete conhecido. Um erro sem tíquete não deve alterar uma coleta por aproximação. Use HTTPS e os controles de origem divulgados pelo órgão.

No IBS, confira o token previamente cadastrado quando houver. Valide a associação entre solicitação, CNPJ e ambiente. Aceite apenas os destinos de download previstos pelo provedor. Isole a extração de arquivos compactados e imponha limites de tamanho e quantidade de entradas.

### Monitoramento

Acompanhe última coleta aplicada, atraso da fonte, cobertura por período, partes ausentes, cota consumida, arquivos próximos de expirar e divergências abertas. Alerte antes de perder uma janela de consulta. Defina retenção, cópias de segurança e testes de restauração com a equipe responsável.

Não registre segredos, links assinados, identificadores pessoais completos ou conteúdo fiscal bruto nos logs. Use IDs internos de correlação e segregue o acesso ao arquivo original.

## 14. Homologação e critérios de aceite

Use arquivos fictícios e respostas simuladas para validar o processamento local. Na homologação externa, confira as credenciais e os resultados com o responsável fiscal do contribuinte.

| Caso de teste | Resultado esperado |
| --- | --- |
| CBS · exemplo da seção 07 | R$ 450 de saldo observado. Nenhum valor liberado para uso financeiro em modo informativo. |
| CBS · arquivo repetido e janela vazia | A posição permanece R$ 450. O histórico registra a coleta sem somar o crédito novamente. |
| CBS · atualização posterior para R$ 320 | O saldo vigente passa a R$ 320. Uma revisão antiga recebida depois não restaura os R$ 450. |
| CBS · falta `saldoCredor` | O registro falha na validação. Um zero explícito é aceito. |
| CBS · webhook duplicado ou sem tíquete reconhecido | Nenhuma baixa ou importação por confiança exclusiva no aviso. |
| IBS · segunda parte recebida primeiro | A cobertura fica parcial. Após a parte 1, o exemplo da seção 09 produz R$ 450 não utilizados. |
| IBS · mesmo lançamento em dois arquivos | Um único efeito financeiro. Conteúdo conflitante gera divergência. |
| Dois tributos e mesmo documento | Saldos separados. Uma proposta de compensação cruzada é bloqueada. |
| Regime ou vigência incompatível | A regra automática é suspensa e o caso recebe motivo de revisão. |
| Transição de 2027 | Confirmar tributo, período, vencimento, saldo em aberto e exclusões. Um pagamento prévio não é abatido duas vezes. |
| Acesso entre empresas ou ambientes | Acesso negado sem revelar conteúdo fiscal. Nenhuma mistura de saldos. |
| Falha antes da confirmação da importação | Nenhuma publicação parcial como definitiva. Retomada sem duplicação. |

### Antes de habilitar o serviço

1. Compare uma competência completa com o portal e verifique exemplos de cancelamento, devolução e ressarcimento.
2. Teste indisponibilidade, rotação de credenciais e recuperação de arquivos. Registre a versão do contrato e os resultados.
3. Habilite primeiro a consulta. Mantenha decisões financeiras sujeitas à validação fiscal e a permissões próprias.

## 15. Referências e manutenção

Fontes verificadas em **20/12/2026**. Os links apontam para os órgãos responsáveis. Confira alterações de versão, vigência e ambiente antes de ativar novas regras.

### Legislação e transição

- **[F1]** [Lei Complementar 214/2025, texto atualizado](https://www2.camara.leg.br/legin/fed/leicom/2025/leicomplementar-214-16-janeiro-2025-796905-normaatualizada-pl.html). Câmara dos Deputados. Ver arts. 27, 39, 41, 45 a 57 e 348.
- **[F2]** [Ato Conjunto RFB/CGIBS 1/2025](https://www.in.gov.br/en/web/dou/-/ato-conjunto-rfb/cgibs-n-1-de-22-de-dezembro-de-2025-677624586). Diário Oficial da União. Ver art. 3º, parágrafo único, sobre 2026.
- **[F3]** [Regime transitório e cronograma de 2027](https://www.gov.br/receitafederal/pt-br/assuntos/noticias/2026/dezembro/receita-federal-e-comite-gestor-ampliam-prazo-para-pagar-cbs-e-ibs-de-janeiro-a-outubro-de-2027/). Receita Federal, 16/12/2026. Ato Conjunto RFB/CGIBS 15/2026, arts. 2º a 7º.

### Receita Federal · CBS

- **[F4]** [Credenciais para as APIs v2](https://www.gov.br/receitafederal/pt-br/assuntos/noticias/2026/novembro/receita-federal-libera-acesso-as-novas-apis-de-apuracao-da-cbs) e [comunicado de dezembro](https://www.gov.br/receitafederal/pt-br/assuntos/noticias/2026/dezembro/liberadas-novas-apis-para-apuracao-de-cbs/). Ambientes e escopo dos serviços.
- **[F5]** [Guia das APIs assíncronas](https://docs.receitafederal.gov.br/apuracao-cbs/guiaapiassincrona.html) e [índice de serviços](https://docs.receitafederal.gov.br/apuracao-cbs/). Pré-requisitos, autenticação, cotas e processamento.
- **[F6]** [Créditos em operações de consumo](https://docs.receitafederal.gov.br/apuracao-cbs/credito.html). Documento v1.5 de 11/12/2026, contrato de entrada, domínios e campos de retorno.
- **[F7]** [Situação](https://docs.receitafederal.gov.br/apuracao-cbs/situacao-solicitacao.html), [download](https://docs.receitafederal.gov.br/apuracao-cbs/download.html) e [perguntas frequentes](https://docs.receitafederal.gov.br/apuracao-cbs/faq.html). Estados, notificações, limites e expiração.
- **[F8]** [JSON Schema do arquivo de créditos](https://docs.receitafederal.gov.br/apuracao-cbs/schemas/credito-retorno.schema.json). Draft 2020-12. Valide o conteúdo antes de normalizar campos monetários.

### Comitê Gestor · IBS

- **[F9]** [Página da integração do IBS](https://cgibs.gov.br/apuracao-assistida-do-ibs) e [manual v1.10](https://cgibs.gov.br/upload/arquivos/202609/23171119-moc-api-apuracao-assistida-ibs-v1-10-23092026.pdf). Cronograma, seções 3 a 5 e anexos de arquivos e lançamentos.
- **[F10]** [Portal de Serviços do CGIBS](https://cgibs.gov.br/portal-de-servicos). Entrada para os serviços e autorizações do contribuinte.

### Revisão de versão

Mantenha uma matriz por provedor, versão, ambiente, início e fim de vigência. Antes de migrar, compare os esquemas, execute novamente os casos da seção 14 e documente o efeito sobre períodos já conciliados. Use este guia como referência de implementação e submeta decisões fiscais específicas à análise profissional.
