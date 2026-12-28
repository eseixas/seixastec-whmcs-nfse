<?php
if (!defined("WHMCS")) { die("This file cannot be accessed directly"); }

/**
 * NfseApiClient
 * Cliente REST para a API NFSe Nacional (SefinNacional)
 *
 * Endpoint emissao: POST /nfse
 * Autenticacao: mTLS com certificado A1 ICP-Brasil
 * Body: XML da DPS assinado, comprimido com gzip (binario puro)
 * Content-Type: application/octet-stream
 *
 * Ambientes:
 *   Producao Restrita: https://sefin.producaorestrita.nfse.gov.br/SefinNacional/
 *   Producao:          https://sefin.nfse.gov.br/v2/ (leiaute 1.02; /SefinNacional/ so aceita 1.01)
 */
class NfseApiClient
{
    const URL_PRODUCAO          = 'https://sefin.nfse.gov.br/v2/';
    const URL_PRODUCAO_RESTRITA = 'https://sefin.producaorestrita.nfse.gov.br/SefinNacional/';

    private $baseUrl;
    private $certPath;
    private $certPassword;
    private $ambiente;

    public function __construct(
        $ambiente,
        $certPath,
        $certPassword
    ) {
        // Normaliza o valor do ambiente: WHMCS dropdown pode retornar "key=label"
        // Ex: "producao_restrita=Producao Restrita (Testes)" -> "producao_restrita"
        $ambienteNorm = (strpos($ambiente, '=') !== false)
            ? trim(explode('=', $ambiente)[0])
            : trim($ambiente);

        $this->ambiente      = $ambienteNorm;
        $this->certPath      = $certPath;
        $this->certPassword  = $certPassword;

        // URL base: se producao usa nfse.gov.br, senao producaorestrita.nfse.gov.br
        $this->baseUrl       = ($ambienteNorm === 'producao' || $ambienteNorm === 'Producao')
            ? self::URL_PRODUCAO
            : self::URL_PRODUCAO_RESTRITA;
    }

    /**
     * Emite NFS-e enviando a DPS assinada
     * POST /nfse
     * Body: XML gzipado como binario puro
     * Content-Type: application/octet-stream
     */
    public function emitir($xmlDpsAssinado, $cnpjPrestador)
    {
        // POST /nfse
        // Formato CONFIRMADO pelo forum ACBr e projetos open source funcionando:
        //   Content-Type: application/json
        //   Body: {"dpsXmlGZipB64": "H4sI..."}
        //
        // O campo se chama exatamente "dpsXmlGZipB64"
        // Referencia (exemplo real funcionando):
        //   projetoacbr.com.br: '{"dpsXmlGZipB64":"H4sIAAAAAAAAA71Wx..."}'
        //
        // ERRADO: json_encode($base64) => "H4sI..."  (string, nao objeto)
        // ERRADO: Content-Encoding: gzip com binario puro
        $endpoint = $this->baseUrl . 'nfse';
        $bodyGzip  = gzencode($xmlDpsAssinado, 9);
        $bodyB64   = base64_encode($bodyGzip);
        $bodyJson  = json_encode(array('dpsXmlGZipB64' => $bodyB64));

        $result = $this->post($endpoint, $bodyJson, 'application/json', false);
        // Sucesso so com a NFS-e autorizada em maos (proxy/HTML/corpo vazio com 2xx nao contam)
        if ($result['success'] && empty($result['nfse_xml'])) {
            $result['success'] = false;
            $result['error']   = 'Resposta da SEFIN sem NFS-e autorizada (HTTP ' . $result['http_code'] . ')';
        }
        // A NFS-e autorizada tem de conter a DPS enviada
        $idEnviado = preg_match('/<infDPS\s[^>]*Id="([^"]+)"/', $xmlDpsAssinado, $mId) ? $mId[1] : '';
        if ($result['success'] && self::idDpsDaNota($result['nfse_xml']) !== $idEnviado) {
            $result = array(
                'success'   => false,
                'http_code' => $result['http_code'],
                'raw'       => $result['raw'],
                'error'     => 'NFS-e devolvida pela SEFIN nao corresponde a DPS enviada (' . $idEnviado . ')',
            );
        }
        return $result;
    }

