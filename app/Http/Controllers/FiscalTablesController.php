<?php

namespace App\Http\Controllers;

use App\NotaNacional\Tabelas\TabelasFiscaisNfse as T;

class FiscalTablesController
{
    public function show(string $tabela)
    {
        $data = match ($tabela) {
            'cst' => T::situacoesTributarias(),'classificacoes' => T::classificacoesTributarias(),'indicadores-operacao' => T::indicadoresDeOperacao(),'tributacao-nacional' => T::codigosDeTributacaoNacional(),'nbs' => T::codigosNbs(),'ufs' => T::unidadesFederativas(),default => null
        };
        abort_if($data === null, 404);

        return ['data' => $data];
    }
}
