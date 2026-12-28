<?php
// Emissao pelo servico real, com banco em memoria e API simulada: php tests/emissao.php
namespace WHMCS\Database {
    class Capsule {
        public static array $linhas = [];   // tabela => primeira linha
        public static array $gravado = [];
        public static function table($t) { return new Q($t); }
        public static function select(...$a) { return [(object)['acquired' => 1]]; }
        public static function transaction($f) { return $f(); }
        public static function schema() { return new class { public function getColumnListing($t) { return ['valor_iss']; } }; }
    }
    class Q {
        public function __construct(private string $t) {}
        public function __call($m, $a) { return $this; }
        public function first() { return Capsule::$linhas[$this->t] ?? null; }
        public function value($c) { return Capsule::$linhas[$this->t]->$c ?? null; }
        public function max($c) { return 0; }
        public function get() { $l = Capsule::$linhas[$this->t] ?? null; return new \ArrayObject2($l && $this->t === 'tblinvoiceitems' ? [$l] : []); }
        public function insert($d) { return 1; }
        public function insertGetId($d) { Capsule::$gravado[] = $d; return 1; }
        public function update($d) { return 1; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit;
class ArrayObject2 extends ArrayIterator { public function toArray() { return $this->getArrayCopy(); } }
define('WHMCS', 1);
require __DIR__ . '/pasta_temporaria.php';
require dirname(__DIR__) . '/modules/addons/nfse_nacional/lib/NfseService.php';
use WHMCS\Database\Capsule;

class PtaxSimulada extends NfsePtax {
    public int $consultas = 0;
    public function __construct(private bool $ok) {}
    protected function baixar(string $url): ?string {
        $this->consultas++;
        $dia = NfseXmlBuilder::momentoEmissao()->modify('-1 day')->format('Y-m-d');
        return $this->ok ? json_encode(['value' => [['cotacaoVenda' => 5.6779, 'dataHoraCotacao' => "$dia 13:00:00"]]]) : null;
    }
}
$k = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['CN' => 'teste'], $k), null, $k, 1), $pem);
openssl_pkey_export($k, $pk);
class CertFalso extends CertManager {
    public function __construct(private array $dados) {}
    public function getStatus(): array { return ['state' => 'ok', 'error' => '']; }
    public function isReady(): bool { return true; }
    public function read(): array { return $this->dados; }
}
class ApiFalsa extends NfseApiClient {
    public array $enviados = [];
    public function emitir($xml, $cnpj) {
        $this->enviados[] = $xml;
        return ['success' => false, 'raw' => '{}', 'error' => 'recusa simulada'];
    }
}
$cfg = ['cnpj' => '11222333000181', 'im' => '1', 'ambiente' => 'Producao Restrita (Testes)', 'aliquota_iss' => '2.00',
    'storage_path' => '{ROOTDIR}/../nfse_nacional_data', 'exp_trib_issqn' => '3 - Exportacao de servico',
    'exp_md_prestacao' => '1 - Transfronteirico', 'exp_mdic' => '0 - Nao enviar', 'exp_ibscbs_cst' => '410', 'exp_ibscbs_cclasstrib' => '410004', 'exp_clientes_resultado' => '5'];
$br = ['id' => 5, 'companyname' => 'Cliente LTDA', 'firstname' => '', 'lastname' => '', 'tax_id' => '11222333000181', 'country' => 'BR',
    'postcode' => '', 'city' => 'Belo Horizonte', 'state' => 'MG', 'address1' => 'Rua A, 1', 'address2' => '', 'email' => 'a@b.com', 'currency' => 1];
$us = array_merge($br, ['tax_id' => '123', 'country' => 'US', 'postcode' => '10001', 'city' => 'New York', 'state' => 'NY']);
$pendente = (object)['id' => 1, 'status' => 'pendente', 'n_dps' => 7, 'xml_enviado' => '<DPS><infDPS Id="DPS7"/></DPS>'];