    private static function eventoCancelado($xml, $chave)
    {
        if (!preg_match('/^[0-9A-Z]{50}\z/', $chave)) return false;
        $xp = self::xpath($xml);
        $ped = '/*[local-name()="evento"]/*[local-name()="infEvento"]'
             . '/*[local-name()="pedRegEvento"]/*[local-name()="infPedReg"]';
        return $xp !== null
            && $xp->evaluate('count(//*[local-name()="infPedReg"])') == 1
            && $xp->evaluate('count(' . $ped . '/*[local-name()="chNFSe"])') == 1
            && $xp->evaluate('count(' . $ped . '[normalize-space(*[local-name()="chNFSe"])="'
                . $chave . '"][*[local-name()="e101101"]])') == 1;
    }

    /**
     * Sem evento, a SEFIN responde 404 em JSON so com data, ambiente e versao (visto em Producao Restrita
     * em 28/12/2026). Campo a mais ou a menos, valor invalido ou outro ambiente nao comprovam a ausencia.
     */
    private function respostaSemEvento($json): bool
    {
        if (!is_array($json) || count($json) !== 3
            || !isset($json['dataHoraProcessamento'], $json['tipoAmbiente'], $json['versaoAplicativo'])) {
            return false;
        }
        $ambiente = $json['tipoAmbiente'];
        $data     = $json['dataHoraProcessamento'];
        $versao   = $json['versaoAplicativo'];
        if (!is_string($versao) || trim($versao) === '') {
            return false;
        }
        if ((!is_int($ambiente) && !is_string($ambiente))
            || (string)$ambiente !== ($this->baseUrl === self::URL_PRODUCAO ? '1' : '2')) {
            return false;
        }
        if (!is_string($data) || !preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(\.\d+)?(Z|[+-](0\d|1[0-3]):[0-5]\d|[+-]14:00)?\z/', $data, $m)) {
            return false;
        }
        $lida = \DateTime::createFromFormat('!Y-m-d\TH:i:s', $m[1]);
        return $lida !== false && $lida->format('Y-m-d\TH:i:s') === $m[1];
    }

    // true = confirmado, false = ausente, null = resultado inconclusivo.
    public function consultarCancelamento($chave)
    {
        if (!preg_match('/^[0-9A-Z]{50}\z/', $chave)) return null;
        $r = $this->get($this->baseUrl . 'nfse/' . $chave . '/eventos/101101/1');
        $json = self::jsonBody($r['raw'] ?? '');
        if (($r['http_code'] ?? 0) == 404
            && (!empty($json['erro']) || !empty($json['erros']) || $this->respostaSemEvento($json))) {
            return false;
        }
        if (!$r['success']) return null;

        $eventos = $json['eventos'] ?? array();
        if (!is_array($eventos)) return null;
        if (isset($json['eventoXmlGZipB64'])) {
            $eventos[] = array('arquivoXml' => $json['eventoXmlGZipB64']);
        }
        foreach ($eventos as $evento) {
            $arquivo = $evento['arquivoXml'] ?? null;
            if (!is_string($arquivo)) continue;
            $xml = self::decodeGzB64($arquivo);
            if ($xml === null) {
                // Alguns retornos encapsulam o gzip/base64 em outra camada base64.
                $xml = self::decodeGzB64(base64_decode($arquivo, true));
            }
            if (self::eventoCancelado($xml, $chave)) return true;
        }
        return null;
    }

