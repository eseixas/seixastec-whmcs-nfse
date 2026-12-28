# Changelog

## [1.9.0] - 2026-12-28

Conformidade com o leiaute 1.02, o Anexo I de 10/12/2026 e a NT 008 v1.03.01.

- **Cliente no exterior:** a DPS passa a enviar o grupo `comExt` (E0330) e, na exportação, `tribISSQN` 3 com `cPaisResult` (E0590) e sem retenção (E0580). O IBS/CBS usa campos próprios. As opções *Exterior* vêm preenchidas para exportação do item 01.08: ISS `3`, modo `1` (transfronteiriço), MDIC `0`, CST `410` e cClassTrib `410004`. A exportação só é emitida para clientes confirmados em *Exterior - Clientes com resultado fora do Brasil*, que vem vazio, e é recusada com o modo `2` (consumo no Brasil). O motivo da falta de NIF não tem padrão. Endereço incompleto e cliente sem NIF e sem motivo também são recusados (o motivo `0`, enviado antes, é rejeitado pela regra E0226).
- **Fatura em dólar:** é convertida pela PTAX de venda do dia anterior à competência ou, sem divulgação nesse dia, pela última disponível (Decreto 12.955/2026, art. 13, § 4º). A nota informa o serviço em reais e registra o valor original e a cotação na descrição. Para cliente no exterior, o grupo `comExt` também leva `tpMoeda` `220` e o valor original em `vFatura`. A margem de 10 minutos do relógio não volta mais para o dia anterior. Sem resposta do Banco Central, a emissão é recusada. Antes, US$ 100 saíam como R$ 100. Outras moedas continuam recusadas.
- **Fontes do DANFSe:** usa a Liberation Sans, livre (SIL OFL 1.1) e com as medidas da Arial, em negrito nos títulos e normal nos conteúdos. Os arquivos acompanham o addon. A NT 008 pede Arial e Microsoft Sans Serif, que exigem licença da Microsoft. Se a fonte não puder ser carregada, usa Helvetica, e o diagnóstico avisa. O diagnóstico também mostra a cotação do dólar.
- **Município do tomador:** quando CEP e cidade/UF não identificam o município, a emissão é recusada. Antes, a nota saía com o município do prestador. O mapa interno de 112 cidades tinha 11 códigos errados (Sete Lagoas, Divinópolis, Mogi das Cruzes, Campo Mourão, Itajaí, Camacan, Vila Velha, Serra, Cachoeiro de Itapemirim, Sinop e Nossa Senhora do Socorro) e foi trocado pela tabela oficial do IBGE, com 5.571 municípios. Falha de rede na consulta do CEP não fica mais gravada por um dia.
- **CNPJ alfanumérico:** aceito no prestador, no tomador, na DPS, no cancelamento, na consulta por chave, nos nomes de arquivo e no DANFSe. O dígito verificador é conferido em todo CNPJ, com ou sem letras (E0080 e E0188), inclusive o do prestador na emissão e no cancelamento.
- **DANFSe v2.1:** novo desenho em uma página, com IBS/CBS, Simples Nacional, destinatário, marca CANCELADA e aviso de homologação. Corrige campos que saíam vazios (valor do serviço, alíquota, retenção, tributos) e a troca entre Imunidade, Exportação e Não Incidência.
- **IBS/CBS no exterior:** operação tributada com `cIndOp` de incidência no domicílio do cliente (`100101`, `100301`, `100501`) é recusada antes de assinar, porque exige CPF/CNPJ e endereço no Brasil (E0239 e E0243).
- **Cancelamento:** sem evento registrado, a SEFIN responde 404 em JSON sem o campo `erro`. O addon tratava essa resposta como inconclusiva e não enviava o cancelamento. Agora ela conta como ausência de evento, se vier exatamente com data válida (e fuso válido, quando informado), versão preenchida e o ambiente consultado. Qualquer outro 404 sem `erro` nem `erros` continua inconclusivo.
- **Recuperação pela DPS:** a consulta `GET /dps/{id}` envia só os 42 números. Com o prefixo `DPS`, a SEFIN recusava com E2400, e a fatura ficava pendente.
- **Teste em homologação:** `tests/emitir_teste_restrita.php` emite, consulta e cancela uma nota sem valor fiscal com a cópia nova, antes de instalar. Não grava no WHMCS.
- Uma DPS pendente continua sendo reenviada e recuperada sem passar pelas novas validações.

