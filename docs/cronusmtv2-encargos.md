# CronusMTV2.0 · Juros e multa por atraso

**Solicitação de implementação para o time de desenvolvimento**

Versão 1.1 · 20/12/2026 · Financeiro, Fiscal e Integrações

## 01. Pedido e resultado esperado

Implementar no CronusMTV2.0 o registro individual de juros e multa de mora em recebimentos ligados a uma venda ou prestação de serviço já faturada. Acompanhar o ajuste fiscal até a autorização, a conciliação e a entrega ao cliente, quando cabíveis.

> Uma cobrança de R$ 1.000,00 quitada com R$ 20,00 de multa e R$ 10,00 de juros gera uma entrada de R$ 1.030,00. O valor adicional a tratar é R$ 30,00. O principal já faturado nunca deve ser lançado como uma segunda venda.

### Entregas solicitadas

1. Capturar os componentes da baixa manual, Pix, CNAB, retorno bancário e conciliação por extrato. Preservar os valores e identificadores de cada evento.
2. Criar um histórico permanente por empresa e tenant, com suporte a pagamentos parciais, estornos e renegociações. Evitar duplicação entre banco, financeiro e fiscal.
3. Criar uma tela de conferência e uma fila de integração. A baixa financeira deve continuar funcionando durante indisponibilidade fiscal.
4. Permitir preparar e transmitir a NF-e de débito modelo 55, tipo 04, em fluxos separados e sujeitos a autorização. Preservar pendências de modelos sem suporte.
5. Exibir conciliação, histórico e envio manual ao cliente. Entregar migrações, testes e instruções de implantação.

### Decisão de arquitetura

Use a IFW Fiscal API quando a nota original existir nessa instalação. O contrato deste documento é o da IFW. Se a origem estiver somente no motor próprio do Cronus, registre a pendência local e defina com a equipe fiscal o caminho de emissão. Nunca crie uma segunda nota de venda na IFW para obter um ID.

Escolha uma única autoridade emissora por origem e ambiente. Se for necessário manter emissão nativa, implemente um adaptador com as mesmas verificações e garanta que o mesmo recebimento não acione ambos os emissores.

## 02. Pontos de integração no Cronus

A inspeção do código identificou os pontos abaixo. Confirme os caminhos na branch em que a funcionalidade for desenvolvida. As mudanças desta seção são solicitações para o Cronus.

| Componente existente | Alteração solicitada |
| --- | --- |
| `RegistrarBaixaManualParcelaAction` | A baixa guarda `juros_multa` agregado. Persistir `valor_juros` e `valor_multa` separados, com principal pago, vencimento, data e UUID da baixa. |
| `EstornarBaixaManualParcelaAction` | Gravar o evento inverso na mesma transação do estorno local e sinalizar o vínculo fiscal para regularização. |
| `ConciliarRecebimentoExtratoAction` | Vincular a liquidação já existente ou criar uma única ocorrência com identificador estável do banco. |
| `RecebimentosDre::ler` | Respeitar as fontes alternativas do recebimento. Preservar deduplicação por `endToEndId` no Pix e o sinal das devoluções. |
| `LivroRecebimentos::sincronizar` | A rotina exclui e reinsere linhas derivadas. Manter as chaves fiscais fora desse livro reconstruível. |
| `ParcelaRecebimentosObserver` | Usar o padrão de execução após o commit e cobrir atualizações em massa por uma rotina de recuperação. |
| `Parcela::notaFiscalVigente()` e `Cobranca::nfeVendas()` | Identificar a nota de serviço vigente por parcela ou cobrança e as notas de mercadoria da venda. Não selecionar automaticamente a primeira se houver várias. |

### Arquivos para começar

```text
app/Actions/Financeiro/RegistrarBaixaManualParcelaAction.php
app/Actions/Financeiro/EstornarBaixaManualParcelaAction.php
app/Actions/Financeiro/ConciliarRecebimentoExtratoAction.php
app/Services/Relatorios/RecebimentosDre.php
app/Financeiro/Recebimentos/LivroRecebimentos.php
app/Observers/ParcelaRecebimentosObserver.php
app/Models/Parcela.php
app/Models/Cobranca.php
```

Não use `recebimentos.id` como identificador fiscal. Uma reconstrução do livro pode alterar esse ID para a mesma liquidação. A criação de uma nova chave durante o reprocessamento produziria um segundo encargo.

## 03. Dados e fluxo financeiro

### Persistência sugerida