    /**
     * Cancela NFS-e via evento de cancelamento
     * POST /nfse/{chaveAcesso}/eventos
     */
    public function cancelar($xmlCancelamento, $chaveAcesso)
    {
        // URL usa 50 digitos SEM prefixo "NFS"
        $chaveUrl = preg_match('/^NFS(.{50})$/i', $chaveAcesso, $mx) ? $mx[1] : $chaveAcesso;
        $chaveUrl = substr(trim($chaveUrl), 0, 50);
        $endpoint  = $this->baseUrl . 'nfse/' . urlencode($chaveUrl) . '/eventos';
        $bodyGzip  = gzencode($xmlCancelamento, 9);
        $bodyB64   = base64_encode($bodyGzip);

        // Formato confirmado: application/json com XML gzipado em base64
        // O servidor retorna 500 para notas ja canceladas (bug SEFIN) 
        // e 415 para qualquer outro content-type
        $bodyJson = json_encode(array('pedidoRegistroEventoXmlGZipB64' => $bodyB64));
        $result   = $this->post($endpoint, $bodyJson, 'application/json', false);

        // Sucesso so com o evento de cancelamento registrado devolvido pela SEFIN
        if ($result['success']) {
            $json      = self::jsonBody($result['raw']);
            $eventoXml = self::decodeGzB64($json['eventoXmlGZipB64'] ?? '');
            if (self::eventoCancelado($eventoXml, $chaveUrl)) {
                $result['evento_xml'] = $eventoXml;
            } else {
                $result['success'] = false;
                $result['error']   = 'Resposta da SEFIN sem evento de cancelamento registrado (HTTP ' . $result['http_code'] . ')';
            }
        }

        if (!$result['success']) {
            $code = $result['http_code'] ?? '?';
            if ($code == 500) {
                $result['error'] = 'Erro no servidor SEFIN (HTTP 500). ' .
                    'Possivel causa: nota ja cancelada, ou bug conhecido do servidor de producao_restrita. ' .
                    'Verifique no Emissor Nacional se a nota ja consta como cancelada. ' .
                    'Detalhe: ' . $result['error'];
            }
        }

        return $result;
    }

    /**
     * Consulta NFS-e pela chave de acesso
     * GET /nfse/{chaveAcesso}
     */
    public function consultarPorChave($chaveAcesso)
    {
        $pedida   = preg_replace('/^NFS/i', '', trim((string)$chaveAcesso));
        $endpoint = $this->baseUrl . 'nfse/' . urlencode($pedida);
        $result   = $this->get($endpoint);

        // parseResponse extrai o JSON nfseXmlGZipB64; aceita tambem o XML direto (gzip ou nao)
        if ($result['success'] && empty($result['nfse_xml'])) {
            $raw = (string)$result['raw'];
            if (strlen($raw) > 2 && ord($raw[0]) === 0x1f && ord($raw[1]) === 0x8b) {
                $raw = (string)@gzdecode($raw);
            }
            self::preencherNfse($result, $raw);
        }
        // sem XML valido nao ha nota
        if ($result['success'] && empty($result['nfse_xml'])) {
            $result['success'] = false;
            $result['error']   = 'Resposta da SEFIN sem NFS-e (HTTP ' . $result['http_code'] . ')';
        }
        // A nota devolvida tem de ser a da chave pedida
        if ($result['success'] && substr($result['chave_acesso'], 3) !== $pedida) {
            $result = array(
                'success'   => false,
                'http_code' => $result['http_code'],
                'raw'       => '',
                'divergencia' => 'chave',
                'error'     => 'NFS-e devolvida (' . $result['chave_acesso'] . ') nao corresponde a chave ' . $pedida,
            );
        }
        return $result;
    }

