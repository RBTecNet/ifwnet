#!/usr/bin/env python3
"""Rebuild after: php artisan route:list --json --path=api > docs/routes.json
php scripts/export-contract.php > docs/catalogos.json
"""
import json,re
from copy import deepcopy
from pathlib import Path
root=Path(__file__).resolve().parents[1]
routes=json.loads((root/'docs/routes.json').read_text());catalogs=json.loads((root/'docs/catalogos.json').read_text())
def obj(props,req=()):return {'type':'object','properties':props,'required':list(req)}
def string(**kw):return dict(type='string',**kw)
def integer(**kw):return dict(type='integer',**kw)
def number(**kw):return dict(type='number',**kw)
def enum(values):return string(enum=values)
def from_rules(fields):
 props={};req=[]
 for name,rule in fields.items():
  v=string(description=rule)
  if '|integer' in rule:v=integer(description=rule)
  if '|numeric' in rule:v=number(description=rule)
  if 'boolean' in rule:v={'type':'boolean','description':rule}
  if rule.startswith('required|'):req.append(name)
  props[name]=v
 return obj(props,req)
schemas={k:from_rules(v) for k,v in catalogs.items()}
schemas['Nfe']=obj({'empresa_id':integer(),'cliente_id':integer(),'natureza_operacao_id':integer(),'itens':{'type':'array','minItems':1,'maxItems':990,'items':obj({'produto_id':integer(),'quantidade':number(exclusiveMinimum=0),'valor_unitario':number(exclusiveMinimum=0),'desconto':number(minimum=0)},['produto_id','quantidade','valor_unitario'])},'forma_pagamento':enum(['01','02','03','04','15','17','18','90']),'a_prazo':{'type':'boolean'},'parcelas':{'type':'array','items':obj({'vencimento':string(format='date'),'valor':number()},['vencimento','valor'])},'valor_frete':number(),'modalidade_frete':integer(enum=[0,1,2,3,4,9]),'chave_referenciada':string(pattern=r'^\d{44}$')},['empresa_id','cliente_id','natureza_operacao_id','itens','forma_pagamento'])
schemas['Nfse']=obj({'empresa_id':integer(),'serie_dps':integer(minimum=1,maximum=49999),'competencia':string(format='date'),'tomador':obj({k:string() for k in ['documento','nome','email','telefone','logradouro','numero','complemento','bairro','codigo_municipio','cep']},['documento','nome','logradouro','numero','bairro','codigo_municipio','cep']),'servico':obj({k:string() for k in ['descricao','codigo_tributacao_nacional','codigo_tributacao_municipal','codigo_nbs','codigo_municipio_prestacao']},['descricao','codigo_tributacao_nacional','codigo_tributacao_municipal','codigo_nbs','codigo_municipio_prestacao']),'valor_servico':number(exclusiveMinimum=0),'iss_retido':{'type':'boolean'},'ibs_cbs':obj({k:string() for k in ['classificacao_tributaria','situacao_tributaria','indicador_operacao']},['classificacao_tributaria','situacao_tributaria','indicador_operacao']),'substituicao':obj({'codigo_motivo':enum(['01','02','03','04','05','99']),'motivo':string(minLength=15,maxLength=255)},['codigo_motivo','motivo'])},['empresa_id','serie_dps','competencia','tomador','servico','valor_servico','iss_retido'])
schemas['Nfse']['properties']['servico']['properties']['codigo_tributacao_municipal']['type']=['string','null']
schemas['Nfe']['properties']['modelo']=integer(enum=[55],default=55)
schemas['Nfce']=obj({
 **{k:schemas['Nfe']['properties'][k] for k in ['empresa_id','cliente_id','natureza_operacao_id','itens','forma_pagamento']},
 'modelo':integer(enum=[65]),'serie_nfce':integer(minimum=1,maximum=999),
 'integracao':obj({'tpIntegra':integer(enum=[1,2]),'CNPJ':string(),'tBand':string(),'cAut':string(),'CNPJReceb':string(),'idTermPag':string()},['tpIntegra'])
},['empresa_id','natureza_operacao_id','itens','forma_pagamento'])
nfse=schemas['Nfse']['properties']
nfse['destinatario']=nfse['tomador']
nfse['servico']['required'].remove('codigo_tributacao_municipal')
nfse['servico']['properties']['codigo_tributacao_municipal']['pattern']=r'^\d{3}$'
nfse['servico']['properties'].update({'tributacao_issqn':integer(enum=[1,3,4]),'pais_resultado':string(pattern='^[A-Z]{2}$')})
for field in ['obra','evento','comercio_exterior','informacoes_complementares']:
 nfse['servico']['properties'][field]={'type':'object','description':'Campos do grupo correspondente no XSD da DPS selecionada.'}