## [1.8.3] - 2026-12-15

- **Cancelamento no leiaute oficial 1.02:** o evento passa a ser um `pedRegEvento` (`versao="1.02"`, `infPedReg` com `Id` `PRE` + chave + `101101` e grupo `e101101`), assinado em `infPedReg` e enviado como `pedidoRegistroEventoXmlGZipB64`. O formato anterior (`evCancNFSe` 1.00) não existe no XSD e seria recusado. Motivo enviado: 9 (Outros). Chave de acesso inválida é recusada antes de assinar.
- **Botão Cancelar** nas últimas emissões (POST com CSRF e confirmação). O cancelamento existia no serviço, mas nunca esteve acessível pelo painel.
- **Recuperação após E0014/timeout:** a consulta usa a rota oficial `GET /dps/{id}`, que devolve a chave, e depois `GET /nfse/{chave}`. A NFS-e recuperada precisa conter a DPS consultada. Antes, o addon chamava `nfse/dps/{id}`, que não existe, e a fatura ficava pendente.
- **Sem falso sucesso:** emissão e consulta só contam com uma NFS-e válida na resposta (base64 estrito, gzip e `infNFSe` com chave). O cancelamento só conta com o `eventoXmlGZipB64` da própria nota. HTTP 200 com corpo vazio, HTML ou base64 inválido passa a ser erro. Erros no formato `erro` (objeto) também viram mensagem legível.
- **Identidade dos documentos:** o XML é lido com DOM. A NFS-e precisa ter uma única `infNFSe`, número e a mesma DPS enviada. Na recuperação, valor e tomador também precisam coincidir. O cancelamento exige chave e `e101101` no mesmo `infPedReg`. O formulário de cancelamento envia o `n_dps` exibido, e a gravação só marca como cancelada a mesma nota ainda emitida. Assim, uma tela antiga ou um cancelamento concorrente não atinge uma nota reemitida.

## [1.8.2] - 2026-12-15

- **Correção E1235 em produção:** a DPS 1.02 passa a ser enviada para `https://sefin.nfse.gov.br/v2/`. O endpoint antigo `/SefinNacional/` de produção só aceita o leiaute 1.01 durante a transição e recusava a nota com "E1235: Falha no esquema XML". Produção Restrita continua em `/SefinNacional/`, que já só aceita 1.02.

## [1.8.1] - 2026-12-15

Correções da revisão de código (Codex) sobre a 1.8.0.

- **Tomador estrangeiro:** o país é verificado antes do tamanho do documento. Um VAT/NIF estrangeiro com 11 ou 14 dígitos (agora possível com o fallback para o Tax ID nativo) não é mais enviado como `<CPF>`/`<CNPJ>`.
- **IBS/CBS:** a emissão é recusada, antes de assinar e enviar (inclusive para o valor `0`), quando CST não tem 3 dígitos, cClassTrib/cIndOp não têm 6 dígitos ou o cClassTrib não começa pelo CST. Antes, valores malformados eram completados com zeros.
- **Script de teste:** XML e resposta são gravados no diretório de debug protegido do addon (0700, fora do webroot), não mais em `/tmp`.
- **Testes:** o corte de 2027 usa o fuso de Brasília, como o builder. Novos casos para configuração IBS/CBS inválida e VAT estrangeiro.

## [1.8.0] - 2026-12-15

### Reforma Tributária (IBS/CBS) — regra de 2027

- DPS migrada para o leiaute **1.02** (XSD oficial de 08/12/2026, NT SE/CGNFS-e 009): `versao="1.02"`, `finNFSe` (0 = regular) e `indDest` (0 = destinatário é o tomador).
- Novo grupo `IBSCBS` com `cIndOp`, `CST`, `cClassTrib` e `gIBSCBS`. Enviado sempre para não optante e, para optante do Simples Nacional, a partir da competência **01/01/2027** (leiaute: "para optantes do Simples Nacional, os grupos IBSCBS só serão obrigatórios a partir de 2027").
- Novas configurações `IBS/CBS - CST`, `IBS/CBS - cClassTrib`, `IBS/CBS - cIndOp` (padrão `000`/`000001`/`100301`, Anexo VIII para item 01.08 / NBS 1.1502.30.00).

