# Implantação da API fiscal

## Estado do ambiente

- Implantado em 2026-12-04 em `/opt/ifw-fiscal` na VPS `vps3`.
- Domínio ativo: `https://nfse.fssdev.com.br`.
- Nginx do host termina TLS e encaminha para `127.0.0.1:18081`; o Certbot renova o certificado e um deploy hook recarrega o Nginx após renovação.
- API, worker e MariaDB rodam em contêineres; o MariaDB não publica portas e sua rede é interna. API e worker têm uma rede de saída para comunicação fiscal.
- `deploy/.env` na VPS tem modo `600` e é montado somente para leitura. A chave administrativa inicial está em `/root/ifw-fiscal-install-credentials.txt`, também com modo `600`.
- As sub-redes padrão são `10.213.88.0/24` (interna) e `10.212.88.0/24` (saída); confira colisões com redes Docker existentes antes de subir.
- O PFX é certificado fiscal. O HTTPS do domínio é separado e é emitido/renovado pelo Certbot usado pelo Nginx.

## Verificações concluídas

- `https://nfse.fssdev.com.br/up`: HTTP `200`, certificado TLS válido.
- A raiz `/` retorna `404` porque o serviço é uma API sem página inicial; use `/up` para saúde e `/api/v1` para os endpoints.
- `POST /api/v1/auth/token` com a chave administrativa: HTTP `200`; o token de teste foi revogado em seguida com HTTP `200`.
- `GET /api/v1/nfses` sem token: HTTP `401`.
- Migrations aplicadas; API e MariaDB saudáveis; worker ativo; nenhuma porta pública do banco.
- O site `nandodesign.fssdev.com.br` continuou respondendo HTTP `200` após a mudança no Nginx.
- Nenhuma transmissão ou consulta fiscal foi executada.

## Preparação

1. Crie `deploy/.env` a partir de `deploy/.env.example`. Gere a chave Laravel com `php artisan key:generate --show` e segredos diferentes para o banco com `openssl rand -hex 32`; grave-os no arquivo sem compartilhá-los.
2. Mantenha `deploy/.env` com permissão `600`; ele é montado somente para leitura nos contêineres e não entra no Git nem na imagem.
3. Construa a imagem a partir da raiz do repositório:

   ```sh
   docker compose --env-file deploy/.env -f deploy/compose.yaml build
   ```

4. Inicie o banco e a API. A API executa as migrations antes de iniciar o Apache; o worker só inicia quando `/up` responder:

   ```sh
   docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
   ```

5. Configure o Nginx para encaminhar `nfse.fssdev.com.br` a `127.0.0.1:18081`, emita o certificado HTTPS pelo Certbot e valide `/up` por HTTPS e uma chamada protegida com token de projeto.
6. Cadastre usuários, projetos, empresas e chaves usando os comandos Artisan documentados na API. Instale o certificado PFX pela API somente após obter a senha do arquivo.

## Limites atuais

- O ambiente inicia em homologação e não habilita a consulta automática de NSU.
- A validação não deve transmitir notas fiscais.
- Não exponha as portas do banco ou do Apache em interfaces públicas; o Nginx do host é a entrada pública.
- Ainda faltam o primeiro usuário/projeto/CNPJ, o cadastro fiscal completo e a instalação do PFX. O arquivo e sua senha não foram enviados à VPS.
- Backup automático e teste de restauração do banco e do `storage/` ainda precisam ser definidos antes de guardar documentos fiscais reais.
- Antes da primeira emissão, valide isolamento entre projetos, credenciais, certificado, fila e ambiente fiscal de homologação.
