<?php
// Simula: cancelamento aceito, resposta perdida, nova tentativa -> E0840
namespace WHMCS\Database {
    class Capsule {
        static $upd = [];
        static $row;
        static function table($t) { return new Q; }
    }
    class Q {
        function where(...$a) { return $this; }
        function first() { return Capsule::$row; }
        function update($d) { Capsule::$upd[] = $d; return 1; }
        function insert($d) { return 1; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit;
define('WHMCS', 1);
define('ROOTDIR', '/tmp/w');
require dirname(__DIR__) . '/modules/addons/nfse_nacional/lib/NfseService.php';
$k = openssl_pkey_new();
$c = openssl_csr_sign(openssl_csr_new(['CN'=>'teste'], $k), null, $k, 1);
openssl_x509_export($c, $pem);
openssl_pkey_export($k, $pk);

class FC extends NfseApiClient {
    public $r = [];
    public $log = [];
    protected function callDirect($m, $e, $b, $ct, $g=false) {
        $this->log[] = "$m $e";
        if (!$this->r) throw new Exception('Consulta extra');
        $x = array_shift($this->r);
        return $x === null ? ['success'=>false,'error'=>'timeout','raw'=>'']
                           : $this->parseResponse($x[1], $x[0]);
    }
}
class CM extends CertManager {
    private $dados;
    function __construct($dados) { $this->dados = $dados; }
    function read(): array { return $this->dados; }
}
$ch='310620021'.'11222333000181'.str_repeat('1',22).'12345';
$nf='<NFSe><infNFSe Id="NFS'.$ch.'"><nNFSe>7</nNFSe><cStat>100</cStat><DPS><infDPS Id="D"/></DPS></infNFSe></NFSe>';
$ok=[200,json_encode(['nfseXmlGZipB64'=>base64_encode(gzencode($nf))])];
WHMCS\Database\Capsule::$row=(object)['id'=>1,'n_dps'=>7,'status'=>'emitida','codigo_verificacao'=>'NFS'.$ch,'numero_nfse'=>'7','xml_retorno'=>$nf,'xml_enviado'=>'','n_dfse'=>''];
$cfg=['cnpj'=>'11222333000181','ambiente'=>'Producao'];$s=new NfseService($cfg);
$api=new FC('Producao','','');foreach (['api'=>$api,'certMgr'=>new CM(['pkey'=>$pk,'cert'=>$pem])] as $p=>$v) {
    $r=new ReflectionProperty('NfseService',$p);
    $r->setAccessible(true);
    $r->setValue($s,$v);
}
$ausente=[404,'{"erro":{"Codigo":"ausente"}}'];
$xml="<evento><infEvento><pedRegEvento><infPedReg><chNFSe>$ch</chNFSe><e101101/></infPedReg></pedRegEvento></infEvento></evento>";
$evento=[200,json_encode(['eventos'=>[['arquivoXml'=>base64_encode(gzencode($xml))]]])];
foreach ([
    [[$ausente,$ok,null,$evento],true,1],
    [[$ausente,$ok,[400,'{"erro":{"Codigo":"E0840"}}'],$evento],true,1],
    [[$ausente,$ok,null,null],false,1],
    [[$evento],true,0],
    [[null],false,0],
] as [$fila,$esperado,$posts]) {
    $api->r=$fila;
    $api->log=[];
    WHMCS\Database\Capsule::$upd=[];
    $res=$s->cancelar(1,'7');
    $gravou=in_array('cancelada',array_column(WHMCS\Database\Capsule::$upd,'status'));
    if ($res['success']!==$esperado || $gravou!==$esperado || count(preg_grep('/^POST /',$api->log))!==$posts || $api->r) {
        throw new Exception(json_encode([$res,$api->log]));
    }
}
$erro=new ReflectionMethod('NfseService','erroRecuperacao');
$erro->setAccessible(true);
foreach (['dados'=>'Valor ou tomador','dps'=>'outra DPS','chave'=>'chave retornada'] as $tipo=>$motivo) {
    $msg=$erro->invoke(null,['divergencia'=>$tipo,'error'=>'privado']);
    if (!str_contains($msg,$motivo) || str_contains($msg,'privado')) throw new Exception($msg);
}
echo "OK: 5 cenarios de cancelamento e 3 mensagens de recuperacao\n";
}