### Alterado

- Padrões de serviço passam a ser de hospedagem (item 01.03, `cTribNac 010302`, NBS `115061000`), conforme CNAE 63.11-9-00, e `cTribMun 009` (BH 0103-0/09, hospedagem de páginas eletrônicas). O padrão anterior (`010801`/`115023000`) era o de confecção de páginas web. Instalações com os campos já preenchidos não mudam.

### Corrigido

- `cServ`: `cNBS` passa a vir antes de `xDescServ`, como exige o XSD.
- CPF/CNPJ do tomador: sem o campo personalizado CPF/CNPJ, passa a usar o Tax ID nativo do perfil do cliente (`tblclients.tax_id`), que antes era descartado.
- Tomador no exterior: `xBairro` (obrigatório no XSD) passa a ser enviado também com `endExt`.

## [1.7.6] - 2026-11-07

### Corrigido

- A base da NFS-e passa a ser conferida contra os itens da fatura (`NfseEmissionPolicy::valorServico`): `tblinvoices.total` precisa ser igual a soma dos itens + impostos. Juros e multa de mora cobrados na fatura devem estar no total e, portanto, na nota. Se o total divergir dos itens (caso da fatura #112: linha "Juros de mora" criada, total nominal mantido), a emissao e recusada com mensagem clara e registro no log, em vez de emitir uma nota com base errada.
- Requer o gateway `bancointer-whmcs` 1.5.5, que passa a incluir juros/multa no total antes da baixa.

### Testes

- `php tests/run.php`: novos casos para total com juros, total sem juros e impostos.

## [1.7.5] - 2026-09-30

### Segurança e correções

- Mensagens administrativas sempre escapadas com `ENT_QUOTES | ENT_SUBSTITUTE` e UTF-8 explícito. Corrigido o tratamento amplo de exceções em Clientes e o retorno de upload de certificado.
- O antigo modo `raw` deixou de permitir HTML nas mensagens. Links fixos de retorno e botões permanecem no renderer; a exceção CSRF é tipada para preservar o link em Clientes.
- Falhas da exportação ZIP/PDF são agregadas como texto e escapadas uma única vez ao renderizar, evitando escape duplicado.
- Token CSRF recebido como array é rejeitado com mensagem controlada. A rotação existente do token NFSe foi preservada.
- Endurecimento preventivo: não foi comprovada uma cadeia XSS com entrada controlada por atacante nem exploração em produção.

### Atualização

- Atualizar `lib/NfseController.php`, `nfse_nacional.php` e `whmcs.json` do addon. Preservar certificados, storage protegido, debug e configurações; sem migração de banco ou troca de credenciais.
- Customizações que chamem `dashboard()`/`exportar()` devem revisar o terceiro argumento, agora `showBackLink`; chamadas nomeadas com `flashRaw` precisam ser adaptadas.

### Testes

- `php tests/run.php`: 69 verificações, zero falhas, no PHP 8.3.33; cobre mensagens com tags/aspas, UTF-8 inválido, CSRF, upload, Clientes, exportação ZIP/PDF e markup fixo legítimo, usando mocks sem banco/certificado/API reais.
- `ext-zip` habilita a regressão de agregação ZIP/PDF; sem ela, esse trecho informa `SKIP`. Não houve emissão fiscal real, consulta à API fiscal ou QA completo em WHMCS/browser real. Requisitos existentes de PHP 8.1+ e WHMCS 8.x+ mantidos.

## [1.7.4] — 2026-09-11

### Correções

- **Idempotência da emissão** — retry, timeout e clique duplo reutilizam o mesmo `n_dps`/XML (`pendente`) ou reconstroem com o mesmo número (`erro`). Só aloca DPS nova na primeira emissão ou após cancelamento. Lock por fatura (`GET_LOCK`) serializa concorrência. E0014 sem consulta bem-sucedida permanece `pendente` em vez de `emitida` sem número.
- **Certificado fora do webroot** — padrão `{ROOTDIR}/../nfse_nacional_data`. Caminho dentro do diretório do WHMCS é recusado; o `certs/` do addon fica só como leitura legada.
- **Configuração por produto** — item `Hosting` resolve `tblhosting.packageid`; `relid` da fatura deixou de ser usado como `product_id`.
- **totTrib** — Simples Nacional envia `pTotTribSN`; não optante envia `pTotTrib` (sem `pTotTribSN`/`indTotTrib`).
- **Tomador estrangeiro** — endereço `endExt` (não mais `endNac` com IBGE do prestador).
- **xDescServ** — montado pelos itens da fatura, não pelas notes internas.

### Testes

- `php tests/run.php` cobre política de emissão, storage, `packageid`, totTrib, endereço e discriminação.

## [1.7.3] — 2026-07-10

### Correções

- **Botão Emitir na fatura (WHMCS 9)** — o widget da fatura usava links relativos (`addonmodules.php?...`). Nas URLs amigáveis do WHMCS 9 (ex.: `/gerenciamento/billing/invoice/59`) isso resolvia para um caminho inexistente, resultando em "Page Not Found" ao clicar em Emitir. Os links agora são montados a partir da base absoluta do admin (emitir, ver NFS-e, baixar XML/PDF e configurar certificado).

## [1.7.2] — 2026-07-10

### Correções

- **Emissão manual** — o botão de emitir no dashboard passa a permitir emissão mesmo com a fatura em aberto (`allow_unpaid`), tratando a ação manual como decisão operacional do operador. Antes, exigia fatura `Paid` independentemente do modo do cliente. O hook `InvoicePaid` continua exigindo fatura paga.

## [1.7.1] — 2026-06-15

### Correções

- **Status do certificado** — `getStatus()` removia a senha do `cert_meta.json` antes de descriptografá-la, fazendo o painel exibir "Certificado ilegível" mesmo com PFX e senha válidos; a validação ao vivo do certificado volta a funcionar corretamente.
- **Dashboard após emissão** — corrigida duplicação do cabeçalho e menu de navegação ao emitir NFS-e manualmente; mensagens de sucesso/erro passam a aparecer uma única vez, logo abaixo do menu.

### Infraestrutura

- **Deploy** — `deploy.ps1` publica o addon via SCP/SSH com staging remoto e `sudo` no servidor; `deploy_ftp.ps1` redireciona para o novo fluxo. Pastas `certs/` e `debug/` não são sobrescritas no deploy.

## [1.7.0] — 2026-06-05

### Funcionalidades

- Reintroduzida a geração de PDF DANFSe a partir do XML autorizado da NFS-e, com QR-Code oficial para consulta pública nacional.
- Adicionado download individual de PDF no dashboard, na visualização da NFS-e e no widget da fatura.
- Exportação por período agora permite baixar ZIP de XMLs ou ZIP de PDFs DANFSe.

### Segurança e Robustez

- Parsing XML endurecido com `LIBXML_NONET` nos pontos de leitura de XML da API, banco e assinatura.
- Certificados e arquivos de debug passam a aceitar caminho de armazenamento protegido fora do webroot, mantendo fallback para o diretório legado do addon.
- Novos uploads de certificado agora exigem a criptografia nativa do WHMCS; o formato legado segue disponível apenas para leitura.
- Consultas ViaCEP passam a usar cache por CEP para evitar chamadas síncronas repetidas durante emissão.

## [1.6.8] — 2026-05-19

### Limpeza

- Removido JavaScript defensivo de remoção de botões PDF do `NfseController` e do widget de fatura — markup PHP que gerava esses botões já não existe, então o JS era dead code (eliminava FOUC e dependência de JS habilitado).
- Substituída string legada "Addons -> NFS-e BH" por "Addons -> NFSE Nacional" em `CertManager` (mensagem de exceção quando o certificado não foi carregado).
- Atualizado header do `nfse_nacional.php` (removida referência herdada a "Belo Horizonte") e mensagem de ativação do addon alinhada à versão atual.

## [1.6.7] — 2026-05-06

### Correções

- **Mapeamento do Alerta de Ambiente** — Corrigida a validação nas views do painel (Controller e Hooks) que exibia incorretamente o aviso de "Produção Restrita" mesmo quando configurado para Produção.

## [1.6.6] — 2026-05-06

### Correções

- **Mapeamento de Configurações** — Adicionado suporte robusto para campos do dropdown de configuração (`regime_tributario`, `tp_ret_issqn`, `ambiente` e `emissao_automatica`) em `NfseXmlBuilder`, `NfseController` e hooks, permitindo a transição entre valores numéricos legados e novas chaves textuais limpas.

## [1.6.5] — 2026-05-06

### Melhorias

- **Visualização das Opções do Simples Nacional** — As chaves das opções foram removidas do dropdown de configuração (`optante_simples`) para evitar exibição duplicada/confusa no painel do WHMCS. As opções agora são exibidas puramente como valores legíveis ("Optante (ME/EPP)", "Optante (MEI)", "Nao Optante"). O código do `NfseXmlBuilder.php` foi ajustado para mapear estes textos diretamente para os códigos `opSimpNac` da SefinNacional.
## [1.6.4] — 2026-05-06

### Correções

- **Opção Simples Nacional (E0160)** — corrigido o mapeamento do campo `opSimpNac` enviado à Receita. O valor `1` no WHMCS (que antes era exibido como "Sim") estava sendo enviado como "Não Optante" (`1` no schema), causando erro E0160 por divergência com o cadastro da Receita. Foram introduzidas novas chaves na configuração (`meepp`, `mei`, `nao`) para clarificar a exibição e adicionado tratamento retroativo em `NfseXmlBuilder.php` para mapear corretamente o `1` (antigo "Sim") para `3` (Optante ME/EPP) e o `2` (antigo "Não") para `1` (Não Optante). A tag `<regApTribSN>` agora é corretamente omitida para Não Optantes.
## [1.6.3] — 2026-05-06

### Correções

- **Clock Skew Timezone (E0008)** — corrigido bug onde o servidor PHP em UTC gerava data/hora correta globalmente (`+00:00`), mas a API da SefinNacional comparava o timestamp desconsiderando o offset, gerando erro de data no futuro. Agora o XML sempre força o timezone de Brasília (`America/Sao_Paulo`) antes da formatação, garantindo conformidade estrita com o fuso local brasileiro.

## [1.6.2] — 2026-05-06

### Correções

- **cTribMun (RNG6110)** — valor padrão de `codigo_tributacao_municipio` corrigido de `010800001` (9 dígitos, inválido pelo schema `TCCodTribMun`) para `001` (3 dígitos, desdobramento municipal).
- **Clock Skew (E0008)** — ajuste do offset de tempo de 60s para 600s (10 minutos) para evitar erro de data de emissão posterior ao processamento em servidores com relógio dessincronizado.
- **Deploy FTP** — script de deploy (`deploy_ftp.ps1`) reescrito para utilizar `lftp` via WSL, garantindo maior estabilidade e suporte a mirror incremental. Credenciais de produção atualizadas no `CLAUDE.md`.

## [1.6] — 2026-04-30

### Correções

- **Modo ao criar fatura** — `InvoiceCreation` agora emite mesmo quando a fatura ainda nao esta paga; emissão manual e `InvoicePaid` continuam exigindo fatura `Paid`
- **Schema centralizado** — criação/migração de tabelas consolidada em uma função compartilhada por `activate()` e pela interface do addon
- **Certificado** — senha do `.pfx` passa a usar `encrypt()`/`decrypt()` do WHMCS quando disponível, preservando leitura do formato legado
- **Higiene de release** — arquivos texto normalizados para LF e `.gitattributes` adicionado para evitar diffs ruidosos por CRLF
- **Segurança admin** — validação de filtros de exportação reforçada e escapes HTML adicionados em saídas do dashboard, widget e logs
- **Licença** — manifesto `whmcs.json` alinhado para GPL-3.0

## [1.5] — 2026-04-30

### Correções

- **Race condition DPS (completo)** — toda a seção crítica (reserva de n_dps + build XML + assinatura + validação + upsert) agora ocorre em uma única transação com `SELECT … FOR UPDATE`; emissões concorrentes são impossíveis de pegar o mesmo número
- **n_dps no retry** — reemissão/retry agora atualiza o campo `n_dps` no banco junto com o novo XML assinado; banco e XML não ficam mais divergentes
- **Config XML completo** — adicionados campos globais `codigo_tributacao_nacional`, `codigo_nbs`, `perc_trib_sn` e `tp_ret_issqn` ao config do addon; XmlBuilder corrigido para ler `codigo_tributacao_nacional` e `codigo_nbs` em vez dos aliases inexistentes `c_trib_nac`/`c_nbs`
- **logModuleCall** — chamadas à API SefinNacional agora registradas no Module Log nativo do WHMCS
- **debugDir lazy** — `debugDir()` agora só é invocado quando o debug está ativo; o diretório `debug/` não é mais criado desnecessariamente

## [1.4] — 2026-04-30

### Correções

- **Schema** — `activate()` agora cria `n_dps` e `n_dfse` na tabela principal; emissão automática antes da primeira visita ao addon não falha mais com *unknown column*
- **Config XML** — `NfseXmlBuilder` corrigido para ler as chaves corretas do config do addon: `optante_simples` (era `op_simples`) e `regime_tributario` (era `reg_ap_trib_sn`) e `codigo_tributacao_municipio` (era `c_trib_mun`); valores do admin agora são efetivamente usados no XML
- **CSRF** — formulário de Serviços/Produtos agora inclui e valida token CSRF
- **Race condition DPS** — `nextDpsNumber()` usa `SELECT … FOR UPDATE` dentro de transação; emissões simultâneas não geram mais o mesmo número de DPS
- **Debug seguro** — arquivos de debug movidos para subdiretório `debug/` protegido com `.htaccess`; não ficam mais expostos na raiz do addon
- **WHMCS guard** — `NfseController`, `CertManager` e `NfseDiagnostico` agora recusam acesso direto via HTTP
- **Migration** — `ALTER TABLE MODIFY COLUMN` removido da execução em toda requisição; schema já é criado corretamente no `activate()` e nas migrations iniciais
- **ViaCEP** — timeout reduzido de 5s para 3s

## [1.3] — 2026-04-27

### Remoções

- Exportação de **PDF** removida em definitivo do addon; exportação mantida apenas como ZIP de XMLs
- Removidas as últimas referências de release e pacote que ainda indicavam download de PDF

### Correções

- Versão do addon alinhada para `1.3` nos metadados e na documentação

## [1.2] — 2026-04-22

### Novidades

- Widget de emissão na fatura agora posicionado entre **Summary** e **Invoice Items** no WHMCS 9 (estratégia de inserção multi-layout aprimorada)

## [1.1] — 2026-03-30

### Novidades

- Campo **Série da NFS-e** adicionado nas configurações do addon (antes era fixo em 2)
- XML agora é extraído diretamente do **Emissor Nacional** (API SefinNacional) em visualização, download individual e exportação em lote
- Widget de emissão na fatura com posicionamento mais robusto (compatível com WHMCS 7/8/9)

### Correções

- Removido arquivo de índice CSV (`_indice.csv`) da exportação ZIP — agora contém apenas os XMLs
- Campo **NFS-e No** agora exibe o valor do **nDPS** (número da DPS) em vez do numero_nfse
- Método `consultarPorChave` agora processa corretamente respostas gzip e JSON com `nfseXmlGZipB64`
- Fallback para XML local quando a API do Emissor Nacional não estiver disponível

## [1.0] — 2026-03-16

### Lançamento inicial

- Emissão de NFS-e Padrão Nacional via API REST SefinNacional (SPED v1.00)
- Autenticação mTLS com certificado A1 ICP-Brasil
- Três modos de emissão: Manual, Ao emitir a fatura, Ao pagar a fatura
- Dashboard com estatísticas e listagem de notas
- Widget na tela de fatura do admin WHMCS
- Configuração de serviço por produto WHMCS (LC 116, NBS, tributação)
- Exportação de XMLs em ZIP por período com índice CSV
- Diagnóstico de conectividade com a API
- Debug configurável (ativa/desativa arquivos de log)
- Migration automática das tabelas na primeira carga
- Assinatura RSA-SHA256 com C14N Exclusive WithComments
