# Rateio de juros e multa em NF-e

Especificação funcional e técnica · IFW Fiscal API e CronusMTV2.0 · Versão 1.0 · 20/12/2026

## 01. Decisão e escopo

O ERP informa a liquidação e as notas que compõem a cobrança. A IFW distribui os encargos entre as origens e, em cada NF-e, entre os itens que sofreram a mora. O responsável fiscal confere o enquadramento antes de preparar o débito.

> A venda de R$ 1.000,00 liquidada por R$ 1.030,00 com R$ 10,00 de juros e R$ 20,00 de multa gera R$ 30,00 para ajuste. Frete e principal já faturados participam do cálculo financeiro quando aplicável, sem nova cobrança.

### O que preservar

- Identidade da empresa, ambiente, chave da nota, número do item original, data da liquidação e referência permanente da baixa.
- Valores originais, desconto incondicional, parcelas de frete, seguro e outras despesas, devoluções conhecidas e principal elegível.
- Classificação de IBS/CBS, alíquotas e percentuais efetivamente aplicáveis a cada item. Códigos de ICMS não substituem a classificação de IBS/CBS.

### Fundamento e escolha de implementação

A LC 214/2025, arts. 7º e 12, trata dos diferentes fornecimentos e da composição da operação. A cartilha do CGIBS, itens 2.4 e 3.1, orienta o vínculo e a tributação por item. A distribuição financeira pelos maiores restos é o critério adotado pela IFW para fechar os centavos. Não se presume uma fórmula única para todos os contratos.

A emissão do ajuste é separada do registro do recebimento. A NF-e de débito tem finalidade 6 e tipo 04. A transmissão em produção exige habilitação e validação fiscal. Serviços e NFC-e podem integrar a baixa, mas a preparação de débito deste fluxo requer origem modelo 55.

## 02. Formação do peso financeiro

A prioridade é o valor financeiro do item no XML autorizado, quando disponível e conciliável. Use o total do item uma única vez. Em documentos sem esse total, reconstrua os componentes suportados. Para cadastros sem detalhamento no XML, use os valores salvos na venda. Não altere XMLs já autorizados.

| Componente | Regra da IFW |
| --- | --- |
| Mercadoria | Valor bruto do item menos o desconto incondicional já concedido. |
| Frete | Considerar o valor faturado pelo fornecedor, se a mora incidir sobre ele. Excluir transporte pago diretamente a terceiro pelo comprador. |
| Seguro e despesas | Usar as parcelas faturadas e elegíveis. Não adicionar tarifa bancária do vendedor. |
| Valores individualizados | Preservar a distribuição explícita. Se também houver total global, exigir igualdade até o centavo. |
| Apenas valor global | Distribuir cada componente pelo valor líquido dos produtos, com desempate na ordem original. |
| Pagamento parcial | Usar somente os itens e os saldos alcançados pela cobrança. Abater principal ativo já distribuído pela IFW. |
| Devolução | Abater por quantidade as devoluções autorizadas na IFW e ligadas à chave. Em caso de dúvida ou devolução externa, o ERP informa os saldos. |

O ERP deve indicar saldos elegíveis quando existirem abatimentos externos, pagamentos sem encargos, parcelas desiguais ou acordos que excluam despesas. Se o principal já foi quitado e a cobrança é só de encargos, informe a composição que sofreu a mora. Nunca use apenas a base fiscal de IBS/CBS para inferir o valor financiado.

### Centavos e ordem

Calcule, em centavos, a quota de cada item multiplicando o montante pelo peso e dividindo pela soma dos pesos. Distribua as partes inteiras. Entregue os centavos restantes às maiores frações, com desempate pela ordem de entrada. Faça isso separadamente para principal, juros e multa. Um item sem encargo positivo não gera linha de débito.

## 03. Exemplo de aceite com frete desigual

A venda tem três produtos e o transporte foi distribuído pelo fornecedor em valores diferentes. Todo o principal sofreu atraso. Valores em reais.

