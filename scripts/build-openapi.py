#!/usr/bin/env python3
"""Rebuild after: php artisan route:list --json --path=api > docs/routes.json
php scripts/export-contract.php > docs/catalogos.json
"""
import json,re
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
body={
 'AuthController@token':obj({'api_key':string()},['api_key']),
 'CatalogController@save':{'oneOf':[{'$ref':'#/components/schemas/'+k} for k in catalogs]},
 'CatalogController@fiscal':obj({'ambiente_nfse':enum(['homologacao','producao']),'codigo_municipio_ibge':string(),'opSimpNac':enum(['1','2','3']),'regApTribSN':enum(['1','2','3']),'regEspTrib':enum(list('0123456'))},['ambiente_nfse','codigo_municipio_ibge','opSimpNac','regEspTrib']),
 'CatalogController@nfe':obj({'nfe_habilitada':{'type':'boolean'},'ambiente_nfe':enum(['homologacao','producao']),'crt':integer(enum=[1,2,3,4]),'serie':integer(minimum=1,maximum=999),'natureza_operacao_padrao_id':integer(),'informacoes_complementares':string()},['nfe_habilitada','ambiente_nfe','crt','serie']),
 'CatalogController@certificado':obj({'certificado':string(format='binary'),'senha':string(),'aceitar_cnpj_divergente':{'type':'boolean'}},['certificado','senha']),
 'NfeController@store':{'$ref':'#/components/schemas/Nfe'},'NfeController@update':{'$ref':'#/components/schemas/Nfe'},
 'NfseController@store':{'$ref':'#/components/schemas/Nfse'},'NfseController@update':{'$ref':'#/components/schemas/Nfse'},'NfseController@substituir':{'$ref':'#/components/schemas/Nfse'},
 'NfeController@consultar':obj({'chave':string(pattern=r'^\d{44}$'),'ambiente':enum(['homologacao','producao'])},['chave','ambiente']),
 'NfeController@cancelar':obj({'justificativa':string(minLength=15,maxLength=255)},['justificativa']),
 'NfeController@corrigir':obj({'correcao':string(minLength=15,maxLength=1000)},['correcao']),
 'NfeController@manifestar':obj({'tipo':enum(['210200','210210','210220','210240']),'justificativa':string(minLength=15,maxLength=255)},['tipo']),
 'NfeController@numeracao':obj({'serie':integer(minimum=1,maximum=999),'ambiente':enum(['homologacao','producao']),'ultima_nota_emitida':integer(minimum=0,maximum=999999998)},['serie','ambiente','ultima_nota_emitida']),
 'NfeController@inutilizar':obj({'serie':integer(),'ambiente':enum(['homologacao','producao']),'numero_inicial':integer(),'numero_final':integer(),'justificativa':string(minLength=15,maxLength=255)},['serie','ambiente','numero_inicial','numero_final','justificativa']),
 'NfseController@cancelar':obj({'motivo':string(minLength=15,maxLength=255),'codigo_motivo':enum(['1','2','9'])},['motivo','codigo_motivo']),
 'BatchController@store':obj({'tipo':enum(['nfe','nfse','nfe_recebida','nfse_recebida']),'acao':enum(['transmitir','pdf']),'itens':{'type':'array','minItems':1,'maxItems':100,'items':integer()}},['tipo','acao','itens'])}