Criar registros próprios para liquidação, distribuição por nota e comandos de integração. O histórico precisa sobreviver à reconstrução da DRE. Use centavos inteiros e datas no fuso da empresa.

| Registro | Dados mínimos |
| --- | --- |
| Liquidação | Tenant, empresa, cobrança, parcela, UUID estável, fonte, referência bancária, vencimento, pagamento, principal, juros, multa, desconto, tarifa e valor bruto recebido |
| Vínculo fiscal | Tipo, ID local, chave autorizada, ambiente, instalação IFW, IDs remotos da empresa e da nota, itens relacionados e parcela dos encargos |
| Integração | Identificador externo, chave de idempotência por ação, corpo enviado sem segredos, tentativas, próximo processamento, erro saneado e IDs remotos |
| Auditoria | Data, usuário, ação, motivo, versão anterior, valores antes e depois, decisão fiscal e confirmação externa |

### Regras de negócio

- Use o UUID da liquidação como identidade durável. Para várias notas na mesma baixa, envie um único `recebimento_id` com `documentos` e guarde os IDs de cada parte. Garanta unicidade por tenant, empresa, ambiente, evento e origem.
- Não some fontes alternativas da mesma baixa. Se o banco só informar o total de acréscimos, solicite a composição ao operador. Não lance todo o valor como juros ou multa por suposição.
- Valide que o valor bruto pago seja igual ao principal liquidado mais juros e multa. Desconto, tarifas bancárias, antecipações, arredondamentos e outras diferenças devem ser classificados à parte.
- Em pagamento parcial, mantenha o saldo do principal no financeiro. Não some o valor original integral de cada baixa parcial para calcular faturamento.
- Se uma cobrança combinar serviços e mercadorias, informe o principal por origem. A IFW distribui juros e multa entre as notas. A soma das partes deve fechar com o comprovante.
- Sem encargo positivo, mantenha apenas a baixa normal. Sem documento autorizado ou vínculo inequívoco, mantenha uma pendência de conferência no Cronus.

## 04. Registrar o recebimento na IFW

A base de todas as rotas deste documento é `/api/v1`. Autentique o servidor do Cronus por `POST /auth/token` com o campo `api_key` da instalação. Guarde `access_token` até `expires_at`. Use HTTPS, credenciais criptografadas e uma associação explícita entre tenant, instalação e empresa.

### Exemplo de uma baixa

```http
POST /api/v1/encargos HTTP/1.1
Authorization: Bearer <TOKEN_IFW>
Idempotency-Key: enc-T7-P812-B34-N55-125-v1
Content-Type: application/json
Accept: application/json
```

```json
{
  "empresa_id": 8,
  "tipo_documento": "nfe",
  "documento_id": 125,
  "recebimento_id": "T7-P812-B34-N55-125",
  "data_recebimento": "2026-12-15",
  "valor_original": "1000.00",
  "valor_principal": "1000.00",
  "valor_multa": "20.00",
  "valor_juros": "10.00",
  "valor_recebido": "1030.00"
}
```

`empresa_id` e `documento_id` são IDs da IFW. Use `nfe` para vendas e `nfse` para serviços. A IFW identifica o ambiente na nota. `valor_original` é o principal de referência, limitado ao valor da nota. Se `valor_principal` for omitido, a IFW assume o valor original. Informe-o sempre em baixas parciais.

O identificador do recebimento aceita até 100 caracteres entre letras, números, ponto, sublinhado, dois-pontos e hífen. O cabeçalho de idempotência exige de 8 a 100 caracteres do mesmo conjunto. Preserve corpo, ordem dos campos, rota e chave ao repetir a mesma intenção.

A resposta HTTP 201 devolve `data.id`, `valor_encargos`, `rateio`, `situacao` e o vínculo fiscal. Salve esse ID antes de iniciar a preparação da nota. Para lotes, envie até 100 baixas em `POST /encargos/lote` dentro de `itens`. Uma falha desfaz o lote inteiro.

## 05. Preparar a nota fiscal de débito

A autorização para registrar encargos deve ser independente das permissões de preparar, transmitir, cancelar e enviar documentos. O operador fiscal revisa a origem, a classificação, a data, o regime e o rateio antes da transmissão.

### Mercadorias com NF-e original modelo 55

Com o encargo 901 registrado para a venda 125, envie `POST /nfes/125/nota-debito` com uma chave de idempotência própria.

```json
{"encargo_id": 901, "confirmar_tributacao": true}
```

