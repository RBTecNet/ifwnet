<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Fiscal extends Model
{
    protected $table = 'fiscals';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['certificado_senha' => 'encrypted', 'certificado_validade' => 'datetime'];
    }

    protected $hidden = ['certificado_senha', 'certificado_path'];

    public function getCertificadoAbsolutePath(): string
    {
        return Storage::disk('local')->path($this->certificado_path ?? 'ausente');
    }

    public function validarCertificadoOuFalhar(): void
    {
        if (! is_file($this->getCertificadoAbsolutePath()) || ! openssl_pkcs12_read(file_get_contents($this->getCertificadoAbsolutePath()), $cert, (string) $this->certificado_senha)) {
            throw new \InvalidArgumentException('Certificado A1 ausente ou senha inválida.');
        }
        $info = openssl_x509_parse($cert['cert']);
        if (($info['validFrom_time_t'] ?? PHP_INT_MAX) > time() || ($info['validTo_time_t'] ?? 0) <= time()) {
            throw new \InvalidArgumentException('Certificado fora da validade.');
        }
    }

    public function possuiCertificadoValido(): bool
    {
        try {
            $this->validarCertificadoOuFalhar();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
