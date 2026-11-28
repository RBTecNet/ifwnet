<?php

/**
 * Dominios enumerados do leiaute da DPS/NFS-e.
 *
 * Fonte: tiposSimples_v1.01.xsd (Esquemas XSD v1.01, 09/02/2026) — codigo e descricao
 * saem da propria documentacao do esquema.
 *
 * NAO EDITAR A MAO: gerado a partir do XSD oficial.
 */
return [

    // TSOpSimpNac
    'opSimpNac' => [
        '1' => 'Não Optante',
        '2' => 'Optante - Microempreendedor Individual (MEI)',
        '3' => 'Optante - Microempresa ou Empresa de Pequeno Porte (ME/EPP)',
    ],

    // TSRegimeApuracaoSimpNac
    'regApTribSN' => [
        '1' => 'Regime de apuração dos tributos federais e municipal pelo SN',
        '2' => 'Regime de apuração dos tributos federais pelo SN e ISSQN por fora do SN conforme respectiva legislação municipal do tributo',
        '3' => 'Regime de apuração dos tributos federais e municipal por fora do SN conforme respectivas legislações federal e municipal de cada tributo',
    ],

    // TSRegEspTrib
    'regEspTrib' => [
        '0' => 'Nenhum',
        '1' => 'Ato Cooperado (Cooperativa)',
        '2' => 'Estimativa',
        '3' => 'Microempresa Municipal',
        '4' => 'Notário ou Registrador',
        '5' => 'Profissional Autônomo',
        '6' => 'Sociedade de Profissionais',
        '9' => 'Outros',
    ],

    // TSTribISSQN
    'tribISSQN' => [
        '1' => 'Operação tributável',
        '2' => 'Imunidade',
        '3' => 'Exportação de serviço',
        '4' => 'Não Incidência',
    ],

    // TSTipoRetISSQN
    'tpRetISSQN' => [
        '1' => 'Não Retido',
        '2' => 'Retido pelo Tomador',
        '3' => 'Retido pelo Intermediario',
    ],

    // TSTipoCST
    'piscofinsCST' => [
        '00' => 'Nenhum',
        '01' => 'Operação Tributável com Alíquota Básica',
        '02' => 'Operação Tributável com Alíquota Diferenciada',
        '03' => 'Operação Tributável com Alíquota por Unidade de Medida de Produto',
        '04' => 'Operação Tributável monofásica - Revenda a Alíquota Zero',
        '05' => 'Operação Tributável por Substituição Tributária',
        '06' => 'Operação Tributável a Alíquota Zero',
        '07' => 'Operação Isenta da Contribuição',
        '08' => 'Operação sem Incidência da Contribuição',
        '09' => 'Operação com Suspensão da Contribuição',
        '49' => 'Outras Operações de Saída',
        '50' => 'Operação com Direito a Crédito – Vinculada Exclusivamente a Receita Tributada no Mercado Interno',
        '51' => 'Operação com Direito a Crédito – Vinculada Exclusivamente a Receita Não-Tributada no Mercado Interno',
        '52' => 'Operação com Direito a Crédito – Vinculada Exclusivamente a Receita de Exportação',
        '53' => 'Operação com Direito a Crédito – Vinculada a Receitas Tributadas e Não-Tributadas no Mercado Interno',
        '54' => 'Operação com Direito a Crédito – Vinculada a Receitas Tributadas no Mercado Interno e de Exportação',
        '55' => 'Operação com Direito a Crédito – Vinculada a Receitas Não Tributadas no Mercado Interno e de Exportação',
        '56' => 'Operação com Direito a Crédito – Vinculada a Receitas Tributadas e Não-Tributadas no Mercado Interno e de Exportação',
        '60' => 'Crédito Presumido – Operação de Aquisição Vinculada Exclusivamente a Receita Tributada no Mercado Interno',
        '61' => 'Crédito Presumido – Operação de Aquisição Vinculada Exclusivamente a Receita Não-Tributada no Mercado Interno',
        '62' => 'Crédito Presumido – Operação de Aquisição Vinculada Exclusivamente a Receita de Exportação',
        '63' => 'Crédito Presumido – Operação de Aquisição Vinculada a Receitas Tributadas e Não-Tributadas no Mercado Interno',
        '64' => 'Crédito Presumido – Operação de Aquisição Vinculada a Receitas Tributadas no Mercado Interno e de Exportação',
        '65' => 'Crédito Presumido – Operação de Aquisição Vinculada a Receitas Não-Tributadas no Mercado Interno e de Exportação',
        '66' => 'Crédito Presumido – Operação de Aquisição Vinculada a Receitas Tributadas e Não-Tributadas no Mercado Interno e de Exportação',
        '67' => 'Crédito Presumido – Outras Operações',
        '70' => 'Operação de Aquisição sem Direito a Crédito',
        '71' => 'Operação de Aquisição com Isenção',
        '72' => 'Operação de Aquisição com Suspensão',
        '73' => 'Operação de Aquisição a Alíquota Zero',
        '74' => 'Operação de Aquisição sem Incidência da Contribuição',
        '75' => 'Operação de Aquisição por Substituição Tributária',
        '98' => 'Outras Operações de Entrada',
        '99' => 'Outras Operações',
    ],

    // TSRTCFinNFSe
    'finNFSe' => [
        '0' => 'NFS-e regular',
    ],

    // TSRTCIndFinal
    'indFinal' => [
        '0' => 'Não',
        '1' => 'Sim',
    ],

    // TSRTCTpOper
    'tpOper' => [
        '1' => 'Fornecimento com pagamento posterior',
        '2' => 'Recebimento do pagamento com fornecimento já realizado',
        '3' => 'Fornecimento com pagamento já realizado',
        '4' => 'Recebimento do pagamento com fornecimento posterior',
        '5' => 'Fornecimento e recebimento do pagamento concomitantes',
    ],

    // TSRTCTpEnteGov
    'tpEnteGov' => [
        '1' => 'União',
        '2' => 'Estado',
        '3' => 'Distrito Federal',
        '4' => 'Município',
    ],

    // TSRTCIndDest
    'indDest' => [
        '0' => 'o destinatário é o próprio tomador/adquirente identificado na NFS-e (tomador = adquirente = destinatário)',
        '1' => 'o destinatário não é o próprio adquirente, podendo ser outra pessoa, física ou jurídica (ou equiparada), ou um estabelecimento diferente do indicado como tomador (tomador = adquirente ≠ destinatário)',
    ],
];