for field in ['tributos_aproximados','tributos_federais','descontos','ajuste_base_calculo']:
 nfse[field]={'type':'object','description':'Campos do grupo correspondente no XSD da DPS selecionada.'}
ibs=nfse['ibs_cbs']
ibs['required'].remove('indicador_operacao')
ibs['properties']['indicador_operacao']['description']='Obrigatório na versão 1.01 e quando o CST exige tributação na versão 1.02.'
ibs['properties'].update({'consumo_pessoal':integer(enum=[0,1]),'imovel':{'type':'object'},'condominios':{'type':'object'},'tributacao':{'type':'object'},
 'bens_moveis':{'type':'array','minItems':1,'maxItems':1000,'items':obj({'cNCMBemMovel':string(pattern=r'^\d{8}$'),'xNCMBemMovel':string(maxLength=150),'qtdNCMBemMovel':integer(minimum=1,maximum=999)},['cNCMBemMovel','xNCMBemMovel','qtdNCMBemMovel'])}})
telefone=string(pattern='^[1-9][0-9]{7,14}$')
anexo=obj({'telefone':telefone,'formato':enum(['pdf','xml']),'legenda':string(maxLength=1024)},['telefone','formato'])
venda={'anyOf':[{'$ref':'#/components/schemas/Nfe'},{'$ref':'#/components/schemas/Nfce'}]}
ambiente_tributos=string(enum=['homologacao','producao_beta'],default='homologacao')
recurso_cbs=string(enum=['creditos','debitos','pagamentos','recolhimentos'],default='creditos')
tributo=enum(['cbs','ibs'])
schemas['CredenciaisCBS']=obj({
 'ambiente':ambiente_tributos,'client_id':string(maxLength=512,writeOnly=True),
 'client_secret':string(maxLength=2048,writeOnly=True,format='password'),
 'ni_consumidor':string(pattern='^([0-9]{11}|[0-9]{14})$',description='CPF ou CNPJ do titular da credencial da Receita')
},['client_id','client_secret','ni_consumidor'])
schemas['ColetaCBS']=obj({'ambiente':ambiente_tributos,'tributo':enum(['cbs']),'recurso':recurso_cbs})
schemas['ArquivoApuracao']={'oneOf':[
 obj({'tributo':enum(['cbs']),'ambiente':ambiente_tributos,'recurso':recurso_cbs,'arquivo':string(format='binary')},['tributo','arquivo']),
 obj({'tributo':enum(['ibs']),'ambiente':enum(['homologacao']),'recurso':enum(['movimentos']),
      'partes':integer(minimum=1,maximum=100),'arquivo':string(format='binary')},['tributo','arquivo','partes'])
]}
schemas['ColetaTributos']=obj({
 'id':integer(),'cedente_id':integer(),'raiz':string(),'ambiente':ambiente_tributos,'tributo':tributo,
 'recurso':string(),'fonte':enum(['receita','arquivo']),'registros':integer(),
 'status':enum(['abrindo','pendente','concluida','erro','incerta','expirada','falha_download']),
 'erro':{'type':['string','null']},'proxima_consulta':{'type':['string','null']},'concluida_em':{'type':['string','null']},
 'created_at':string(),'updated_at':string()
},['id','tributo','recurso','status'])
schemas['PosicaoTributaria']=obj({
 'id':integer(),'coleta_id':integer(),'ambiente':ambiente_tributos,'tributo':tributo,'recurso':string(),
 'competencia':string(),'chave':{'type':['string','null']},'atualizacao':string(format='date-time'),
 'detalhes':{'type':'object'},'valores':{'type':'object','additionalProperties':string()},'fonte':enum(['receita','arquivo']),
 'documento_localizado':{'type':'boolean'},'nfe_recebida_id':{'type':['integer','null']},'nfse_recebida_id':{'type':['integer','null']}
})
resumo_tributo=obj({'tipo':enum(['posicoes','movimentos']),'cobertura':enum(['sem_dados','parcial']),
 'registros':integer(),'ultima_atualizacao':{'type':['string','null']},'saldo_credor_observado':{'type':['string','null']},
 'saldo_liberado_para_uso':{'type':'null'},'totais':{'type':['object','array']}})
