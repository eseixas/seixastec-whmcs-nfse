# NFS-e Nacional para WHMCS v1.9.0

Addon para emissão de **NFS-e Padrão Nacional** (SefinNacional SPED v1.02) diretamente pelo WHMCS, via API REST com autenticação mTLS (certificado digital A1 ICP-Brasil).

---

## Novidades da 1.9.0

- **Cancelamento e recuperação.** O módulo passa a reconhecer a resposta da SEFIN para nota sem evento de cancelamento. Até a 1.8.3, ela era tratada como inconclusiva e o pedido não saía. A busca da nota pela DPS também foi corrigida (erro `E2400`).
- **DANFSe v2.1.** PDF em uma página, com IBS/CBS, marca de cancelada e aviso de homologação.
- **Município do tomador.** Usa a tabela oficial do IBGE. Se CEP e cidade não identificam o município, a emissão é recusada.
- **CNPJ alfanumérico.** Aceito em todo o fluxo, com conferência do dígito verificador.
- **Cliente no exterior e fatura em dólar.** Grupo `comExt`, exportação de serviço e conversão pela cotação oficial do Banco Central.

**O que foi testado.** Em 28/12/2026, a 1.9.0 emitiu, consultou e cancelou uma nota no ambiente de testes da SEFIN (Produção Restrita). Não foram testados lá: cliente no exterior, fatura em dólar e o endereço de produção. Acompanhe a primeira emissão e o primeiro cancelamento reais.

A lista completa está no [histórico de mudanças](CHANGELOG.md).

## Funcionalidades

- **Emissão automática** ao criar ou pagar uma fatura, ou **manual** pelo dashboard
- **Cancelamento** pelo botão nas últimas emissões, com consulta da situação da nota antes do pedido
- **Recuperação** da nota já autorizada quando a resposta da SEFIN se perde
- **Dashboard** com estatísticas (emitidas, pendentes, erros) e listagem das últimas notas
- **Widget na fatura** — botões de emitir, ver e baixar XML diretamente na tela de edição de fatura no admin
- **Configuração por produto** — código de serviço (LC 116), tributação municipal/nacional e NBS individualmente por produto WHMCS
- **Diagnóstico** — testa DNS, TCP 443 e HTTPS para os endpoints da Receita Federal, a cotação do dólar e as fontes do PDF
- **PDF DANFSe v2.1** — com QR-Code para consulta pública nacional
- **Exportar XML/PDF** — baixa ZIP com XMLs ou PDFs de todas as notas de um período
- **Debug configurável** — salva arquivos `debug_*.xml/txt` apenas quando ativado, preferencialmente em armazenamento protegido fora do webroot (desative em produção)
- **Idempotência** — retry, timeout e clique duplo reutilizam a mesma DPS; não geram segunda nota na mesma fatura

---

## Requisitos