    /**
     * Recupera a NFS-e gerada a partir de uma DPS (ex.: apos E0014 ou timeout).
     * GET /dps/{42 numeros, sem o prefixo DPS (E2400)} devolve so a chave; o XML vem de GET /nfse/{chave}.
     */
    public function consultarPorIdDps($idDps, $dpsEnviada = null)
    {
        $result = $this->get($this->baseUrl . 'dps/' . urlencode(preg_replace('/^DPS/', '', $idDps)));
        if (!$result['success']) {
            return $result;
        }

        $json  = self::jsonBody($result['raw']);
        $chave = preg_replace('/^NFS/i', '', trim((string)($json['chaveAcesso'] ?? '')));
        if (!preg_match('/^[0-9A-Z]{50}\z/', $chave)) {
            $result['success'] = false;
            $result['error']   = 'Consulta da DPS sem chave de acesso valida (HTTP ' . $result['http_code'] . ')';
            return $result;
        }

        $nfse = $this->consultarPorChave($chave);
        // A NFS-e recuperada tem de conter exatamente a DPS consultada
        // Mesmo Id pode vir de outro sistema com o mesmo CNPJ/serie/numero: confere valor e tomador
        if ($nfse['success'] && $dpsEnviada !== null
            && self::assinaturaDps($nfse['nfse_xml'], '//*[local-name()="infNFSe"]/*[local-name()="DPS"]')
               !== self::assinaturaDps($dpsEnviada, '')) {
            $nfse = array(
                'success'   => false,
                'http_code' => $nfse['http_code'],
                'raw'       => '',
                'divergencia' => 'dados',
                'error'     => 'NFS-e da DPS ' . $idDps . ' tem valor ou tomador diferente do enviado; confira no Emissor Nacional',
            );
        }
        if ($nfse['success'] && self::idDpsDaNota($nfse['nfse_xml']) !== $idDps) {
            $nfse = array(
                'success'   => false,
                'http_code' => $nfse['http_code'],
                'raw'       => '',
                'divergencia' => 'dps',
                'error'     => 'NFS-e da chave ' . $chave . ' nao corresponde a DPS ' . $idDps,
            );
        }
        return $nfse;
    }

    // --- Helpers de resposta ---------------------------------------------------

    /** Decodifica um campo *XmlGZipB64 (base64 estrito + gzip). Null se invalido. */
    private static function decodeGzB64($b64)
    {
        $bin = base64_decode((string)$b64, true);
        if ($bin === false || $bin === '') {
            return null;
        }
        $xml = @gzdecode($bin);
        return ($xml === false || $xml === '') ? null : $xml;
    }

    /** JSON do corpo da resposta (descomprime gzip se preciso). */
    private static function jsonBody($raw)
    {
        $body = (string)$raw;
        if (strlen($body) > 2 && ord($body[0]) === 0x1f && ord($body[1]) === 0x8b) {
            $dec  = @gzdecode($body);
            $body = $dec !== false ? $dec : $body;
        }
        $json = json_decode($body, true);
        return is_array($json) ? $json : array();
    }

