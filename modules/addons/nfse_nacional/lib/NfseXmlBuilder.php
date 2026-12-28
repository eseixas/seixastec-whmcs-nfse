<?php
if (!defined("WHMCS")) { die("This file cannot be accessed directly"); }

require_once __DIR__ . '/NfseStorage.php';
require_once __DIR__ . '/NfseDocumento.php';
require_once __DIR__ . '/NfseMunicipios.php';

/** Cadastro do cliente ou configuracao do addon impede a nota; a mensagem e para o usuario. */
class NfseClienteInvalidoException extends \Exception {}

/**
 * NfseXmlBuilder
 * Gera o XML da DPS no padrao NFSe Nacional SPED v1.02 (leiaute RTC: IBS/CBS, NT 009)
 *
 * Baseado no XML real do projeto (NFS31062002...xml) que foi aceito pela API.
 * Gera XML compacto (sem espacos/indentacao) para evitar problemas de parsing.
 *
 * Id da DPS: DPS + cMunEmissor(7) + tpInsc(1) + CNPJ(14) + serie(5) + nDPS(15) = 45 chars
 * tpInsc: 1=CPF, 2=CNPJ
 */
class NfseXmlBuilder
{
    private $config;
    private array $municipioPorCep = array();

    public function __construct($config)
    {
        $this->config = $config;
    }