- WHMCS 8.x ou superior
- PHP 8.1+ com extensões: `openssl`, `curl`, `dom`, `zlib`, `mbstring`, `zip`
- TCPDF disponível no WHMCS para geração do DANFSe em PDF
- Certificado digital **A1 ICP-Brasil** (arquivo `.pfx` / PKCS#12) do prestador de serviços
- Município aderente ao **Padrão Nacional NFS-e** (`nfse.gov.br`)
- Saída HTTPS do servidor para `sefin.nfse.gov.br` (produção), `sefin.producaorestrita.nfse.gov.br` (testes), `viacep.com.br` (município pelo CEP) e `olinda.bcb.gov.br` (faturas em dólar)

---

## Instalação

1. Baixe `nfse_nacional_1.9.0.zip` na [release v1.9.0](https://github.com/eseixas/seixastec-whmcs-nfse/releases/tag/v1.9.0) e copie as pastas `modules/` e `includes/` para a raiz do seu WHMCS, respeitando a estrutura:

```
modules/addons/nfse_nacional/
includes/hooks/nfse_nacional_hooks.php
```

2. No admin do WHMCS, acesse **Configurações → Módulos de Addon → NFSE Nacional** e clique em **Ativar**.

3. Preencha as configurações (CNPJ, IM, regime tributário, ambiente etc.) e clique em **Salvar**.

4. Acesse **Addons → NFSE Nacional → Certificado Digital** e faça upload do arquivo `.pfx` com a senha.

5. Use **Addons → NFSE Nacional → Diagnóstico** para verificar a conectividade com a API.

6. Confira **Caminho de Armazenamento Protegido**. O padrão é `{ROOTDIR}/../nfse_nacional_data` (fora do webroot). Caminho dentro da pasta do WHMCS é recusado.

---

## Atualização (1.8.3 → 1.9.0)

1. Salve uma cópia de `modules/addons/nfse_nacional/` fora da pasta pública.
2. Substitua a pasta `modules/addons/nfse_nacional/`, sem apagar `certs/`. Há quatro arquivos novos em `lib/`: `NfseDocumento.php`, `NfseMunicipios.php`, `NfsePtax.php` e `municipios_ibge.php`, além da pasta `fontes/`. Não há mudança no banco.
3. Clientes no exterior: os campos *Exterior* já vêm para exportação de serviço. Cadastre o número fiscal (NIF) no Tax ID de cada cliente. Se o cliente não tiver número, escolha o motivo em *Exterior - Cliente sem NIF*, que vale para todos os clientes sem número. Sem NIF e sem motivo, a nota é recusada. Para exportação, inclua também em *Exterior - Clientes com resultado fora do Brasil* o ID de cada cliente que usa o serviço fora do Brasil. Sem o ID, a nota de exportação é recusada. Se o cliente usa o serviço no Brasil, não é exportação e há ISS: não inclua o ID e consulte a contabilidade.
4. Fontes do DANFSe: a Liberation Sans acompanha o addon, na pasta `fontes/`. Não há arquivo para copiar. Na primeira nota em PDF, o addon grava a versão convertida na pasta `fontes` do armazenamento protegido, que precisa de escrita para o PHP. Se falhar, o PDF usa Helvetica.
5. Abra *Diagnóstico* e confira a cotação do dólar e as fontes. O servidor precisa acessar `olinda.bcb.gov.br`.
6. Confira a sintaxe com `php -l` e abra o painel. Em caso de falha, restaure a pasta inteira.

Para versões anteriores, consulte o [histórico de mudanças](CHANGELOG.md). Os procedimentos abaixo são específicos das versões indicadas.

## Atualização (1.7.4 → 1.7.5)

1. Faça backup dos arquivos afetados fora do webroot. Confira o SHA-256 do ZIP do [Release 1.7.5](https://github.com/eseixas/seixastec-whmcs-nfse/releases/tag/v1.7.5).
2. Atualize `modules/addons/nfse_nacional/lib/NfseController.php`, `modules/addons/nfse_nacional/nfse_nacional.php` e `modules/addons/nfse_nacional/whmcs.json`.
3. Preserve configurações, certificados em `certs/`, armazenamento protegido e arquivos de debug. Não desative/reative o addon e não envie certificado como parte desta atualização. Não há migração de banco ou troca de credenciais nesta versão.
4. Confira sintaxe e telas de Clientes, certificado e exportação, mantendo rollback disponível. Não emita NFS-e nem execute diagnóstico da API como smoke test.
5. Se houver customizações chamando `dashboard()`/`exportar()`, o terceiro argumento agora é `showBackLink` (link fixo), não autorização para HTML. Adapte chamadas com argumento nomeado `flashRaw`.

As mensagens são escapadas em UTF-8 com substituição de bytes inválidos; links/botões fixos ficam separados do texto. A rotação CSRF existente é mantida. A mudança corrige uma saída sem escape, mas não comprova uma cadeia XSS explorável em produção.

---

## Atualização (1.7.3 → 1.7.4)

1. Substitua `modules/addons/nfse_nacional/` e `includes/hooks/nfse_nacional_hooks.php` (não apague `certs/` legado no servidor).
2. No admin, abra o addon uma vez para o `ensure_schema` criar diretórios de storage.
3. Em **Configurações do Addon**, preencha **Caminho de Armazenamento Protegido** com um path fora do webroot, ou deixe o padrão `{ROOTDIR}/../nfse_nacional_data`.
4. Reenvie o certificado se quiser migrá-lo do `certs/` legado para o storage protegido (a leitura do PFX antigo continua funcionando).
5. Revise **Servicos/Produtos**: a config por produto agora usa `tblhosting.packageid`. Mapeamentos que “funcionavam” porque o `relid` coincidia com o ID do produto precisam ser conferidos.
6. No WHMCS, **Utilidades → Atualizar** (ou reabra o addon) para registrar a versão 1.7.4.

---

## Testes

Na raiz do repositório (PHP 8.1+, sem WHMCS):

```bash
php tests/run.php
php tests/reconciliar.php
php tests/emissao.php
php tests/roteiro.php
```

Para desenhar o DANFSe e validar a DPS assinada no esquema oficial, informe `NFSE_TCPDF=/caminho/tcpdf.php` e `NFSE_XSD_DIR=/pasta/1.02` antes do primeiro comando. Sem eles, essas partes aparecem como `SKIP`.

Para o teste real em Produção Restrita, sem valor fiscal, copie o pacote para fora da pasta pública do servidor e rode com o usuário da conta do WHMCS:

```bash
php tests/emitir_teste_restrita.php --whmcs=/caminho/do/whmcs --fatura=ID [--com-ibscbs]
```

O roteiro emite, consulta e cancela uma nota com esta cópia, sem instalar nada e sem gravar no banco. Também confere o PDF e, em resultado separado, o acesso ao Banco Central. Se parar no meio, rode de novo na mesma cópia: ele retoma a nota já enviada. Cada cópia emite no máximo uma vez, mesmo que a nota seja recusada. Os arquivos ficam em `saida-homologacao/` e contêm dados do cliente.

Cobre política de emissão (idempotência), storage fora do webroot, resolução `packageid`, `totTrib`, endereço estrangeiro e `xDescServ`. Inclui regressões de escape de mensagens, Clientes, CSRF, upload e falhas de exportação ZIP/PDF com mocks, tags, aspas e UTF-8 inválido; preserva links e botões fixos.

Na 1.9.0, passaram 363 verificações do primeiro comando e 14 simulações do segundo (11 de cancelamento e três de recuperação). Sem `ext-zip`, os testes de ZIP podem aparecer como `SKIP`. Ainda falta conferir as mensagens no painel autenticado.

---

## Configurações

| Campo | Descrição |
|-------|-----------|
| CNPJ do Prestador | Com ou sem pontuação; aceita o CNPJ alfanumérico |
| Inscrição Municipal | Cadastro na prefeitura |
| Razão Social | Nome da empresa |
| Regime Tributário | Simples Nacional, Excesso ou Normal |
| Alíquota ISS (%) | Alíquota do ISS (ex: `2.00`) |
| Optante pelo Simples Nacional | `Optante (ME/EPP)`, `Optante (MEI)` ou `Nao Optante` |
| Incentivador Cultural | `Sim` ou `Nao`. Não é enviado na nota |
| Item da Lista de Serviço (LC 116) | Valor sugerido ao configurar um produto. Padrão `01.03` |
| Código Tributação Município (cTribMun) | Padrão `002`. Em Belo Horizonte, com `010302`: dados `001`, páginas `002`, aplicativos e sistemas `003` |
| Código Tributação Nacional | Usado quando o produto não tem código próprio. Padrão `010302` |
| Código NBS | Usado quando o produto não tem código próprio. Padrão `115061000` |
| IBS/CBS - CST, cClassTrib e cIndOp | Classificação para clientes no Brasil. Padrão `000` / `000001` / `100301` |
| Exterior - Tributação do ISSQN | `1` tributável ou `3` exportação. Padrão `3` |
| Exterior - Clientes com resultado fora do Brasil | IDs dos clientes confirmados, separados por vírgula. Obrigatório para exportação (ISSQN `3` ou cClassTrib `410004`). Padrão vazio |
| Exterior - Modo de Prestação | Campo `mdPrestacao`. Padrão `1` (transfronteiriço). O `2` não é aceito com exportação |
| Exterior - Compartilhar com o MDIC | Campo `mdic`. Padrão `0` (não enviar) |
| Exterior - Cliente sem NIF | Motivo enviado quando falta o número fiscal. Sem padrão |
| Exterior - IBS/CBS CST, cClassTrib e cIndOp | Classificação só para clientes no exterior. Padrão `410` / `410004` / vazio |
| Percentual Total de Tributos SN (%) | Campo `pTotTribSN`. Padrão `6.00` |
| Tipo Retenção ISSQN | Não retido, retido pelo tomador ou retido pelo intermediário |
| Discriminação Padrão do Serviço | Usado quando a fatura não tem itens com descrição |
| Código Município de Prestação (IBGE) | Padrão `3106200` (Belo Horizonte) |
| Ambiente | `Producao Restrita (Testes)` ou `Producao` |
| Modo de Emissão | `Manual`, `Ao emitir a fatura` ou `Ao pagar a fatura` |
| Debug | Ativa/desativa geração de arquivos de debug |
| Caminho de Armazenamento Protegido | Fora do webroot. Padrão `{ROOTDIR}/../nfse_nacional_data`. Aceita `{ROOTDIR}` |
| Número DPS Inicial | Evitar conflito com outro sistema emissor |
| Série da NFS-e | Série da DPS. Padrão `2` |

A atualização preserva os valores salvos. Confira os códigos de serviço com a contabilidade antes de mudar o enquadramento.

---

## Modos de Emissão

| Modo | Comportamento |
|------|--------------|
| **Manual** | A nota só é emitida pelo botão no Dashboard ou no widget da fatura |
| **Ao emitir a fatura** | A nota é emitida automaticamente quando uma fatura é criada no WHMCS, mesmo antes do pagamento |
| **Ao pagar a fatura** | A nota é emitida automaticamente quando o pagamento da fatura é confirmado |

---

## Cancelamento e recuperação

- **Cancelar.** O módulo consulta o evento `101101` antes de enviar. Se a nota já estiver cancelada, só atualiza o registro. Se a consulta for inconclusiva, não envia o pedido. Depois do envio sem confirmação, consulta de novo. Se continuar sem confirmação, confira a nota no [Emissor Nacional](https://www.nfse.gov.br/EmissorNacional) antes de repetir.
- **Recuperar.** Após falha de comunicação ou erro `E0014`, o módulo consulta a Declaração de Prestação de Serviços (DPS) e busca a nota pela chave. Se houver divergência de chave, DPS, valor ou tomador, compare a fatura com a nota antes de tentar novamente, para não emitir em duplicidade.

---

## Estrutura do Projeto

```
modules/addons/nfse_nacional/
├── nfse_nacional.php          ← Config, activate, output, migrations
├── fontes/                    ← Liberation Sans do DANFSe e sua licença (SIL OFL 1.1)
└── lib/
    ├── NfseApiClient.php      ← Cliente REST SefinNacional (mTLS direto)
    ├── NfsePdfGenerator.php   ← DANFSe v2.1 em PDF com QR-Code oficial
    ├── NfseDocumento.php      ← CPF e CNPJ, inclusive alfanumérico
    ├── NfseMunicipios.php     ← Código e nome dos municípios (municipios_ibge.php)
    ├── NfsePtax.php           ← Cotação oficial do dólar no Banco Central
    ├── NfseXmlBuilder.php     ← Geração do XML DPS (SPED v1.02)
    ├── NfseSigner.php         ← Assinatura RSA-SHA256 + C14N Exclusive WithComments
    ├── NfseService.php        ← Orquestra emissão, consulta e lógica de negócio
    ├── NfseController.php     ← Interface admin (dashboard, produtos, exportar etc.)
    ├── CertManager.php        ← Upload e armazenamento do certificado A1
    ├── NfseStorage.php        ← Caminhos de cert/debug/cache fora do webroot
    ├── NfseEmissionPolicy.php ← Idempotência de retry (mesmo DPS)
    └── NfseDiagnostico.php    ← Testa DNS, TCP e HTTPS para a API

includes/hooks/
└── nfse_nacional_hooks.php    ← Hooks InvoiceCreation, InvoicePaid e widget admin

tests/
├── pasta_temporaria.php       ← Pasta exclusiva de cada execução dos testes
├── conformidade.php           ← Exterior, municípios, CNPJ e DANFSe (incluído por run.php)
├── emissao.php                ← Emissão pelo serviço com banco e API simulados
├── api_client.php             ← Respostas simuladas da SEFIN (incluído por run.php)
├── security.php               ← Escape, CSRF, upload e exportação (security-capsule.php simula o banco)
├── reconciliar.php            ← Simulações de cancelamento e recuperação
├── roteiro.php                ← Teste do roteiro de homologação, sem rede
├── emitir_teste_restrita.php  ← Teste real em Produção Restrita
├── homologacao.php            ← Etapas do teste real
└── run.php                    ← Testes de política, storage e XML (sem WHMCS)
```

---

## Banco de Dados

Tabelas criadas automaticamente na primeira carga:

| Tabela | Conteúdo |
|--------|----------|
| `mod_nfse_nacional` | Registro de cada NFS-e emitida (número, chave, XML, status) |
| `mod_nfse_nacional_produtos` | Configuração de serviço por produto WHMCS |
| `mod_nfse_nacional_log` | Log de todas as operações |

---

## Observações

- Para DPS 1.02, a produção usa `https://sefin.nfse.gov.br/v2/`. Produção Restrita mantém a rota `/SefinNacional/`.
- A emissão pelo hook de pagamento (`InvoicePaid`) exige fatura paga. A **emissão manual** (botão no dashboard) e o modo **Ao emitir a fatura** permitem emissão antes do pagamento, por decisão operacional do usuário.
- Apenas municípios aderentes ao Padrão Nacional são suportados. Verifique em [nfse.gov.br](https://www.nfse.gov.br).
- O certificado digital **não deve ser versionado**. Novos uploads gravam fora do webroot (`{ROOTDIR}/../nfse_nacional_data` por padrão). O diretório legado `certs/` continua só para leitura.
- A senha do certificado é gravada com `encrypt()` / `decrypt()` do WHMCS. O formato legado continua apenas para leitura/migração.
- Configuração por produto aplica-se a itens de fatura do tipo **Hosting** (`tblhosting.packageid`). Não use o `relid` da fatura como ID de produto.
- Reforma Tributária (leiaute DPS 1.02 / NT 009): a DPS envia `finNFSe`, `indDest` e o grupo `IBSCBS` (`cIndOp`, `CST`, `cClassTrib`), configuráveis em *IBS/CBS - CST/cClassTrib/cIndOp* (padrão `000`/`000001`/`100301`). Não optante envia sempre; optante do Simples Nacional envia a partir da competência 01/01/2027. Tomador no exterior usa os campos *Exterior - IBS/CBS*.
- Simples Nacional envia `pTotTribSN`. Não optante envia o grupo `pTotTrib` (sem `pTotTribSN`). Tomador no exterior usa `endExt` e `comExt`. O `comExt` informa sempre: sem vínculo entre as partes, sem mecanismo de fomento e sem movimentação temporária de bens.
- A fatura pode estar em real ou dólar. O dólar é convertido pela PTAX de venda do dia anterior à emissão da nota. Outras moedas são recusadas.
- A discriminação da nota (`xDescServ`) vem dos **itens da fatura**, não do campo Notes.
- Retry de emissão reutiliza o mesmo número de DPS quando a nota ainda não está `emitida` (exceto após cancelamento).
- O QR-Code do DANFSe usa a URL oficial `https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave={chave}`.

---

## Licença

GPL 3.0 — Use por sua conta e risco. Sem garantias de qualquer tipo.