schemas['SaldosTributos']=obj({'empresa_id':integer(),'cnpj_raiz':string(),'ambiente':ambiente_tributos,
 'competencia':{'type':['string','null']},'chave':{'type':['string','null']},'moeda':enum(['BRL']),
 'natureza':enum(['informativa']),'tributos':obj({'cbs':resumo_tributo,'ibs':resumo_tributo})})
dinheiro={'oneOf':[number(minimum=0,multipleOf=0.01),string(pattern=r'^[0-9]{1,13}(?:\.[0-9]{1,2})?$')]}
despesas={k:dinheiro for k in ['valor_frete','valor_seguro','outras_despesas']}
nfe=schemas['Nfe']['properties']
nfe['itens']=deepcopy(nfe['itens'])
nfe['itens']['items']['properties'].update(despesas)
nfe.update(despesas)
selecao={'itens_origem':{'type':'array','items':integer(minimum=1,maximum=990),'uniqueItems':True,'minItems':1,'maxItems':990},
 'saldos_itens':{'type':'array','minItems':1,'maxItems':990,'items':obj({'item':integer(minimum=1,maximum=990),'valor':dinheiro},['item','valor'])}}
regra_selecao={'not':{'required':['itens_origem','saldos_itens']}}
schemas['Encargo']=obj({
 'empresa_id':integer(),'tipo_documento':enum(['nfe','nfse']),'documento_id':integer(minimum=1),
 'recebimento_id':string(pattern='^[A-Za-z0-9_.:-]{1,100}$'),'data_recebimento':string(format='date'),
 'valor_original':dinheiro,'valor_principal':dinheiro,'valor_juros':dinheiro,'valor_multa':dinheiro,'valor_recebido':dinheiro,
 **selecao
},['empresa_id','tipo_documento','documento_id','recebimento_id','data_recebimento','valor_original','valor_recebido'])
schemas['Encargo'].update(regra_selecao)
origem=obj({'tipo':enum(['nfe','nfse']),'documento_id':integer(minimum=1),'valor_principal':dinheiro,'valor_original':dinheiro,
 **selecao},['tipo','documento_id','valor_principal'])
origem.update(regra_selecao,additionalProperties=False)
comuns=['empresa_id','recebimento_id','data_recebimento','valor_principal','valor_recebido']
schemas['RecebimentoDocumentos']=obj({
 **{k:schemas['Encargo']['properties'][k] for k in comuns+['valor_juros','valor_multa']},
 'documentos':{'type':'array','items':origem,'minItems':1,'maxItems':100}
},comuns+['documentos'])
schemas['RecebimentoDocumentos']['additionalProperties']=False
encargo={'$ref':'#/components/schemas/Encargo'}
aliquota={'oneOf':[number(minimum=0,maximum=100),string(pattern=r'^[0-9]{1,3}(?:\.[0-9]{1,4})?$')]}
classes=json.loads((root/'resources/classificacoes-encargos-nfe.json').read_text())
tributacao_encargo={'oneOf':[]}
taxas={k:aliquota for k in ['ibs_uf','ibs_mun','cbs']}
for cst in sorted({classe['cst'] for classe in classes.values()}):
 props={'item':integer(minimum=1,maximum=990),'cst':enum([cst]),
        'c_class_trib':enum([codigo for codigo,classe in classes.items() if classe['cst']==cst])}
 if cst!='410':props.update(taxas)
 if cst in ['510','515']:props['diferimento']={**obj(taxas,taxas),'additionalProperties':False}
 tributacao_encargo['oneOf'].append({**obj(props,props),'additionalProperties':False})