| Item | Bruto | Desconto | Frete | Peso | Participação |
| --- | ---: | ---: | ---: | ---: | ---: |
| A | 600,00 | 100,00 | 80,00 | 580,00 | 58% |
| B | 300,00 | 0,00 | 10,00 | 310,00 | 31% |
| C | 100,00 | 0,00 | 10,00 | 110,00 | 11% |
| Total | 1.000,00 | 100,00 | 100,00 | 1.000,00 | 100% |

### Distribuição do encargo

| Item | Tratamento ilustrativo | Multa | Juros | Ajuste |
| --- | --- | ---: | ---: | ---: |
| A | Integral | 11,60 | 5,80 | 17,40 |
| B | Redução de 60% | 6,20 | 3,10 | 9,30 |
| C | Redução de 100% | 2,20 | 1,10 | 3,30 |
| Total | Três referências | 20,00 | 10,00 | 30,00 |

O item C mantém seus R$ 3,30 de participação financeira. A redução integral pode zerar os tributos desse item, sem deslocar os R$ 3,30 para os produtos A e B. Os códigos fiscais devem ser confirmados no XML e na tabela vigente.

### Quando a parcela é diferente

Se apenas A e B estiverem em atraso, com saldos elegíveis de R$ 200,00 e R$ 100,00, um encargo de R$ 9,00 atribui R$ 6,00 a A e R$ 3,00 a B. C fica de fora porque não participou da obrigação em atraso.

Se houver apenas frete global de R$ 100,00 e produtos líquidos de R$ 500,00, R$ 300,00 e R$ 100,00, o critério padrão distribui o frete em R$ 55,56, R$ 33,33 e R$ 11,11. Usar esses valores no primeiro exemplo perderia o detalhe de transporte efetivamente informado.

## 04. Contrato da baixa e da venda

Use Bearer da IFW e `Idempotency-Key` em cada gravação. O caminho abaixo admite uma baixa com várias origens. O formato anterior de uma única nota permanece válido. Os IDs são da IFW.

```json
{
  "empresa_id": 8,
  "recebimento_id": "T7-BAIXA-812",
  "data_recebimento": "2026-12-15",
  "valor_principal": "1000.00",
  "valor_juros": "10.00",
  "valor_multa": "20.00",
  "valor_recebido": "1030.00",
  "documentos": [
    {"tipo":"nfe","documento_id":125,"valor_principal":"700.00"},
    {"tipo":"nfse","documento_id":93,"valor_principal":"300.00"}
  ]
}
```

Envie `POST /api/v1/encargos`. Uma transação cria as partes da mesma empresa e ambiente. Valide a soma dos principais e proíba origens repetidas. A distribuição acima gera R$ 21,00 para a NF-e e R$ 9,00 para o serviço. A resposta deve identificar cada registro ou parte sem centavos de encargo. A preparação fiscal continua individual por documento.

Para NF-e, use `itens_origem` com os números originais ou `saldos_itens` com a composição líquida da parcela. Não combine os dois. Exemplo de recorte para uma baixa de R$ 300,00 de principal.

```json
{"saldos_itens":[{"item":1,"valor":"200.00"},{"item":2,"valor":"100.00"}]}
```

Na venda, `POST /api/v1/nfes` aceita `valor_frete`, `valor_seguro` e `outras_despesas` no cabeçalho ou nos itens. Ao informar um componente por item, os itens omitidos recebem zero nesse componente. Informe a modalidade de frete compatível com a operação. Confira se o XML tem a mesma soma no detalhe e no total.

## 05. Tributação e preparação do XML

Use `POST /api/v1/nfes/{id}/nota-debito` com `encargo_id` e `confirmar_tributacao=true`. O XML original prevalece. Se a venda não trouxer IBS/CBS, o responsável fiscal deverá declarar os dados faltantes em `tributacao_itens`. É vedado substituir uma classificação já identificada na origem.