    /** XPath sobre um XML bem formado (sem rede); null se o XML for invalido. */
    private static function xpath($xml)
    {
        if (trim((string)$xml) === '') {
            return null; // loadXML('') lanca ValueError no PHP 8
        }
        $doc  = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok   = $doc->loadXML((string)$xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $ok ? new DOMXPath($doc) : null;
    }

    /** "valor|documento do tomador" de uma DPS (sob $base), para comparar envio e recuperacao. */
    private static function assinaturaDps($xml, $base)
    {
        $xp = self::xpath($xml);
        if ($xp === null) {
            return null;
        }
        $inf  = $base . '//*[local-name()="infDPS"]';
        $vServ = $xp->evaluate('string(' . $inf . '/*[local-name()="valores"]/*[local-name()="vServPrest"]/*[local-name()="vServ"])');
        $doc   = $xp->evaluate('string(' . $inf . '/*[local-name()="toma"]/*[local-name()="CNPJ" or local-name()="CPF" or local-name()="NIF"])');
        return number_format((float)$vServ, 2, '.', '') . '|' . trim($doc);
    }

    /** Id da DPS contida na NFS-e (NFSe/infNFSe/DPS/infDPS/@Id); '' se ausente. */
    private static function idDpsDaNota($xml)
    {
        $xp = self::xpath($xml);
        return $xp ? $xp->evaluate('string(/*[local-name()="NFSe"]/*[local-name()="infNFSe"]'
            . '/*[local-name()="DPS"]/*[local-name()="infDPS"]/@Id)') : '';
    }

    /** Preenche nfse_xml, chave, numero e nDFSe; false se o XML nao e uma NFS-e completa. */
    private static function preencherNfse(array &$result, $xml)
    {
        $xp = self::xpath($xml);
        if ($xp === null) {
            return false;
        }
        // Exatamente uma infNFSe com uma DPS: chave, numero e DPS vem do mesmo documento
        if ($xp->evaluate('count(//*[local-name()="infNFSe"])') != 1
            || $xp->evaluate('count(//*[local-name()="infDPS"])') != 1) {
            return false;
        }
        $inf    = '/*[local-name()="NFSe"]/*[local-name()="infNFSe"]';
        $id     = $xp->evaluate('string(' . $inf . '/@Id)');
        $numero = trim($xp->evaluate('string(' . $inf . '/*[local-name()="nNFSe"])'));
        if (!preg_match('/^NFS[0-9A-Z]{50}\z/', $id) || $numero === '') {
            return false;
        }
        $result['nfse_xml']     = $xml;
        $result['chave_acesso'] = $id;
        $result['numero_nfse']  = $numero;
        $nDfse = trim($xp->evaluate('string(' . $inf . '/*[local-name()="nDFSe"])'));
        if ($nDfse !== '') {
            $result['n_dfse'] = $nDfse;
        }
        return true;
    }

    // --- Metodos internos ----------------------------------------------------

    private function post($endpoint, $body, $contentType, $isGzip = false)
    {
        return $this->callDirect('POST', $endpoint, $body, $contentType, $isGzip);
    }

    private function get($endpoint)
    {
        return $this->callDirect('GET', $endpoint, '', '');
    }

    // --- Chamada direta ------------------------------------------------------

    protected function callDirect($method, $endpoint, $body, $contentType, $isGzip = false)
    {
        $headers = array(
            'Accept: application/xml, application/json, */*',
        );

        if (!empty($contentType)) {
            $headers[] = 'Content-Type: ' . $contentType;
        }

        if ($isGzip) {
            $headers[] = 'Content-Encoding: gzip';
        }

        if (!empty($body)) {
            $headers[] = 'Content-Length: ' . strlen($body);
        }

        $opts = array(
            CURLOPT_URL             => $endpoint,
            CURLOPT_CUSTOMREQUEST   => $method,
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_TIMEOUT         => 60,
            CURLOPT_CONNECTTIMEOUT  => 15,
            CURLOPT_HTTPHEADER      => $headers,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_SSLVERSION      => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_SSLCERT         => $this->certPath,
            CURLOPT_SSLCERTPASSWD   => $this->certPassword,
            CURLOPT_SSLCERTTYPE     => 'P12',
        );

        if (!empty($body)) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }

        $icpBundle = __DIR__ . '/../certs/icp_brasil.pem';
        // O icp_brasil.pem contem CAs ICP-Brasil para verificacao do CERTIFICADO DO CLIENTE.
        // O SERVIDOR (sefin.nfse.gov.br) usa certificado Sectigo, que esta no bundle do sistema.
        // Portanto: verificar servidor com CA do sistema (default curl), NAO com icp_brasil.pem.
        // CURLOPT_SSLCERT ja cuida do certificado do cliente (mTLS).
        $opts[CURLOPT_SSL_VERIFYPEER] = true;
        $opts[CURLOPT_SSL_VERIFYHOST] = 2;
        // Nao definir CURLOPT_CAINFO = usar bundle CA do sistema (inclui Sectigo)

        $ch = curl_init();
        curl_setopt_array($ch, $opts);
        $response  = curl_exec($ch);
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if (function_exists('logModuleCall')) {
            logModuleCall(
                'nfse_nacional',
                $method . ' ' . $endpoint,
                $body,
                $curlError ?: (string)$response,
                '',
                array($this->certPassword)
            );
        }

        if ($curlError) {
            return array('success' => false, 'error' => 'Erro de conexao: ' . $curlError, 'raw' => '');
        }

        return $this->parseResponse((string)$response, $httpCode);
    }