motivo_encargo=string(minLength=15,maxLength=255)
body={
 'EncargoController@store':{'oneOf':[encargo,{'$ref':'#/components/schemas/RecebimentoDocumentos'}]},
 'EncargoController@lote':obj({'itens':{'type':'array','items':encargo,'minItems':1,'maxItems':100}},['itens']),
 'EncargoController@estornar':obj({'motivo':motivo_encargo},['motivo']),
 'EncargoController@renegociar':obj({'motivo':motivo_encargo,'novo':encargo},['motivo','novo']),
 'EncargoController@debitoNfe':obj({'encargo_id':integer(minimum=1),'confirmar_tributacao':{'const':True},
    'tributacao_itens':{'type':'array','items':tributacao_encargo,'minItems':1,'maxItems':990}},['encargo_id','confirmar_tributacao']),
 'EncargoController@debitoNfse':obj({'encargo_id':integer(minimum=1)},['encargo_id']),
 'TributoController@configurar':{'$ref':'#/components/schemas/CredenciaisCBS'},
 'TributoController@sincronizar':{'$ref':'#/components/schemas/ColetaCBS'},
 'TributoController@importar':{'$ref':'#/components/schemas/ArquivoApuracao'},
 'WhatsAppController@mensagem':obj({'telefone':telefone,'mensagem':string(maxLength=4096)},['telefone','mensagem']),
 'WhatsAppController@nfe':anexo,'WhatsAppController@nfse':anexo,
 'AuthController@token':obj({'api_key':string()},['api_key']),
 'CatalogController@save':{'oneOf':[{'$ref':'#/components/schemas/'+k} for k in catalogs]},
 'CatalogController@fiscal':obj({'ambiente_nfse':enum(['homologacao','producao']),'codigo_municipio_ibge':string(),'opSimpNac':enum(['1','2','3']),'regApTribSN':enum(['1','2','3']),'regEspTrib':enum(list('0123456'))},['ambiente_nfse','codigo_municipio_ibge','opSimpNac','regEspTrib']),
 'CatalogController@nfe':obj({'nfe_habilitada':{'type':'boolean'},'ambiente_nfe':enum(['homologacao','producao']),'crt':integer(enum=[1,2,3,4]),'serie':integer(minimum=1,maximum=999),'natureza_operacao_padrao_id':integer(),'informacoes_complementares':string()},['nfe_habilitada','ambiente_nfe','crt','serie']),
 'CatalogController@certificado':obj({'certificado':string(format='binary'),'senha':string(),'aceitar_cnpj_divergente':{'type':'boolean'}},['certificado','senha']),
 'NfeController@converter':{
  **obj({'cliente_id':integer(description='Obrigatório se a NFC-e não identifica o comprador.'),
         'cancelar_nfce':{'type':'boolean','default':False,'description':'Confirma a solicitação de cancelamento da NFC-e autorizada.'},
         'sem_circulacao':{'type':'boolean'},'justificativa':string(minLength=15,maxLength=255)}),
  'if':{'required':['cancelar_nfce'],'properties':{'cancelar_nfce':{'const':True}}},
  'then':{'required':['sem_circulacao','justificativa'],'properties':{'sem_circulacao':{'const':True}}}},
 'NfeController@store':venda,'NfeController@update':venda,
 'NfseController@store':{'$ref':'#/components/schemas/Nfse'},'NfseController@update':{'$ref':'#/components/schemas/Nfse'},'NfseController@substituir':{'$ref':'#/components/schemas/Nfse'},
 'NfeController@consultar':obj({'chave':string(pattern=r'^\d{44}$'),'ambiente':enum(['homologacao','producao'])},['chave','ambiente']),
 'NfeController@cancelar':obj({'justificativa':string(minLength=15,maxLength=255)},['justificativa']),
 'NfeController@corrigir':obj({'correcao':string(minLength=15,maxLength=1000)},['correcao']),
 'NfeController@manifestar':obj({'tipo':enum(['210200','210210','210220','210240']),'justificativa':string(minLength=15,maxLength=255)},['tipo']),
 'NfeController@numeracao':obj({'serie':integer(minimum=1,maximum=999),'ambiente':enum(['homologacao','producao']),'ultima_nota_emitida':integer(minimum=0,maximum=999999998)},['serie','ambiente','ultima_nota_emitida']),
 'NfeController@inutilizar':obj({'serie':integer(),'ambiente':enum(['homologacao','producao']),'numero_inicial':integer(),'numero_final':integer(),'justificativa':string(minLength=15,maxLength=255)},['serie','ambiente','numero_inicial','numero_final','justificativa']),
 'NfseController@cancelar':obj({'motivo':string(minLength=15,maxLength=255),'codigo_motivo':enum(['1','2','9'])},['motivo','codigo_motivo']),
 'BatchController@store':obj({'tipo':enum(['nfe','nfse','nfe_recebida','nfse_recebida']),'acao':enum(['transmitir','pdf']),'itens':{'type':'array','minItems':1,'maxItems':100,'items':integer()}},['tipo','acao','itens'])}