| Cenário | Critério de cálculo e de segurança |
| --- | --- |
| Integral · 000 | Preservar a classificação e aplicar as alíquotas da origem. |
| Redução · 200 | Reproduzir a redução por componente e a alíquota efetiva. Aceitar redução total documentada. |
| Imunidade e não incidência · 410 | Preservar a classificação sem grupo de cálculo. O CST 400 fica para revisão por falta de classe habilitada para NF-e na tabela consultada. |
| Diferimento · 510/515 | Recalcular o diferido para o encargo usando a alíquota efetiva quando houver redução. |
| Monofásico, regimes especiais e dados insuficientes | Manter o registro financeiro. Bloquear a preparação automática até dispor de regra específica. |

Cada linha de ajuste deve referenciar a chave e o `nItem` da origem em `DFeReferenciado`. Não destacar novamente ICMS, PIS, COFINS ou o frete já faturado. Separar IBS estadual, municipal e CBS. O uso de um único percentual médio para a nota é vedado por esta especificação.

### Validação dos totais

Até 2026, os tributos de teste não são somados ao total do item. A partir de 2027, o contrato considera o encargo informado como total recebido já com tributos. Determinar a base em centavos que reconcilia o total com os tributos líquidos calculados individualmente. Bloquear o ajuste se não existir fechamento exato.

Se houver classificação não suportada, não emitir só os itens mais simples de uma nota. O erro deve identificar a pendência. Estornos, renegociações e cancelamentos fiscais preservam o histórico.

## 06. Homologação, controles e referências

### Critérios para aceitar a entrega

1. Conferir o exemplo de R$ 30,00 e testar frete individual, frete global, seguro e despesas. As somas dos itens devem coincidir com o documento.
2. Validar no XML assinado os grupos de redução e diferimento, a referência original e os totais. Garantir que uma linha com redução total mantenha sua parcela financeira.
3. Testar parcelas específicas, devolução parcial, item totalmente devolvido, principal excedente, centavo residual, pagamento prévio e estorno.
4. Repetir uma baixa com a mesma chave HTTP e com uma chave nova. Não duplicar o identificador financeiro. Nenhuma parte deve persistir se outra falhar.
5. Rejeitar mistura de empresas ou ambientes, classificação conflitante e tentativa de emissão para modelo sem suporte. Registrar e consultar os casos pendentes.
6. Comparar os valores por documento e competência com a apuração assistida. Um retorno ausente não equivale a saldo zero.

### Operação entre os sistemas

No CronusMTV2.0, conservar o identificador permanente da liquidação, as alocações por documento e os IDs retornados. Não usar o ID do livro de recebimentos reconstruível. Não duplicar estoque, receita, cobrança ou envio ao cliente. A IFW deve manter compatibilidade com encargos existentes sem refazer XMLs nem recalcular o histórico automaticamente.

Habilitar produção apenas após homologação e decisão do responsável fiscal. A análise da obrigação de emitir é distinta da disponibilidade de campos no leiaute.

### Referências públicas

- [Lei Complementar 214/2025, arts. 7º e 12](https://www2.camara.leg.br/legin/fed/leicom/2025/leicomplementar-214-16-janeiro-2025-796905-normaatualizada-pl.html) e [Decreto 12.955/2026, art. 13](https://www.planalto.gov.br/ccivil_03/_ato2023-2026/2026/decreto/d12955.htm).
- [Cartilha de apuração do IBS, volume 1, itens 2.4 e 3.1](https://cgibs.gov.br/upload/arquivos/202511/13142212-item-2-3-cartilha-do-ibs-vol-1-formatada-20251110-1506.pdf#page=17).
- [Regras de validação da NF-e](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/RegrasDeValida%C3%A7%C3%A3o.html), em especial B25, UB, VB, VC e W. Consultar também o [Portal da Conformidade Fácil](https://dfe-portal.svrs.rs.gov.br/CFF/ClassificacaoTributaria).