    // --- Parser da resposta --------------------------------------------------

    protected function parseResponse($response, $httpCode)
    {
        $result = array(
            'success'      => ($httpCode >= 200 && $httpCode < 300),
            'http_code'    => $httpCode,
            'raw'          => $response,
            'error'        => '',
            'numero_nfse'  => null,
            'chave_acesso' => null,
        );

        if (empty($response)) {
            if (!$result['success']) {
                $result['error'] = 'Resposta vazia (HTTP ' . $httpCode . ')';
            }
            return $result;
        }

        // Tenta descomprimir se gzip
        $body = $response;
        if (strlen($body) > 2 && ord($body[0]) === 0x1f && ord($body[1]) === 0x8b) {
            $dec = @gzdecode($body);
            if ($dec !== false) {
                $body = $dec;
            }
        }

        // Tenta parsear como JSON
        $json = json_decode($body, true);
        if (is_array($json)) {
            // Erros da API NFSe Nacional
            // POST /nfse devolve "erros" (lista); demais rotas devolvem "erro" (objeto)
            $listaErros = !empty($json['erros']) ? $json['erros']
                : (!empty($json['erro']) && is_array($json['erro']) ? array($json['erro']) : array());
            if ($listaErros) {
                $msgs = array();
                foreach ($listaErros as $e) {
                    $cod  = $e['Codigo']    ?? $e['codigo']    ?? '?';
                    $desc = $e['Descricao'] ?? $e['descricao'] ?? '?';
                    $msgs[] = $cod . ': ' . $desc;
                }
                $result['error']   = implode(' | ', $msgs);
                $result['success'] = false;
                return $result;
            }

            // Sucesso (201 emissao / 200 consulta): {"chaveAcesso":"...","nfseXmlGZipB64":"H4sI..."}
            if (array_key_exists('nfseXmlGZipB64', $json)) {
                $nfseXml = self::decodeGzB64($json['nfseXmlGZipB64']);
                if ($nfseXml === null || !self::preencherNfse($result, $nfseXml)) {
                    $result['success'] = false;
                    $result['error']   = 'NFS-e invalida na resposta da SEFIN (HTTP ' . $httpCode . ')';
                    return $result;
                }
                $result['success'] = ($httpCode >= 200 && $httpCode < 300);
                return $result;
            }

            // Outros JSON de sucesso (ex: consulta)
            if ($result['success']) {
                return $result;
            }
        }

        // Tenta parsear como XML (resposta legada)
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();

        if ($xml === false) {
            if (!$result['success']) {
                // Inclui os primeiros 500 chars do body para diagnostico
                $preview = mb_substr($body, 0, 500);
                $result['error'] = 'Resposta nao reconhecida (HTTP ' . $httpCode . '): ' . $preview;
            }
            return $result;
        }

        $xmlStr = $body;

        // cStat 100 = autorizada
        if (preg_match('/<cStat[^>]*>(\d+)</', $xmlStr, $m)) {
            if ($m[1] !== '100') {
                $result['success'] = false;
                if (preg_match('/<xMotivo[^>]*>(.*?)<\/xMotivo>/s', $xmlStr, $mx)) {
                    $result['error'] = 'cStat ' . $m[1] . ': ' . trim($mx[1]);
                }
            }
        }

        if (preg_match('/<nNFSe[^>]*>(.*?)<\/nNFSe>/s', $xmlStr, $m)) {
            $result['numero_nfse'] = trim($m[1]);
            $result['success']     = ($httpCode >= 200 && $httpCode < 300);
        }

        if (preg_match('/<chNFSe[^>]*>(.*?)<\/chNFSe>/s', $xmlStr, $m)) {
            $result['chave_acesso'] = trim($m[1]);
        }

        if ($httpCode >= 400 && empty($result['error'])) {
            if (preg_match('/<Mensagem[^>]*>(.*?)<\/Mensagem>/s', $xmlStr, $m)) {
                $result['error']   = trim($m[1]);
                $result['success'] = false;
            }
        }

        return $result;
    }
}