    /**
     * Gera a DPS sem assinatura.
     * O elemento assinavel eh <infDPS Id="...">.
     * A assinatura eh inserida dentro de <DPS> apos </infDPS> pelo NfseSigner.
     *
     * Formato exato enviado para a API (apenas o <DPS>, sem o envelope <NFSe>):
     *   <?xml version="1.0" encoding="UTF-8"?>
     *   <DPS xmlns="..." versao="1.02"><infDPS Id="...">...</infDPS></DPS>
     */
    public function buildDps($invoice, $client, $nDps)
    {
        $erro = $this->validarCliente($client);
        if ($erro !== null) {
            throw new NfseClienteInvalidoException($erro);
        }
        $exterior  = !self::isClienteBrasileiro($client);
        if ($client['moeda'] !== 'BRL' && empty($invoice['cambio'])) {
            throw new NfseClienteInvalidoException('Fatura em ' . $client['moeda'] . ' sem conversao para reais. A nota nao foi emitida.');
        }

        $cnpj      = $this->cnpjPrestador();
        $im        = preg_replace('/\D/', '', $this->config['im']);
        $cLocEmi   = preg_replace('/\D/', '', $this->config['codigo_municipio_prestacao'] ?? '3106200');

        // A conversao de moeda fixa o momento: a cotacao e a do dia anterior a esta competencia.
        $dt        = $invoice['cambio']['emissao'] ?? self::momentoEmissao();
        $dhEmi     = $dt->format('Y-m-d\TH:i:sP');
        $dCompet   = $dt->format('Y-m-d');
        $serie     = trim($this->config['serie'] ?? '2') ?: '2';
        $seriePad  = str_pad($serie, 5, '0', STR_PAD_LEFT);
        $nDpsPad   = str_pad($nDps, 15, '0', STR_PAD_LEFT);
        $cLocEmiPad= str_pad($cLocEmi, 7, '0', STR_PAD_LEFT);

        // tpInsc: 1=CPF, 2=CNPJ
        $tpInsc = '2';
        $idDps  = 'DPS' . $cLocEmiPad . $tpInsc . str_pad($cnpj, 14, '0', STR_PAD_LEFT) . $seriePad . $nDpsPad;

        // Ambiente: producao=1, qualquer outro=2 (producao restrita / homologacao)
        $rawAmb = $this->config['ambiente'] ?? 'Producao Restrita (Testes)';
        $ambNorm = (strpos($rawAmb, '=') !== false) ? trim(explode('=', $rawAmb)[0]) : trim($rawAmb);
        $tpAmb = ($ambNorm === 'producao' || $ambNorm === 'Producao') ? '1' : '2';

        // Tributos
        $vServ      = number_format((float)$invoice['total'], 2, '.', '');
        $pTotTribSN = number_format((float)($this->config['perc_trib_sn'] ?? 6), 2, '.', '');
        // opSimpNac: 1 = Nao Optante, 2 = MEI, 3 = ME/EPP
        $rawOpSimp  = $this->dropdownVal($this->config['optante_simples'] ?? 'Optante (ME/EPP)');
        if ($rawOpSimp === '1' || $rawOpSimp === 'meepp' || $rawOpSimp === 'Optante (ME/EPP)') {
            // Legado: 1 era "Sim", assumimos ME/EPP (3)
            $opSimpNac = '3';
        } elseif ($rawOpSimp === '2' || $rawOpSimp === 'nao' || $rawOpSimp === 'Nao Optante') {
            // Legado: 2 era "Nao", mapeamos para Nao Optante (1)
            $opSimpNac = '1';
        } elseif ($rawOpSimp === 'mei' || $rawOpSimp === 'Optante (MEI)') {
            $opSimpNac = '2';
        } else {
            $opSimpNac = '3';
        }
        $rawReg = $this->dropdownVal($this->config['regime_tributario'] ?? 'Simples Nacional');
        if ($rawReg === '1' || $rawReg === 'Simples Nacional') {
            $regApTrib = '1';
        } elseif ($rawReg === '2' || $rawReg === 'Simples Nacional - Excesso') {
            $regApTrib = '2';
        } else {
            $regApTrib = '3';
        }

        // Codigos de servico: tblinvoiceitems.relid de Hosting e tblhosting.id, nao product_id.
        $productId = self::resolveProductIdFromInvoiceItems(
            $invoice['items'] ?? array(),
            [$this, 'lookupHostingProductId']
        );
        $prodCfg = null;
        if ($productId > 0) {
            try {
                $prodCfg = \WHMCS\Database\Capsule::table('mod_nfse_nacional_produtos')
                    ->where('product_id', $productId)->first();
            } catch (\Exception $ignored) {}
        }
        $cTribNac = !empty($prodCfg->codigo_tributacao_nacional)
            ? $prodCfg->codigo_tributacao_nacional
            : ($this->config['codigo_tributacao_nacional'] ?? '010302');
        $cTribMun = !empty($prodCfg->codigo_tributacao_municipio)
            ? $prodCfg->codigo_tributacao_municipio
            : ($this->config['codigo_tributacao_municipio'] ?? '002');
        $cNbs = !empty($prodCfg->codigo_nbs)
            ? $prodCfg->codigo_nbs
            : ($this->config['codigo_nbs'] ?? '115061000');
        $xDescServ  = $this->buildDiscriminacao($invoice);
        
        $rawRet = $this->dropdownVal($this->config['tp_ret_issqn'] ?? 'Nao retido');
        if ($rawRet === '1' || $rawRet === 'Nao retido') {
            $tpRetISSQN = '1';
        } elseif ($rawRet === '2' || $rawRet === 'Retido pelo tomador') {
            $tpRetISSQN = '2';
        } else {
            $tpRetISSQN = '3';
        }

        // 1 = Operacao tributavel; 3 = Exportacao, sem retencao (E0580) e com o pais do resultado (E0590).
        $tribISSQN  = $exterior ? $this->opcaoExterior('exp_trib_issqn') : '1';
        $paisResult = '';
        if ($tribISSQN === '3') {
            $tpRetISSQN = '1';
            $paisResult = '<cPaisResult>' . self::paisIso($client) . '</cPaisResult>';
        }

        // Tomador
        $tomadorXml = $this->buildTomador($client);

        // Monta XML compacto (sem newlines desnecessarios - igual ao XML real do projeto)
        $x = '<?xml version="1.0" encoding="UTF-8"?>';
        $x .= '<DPS xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.02">';
        $x .= '<infDPS Id="' . $idDps . '">';
        $x .= '<tpAmb>' . $tpAmb . '</tpAmb>';
        $x .= '<dhEmi>' . $dhEmi . '</dhEmi>';
        $x .= '<verAplic>1.00</verAplic>';
        $x .= '<serie>' . $serie . '</serie>';
        $x .= '<nDPS>' . $nDps . '</nDPS>';
        $x .= '<dCompet>' . $dCompet . '</dCompet>';
        $x .= '<tpEmit>1</tpEmit>';
        $x .= '<finNFSe>0</finNFSe>'; // 0 = NFS-e regular
        $x .= '<cLocEmi>' . $cLocEmi . '</cLocEmi>';

        // Prestador
        $x .= '<prest>';
        $x .= '<CNPJ>' . $cnpj . '</CNPJ>';
        $x .= '<IM>' . $im . '</IM>';
        $x .= '<regTrib>';
        $x .= '<opSimpNac>' . $opSimpNac . '</opSimpNac>';
        if ($opSimpNac !== '1') {
            $x .= '<regApTribSN>' . $regApTrib . '</regApTribSN>';
        }
        $x .= '<regEspTrib>0</regEspTrib>';
        $x .= '</regTrib>';
        $x .= '</prest>';

        // Tomador
        $x .= $tomadorXml;
        $x .= '<indDest>0</indDest>'; // destinatario = o proprio tomador

        // Servico
        $x .= '<serv>';
        $x .= '<locPrest>';
        $x .= '<cLocPrestacao>' . $cLocEmi . '</cLocPrestacao>';
        $x .= '</locPrest>';
        $x .= '<cServ>';
        $x .= '<cTribNac>' . htmlspecialchars($cTribNac, ENT_QUOTES, 'UTF-8') . '</cTribNac>';
        $x .= '<cTribMun>' . htmlspecialchars($cTribMun, ENT_QUOTES, 'UTF-8') . '</cTribMun>';
        $x .= '<cNBS>' . htmlspecialchars($cNbs, ENT_QUOTES, 'UTF-8') . '</cNBS>';
        $x .= '<xDescServ>' . htmlspecialchars($xDescServ, ENT_QUOTES, 'UTF-8') . '</xDescServ>';
        $x .= '</cServ>';
        if ($exterior) {
            $x .= $this->buildComExtXml($invoice);
        }
        $x .= '</serv>';

        // Valores
        $x .= '<valores>';
        $x .= '<vServPrest>';
        $x .= '<vServ>' . $vServ . '</vServ>';
        $x .= '</vServPrest>';
        $x .= '<trib>';
        $x .= '<tribMun>';
        $x .= '<tribISSQN>' . $tribISSQN . '</tribISSQN>' . $paisResult;
        $x .= '<tpRetISSQN>' . $tpRetISSQN . '</tpRetISSQN>';
        $x .= '</tribMun>';
        $x .= $this->buildTotTribXml($opSimpNac, $pTotTribSN);
        $x .= '</trib>';
        $x .= '</valores>';

        // IBSCBS: obrigatorio para nao optante desde 2026 e para optante do SN a partir de 01/01/2027.
        if ($opSimpNac === '1' || $dCompet >= '2027-01-01') {
            $x .= $this->buildIbsCbsXml($exterior);
        }

        $x .= '</infDPS>';
        $x .= '</DPS>';

        return $x;
    }