summary={'index':'Listar','show':'Consultar registro','store':'Criar ou preparar','update':'Atualizar documento','save':'Salvar cadastro','token':'Obter Bearer token','revoke':'Revogar Bearer token','transmitir':'Transmitir documento','recibo':'Consultar recibo na SEFAZ','reconciliar':'Reconciliar autorização pela chave salva','consultar':'Consultar serviço fiscal','fiscal':'Configuração fiscal NFS-e','nfe':'Configuração NF-e','certificado':'Instalar certificado A1','cancelar':'Cancelar documento','corrigir':'Registrar carta de correção','numeracao':'Consultar ou configurar numeração','inutilizar':'Inutilizar faixa de números','manifestar':'Manifestar destinatário','xml':'Baixar XML','danfe':'Gerar DANFE','danfse':'Gerar DANFSe','substituir':'Preparar DPS substituta','status':'Consultar cursor NSU','sincronizar':'Sincronizar documentos por NSU','recebidas':'Listar documentos recebidos','documento':'Consultar documento recebido ou baixar XML/PDF','inbox':'Listar envelopes fiscais arquivados','envelope':'Baixar envelope fiscal original','download':'Baixar ZIP do lote'}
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
    sch=integer() if name in ['id','nfe','nfse','empresa','recebida','lote'] else string()
    if name=='catalog':sch=enum(list(catalogs))
    if name=='tipo':sch=enum(['nfe','nfse'])
    if name=='formato':sch=enum(['xml','pdf'])
    if name=='tabela':sch=enum(['cst','classificacoes','indicadores-operacao','tributacao-nacional','nbs','ufs'])
    params.append({'name':name,'in':'path','required':True,'schema':sch})
   if method=='get' and methodname in ['index','recebidas','inbox']:params.append({'name':'page','in':'query','schema':integer(minimum=1)})
   if method=='get' and action=='CatalogController@index':params.append({'name':'per_page','in':'query','schema':integer(minimum=1,maximum=100)})
   if method=='get' and action in ['NfeController@index','NfseController@index']:params.append({'name':'empresa_id','in':'query','schema':integer()})
   if method=='get' and action=='NfeController@numeracao':
    for name,sch in [('serie',integer()),('ambiente',enum(['homologacao','producao']))]:params.append({'name':name,'in':'query','required':True,'schema':sch})
   if method=='get' and action=='NfseController@xml':params.append({'name':'tipo','in':'query','schema':enum(['nfse','dps','assinado'])})
   auth=action=='AuthController@token';mut=method in ['post','put'] and not auth
   if mut:params.append({'name':'Idempotency-Key','in':'header','required':True,'schema':string(minLength=8,maxLength=100,pattern=r'^[A-Za-z0-9_.:-]+$')})
   code='202' if action=='BatchController@store' else '201' if action in ['NfeController@store','NfseController@store','NfseController@substituir'] or action=='CatalogController@save' and method=='post' else '200'
   media='application/pdf' if methodname in ['danfe','danfse'] else 'application/xml' if methodname=='xml' else 'application/zip' if methodname=='download' else 'application/json'
   op={'summary':summary.get(methodname,methodname),'tags':[action.split('Controller')[0]],'operationId':action.replace('@','_')+'_'+method+'_'+re.sub(r'[^a-zA-Z0-9]','_',path),'parameters':params,'responses':{code:{'description':'Sucesso. Consulte docs/API.md para estados fiscais e formato dos registros.','content':{media:{'schema':{} if media=='application/json' else string(format='binary')}}},**{str(c):{'description':desc} for c,desc in [(401,'Autenticação inválida'),(404,'Recurso não encontrado'),(409,'Conflito ou operação pendente'),(422,'Validação ou rejeição fiscal'),(429,'Limite de chamadas'),(502,'Falha no serviço fiscal')]}}}
   if auth:op['security']=[]
   if method in ['post','put']:
    media='multipart/form-data' if methodname=='certificado' else 'application/json';op['requestBody']={'required':True,'content':{media:{'schema':body.get(action,obj({}))}}}
   paths.setdefault(path,{})[method]=op
spec={'openapi':'3.1.0','info':{'title':'IFW Fiscal API','version':'1.0.0','description':'API fiscal independente. Manual completo em docs/API.md. Operações de gravação usam Idempotency-Key.'},'servers':[{'url':'http://localhost:8000/api/v1'}],'security':[{'bearerAuth':[]}],'paths':paths,'components':{'securitySchemes':{'bearerAuth':{'type':'http','scheme':'bearer'}},'schemas':schemas}}
(root/'docs/openapi.json').write_text(json.dumps(spec,ensure_ascii=False,indent=2)+'\n')
print(f'{len(paths)} caminhos, {sum(len(x) for x in paths.values())} operações OpenAPI')