foreach ([
    // nome, cliente, moeda, registro anterior, trecho da mensagem, DPS enviadas, ISS gravado, valor gravado, Banco Central responde, consultas
    ['Brasil em reais', $br, 'BRL', null, 'recusa simulada', 1, 2.0],
    ['exportacao em reais', $us, 'BRL', null, 'recusa simulada', 1, 0.0],
    ['exportacao em dolar', $us, 'USD', null, 'recusa simulada', 1, 0.0, 567.79, true, 1],
    ['Brasil em dolar', $br, 'USD', null, 'recusa simulada', 1, 11.36, 567.79, true, 1],
    ['dolar sem cotacao', $us, 'USD', null, 'Banco Central', 0, null, null, false, 1],
    ['dolar com cadastro incompleto nao consulta', array_merge($us, ['postcode' => '']), 'USD', null, 'postal', 0, null, null, true, 0],
    ['exportacao nao confirmada nao consulta', array_merge($us, ['id' => 55]), 'USD', null, 'nao confirmada', 0, null, null, true, 0],
    ['outra moeda', $us, 'EUR', null, 'EUR', 0, null],
    ['moeda desconhecida', $br, null, null, 'desconhecida', 0, null],
    ['cidade desconhecida', array_merge($br, ['city' => 'Lugar Nenhum']), 'BRL', null, 'nao identificado', 0, null],
    ['CNPJ do cliente com DV errado', array_merge($br, ['tax_id' => '11222333000182']), 'BRL', null, 'CPF/CNPJ', 0, null],
    ['pendente em dolar e recuperada', $us, 'USD', $pendente, 'recusa simulada', 1, null, null, false, 0],
    ['pendente com documento invalido e recuperada', array_merge($br, ['tax_id' => 'sem documento']), 'BRL', $pendente, 'recusa simulada', 1, null],
] as $caso) {
    [$nome, $cliente, $moeda, $anterior, $trecho, $envios, $iss] = $caso;
    [$valor, $bcbOk, $consultas] = array_slice($caso, 7) ?: [$iss === null ? null : '100.00', true, 0];
    Capsule::$gravado = [];
    Capsule::$linhas = [
        'tblinvoices' => (object)['id' => 9, 'userid' => 5, 'status' => 'Paid', 'total' => '100.00', 'tax' => '0', 'tax2' => '0', 'notes' => ''],
        'tblinvoiceitems' => (object)['type' => '', 'relid' => 0, 'description' => 'Plano', 'amount' => '100.00'],
        'tblclients' => (object)$cliente, 'tblcurrencies' => $moeda === null ? null : (object)['code' => $moeda], 'mod_nfse_nacional' => $anterior,
    ];
    $s = new NfseService($cfg);
    $api = new ApiFalsa('Producao Restrita (Testes)', '', '');
    $ptax = new PtaxSimulada($bcbOk);
    foreach (['ptax' => $ptax, 'api' => $api, 'certMgr' => new CertFalso(['cert' => $pem, 'pkey' => $pk])] as $p => $v) {
        $r = new ReflectionProperty('NfseService', $p);
        $r->setAccessible(true);
        $r->setValue($s, $v);
    }
    $res = $s->emitirParaFatura(9);
    $gravou = Capsule::$gravado[0]['valor_iss'] ?? null;
    if ($res['success'] || !str_contains($res['message'], $trecho) || str_contains($res['message'], 'Erro interno')
        || count($api->enviados) !== $envios || $gravou !== $iss
        || (Capsule::$gravado[0]['valor'] ?? null) !== $valor || $ptax->consultas !== $consultas
        || ($anterior && $api->enviados !== [$anterior->xml_enviado])) {
        throw new Exception($nome . ': ' . json_encode([$res, count($api->enviados), $gravou]));
    }
}
echo "OK: 13 cenarios de emissao\n";