    /**
     * Pedido de registro do evento de cancelamento (pedRegEvento 1.02).
     * POST /nfse/{chave}/eventos
     *
     * @param string $nNFSe       Numero da NFS-e (usado so se nao houver chave)
     * @param string $chaveAcesso Chave de acesso, com ou sem prefixo "NFS"
     * @param string $nDFSe       Nao usado no leiaute 1.02; mantido pela assinatura publica
     */
    public function buildCancelamento($nNFSe, $chaveAcesso = '', $nDFSe = '')
    {
        $cnpj    = $this->cnpjPrestador();
        $rawAmb = $this->config['ambiente'] ?? 'Producao Restrita (Testes)';
        $ambNorm2 = (strpos($rawAmb, '=') !== false) ? trim(explode('=', $rawAmb)[0]) : trim($rawAmb);
        $tpAmb   = ($ambNorm2 === 'producao' || $ambNorm2 === 'Producao') ? '1' : '2';
        $dhEvento = date('Y-m-d\TH:i:sP', time() - 30);

        // Chave SEM prefixo NFS: 50 posicoes; no leiaute 1.02 pode ter letras
        $chaveRaw = $chaveAcesso ?: $nNFSe;
        $chave    = preg_match('/^NFS(.{50})$/i', $chaveRaw, $mx) ? $mx[1] : $chaveRaw;
        if (!preg_match('/^[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]\z/', $chave)) {
            throw new \Exception('Chave de acesso invalida para cancelamento: ' . $chaveRaw);
        }

        // Pedido de registro de evento (leiaute 1.02, pedRegEvento_v1.02.xsd)
        // Id = "PRE" + chave(50) + tipo do evento(6); 101101 = cancelamento
        $x = '<?xml version="1.0" encoding="UTF-8"?>';
        $x .= '<pedRegEvento xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.02">';
        $x .= '<infPedReg Id="PRE' . $chave . '101101">';
        $x .= '<tpAmb>' . $tpAmb . '</tpAmb>';
        $x .= '<verAplic>1.00</verAplic>';
        $x .= '<dhEvento>' . $dhEvento . '</dhEvento>';
        $x .= '<CNPJAutor>' . $cnpj . '</CNPJAutor>';
        $x .= '<chNFSe>' . $chave . '</chNFSe>';
        $x .= '<e101101>';
        $x .= '<xDesc>Cancelamento de NFS-e</xDesc>';
        $x .= '<cMotivo>9</cMotivo>'; // 9 = Outros
        $x .= '<xMotivo>Cancelamento solicitado pelo prestador do servico</xMotivo>';
        $x .= '</e101101>';
        $x .= '</infPedReg>';
        $x .= '</pedRegEvento>';

        return $x;
    }

    // --- Helpers -------------------------------------------------------------

    /** CNPJ do addon com o DV conferido (E0080). */
    private function cnpjPrestador(): string
    {
        $cnpj = NfseDocumento::normalizar((string)($this->config['cnpj'] ?? ''));
        if (!NfseDocumento::cnpjValido($cnpj)) {
            throw new NfseClienteInvalidoException('CNPJ do Prestador ausente ou invalido na configuracao do addon. Confira os digitos verificadores.');
        }
        return $cnpj;
    }

