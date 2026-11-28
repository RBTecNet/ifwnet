<?php

namespace App\NotaNacional\Tabelas;

use RuntimeException;

/**
 * Acesso às tabelas oficiais do leiaute da NFS-e nacional.
 *
 * Os dados ficam em `Dados/`, gerados a partir das planilhas publicadas pelo fisco — não
 * são digitados à mão. Quem consulta aqui recebe só o que é válido para nota de SERVIÇO:
 * as tabelas nacionais atendem todos os documentos fiscais (NF-e, CT-e, NFS-e...) e mandar
 * um código de outro documento é rejeição na emissão (E0901 para cIndOp, E0958 para
 * cClassTrib).
 */
class TabelasFiscaisNfse
{
    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    /**
     * Situações tributárias do IBS/CBS: código de 3 dígitos => descrição.
     *
     * @return array<string, string>
     */
    public static function situacoesTributarias(): array
    {
        return self::carregar('cst_ibscbs');
    }

    public static function exigeTributacaoIbsCbs(string $cst): bool
    {
        $indicadores = self::carregar('cst_indicadores_nfse');

        return $indicadores[$cst] ?? throw new RuntimeException('CST sem indicador de tributação IBS/CBS na tabela oficial.');
    }

    /**
     * Classificações tributárias do IBS/CBS que valem para NFS-e.
     *
     * @return array<string, array{cst: string, nome: string, reducao_ibs: int|float, reducao_cbs: int|float, exige_tributacao_regular: bool}>
     */
    public static function classificacoesTributarias(): array
    {
        return self::carregar('cclasstrib_nfse');
    }

    /**
     * @return array{cst: string, nome: string, reducao_ibs: int|float, reducao_cbs: int|float, exige_tributacao_regular: bool}|null
     */
    public static function classificacaoTributaria(?string $codigo): ?array
    {
        return self::classificacoesTributarias()[trim((string) $codigo)] ?? null;
    }

    /**
     * A situação tributária é DERIVADA da classificação: na tabela oficial cada cClassTrib
     * pertence a um único CST. Guardar os dois separados no cadastro só criaria a chance de
     * ficarem incoerentes entre si.
     */
    public static function situacaoDaClassificacao(?string $cClassTrib): ?string
    {
        return self::classificacaoTributaria($cClassTrib)['cst'] ?? null;
    }

    /**
     * Indicadores de operação válidos para NFS-e: código de 6 dígitos => descrição.
     *
     * @return array<string, string>
     */
    public static function indicadoresDeOperacao(): array
    {
        return self::carregar('cindop_nfse');
    }

    /**
     * Códigos de tributação nacional do ISSQN (lista de serviços da LC 116).
     *
     * @return array<string, string>
     */
    public static function codigosDeTributacaoNacional(): array
    {
        return self::carregar('ctribnac');
    }

    /**
     * Nomenclatura Brasileira de Serviços.
     *
     * @return array<string, string>
     */
    public static function codigosNbs(): array
    {
        return self::carregar('cnbs');
    }

    /**
     * Siglas de UF aceitas pelo leiaute (tipo TSUF do XSD).
     *
     * @return array<int, string>
     */
    public static function unidadesFederativas(): array
    {
        return array_values(self::carregar('ufs'));
    }

    /**
     * Domínios enumerados do leiaute (opSimpNac, regEspTrib, tribISSQN...).
     *
     * @return array<string, string>
     */
    public static function dominio(string $campo): array
    {
        $dominios = self::carregar('enums_dps');

        return $dominios[$campo] ?? throw new RuntimeException("Domínio desconhecido no leiaute da DPS: {$campo}.");
    }

    /**
     * Rótulo "código — descrição" para uso direto em select, com a descrição encurtada:
     * algumas entradas oficiais passam de 200 caracteres e estouram a largura do campo.
     *
     * @param  array<string, string>  $tabela
     * @return array<string, string>
     */
    public static function paraSelect(array $tabela, int $limite = 90): array
    {
        $opcoes = [];

        foreach ($tabela as $codigo => $descricao) {
            $texto = trim((string) $descricao);

            if (mb_strlen($texto) > $limite) {
                $texto = mb_substr($texto, 0, $limite - 1).'…';
            }

            $opcoes[$codigo] = $texto === '' ? $codigo : "{$codigo} — {$texto}";
        }

        return $opcoes;
    }

    /**
     * Classificações tributárias prontas para select, com a redução destacada — é o que
     * distingue, por exemplo, locação de bem móvel (redução) de serviço comum (integral).
     *
     * @return array<string, string>
     */
    public static function classificacoesTributariasParaSelect(): array
    {
        $opcoes = [];

        foreach (self::classificacoesTributarias() as $codigo => $dados) {
            $reducao = (float) $dados['reducao_ibs'] > 0 ? " (redução de {$dados['reducao_ibs']}%)" : '';
            $nome = mb_strlen($dados['nome']) > 80 ? mb_substr($dados['nome'], 0, 79).'…' : $dados['nome'];

            $opcoes[$codigo] = "{$codigo} — {$nome}{$reducao} [CST {$dados['cst']}]";
        }

        return $opcoes;
    }

    /**
     * Atenção ao tipo da chave: o PHP converte para int toda chave que pareça um inteiro,
     * então '200027' vira 200027 enquanto '000001' continua string (por causa dos zeros à
     * esquerda). Não há como evitar — arrays PHP não guardam chave string numérica. Buscar
     * por string funciona normalmente (`$tabela['200027']`), mas quem itera as chaves deve
     * converter com `(string)` antes de comparar de forma estrita ou montar XML.
     *
     * @return array<array-key, mixed>
     */
    private static function carregar(string $arquivo): array
    {
        return self::$cache[$arquivo] ??= require __DIR__."/Dados/{$arquivo}.php";
    }
}
