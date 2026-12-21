<?php

namespace App\Services\Fiscal;

use Generator;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use JsonSchema\Validator;
use ZipArchive;

final class ArquivoApuracao
{
    public const LIMITE = 8 * 1024 * 1024;

    /** @return Generator<string> */
    public function partes(UploadedFile $arquivo, int $esperadas): Generator
    {
        $zip = new ZipArchive;
        if ($zip->open($arquivo->getRealPath(), ZipArchive::RDONLY) !== true) {
            if ($esperadas !== 1) {
                throw ValidationException::withMessages(['partes' => 'Envie todas as partes em um ZIP.']);
            }
            yield $arquivo->getContent();

            return;
        }
        try {
            if ($zip->numFiles !== $esperadas) {
                throw ValidationException::withMessages(['partes' => 'A quantidade de entradas do ZIP difere do total esperado.']);
            }
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $info = $zip->statIndex($i);
                if (! $info || ! str_ends_with(strtolower($info['name']), '.json')
                    || $info['size'] < 1 || ($total += $info['size']) > self::LIMITE) {
                    throw ValidationException::withMessages(['arquivo' => 'O ZIP deve conter apenas JSONs, até 8 MiB descompactados.']);
                }
                $parte = $zip->getFromIndex($i, $info['size'] + 1);
                if ($parte === false || strlen($parte) !== $info['size']) {
                    throw ValidationException::withMessages(['arquivo' => 'Parte ilegível no ZIP.']);
                }
                yield $parte;
            }
        } finally {
            $zip->close();
        }
    }

    /** @return array<string, mixed> */
    public function ler(string $json, ?string $recursoCbs): array
    {
        if (strlen($json) > self::LIMITE || ! json_validate($json, 32)) {
            throw ValidationException::withMessages(['arquivo' => 'JSON inválido ou maior que 8 MiB.']);
        }

        if ($recursoCbs !== null) {
            $this->validarCbs($json, $recursoCbs);
        }

        /** Preservar a representação decimal original antes de qualquer soma ou conversão em float. */
        $exato = preg_replace('~"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|-?\d+(?:\.\d+([eE][+-]?\d+)?|[eE][+-]?\d+)~s', '"$0"', $json);
        if ($exato === null) {
            throw ValidationException::withMessages(['arquivo' => 'Não foi possível ler os valores do arquivo.']);
        }
        $dados = json_decode($exato, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (! is_array($dados) || array_is_list($dados)) {
            throw ValidationException::withMessages(['arquivo' => 'O arquivo deve conter um objeto JSON.']);
        }

        return $dados;
    }

    private function validarCbs(string $json, string $recurso): void
    {
        if (! in_array($recurso, ['creditos', 'debitos', 'pagamentos', 'recolhimentos'], true)) {
            throw ValidationException::withMessages(['recurso' => 'Recurso de CBS inválido.']);
        }
        $schema = json_decode(file_get_contents(resource_path("apuracao/{$recurso}.schema.json")), false, 32, JSON_THROW_ON_ERROR);
        /** A escala é validada sobre o texto exato por dinheiro(), sem arredondamento binário. */
        unset($schema->{'$defs'}->valorMonetario->multipleOf);
        if ($recurso === 'pagamentos') {
            /** O exemplo e a tabela da Receita usam data simples. O schema do RAD também prevê data e hora. */
            $schema->{'$defs'}->composicaoRAD->properties->vencimento = (object) [
                'type' => 'string',
                'anyOf' => [(object) ['format' => 'date'], (object) ['format' => 'date-time']],
            ];
        }
        $dados = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        $validador = new Validator;
        $validador->validate($dados, $schema);
        if (! $validador->isValid()) {
            $campo = $validador->getErrors()[0]['property'] ?? '';
            throw ValidationException::withMessages(['arquivo' => "JSON incompatível com o esquema CBS de {$recurso}. Verifique o campo {$campo}."]);
        }
    }

    public function dinheiro(mixed $valor): string
    {
        if ((! is_int($valor) && ! is_string($valor)) || ! preg_match('/^-?\d{1,16}(?:\.\d{1,2})?$/D', (string) $valor)) {
            throw ValidationException::withMessages(['arquivo' => 'Valor monetário inválido. Use até 16 dígitos inteiros e duas casas decimais.']);
        }

        return bcadd((string) $valor, '0', 2);
    }
}