for action in ['NfeController@numeracao','NfeController@inutilizar']:
 body[action]['properties']['modelo']=integer(enum=[55,65],default=55)
summary={'converter':'Preparar NF-e a partir da NFC-e de uma venda presencial','conectar':'Conectar ao WhatsApp','qr':'Obter QR Code de pareamento','mensagem':'Enviar mensagem pelo WhatsApp','index':'Listar','show':'Consultar registro','store':'Criar ou preparar','update':'Atualizar documento','save':'Salvar cadastro','token':'Obter Bearer token','revoke':'Revogar Bearer token','transmitir':'Transmitir documento','recibo':'Consultar recibo na SEFAZ','reconciliar':'Reconciliar autorização pela chave salva','consultar':'Consultar serviço fiscal','fiscal':'Configuração fiscal NFS-e','nfe':'Configuração NF-e','certificado':'Instalar certificado A1','cancelar':'Cancelar documento','corrigir':'Registrar carta de correção','numeracao':'Consultar ou configurar numeração','inutilizar':'Inutilizar faixa de números','manifestar':'Manifestar destinatário','xml':'Baixar XML','danfe':'Gerar DANFE','danfse':'Gerar DANFSe','substituir':'Preparar DPS substituta','status':'Consultar cursor NSU','sincronizar':'Sincronizar documentos por NSU','recebidas':'Listar documentos recebidos','documento':'Consultar documento recebido ou baixar XML/PDF','inbox':'Listar envelopes fiscais arquivados','envelope':'Baixar envelope fiscal original','download':'Baixar ZIP do lote'}
paths={}
for r in routes:
 action=r['action'].replace('App\\Http\\Controllers\\','');methodname=action.split('@')[-1]
 path='/'+r['uri'].removeprefix('api/v1/')
 variants=[path.replace('/{formato?}',''),path.replace('{formato?}','{formato}')] if '{formato?}' in path else [path]
 for path in variants:
  for method in r['method'].split('|'):
   if method=='HEAD':continue
   method=method.lower();params=[]
   for name in re.findall(r'{([^}]+)}',path):
    sch=integer() if name in ['id','nfe','nfce','nfse','empresa','recebida','lote','coleta','encargo'] else string()
    if name=='catalog':sch=enum(list(catalogs))
    if name=='tipo':sch=enum(['nfe','nfse'])
    if name=='formato':sch=enum(['xml','pdf'])
    if name=='tabela':sch=enum(['cst','classificacoes','indicadores-operacao','tributacao-nacional','nbs','ufs'])
    params.append({'name':name,'in':'path','required':True,'schema':sch})
   if method=='get' and methodname in ['index','recebidas','inbox']:params.append({'name':'page','in':'query','schema':integer(minimum=1)})
   if method=='get' and action=='CatalogController@index':params.append({'name':'per_page','in':'query','schema':integer(minimum=1,maximum=100)})
   if method=='get' and action in ['NfeController@index','NfseController@index']:params.append({'name':'empresa_id','in':'query','schema':integer()})
   if method=='get' and action in ['NfeController@index','NfeController@numeracao']:params.append({'name':'modelo','in':'query','schema':integer(enum=[55,65])})
   if method=='get' and action=='NfeController@numeracao':
    for name,sch in [('serie',integer()),('ambiente',enum(['homologacao','producao']))]:params.append({'name':name,'in':'query','required':True,'schema':sch})
   if method=='get' and action=='NfseController@xml':params.append({'name':'tipo','in':'query','schema':enum(['nfse','dps','assinado'])})
   auth=action=='AuthController@token';mut=method in ['post','put'] and not auth
   if mut:params.append({'name':'Idempotency-Key','in':'header','required':True,'schema':string(minLength=8,maxLength=100,pattern=r'^[A-Za-z0-9_.:-]+$')})
   code='202' if action=='BatchController@store' else '201' if action in ['NfeController@store','NfeController@converter','NfseController@store','NfseController@substituir'] or action=='CatalogController@save' and method=='post' else '200'
   media='application/pdf' if methodname in ['danfe','danfse'] else 'application/xml' if methodname=='xml' else 'application/zip' if methodname=='download' else 'application/json'
   op={'summary':summary.get(methodname,methodname),'tags':[action.split('Controller')[0]],'operationId':action.replace('@','_')+'_'+method+'_'+re.sub(r'[^a-zA-Z0-9]','_',path),'parameters':params,'responses':{code:{'description':'Sucesso. Consulte docs/API.md para estados fiscais e formato dos registros.','content':{media:{'schema':{} if media=='application/json' else string(format='binary')}}},**{str(c):{'description':desc} for c,desc in [(401,'Autenticação inválida'),(404,'Recurso não encontrado'),(409,'Conflito ou operação pendente'),(422,'Validação ou rejeição fiscal'),(429,'Limite de chamadas'),(502,'Falha no serviço fiscal')]}}}
   if auth:op['security']=[]
   if method in ['post','put']:
    media='multipart/form-data' if methodname=='certificado' else 'application/json';op['requestBody']={'required':True,'content':{media:{'schema':body.get(action,obj({}))}}}
   if method=='get' and action=='NfeController@index':
    params.append({'name':'finalidade','in':'query','schema':enum(['venda','debito_encargo'])})
   if action.startswith('EncargoController@'):
    op['tags']=['Encargos']
    op['summary']={'store':'Ratear encargos de uma baixa entre notas e itens','index':'Listar encargos','resumo':'Consolidar encargos por competência',
     'show':'Consultar encargo e conciliação','lote':'Registrar lote atômico de recebimentos','estornar':'Estornar registro financeiro',
     'renegociar':'Substituir registro por uma baixa corrigida','debitoNfe':'Preparar NF-e de débito 04','debitoNfse':'Consultar bloqueio do leiaute nacional de débito'}[methodname]
    if path.endswith('/pendentes'):op['summary']='Listar encargos ativos sem nota de débito'
    if methodname=='store':op['description']='Para várias origens, a soma dos principais positivos deve fechar o principal da baixa. A resposta data contém uma parte por nota. Use recebimento_id para recuperar o grupo.'
    if methodname=='debitoNfe':op['description']='Declare somente os itens com encargos positivos sem IBS/CBS no XML de origem. O débito referencia a chave e o número de cada item.'
    if methodname in ['index','resumo']:
     filtros={'empresa_id':integer(),'competencia':string(pattern='^[0-9]{4}-(0[1-9]|1[0-2])$'),'tipo_documento':enum(['nfe','nfse']),
       'documento_id':integer(),'recebimento_id':string(),'ambiente':enum(['homologacao','producao']),'situacao':enum(['ativo','estornado','renegociado'])}
     params.extend({'name':k,'in':'query','schema':v} for k,v in filtros.items())
    if methodname in ['store','lote','renegociar','debitoNfe']:op['responses']['201']=op['responses'].pop(code)
    if methodname=='debitoNfse':
     op['responses'].pop(code)
     op['responses']['409']={'description':'NFSE_DEBITO_INDISPONIVEL. O encargo permanece registrado sem criação de DPS.'}
   if action.startswith('TributoController@'):
    endpoint=path.rsplit('/',1)[-1]
    op['tags']=['Apuração IBS e CBS']
    op['summary']={'configurar':'Salvar credenciais CBS','sincronizar':'Solicitar dados da Receita Federal',
       'importar':'Importar arquivo fiscal JSON ou ZIP','coletas':'Listar coletas','coleta':'Consultar andamento',
       'atualizar':'Atualizar o tíquete existente','status':'Ver configuração e cota local'}.get(methodname,'Consultar '+endpoint)
    if methodname in ['coletas','consultar','status']:
     filtros={'ambiente':ambiente_tributos}
     if methodname!='status':filtros['tributo']=tributo
     if methodname=='consultar':
      filtros.update({'competencia':string(pattern='^[0-9]{4}-(0[1-9]|1[0-2])$'),'chave':string(maxLength=100)})
      if endpoint!='saldos':filtros['per_page']=integer(minimum=1,maximum=100)
     if methodname!='status' and endpoint!='saldos':filtros['page']=integer(minimum=1)
     params.extend({'name':k,'in':'query','schema':v} for k,v in filtros.items())
    if methodname=='importar':
     op['requestBody']['content']={'multipart/form-data':{'schema':body[action]}}
    result={'$ref':'#/components/schemas/ColetaTributos'}
    if methodname=='status':result=obj({'empresa_id':integer(),'cnpj_raiz':string(),'ambiente':ambiente_tributos,'configurada':{'type':'boolean'},'aberturas_restantes':{'type':['object','null']}})
    if methodname=='configurar':result=obj({'empresa_id':integer(),'ambiente':ambiente_tributos,'configurada':{'type':'boolean'}})
    if methodname=='consultar':result={'$ref':'#/components/schemas/'+('SaldosTributos' if endpoint=='saldos' else 'PosicaoTributaria')}
    if methodname in ['coletas','consultar'] and endpoint!='saldos':result={'type':'array','items':result}
    status={'importar':'201','sincronizar':'202'}.get(methodname,'200')
    op['responses'][status]=op['responses'].pop(code)
    op['responses'][status]['content']['application/json']['schema']=obj({'data':result},['data'])
    if methodname=='sincronizar':op['responses']['504']={'description':'Abertura sem confirmação. Consulte as coletas antes de repetir.'}
   if action=='WhatsAppController@nfe':op['summary']='Enviar NF-e ou NFC-e pelo WhatsApp'
   if action=='WhatsAppController@nfse':op['summary']='Enviar NFS-e pelo WhatsApp'
   if action=='WhatsAppController@status':op['summary']='Consultar conexão do WhatsApp'
   if path=='/nfces':
    op['requestBody']['content']['application/json']['schema']={'$ref':'#/components/schemas/Nfce'}
    op['summary']='Preparar NFC-e modelo 65'
   if path in ['/nfses/1.01','/nfses/1.02']:op['summary']='Preparar e assinar DPS '+path.split('/')[-1]
   paths.setdefault(path,{})[method]=op
spec={'openapi':'3.1.0','info':{'title':'IFW Fiscal API','version':'1.0.0','description':'API fiscal independente. Manual completo em docs/API.md. Operações de gravação usam Idempotency-Key.'},'servers':[{'url':'http://localhost:8000/api/v1'}],'security':[{'bearerAuth':[]}],'paths':paths,'components':{'securitySchemes':{'bearerAuth':{'type':'http','scheme':'bearer'}},'schemas':schemas}}
(root/'docs/openapi.json').write_text(json.dumps(spec,ensure_ascii=False,indent=2)+'\n')
print(f'{len(paths)} caminhos, {sum(len(x) for x in paths.values())} operações OpenAPI')
