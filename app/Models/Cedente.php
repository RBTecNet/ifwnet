<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Cedente extends Model
{
    protected $table = 'cedentes';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['nsu_habilitado' => 'boolean', 'nfe_nsu_habilitado' => 'boolean'];
    }

    public function fiscal()
    {
        return $this->hasOne(Fiscal::class);
    }

    public function configuracaoNfe()
    {
        return $this->hasOne(NfeConfiguracao::class);
    }

    public static function nomeVisivel()
    {
        return config('app.name');
    }

    public function noAmbienteNfe($ambiente): self
    {
        $c = clone $this;
        $cfg = clone $this->configuracaoNfe;
        $cfg->ambiente_nfe = $ambiente;
        $c->setRelation('configuracaoNfe', $cfg);

        return $c;
    }
}
