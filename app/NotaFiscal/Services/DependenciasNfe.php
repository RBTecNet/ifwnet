<?php

namespace App\NotaFiscal\Services;

use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Support\MensagensEmissaoNfe;
use Composer\InstalledVersions;

class DependenciasNfe
{
    public const ARQUIVOS = [
        'storage/config.schema', 'storage/autorizadores.json', 'storage/cstat.json',
        'storage/wsnfe_4.00_mod55.xml', 'storage/wsnfe_4.00_mod65.xml',
        'storage/txtstructure310.json', 'storage/txtstructure400.json',
        'storage/txtstructure400_sebrae.json', 'storage/txtstructure400_v1.2.json',
        'storage/txtstructure400_v1.3.json', 'storage/uri_consulta_nfce.json',
        'schemes/PL_010g/nfe_v4.00.xsd', 'schemes/PL_010g/enviNFe_v4.00.xsd',
        'schemes/PL_009_V4/nfe_v4.00.xsd', 'schemes/PL_009_V4/enviNFe_v4.00.xsd',
    ];

    public function __construct(private readonly ?string $diretorio = null) {}

    /** @return list<string> */
    public function ausentes(): array
    {
        $base = $this->diretorio ?? (InstalledVersions::isInstalled('nfephp-org/sped-nfe')
            ? InstalledVersions::getInstallPath('nfephp-org/sped-nfe') : null);

        return array_values(array_filter(self::ARQUIVOS, fn (string $arquivo) => ! $base
            || ! is_file($base.'/'.$arquivo) || ! is_readable($base.'/'.$arquivo)));
    }

    public function garantir(): void
    {
        if ($this->ausentes() !== []) {
            throw new NfeGatewayException(MensagensEmissaoNfe::INSTALACAO);
        }
    }
}