A IFW lê o grupo IBS/CBS do XML original. Se ele faltar, exija confirmação do responsável fiscal e informe somente os itens sem o grupo. Este é um exemplo de payload para um único item, com percentuais fictícios. Não copie esses valores para produção.

```json
{
  "encargo_id": 901,
  "confirmar_tributacao": true,
  "tributacao_itens": [
    {"item": 1, "cst": "000", "c_class_trib": "000001",
     "ibs_uf": "0.1000", "ibs_mun": "0.0000", "cbs": "0.9000"}
  ]
}
```

Consulte a [especificação de rateio em NF-e](rateio-encargos-nfe.md) e o [contrato atualizado](API.md#encargos) para a baixa com várias notas, saldos por item e tributação mista. A IFW preserva o grupo de IBS/CBS do XML e aceita declarações apenas para itens sem o grupo. Preserve os IDs de todas as partes retornadas para uma baixa com `documentos`.

A resposta 201 cria um rascunho de modelo 55 sem consumir número. Salve o **novo ID**. A NF-e é de saída, finalidade 6, tipo 04. A data fiscal acompanha o recebimento. Cada item referencia a chave e o número do item original. Confira `vItem` e `vNFTot`. A partir de 2027, a IFW considera os tributos incluídos no total recebido e bloqueia diferenças de arredondamento.

### Serviços e NFC-e

`POST /nfses/{nfse}/nota-debito` com `encargo_id` retorna 409 e `NFSE_DEBITO_INDISPONIVEL` enquanto os XSD instalados admitirem apenas NFS-e regular. Preserve a pendência. Não emita serviço fictício, substituição ou devolução. Para NFC-e, o registro financeiro é possível, mas a preparação fiscal deste fluxo exige origem modelo 55.

## 06. Transmissão, falhas e correções

Grave a baixa local e a tarefa de integração na mesma transação. Execute as chamadas HTTP somente após o commit, em fila. Um processo agendado deve recuperar tarefas interrompidas sem reenviar operações já confirmadas.

| Ação | Rota e comportamento |
| --- | --- |
| Consultar a origem | `GET /nfes/{nfe}` ou `GET /nfses/{nfse}`. Verificar empresa, ambiente, chave e autorização. |
| Transmitir o débito | `POST /nfes/{debito}/transmitir` com `{}`. Use o ID do rascunho de débito, jamais o ID da venda. |
| Recuperar retorno | `POST /nfes/{debito}/consultar-recibo` se houver recibo ou `POST /nfes/{debito}/reconciliar` quando houver chave. |
| Consultar encargo | `GET /encargos/{encargo}`. Ler separadamente `situacao`, `nota_debito_id` e `status_nota`. |
| Estornar | `POST /encargos/{encargo}/estornar` com `motivo` de 15 a 255 caracteres. |
| Renegociar | `POST /encargos/{encargo}/renegociar` com `motivo` e `novo`. O objeto novo repete o contrato de registro com outro identificador e a mesma origem. |

### Correções sem duplicar receita

O estorno preserva o histórico. A renegociação cria um novo registro ligado por `anterior_id` e marca o anterior como renegociado. Só envie a substituição quando houver uma nova composição efetivamente liquidada. Uma promessa de pagamento futura deve ficar no financeiro.

A IFW aceita a correção antes da emissão, com rascunho sem número ou após cancelamento confirmado. Não transmita o rascunho vinculado ao evento desfeito. Se já houver tentativa de transmissão, aprovação ou rejeição, suspenda a correção automática e encaminhe à conferência fiscal. A baixa financeira não cancela uma nota na SEFAZ.

### Recuperação

Renove o token em 401. Em 422, mostre os campos inválidos. Em 409, consulte a origem e procure o registro por `empresa_id` e `recebimento_id`. Em timeout ou 5xx, verifique também `GET /operacoes` antes de repetir. Se mudar o conteúdo, use uma nova chave de idempotência apenas depois de confirmar o resultado anterior.

## 07. Tela, conciliação e entrega ao cliente

Criar a tela **Financeiro → Encargos por atraso**, com acesso à parcela, à cobrança, à nota original e ao documento de ajuste. Incluir filtros por empresa, ambiente, competência de recebimento, origem, cliente, situação financeira e situação fiscal. Aplicar permissões do tenant no servidor e nos jobs.

| Área | Informações e ações |
| --- | --- |
| Baixa | Vencimento, data de pagamento, principal, desconto, juros, multa, recebido, saldo, origem bancária e identificador estável |
| Conferência | Diferença sem classificação, documento ausente, composição parcial, destinatário divergente ou pendência de leiaute |
| Fiscal | Rateio, regime, alíquotas, origem dos dados fiscais, ID do ajuste, número, protocolo e motivo de rejeição |
| Histórico | Autor, data, motivo, operação remota, tentativas, estorno e vínculo com eventual substituto |
| Entrega | Baixar DANFE/XML e enviar manualmente ao destinatário confirmado |

### Consultas da IFW

- `GET /encargos` lista os registros. `GET /encargos/pendentes` mostra os ativos ainda sem nota vinculada. Para rascunhos e rejeições, confira `status_nota` na listagem geral.
- `GET /encargos/resumo?empresa_id=8&competencia=2026-12` consolida os ativos por empresa, ambiente, competência e tipo. O relatório soma os principais efetivamente liquidados, juros e multas.
- `GET /nfes?finalidade=debito_encargo` separa os ajustes. Use `finalidade=venda` para excluir débitos de encargos das vendas. Não gere nova cobrança, comissão, saída de estoque ou segundo lançamento de receita sobre o mesmo valor.
- `GET /encargos/{encargo}` apresenta a conciliação após a autorização. Compare os valores esperados de CBS e IBS com os dados já importados para a chave e competência. Um valor observado nulo significa ausência de dados. Mantenha o relatório informativo.

### WhatsApp opcional

Após autorização e confirmação do telefone, use `POST /nfes/{debito}/whatsapp` com `telefone` em dígitos com DDI, `formato` igual a `pdf` ou `xml` e `legenda` opcional. Utilize uma chave própria para cada arquivo. Registre `data.id` do envio. Confira a conversa antes de repetir um envio sem confirmação. Não envie o documento duas vezes pelo Cronus e pela IFW.

## 08. Critérios de aceite e liberação

Os testes abaixo devem passar no Cronus com HTTP simulado e banco isolado. A homologação fiscal exige uma instalação de teste com os emissores e certificados corretos.

| Cenário | Evidência esperada |
| --- | --- |
| Baixa sem atraso ou sem encargo | Nenhuma solicitação de débito de mora. |
| R$ 1.000 + R$ 20 + R$ 10 | Financeiro totaliza R$ 1.030 e só R$ 30 ficam vinculados ao ajuste. |
| R$ 40 de principal e R$ 3,01 de encargos | Em itens de R$ 60 e R$ 40, juros de R$ 1,01 e multa de R$ 2 geram R$ 1,81 e R$ 1,20. O principal restante é R$ 60. |
| Pix repetido, retorno bancário duplicado ou reconstrução do livro | O mesmo evento mantém a identidade. Não há segundo registro, nota ou movimentação. |
| Encargo agregado sem composição | A tela exige conferência. Nenhuma separação automática sem evidência. |
| Erro no segundo item do lote | Nenhum registro do lote persiste. A baixa financeira permanece íntegra. |
| NFS-e sem suporte ou NFC-e | Nenhuma nota artificial. A pendência é visível e recuperável. |
| Estorno, renegociação ou retorno incerto | Histórico preservado, sem reenvio cego. A nota autorizada não é cancelada por efeito da baixa. |
| Empresa ou tenant incorreto | Nenhum acesso a dados, credenciais ou documentos de outra empresa. |
| Serviço fiscal indisponível | A baixa finaliza. A tarefa fica disponível para recuperação e auditoria. |

### Implantação e fontes

Liberar primeiro o registro e a conferência. Em seguida, validar a emissão em homologação. A IFW bloqueia a transmissão do débito em produção por padrão. Só ativar `FISCAL_DEBITO_ENCARGOS_PRODUCAO` após aprovação fiscal e testes. No Cronus, controlar a permissão por empresa. Não emitir ajustes retroativos em massa ao reconstruir o livro.

Validar com a contabilidade o enquadramento e a vigência. Consultar a [Resolução CGSN 196/2026](https://normasinternet2.receita.fazenda.gov.br/#/consulta/externa/154694), a [LC 214/2025, art. 12](https://www2.camara.leg.br/legin/fed/leicom/2025/leicomplementar-214-16-janeiro-2025-796905-normaatualizada-pl.html), as [regras da NF-e](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/RegrasDeValida%C3%A7%C3%A3o.html) e os [esquemas da NFS-e](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/). A inclusão dos encargos na receita bruta do Simples a partir de 2027 não autoriza inferir emissão automática universal.
