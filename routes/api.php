<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BatchController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\EncargoController;
use App\Http\Controllers\FiscalTablesController;
use App\Http\Controllers\NfeController;
use App\Http\Controllers\NfseController;
use App\Http\Controllers\NsuController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\TributoController;
use App\Http\Controllers\WhatsAppController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('auth/token', [AuthController::class, 'token'])->middleware('throttle:auth');
    Route::middleware(['auth:sanctum', 'project.access', 'throttle:api'])->group(function () {
        Route::delete('auth/token', [AuthController::class, 'revoke']);
        Route::get('lotes', [BatchController::class, 'index']);
        Route::get('lotes/{lote}', [BatchController::class, 'show']);
        Route::get('lotes/{lote}/arquivo', [BatchController::class, 'download']);
        Route::get('empresas/{empresa}/dfe/{tipo}', [NsuController::class, 'inbox']);
        Route::get('dfe/{id}/conteudo', [NsuController::class, 'envelope']);
        Route::get('tabelas-fiscais/{tabela}', [FiscalTablesController::class, 'show']);
        Route::get('whatsapp/status', [WhatsAppController::class, 'status']);
        Route::get('whatsapp/qr', [WhatsAppController::class, 'qr']);
        Route::prefix('empresas/{empresa}/tributos')->controller(TributoController::class)->group(function () {
            Route::get('status', 'status');
            Route::get('coletas', 'coletas');
            Route::get('coletas/{coleta}', 'coleta')->whereNumber('coleta');
            foreach (['creditos', 'debitos', 'pagamentos', 'recolhimentos', 'movimentos', 'saldos', 'conciliacao'] as $recurso) {
                Route::get($recurso, 'consultar')->defaults('recurso', $recurso);
            }
            Route::middleware('fiscal.operation')->group(function () {
                Route::put('credenciais/cbs', 'configurar');
                Route::post('sincronizar', 'sincronizar');
                Route::post('coletas/{coleta}/atualizar', 'atualizar')->whereNumber('coleta');
                Route::post('importar', 'importar');
            });
        });
        Route::get('encargos', [EncargoController::class, 'index']);
        Route::get('encargos/pendentes', [EncargoController::class, 'index'])->defaults('pendentes', true);
        Route::get('encargos/resumo', [EncargoController::class, 'resumo']);
        Route::get('encargos/{encargo}', [EncargoController::class, 'show'])->whereNumber('encargo');
        Route::get('operacoes', [OperationController::class, 'index']);
        Route::get('catalogos/{catalog}', [CatalogController::class, 'index']);
        Route::get('catalogos/{catalog}/{id}', [CatalogController::class, 'show']);
        Route::get('empresas/{empresa}/fiscal', [CatalogController::class, 'fiscal']);
        Route::get('empresas/{empresa}/nfe', [CatalogController::class, 'nfe']);
        Route::get('empresas/{empresa}/nfe/numeracao', [NfeController::class, 'numeracao']);
        Route::get('nfes', [NfeController::class, 'index']);
        Route::get('nfes/{nfe}', [NfeController::class, 'show']);
        Route::get('nfes/{nfe}/xml', [NfeController::class, 'xml']);
        Route::get('nfes/{nfe}/danfe', [NfeController::class, 'danfe']);
        Route::get('nfses', [NfseController::class, 'index']);
        Route::get('nfses/{nfse}', [NfseController::class, 'show']);
        Route::get('nfses/{nfse}/xml', [NfseController::class, 'xml']);
        Route::get('nfses/{nfse}/danfse', [NfseController::class, 'danfse']);
        Route::get('empresas/{empresa}/nsu/{tipo}', [NsuController::class, 'status']);
        Route::get('empresas/{empresa}/recebidas/{tipo}', [NsuController::class, 'recebidas']);
        Route::get('recebidas/{tipo}/{id}/{formato?}', [NsuController::class, 'documento']);
        Route::middleware('fiscal.operation')->group(function () {
            Route::post('whatsapp/conectar', [WhatsAppController::class, 'conectar']);
            Route::post('whatsapp/mensagens', [WhatsAppController::class, 'mensagem']);
            Route::post('nfes/{nfe}/whatsapp', [WhatsAppController::class, 'nfe']);
            Route::post('nfses/{nfse}/whatsapp', [WhatsAppController::class, 'nfse']);
            Route::post('encargos', [EncargoController::class, 'store']);
            Route::post('encargos/lote', [EncargoController::class, 'lote']);
            Route::post('encargos/{encargo}/estornar', [EncargoController::class, 'estornar'])->whereNumber('encargo');
            Route::post('encargos/{encargo}/renegociar', [EncargoController::class, 'renegociar'])->whereNumber('encargo');
            Route::post('nfes/{nfe}/nota-debito', [EncargoController::class, 'debitoNfe']);
            Route::post('nfses/{nfse}/nota-debito', [EncargoController::class, 'debitoNfse']);
            Route::post('lotes', [BatchController::class, 'store']);
            Route::post('catalogos/{catalog}', [CatalogController::class, 'save']);
            Route::put('catalogos/{catalog}/{id}', [CatalogController::class, 'save']);
            Route::put('empresas/{empresa}/fiscal', [CatalogController::class, 'fiscal']);
            Route::put('empresas/{empresa}/nfe', [CatalogController::class, 'nfe']);
            Route::post('empresas/{empresa}/certificado', [CatalogController::class, 'certificado']);
            Route::put('empresas/{empresa}/nfe/numeracao', [NfeController::class, 'numeracao']);
            Route::post('empresas/{empresa}/nfe/consulta', [NfeController::class, 'consultar']);
            Route::post('empresas/{empresa}/nfe/inutilizacoes', [NfeController::class, 'inutilizar']);
            Route::post('nfes', [NfeController::class, 'store']);
            Route::post('nfces', [NfeController::class, 'store'])->defaults('modelo', 65);
            Route::post('nfces/{nfce}/converter-em-nfe', [NfeController::class, 'converter']);
            Route::post('nfes/{nfe}/reconciliar', [NfeController::class, 'reconciliar']);
            Route::put('nfes/{nfe}', [NfeController::class, 'update']);
            Route::post('nfes/{nfe}/transmitir', [NfeController::class, 'transmitir']);
            Route::post('nfes/{nfe}/consultar-recibo', [NfeController::class, 'recibo']);
            Route::post('nfes/{nfe}/cancelar', [NfeController::class, 'cancelar']);
            Route::post('nfes/{nfe}/carta-correcao', [NfeController::class, 'corrigir']);
            Route::post('recebidas/nfe/{recebida}/manifestar', [NfeController::class, 'manifestar']);
            Route::post('nfses', [NfseController::class, 'store']);
            Route::post('nfses/1.01', [NfseController::class, 'store'])->defaults('versao', '1.01');
            Route::post('nfses/1.02', [NfseController::class, 'store'])->defaults('versao', '1.02');
            Route::put('nfses/{nfse}', [NfseController::class, 'update']);
            Route::post('nfses/{nfse}/transmitir', [NfseController::class, 'transmitir']);
            Route::post('nfses/{nfse}/consultar', [NfseController::class, 'consultar']);
            Route::post('nfses/{nfse}/cancelar', [NfseController::class, 'cancelar']);
            Route::post('nfses/{nfse}/substituir', [NfseController::class, 'substituir']);
            Route::post('empresas/{empresa}/nsu/{tipo}/sincronizar', [NsuController::class, 'sincronizar']);
        });
    });
});