    /**
     * Item Hosting: relid = tblhosting.id; product_id = tblhosting.packageid.
     *
     * @param callable|null $hostingProductId function(int $hostingId): int
     */
    public static function resolveProductIdFromInvoiceItems(array $items, $hostingProductId = null): int
    {
        foreach ($items as $item) {
            $type  = (string)($item['type'] ?? '');
            $relid = (int)($item['relid'] ?? 0);
            if ($relid <= 0 || strcasecmp($type, 'Hosting') !== 0) {
                continue;
            }
            if (!is_callable($hostingProductId)) {
                continue;
            }
            $productId = (int)$hostingProductId($relid);
            if ($productId > 0) {
                return $productId;
            }
        }
        return 0;
    }

    private function lookupHostingProductId(int $hostingId): int
    {
        try {
            $row = \WHMCS\Database\Capsule::table('tblhosting')->where('id', $hostingId)->first();
            return $row ? (int)$row->packageid : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Grupo IBSCBS da DPS (CST, cClassTrib e cIndOp vindos da configuracao).
     * Padrao 000/000001/100301 = tributacao integral, local do adquirente (Anexo VIII; vale para itens 01.01-01.04, 01.06, 01.08, 08.02 online).
     * Cliente no exterior usa os campos exp_*. Padrao 410/410004 = exportacao de servicos, imune (LC 214/2025, arts. 8 e 80).
     */
    public function buildIbsCbsXml(bool $exterior = false): string
    {
        // Padrao so para campo vazio: '0' e invalido e deve ser recusado, nao trocado.
        $cfg = function ($key, $padrao) use ($exterior) {
            if ($exterior) { // nunca salvo = regra de exportacao; apagado no painel = recusa
                return trim((string)($this->config['exp_' . $key] ?? self::EXP_IBSCBS[$key]));
            }
            $v = trim((string)($this->config[$key] ?? ''));
            return $v === '' ? $padrao : $v;
        };
        $cst        = $cfg('ibscbs_cst', '000');
        $cClassTrib = $cfg('ibscbs_cclasstrib', '000001');
        $cIndOp     = $cfg('ibscbs_cindop', '100301');
        // shortcut: lista fixa de CST sem tributacao (ind_gIBSCBS = 0); consultar a calculadora se usar outros CST.
        $tributado  = !in_array($cst, array('400', '410', '820'), true);
        $semIndOp   = $exterior && !$tributado && $cIndOp === '';
        if (!preg_match('/^\d{3}$/', $cst) || !preg_match('/^\d{6}$/', $cClassTrib) || (!$semIndOp && !preg_match('/^\d{6}$/', $cIndOp))) {
            throw new NfseClienteInvalidoException('Configuracao IBS/CBS ' . ($exterior ? 'para cliente no exterior ausente ou ' : '') . 'invalida: CST deve ter 3 digitos, cClassTrib e cIndOp 6 digitos.');
        }
        if (strpos($cClassTrib, $cst) !== 0) {
            throw new NfseClienteInvalidoException('Configuracao IBS/CBS invalida: cClassTrib ' . $cClassTrib . ' deve comecar pelo CST ' . $cst . '.');
        }
        // E0239/E0243: com incidencia no domicilio do adquirente (Anexo VIII), ele precisa de CPF/CNPJ e endereco no Brasil.
        if ($exterior && $tributado && in_array($cIndOp, array('100101', '100301', '100501'), true)) {
            throw new NfseClienteInvalidoException('Cliente no exterior: "Exterior - IBS/CBS cIndOp" ' . $cIndOp . ' indica tributacao no domicilio do cliente, '
                . 'que exige CPF/CNPJ e endereco no Brasil. Revise o CST, o cClassTrib e o cIndOp com a contabilidade.');
        }

        $x = '<IBSCBS>';
        if ($tributado) {
            $x .= '<cIndOp>' . $cIndOp . '</cIndOp>';
        }
        $x .= '<valores><trib>';
        $x .= '<CST>' . $cst . '</CST>';
        $x .= '<cClassTrib>' . $cClassTrib . '</cClassTrib>';
        if ($tributado) {
            $x .= '<gIBSCBS/>';
        }
        $x .= '</trib></valores>';
        $x .= '</IBSCBS>';
        return $x;
    }

    /**
     * totTrib e XOR: pTotTribSN (SN) ou pTotTrib (nao optante). Nunca pTotTribSN fora do SN.
     */
    public function buildTotTribXml(string $opSimpNac, string $pTotTribSN): string
    {
        $x = '<totTrib>';
        if ($opSimpNac === '1') {
            $pMun = number_format((float)($this->config['aliquota_iss'] ?? 0), 2, '.', '');
            $x .= '<pTotTrib>';
            $x .= '<pTotTribFed>0.00</pTotTribFed>';
            $x .= '<pTotTribEst>0.00</pTotTribEst>';
            $x .= '<pTotTribMun>' . $pMun . '</pTotTribMun>';
            $x .= '</pTotTrib>';
        } else {
            $x .= '<pTotTribSN>' . $pTotTribSN . '</pTotTribSN>';
        }
        $x .= '</totTrib>';
        return $x;
    }

    public function buildDiscriminacao($invoice)
    {
        $items = array();
        foreach (($invoice['items'] ?? array()) as $item) {
            $desc = trim((string)($item['description'] ?? ''));
            if ($desc !== '') {
                $items[] = $desc;
            }
        }
        $texto = $items ? implode(' | ', $items) : trim((string)($this->config['discriminacao_padrao'] ?? ''));
        $texto = $texto !== '' ? $texto : 'Servicos de tecnologia';
        $sufixo = '';
        if (!empty($invoice['cambio'])) {
            $c = $invoice['cambio'];
            $sufixo = ' | Valor original: US$ ' . number_format($c['valor'], 2, ',', '.') . '. Convertido pela PTAX de venda de '
                . date('d/m/Y', strtotime($c['data'])) . ': R$ ' . number_format($c['taxa'], 4, ',', '.') . '.';
        }
        return mb_substr($texto, 0, 2000 - mb_strlen($sufixo, 'UTF-8'), 'UTF-8') . $sufixo;
    }

    /**
     * Confere tudo que depende do cadastro do cliente e das opcoes de exterior. Chamado por buildDps.
     * Retorna mensagem de erro ou null se OK.
     */
    public function validarCliente(array $client): ?string
    {
        $erro = self::validarDocumentoTomador($client);
        if ($erro !== null) {
            return $erro;
        }
        $nome = self::nomeCliente($client);

        // Ausente ou vazia: nao foi possivel identificar a moeda. Nunca presume real.
        $moeda = $client['moeda'] ?? '';
        if (!isset(self::MOEDAS[$moeda])) {
            return 'A moeda do cliente ' . $nome . ' e ' . ($moeda ?: 'desconhecida') . '. O addon emite para faturas em '
                . 'real (BRL) ou dolar (USD). A nota nao foi emitida.';
        }

        if (self::isClienteBrasileiro($client)) {
            if ($this->codigoMunicipio($client) === null) {
                return 'Municipio do cliente ' . $nome . ' nao identificado (CEP "' . ($client['postcode'] ?? '')
                    . '", cidade "' . ($client['city'] ?? '') . '", UF "' . ($client['state'] ?? '')
                    . '"). Corrija o endereco no cadastro. Se estiver correto, tente de novo: a consulta do CEP pode estar fora do ar.';
            }
            return null;
        }

        $faltam = array();
        if (!preg_match('/^[A-Z]{2}$/', self::paisIso($client))) {
            $faltam[] = 'pais (2 letras)';
        }
        foreach (array('address1' => 'endereco', 'city' => 'cidade', 'state' => 'estado ou provincia') as $campo => $rotulo) {
            if (trim((string)($client[$campo] ?? '')) === '') {
                $faltam[] = $rotulo;
            }
        }
        if (self::cepExterior($client) === '') {
            $faltam[] = 'codigo postal';
        }
        if ($faltam) {
            return 'Complete o cadastro do cliente no exterior ' . $nome . ': ' . implode(', ', $faltam) . '.';
        }

        $temNif = self::resolveTomadorDocumentoFromClient($client)['tipo'] === 'nif';
        foreach (self::OPCOES_EXTERIOR as $chave => $opcao) {
            if (($chave === 'exp_sem_nif' && $temNif) || $this->opcaoExterior($chave) !== '') {
                continue;
            }
            return 'Cliente no exterior: configure "' . $opcao[0] . '" no addon, conforme a contabilidade.'
                . ($chave === 'exp_sem_nif' ? ' Ou informe o numero fiscal (NIF) do cliente ' . $nome . '.' : '');
        }
        return $this->validarExportacao($client, $nome);
    }

    /**
     * Pais estrangeiro nao prova exportacao: o resultado do servico precisa ocorrer fora do Brasil
     * (LC 116/2003, art. 2, paragrafo unico; LC 214/2025, art. 80). A equipe confirma cliente a cliente.
     */
    private function validarExportacao(array $client, string $nome): ?string
    {
        $cClassTrib = trim((string)($this->config['exp_ibscbs_cclasstrib'] ?? self::EXP_IBSCBS['ibscbs_cclasstrib']));
        if (!$this->exportacaoDeServico($client) && $cClassTrib !== self::EXP_IBSCBS['ibscbs_cclasstrib']) {
            return null;
        }
        if ($this->opcaoExterior('exp_md_prestacao') === '2') {
            return 'Cliente no exterior: o modo de prestacao "2 - Consumo no Brasil" nao combina com exportacao '
                . '(ISSQN 3 ou cClassTrib 410004). Corrija as opcoes Exterior no addon.';
        }
        $lista = trim((string)($this->config['exp_clientes_resultado'] ?? ''));
        if ($lista !== '' && !preg_match('/^[1-9]\d*(\s*,\s*[1-9]\d*)*$/D', $lista)) {
            return 'O campo "Exterior - Clientes com resultado fora do Brasil" deve ter so os IDs dos clientes, separados por virgula.';
        }
        $id = (string)($client['id'] ?? '');
        if ($id === '' || !in_array($id, preg_split('/\s*,\s*/', $lista), true)) {
            return 'Exportacao nao confirmada para o cliente ' . $nome . ' (ID ' . ($id ?: 'desconhecido') . '). Se ele usa o servico '
                . 'fora do Brasil, inclua o ID em "Exterior - Clientes com resultado fora do Brasil". Se o resultado ocorre no Brasil, '
                . 'ha ISS: consulte a contabilidade antes de emitir.';
        }
        return null;
    }

    /**
     * Valida documento do tomador antes da emissao.
     * Retorna mensagem de erro ou null se OK.
     */
    public static function validarDocumentoTomador(array $client)
    {
        $docInfo = self::resolveTomadorDocumentoFromClient($client);
        if ($docInfo['tipo'] !== 'invalido') {
            return null;
        }

        if (self::isClienteBrasileiro($client)) {
            return 'CPF/CNPJ do tomador nao informado ou invalido para o cliente '
                . self::nomeCliente($client)
                . '. Cadastre o campo personalizado CPF/CNPJ no perfil do cliente no WHMCS.';
        }

        return null;
    }

    /**
     * Resolve identificacao do tomador conforme schema NFSe Nacional.
     * NIF e cNaoNIF sao mutuamente exclusivos; cNaoNIF aceita apenas 0, 1 ou 2.
     *
     * @return array{tipo:string,valor:string}
     */
    private static function resolveTomadorDocumentoFromClient(array $client)
    {
        $raw = trim($client['tax_id'] ?? '');

        // Pais primeiro: VAT estrangeiro com 11/14 digitos nao e CPF/CNPJ.
        if (!self::isClienteBrasileiro($client)) {
            $nif = preg_replace('/[^a-zA-Z0-9]/', '', $raw);
            if ($nif !== '') {
                return array('tipo' => 'nif', 'valor' => substr($nif, 0, 40));
            }
            return array('tipo' => 'cnaonif', 'valor' => ''); // o motivo vem de exp_sem_nif
        }

        return NfseDocumento::identificar($raw);
    }

    private static function nomeCliente(array $client): string
    {
        $nome = trim(($client['companyname'] ?? '') ?: trim(($client['firstname'] ?? '') . ' ' . ($client['lastname'] ?? '')));
        return $nome !== '' ? $nome : ('#' . ($client['id'] ?? '?'));
    }

    // --- Cliente no exterior -------------------------------------------------

    /** Codigo da moeda na tabela do Banco Central (tpMoeda). */
    private const MOEDAS = array('BRL' => '790', 'USD' => '220');

    private const EXP_IBSCBS = array('ibscbs_cst' => '410', 'ibscbs_cclasstrib' => '410004', 'ibscbs_cindop' => '');

    /** Vale quando a opcao nunca foi salva no painel. exp_sem_nif depende de cada cliente e nao tem padrao. */
    private const PADRAO_EXTERIOR = array('exp_trib_issqn' => '3', 'exp_md_prestacao' => '1', 'exp_mdic' => '0');

    /** [nome do campo no addon, codigo => texto da opcao no painel]. */
    private const OPCOES_EXTERIOR = array(
        'exp_trib_issqn'   => array('Exterior - Tributacao do ISSQN', array('1' => 'Operacao tributavel', '3' => 'Exportacao de servico')),
        'exp_md_prestacao' => array('Exterior - Modo de Prestacao', array('1' => 'Transfronteirico', '2' => 'Consumo no Brasil',
            '3' => 'Movimento temporario de pessoas fisicas', '4' => 'Consumo no exterior')),
        'exp_mdic'         => array('Exterior - Compartilhar com o MDIC', array('0' => 'Nao enviar', '1' => 'Enviar')),
        'exp_sem_nif'      => array('Exterior - Cliente sem NIF', array('1' => 'Dispensado do NIF', '2' => 'Nao exigencia do NIF')), // 0 e recusado (E0226)
    );

    private function opcaoExterior(string $chave): string
    {
        $valor = trim((string)($this->config[$chave] ?? self::PADRAO_EXTERIOR[$chave] ?? ''));
        foreach (self::OPCOES_EXTERIOR[$chave][1] as $codigo => $texto) {
            if ($valor === (string)$codigo || $valor === $codigo . ' - ' . $texto) {
                return (string)$codigo;
            }
        }
        return '';
    }

    /** Nota de exportacao (tribISSQN = 3): nao ha ISS devido. */
    public function exportacaoDeServico(array $client): bool
    {
        return !self::isClienteBrasileiro($client) && $this->opcaoExterior('exp_trib_issqn') === '3';
    }

    /** Obrigatorio para tomador no exterior (E0330). */
    private function buildComExtXml(array $invoice): string
    {
        $cambio = $invoice['cambio'] ?? null;
        return '<comExt>'
            . '<mdPrestacao>' . $this->opcaoExterior('exp_md_prestacao') . '</mdPrestacao>'
            . '<vincPrest>0</vincPrest>'       // sem vinculo societario com o cliente
            . '<tpMoeda>' . self::MOEDAS[$cambio ? 'USD' : 'BRL'] . '</tpMoeda>'
            . '<vFatura>' . number_format((float)($cambio['valor'] ?? $invoice['total']), 2, '.', '') . '</vFatura>' // na moeda de tpMoeda
            . '<mecAFComexP>01</mecAFComexP>'  // nenhum mecanismo de fomento
            . '<mecAFComexT>01</mecAFComexT>'
            . '<movTempBens>1</movTempBens>'   // sem movimentacao temporaria de bens
            . '<mdic>' . $this->opcaoExterior('exp_mdic') . '</mdic>'
            . '</comExt>';
    }

    /**
     * Momento informado na DPS, em Brasilia. Subtrai 10 min para evitar E0008 (relogio adiantado).
     * A SEFIN parece ignorar o offset +00:00 e comparar o texto, entao o fuso e sempre -03:00.
     * A margem nunca volta para o dia anterior, que mudaria a competencia e a cotacao do dolar.
     */
    public static function momentoEmissao(?int $agora = null): \DateTimeImmutable
    {
        $real     = (new \DateTimeImmutable('@' . ($agora ?? time())))->setTimezone(new \DateTimeZone('America/Sao_Paulo'));
        $informado = $real->modify('-600 seconds');
        return $informado->format('Y-m-d') === $real->format('Y-m-d') ? $informado : $real->setTime(0, 0);
    }

    private static function paisIso(array $client): string
    {
        return strtoupper(trim((string)($client['country'] ?? '')));
    }

    private static function cepExterior(array $client): string
    {
        return trim(substr(preg_replace('/[^A-Za-z0-9\- ]/', '', trim((string)($client['postcode'] ?? ''))), 0, 11));
    }

    public static function isClienteBrasileiro(array $client)
    {
        $country = strtolower(trim($client['country'] ?? ''));
        if ($country === '' || $country === 'br' || $country === 'brazil' || $country === 'brasil') {
            return true;
        }
        return false;
    }

    private function buildTomador($client)
    {
        $nome = mb_substr(
            trim($client['companyname'] ?: ($client['firstname'] . ' ' . $client['lastname'])),
            0, 150, 'UTF-8'
        );
        $email  = trim($client['email'] ?? '');
        $lgr    = mb_substr(trim($client['address1'] ?? ''), 0, 125, 'UTF-8');
        $nro    = 'S/N';
        $cpl    = mb_substr(trim($client['address2'] ?? ''), 0, 60, 'UTF-8');
        $bairro = mb_substr(trim((string)($client['address2'] ?? '')), 0, 60, 'UTF-8');
        if ($bairro === '') {
            $bairro = mb_substr(trim((string)($client['city'] ?? '')), 0, 60, 'UTF-8');
        }

        if (preg_match('/^(.*?)[,\s]+(\d+\S*)\s*$/', $lgr, $m)) {
            $lgr = trim($m[1]);
            $nro = trim($m[2]);
        }

        $x = '<toma>';

        $docInfo = self::resolveTomadorDocumentoFromClient($client);
        switch ($docInfo['tipo']) {
            case 'cnpj':
                $x .= '<CNPJ>' . $docInfo['valor'] . '</CNPJ>';
                break;
            case 'cpf':
                $x .= '<CPF>' . $docInfo['valor'] . '</CPF>';
                break;
            case 'nif':
                $x .= '<NIF>' . htmlspecialchars($docInfo['valor'], ENT_QUOTES, 'UTF-8') . '</NIF>';
                break;
            case 'cnaonif':
                $x .= '<cNaoNIF>' . $this->opcaoExterior('exp_sem_nif') . '</cNaoNIF>';
                break;
        }

        $x .= '<xNome>' . htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') . '</xNome>';
        $x .= '<end>';
        if (self::isClienteBrasileiro($client)) {
            $cep = str_pad(preg_replace('/\D/', '', $client['postcode'] ?? ''), 8, '0', STR_PAD_LEFT);
            $x .= '<endNac>';
            $x .= '<cMun>' . $this->codigoMunicipio($client) . '</cMun>';
            $x .= '<CEP>' . $cep . '</CEP>';
            $x .= '</endNac>';
        } else {
            $x .= $this->buildEndExtXml($client);
        }
        if (!empty($lgr)) {
            $x .= '<xLgr>' . htmlspecialchars($lgr, ENT_QUOTES, 'UTF-8') . '</xLgr>';
            $x .= '<nro>' . htmlspecialchars($nro, ENT_QUOTES, 'UTF-8') . '</nro>';
        }
        if (!empty($cpl) && self::isClienteBrasileiro($client)) {
            $x .= '<xCpl>' . htmlspecialchars($cpl, ENT_QUOTES, 'UTF-8') . '</xCpl>';
        }
        if (!empty($bairro)) { // xBairro e obrigatorio no XSD tambem para endExt
            $x .= '<xBairro>' . htmlspecialchars($bairro, ENT_QUOTES, 'UTF-8') . '</xBairro>';
        }
        $x .= '</end>';

        if (!empty($email)) {
            $x .= '<email>' . htmlspecialchars(substr($email, 0, 80), ENT_QUOTES, 'UTF-8') . '</email>';
        }

        $x .= '</toma>';

        return $x;
    }

    /** Codigo IBGE pelo CEP ou, sem ele, por cidade/UF. Null se nao identificar: nunca usa o do prestador. */
    private function codigoMunicipio(array $client): ?string
    {
        $cep = str_pad(preg_replace('/\D/', '', $client['postcode'] ?? ''), 8, '0', STR_PAD_LEFT);
        if (!array_key_exists($cep, $this->municipioPorCep)) {
            $this->municipioPorCep[$cep] = $this->getCodMunIBGEByCep($cep);
        }
        return $this->municipioPorCep[$cep]
            ?: NfseMunicipios::codigo((string)($client['city'] ?? ''), (string)($client['state'] ?? ''));
    }

    private function dropdownVal($v)
    {
        if (strpos($v, '=') !== false) {
            return trim(explode('=', $v)[0]);
        }
        return trim($v);
    }

    /**
     * Retorna codigo IBGE do municipio consultando o CEP via ViaCEP.
     * Null se o CEP nao existir ou a consulta falhar.
     */
    private function getCodMunIBGEByCep($cep)
    {
        // CEP deve ter 8 digitos
        $cepClean = preg_replace('/\D/', '', $cep);
        if (strlen($cepClean) !== 8 || $cepClean === '00000000') {
            return null;
        }

        $cache = $this->readCepCache();
        $cached = $cache[$cepClean] ?? null;
        if (is_array($cached) && !empty($cached['expires_at']) && $cached['expires_at'] > time()) {
            // Ate a 1.8.3, falha de rede ficava gravada como CEP sem municipio: so vale com 'inexistente'.
            if (!empty($cached['ibge']) || !empty($cached['inexistente'])) {
                return $cached['ibge'] ?: null;
            }
        }

        // Tenta consultar ViaCEP (timeout curto para nao travar emissao)
        $url = 'https://viacep.com.br/ws/' . $cepClean . '/json/';
        $ctx = stream_context_create(array('http' => array('timeout' => 3)));
        $json = @file_get_contents($url, false, $ctx);
        if ($json !== false) {
            $data = json_decode($json, true);
            if (!empty($data['ibge'])) {
                $cache[$cepClean] = array(
                    'ibge'       => preg_replace('/\D/', '', $data['ibge']),
                    'expires_at' => time() + 2592000,
                );
                $this->writeCepCache($cache);
                return $cache[$cepClean]['ibge'];
            }
            if (!empty($data['erro'])) {
                $cache[$cepClean] = array('ibge' => null, 'inexistente' => true, 'expires_at' => time() + 86400);
                $this->writeCepCache($cache);
            }
        }
        return null;
    }

    private function readCepCache()
    {
        $path = $this->cepCachePath();
        if (!is_file($path)) {
            return array();
        }
        $data = json_decode((string)@file_get_contents($path), true);
        return is_array($data) ? $data : array();
    }

    private function writeCepCache(array $cache): void
    {
        $path = $this->cepCachePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @file_put_contents($path, json_encode($cache));
    }

    /** Os quatro campos sao obrigatorios no XSD e ja foram conferidos em validarCliente(). */
    private function buildEndExtXml(array $client): string
    {
        $xCidade = mb_substr(trim((string)$client['city']), 0, 60, 'UTF-8');
        $xEst    = mb_substr(trim((string)$client['state']), 0, 60, 'UTF-8');
        return '<endExt>'
            . '<cPais>' . self::paisIso($client) . '</cPais>'
            . '<cEndPost>' . self::cepExterior($client) . '</cEndPost>'
            . '<xCidade>' . htmlspecialchars($xCidade, ENT_QUOTES, 'UTF-8') . '</xCidade>'
            . '<xEstProvReg>' . htmlspecialchars($xEst, ENT_QUOTES, 'UTF-8') . '</xEstProvReg>'
            . '</endExt>';
    }

    private function cepCachePath(): string
    {
        return NfseStorage::cacheDir((array)$this->config) . DIRECTORY_SEPARATOR . 'viacep_ibge.json';
    }
}
