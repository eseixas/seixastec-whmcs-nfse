# CLAUDE.md

Addon WHMCS que emite NFS-e Padrão Nacional (SEFIN, DPS 1.02) via REST com mTLS (certificado A1).
PHP 8.1+, sem Composer, sem build e sem linter. Código, mensagens e commits em português.

## Verificação

Antes de dar uma mudança por concluída, na raiz do repositório:

```bash
php tests/run.php
```

```bash
php tests/reconciliar.php
```

```bash
git ls-files '*.php' | xargs -n1 php -l
```

- Os testes não usam WHMCS nem PHPUnit: `Capsule` e a API são mocks. `tests/api_client.php` e `tests/security.php` rodam por dentro do `run.php`, não sozinhos.
- Lógica nova ganha um caso nesses scripts.
- Passar nos testes não prova que a SEFIN aceita o XML. Diga o que ficou sem validar em Produção Restrita.
- `tests/emitir_teste_restrita.php` envia uma DPS real (Produção Restrita) e exige um WHMCS instalado. Só rode a pedido.

## Onde está o quê

- `modules/addons/nfse_nacional/nfse_nacional.php`: config, schema/migrações e roteamento por `?action=`.
- `includes/hooks/nfse_nacional_hooks.php`: `InvoiceCreation`, `InvoicePaid`, widget da fatura e helpers `nfse_nacional_*`.
- `modules/addons/nfse_nacional/lib/`: `NfseService` orquestra (`NfseXmlBuilder` → `NfseSigner` → `NfseApiClient`); `NfseController` é a interface admin; `NfseEmissionPolicy` guarda idempotência e valor; `NfseStorage` resolve caminhos.

## Regras que não podem quebrar

Um erro aqui gera nota fiscal duplicada, errada ou vazamento de certificado.

- Retry reutiliza o mesmo número de DPS enquanto a nota não está `emitida`, exceto após cancelamento.
- Sucesso só com NFS-e válida na resposta. HTTP 200 sozinho não basta; o cancelamento exige o `eventoXmlGZipB64` da própria nota.
- O XML segue a ordem dos elementos do XSD oficial. Não reordene nem invente campos sem conferir o leiaute.
- A URL de produção é `sefin.nfse.gov.br/v2/`; a Produção Restrita é `/SefinNacional/`. Não unifique.
- Certificado, senha, debug e cache ficam fora do webroot (`NfseStorage`). Nunca versione `.pfx`/`.pem`. `certs/` é legado, só leitura.
- Toda ação que altera estado verifica CSRF. Toda mensagem vai escapada para o HTML.

## Armadilhas

- Dropdowns do WHMCS podem devolver `chave=Rótulo`. Para o modo de emissão use `nfse_nacional_normalizar_modo()`.
- Configuração por produto usa `tblhosting.packageid`, nunca o `relid` do item da fatura.
- Migrações rodam em `nfse_nacional_ensure_schema()` a cada abertura do addon: precisam ser idempotentes.

## Ao lançar versão

Atualize o número em `nfse_nacional.php` (cabeçalho, config e mensagem de ativação), `whmcs.json`, `README.md` e `CHANGELOG.md`.
