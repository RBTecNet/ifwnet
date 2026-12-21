<?php

namespace App\Models;

use App\Enums\Fiscal\AmbienteNfe;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Cedente extends Model
{
    public int $modeloNfe = 55;

    public bool $debitoEncargo = false;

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

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_cedente')->withTimestamps();
    }

    public static function nomeVisivel()
    {
        return config('app.name');
    }

    public function noAmbienteNfe(AmbienteNfe $ambiente, int $modelo = 55): self
    {
        $c = clone $this;
        $c->modeloNfe = $modelo;
        $cfg = clone $this->configuracaoNfe;
        $cfg->ambiente_nfe = $ambiente;
        $c->setRelation('configuracaoNfe', $cfg);

        return $c;
    }
}