// --- Roteiro de homologacao com API simulada ---
require __DIR__ . '/homologacao.php';
require dirname(__DIR__) . '/modules/addons/nfse_nacional/lib/NfsePdfGenerator.php';
if ($tcpdf = getenv('NFSE_TCPDF')) {
    require_once $tcpdf;
}
class ApiHomologacao extends NfseApiClient {
    public array $chamadas = [];
    public string $dps = '';
    private ?bool $evento = false;
    // Texto da SEFIN com dados pessoais: nada disso pode aparecer na tela.
    private const FALHA = ['success' => false, 'http_code' => 400, 'raw' => 'Cliente LTDA', 'error' => 'E0001: recusa de Cliente LTDA a@b.com 52998224725'];
    private const PERDIDA = ['success' => false, 'raw' => '', 'error' => 'timeout Cliente LTDA'];
    public function __construct(private string $caso) {
        $this->evento = match ($caso) { 'ja cancelada' => true, 'evento incerto' => null, default => false };
    }
    private function nota(): array {
        $id = 'NFS' . '310620021' . '11222333000181' . str_repeat('1', 22) . '12345';
        $xml = '<NFSe><infNFSe Id="' . $id . '"><nNFSe>7</nNFSe><cStat>100</cStat>' . preg_replace('/^<\?xml.*?\?>/', '', $this->dps) . '</infNFSe></NFSe>';
        return ['success' => true, 'http_code' => 201, 'raw' => '{}', 'nfse_xml' => $xml, 'chave_acesso' => $id, 'numero_nfse' => '7', 'error' => ''];
    }
    public function emitir($xml, $cnpj) {
        $this->chamadas[] = 'emitir'; $this->dps = $xml;
        return match ($this->caso) {
            'recusada', 'recusa sem consulta' => self::FALHA,
            'duplicada' => ['error' => 'E0014: ja existe'] + self::FALHA,
            '400 sem codigo' => ['error' => 'Resposta nao reconhecida (HTTP 400): Cliente LTDA'] + self::FALHA,
            'incerta', 'recuperada' => self::PERDIDA,
            default => $this->nota(),
        };
    }
    public function consultarPorIdDps($id, $dps = null) {
        $this->chamadas[] = 'dps';
        return match ($this->caso) {
            'recusada', 'duplicada', '400 sem codigo' => ['http_code' => 404] + self::FALHA,
            'incerta', 'recusa sem consulta' => self::PERDIDA,
            default => $this->nota(),
        };
    }
    public function consultarPorChave($c) { $this->chamadas[] = 'chave'; return $this->nota(); }
    public function consultarCancelamento($c) { $this->chamadas[] = 'evento'; return $this->evento; }
    public function cancelar($xml, $c) {
        $this->chamadas[] = 'cancelar';
        if ($this->caso === 'sem cancelar') return self::FALHA;
        $this->evento = true;
        return ['success' => true, 'http_code' => 201, 'raw' => '{}'];
    }
}
// Cliente real, so com o transporte simulado: a DPS existe, mas a busca da nota pela chave devolve 404.
class TransporteHomologacao extends NfseApiClient {
    public array $chamadas = [];
    public string $dps = '';
    public function __construct() { parent::__construct('Producao Restrita (Testes)', '', ''); }
    protected function callDirect($method, $endpoint, $body, $contentType, $isGzip = false) {
        $rota = explode('/', substr($endpoint, strlen(self::URL_PRODUCAO_RESTRITA)))[0];
        $this->chamadas[] = "$method $rota";
        if ($method === 'POST') {
            $this->dps = gzdecode(base64_decode(json_decode($body, true)['dpsXmlGZipB64']));
            return $this->parseResponse('{"erros":[{"Codigo":"E0001","Descricao":"recusa de Cliente LTDA"}]}', 400);
        }
        return $rota === 'dps'
            ? $this->parseResponse('{"chaveAcesso":"310620021' . '11222333000181' . str_repeat('1', 22) . '12345"}', 200)
            : $this->parseResponse('{"erro":{"codigo":"E0404","descricao":"nao encontrada"}}', 404);
    }
}
$fluxo   = ['emitir', 'dps', 'chave', 'evento', 'cancelar', 'evento'];
$retomar = ['dps', 'chave', 'evento'];
$casos = [
    // caso, chamadas da 1a execucao, chamadas da 2a na mesma pasta, trecho mostrado na 1a, passou (1a e 2a)
    ['completa', $fluxo, $retomar, 'Consulta do cancelamento          OK', true],
    ['recuperada', $fluxo, $retomar, 'Consulta do cancelamento          OK', true],
    ['sem cancelar', $fluxo, array_slice($fluxo, 1), 'cancelamento nao confirmado', false],
    ['ja cancelada', array_slice($fluxo, 0, 4), $retomar, 'ja estava cancelada', false],
    ['evento incerto', array_slice($fluxo, 0, 4), $retomar, 'nenhum cancelamento enviado', false],
    ['recusada', ['emitir', 'dps'], ['dps'], 'segue incerta', false],
    ['chave sem nota', ['POST nfse', 'GET dps', 'GET nfse'], ['GET dps', 'GET nfse'], 'segue incerta', false],
    ['duplicada', ['emitir', 'dps'], ['dps'], 'E0014', false],
    ['400 sem codigo', ['emitir', 'dps'], ['dps'], 'segue incerta', false],
    ['recusa sem consulta', ['emitir', 'dps'], ['dps'], 'segue incerta', false],
    ['incerta', ['emitir', 'dps'], ['dps'], 'segue incerta', false],
    ['cadastro invalido', [], [], 'PAROU na etapa: Preparacao', false],
    ['em andamento', [], [], 'outro teste esta em andamento', false],
];
foreach ($casos as [$caso, $primeira, $segunda, $trecho, $passou]) {
    $saida = $pastaTeste . "/homologacao[1] $caso"; // colchetes e espaco no caminho nao podem esconder a DPS gravada
    mkdir($saida, 0700);
    $cliente = $caso === 'cadastro invalido' ? ['tax_id' => '11222333000199'] + $br : $br;
    Capsule::$linhas = [
        'tblinvoices' => (object)['id' => 9, 'userid' => 5, 'status' => 'Paid', 'total' => '100.00', 'tax' => '0', 'tax2' => '0', 'notes' => ''],
        'tblinvoiceitems' => (object)['type' => '', 'relid' => 0, 'description' => 'Plano', 'amount' => '100.00'],
        'tblclients' => (object)$cliente, 'tblcurrencies' => (object)['code' => 'BRL'],
    ];
    $trava = $caso === 'em andamento' ? fopen("$saida/.trava", 'c') : null;
    if ($trava) flock($trava, LOCK_EX);
    $api = $caso === 'chave sem nota' ? new TransporteHomologacao() : new ApiHomologacao($caso);
    foreach ([$primeira, $segunda] as $vez => $chamadas) {
        $api->chamadas = [];
        ob_start();
        $ok = executarHomologacao(['storage_path' => $saida] + $cfg, ['cert' => $pem, 'pkey' => $pk], $api, 9, true, $saida);
        $texto = ob_get_clean();
        $vazou = preg_match('/Cliente LTDA|a@b\.com|52998224725|11222333000199/', $texto) || str_contains($api->dps, 'a@b.com');
        // Sem NFSE_TCPDF o PDF falha e o resultado nunca e PASSOU.
        if ($api->chamadas !== $chamadas || count(preg_grep('/dps\.xml$/', scandir($saida))) !== ($primeira ? 1 : 0) || $vazou || $ok !== ($passou && $tcpdf) || ($vez === 0 && !str_contains($texto, $trecho))
            || ($api->dps !== '' && (!str_contains($api->dps, '<IBSCBS>') || !str_contains($api->dps, '<tpAmb>2</tpAmb>')))) {
            throw new Exception("homologacao $caso, execucao " . ($vez + 1) . ': ' . json_encode([$ok, $api->chamadas, $texto]));
        }
    }
}
echo 'OK: ' . count($casos) . " cenarios do roteiro de homologacao, cada um executado duas vezes\n";
}
