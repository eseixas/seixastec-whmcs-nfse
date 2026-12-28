<?php
// Roda emitir_teste_restrita.php inteiro, nos dois processos, com um WHMCS falso e a rede cortada.
require __DIR__ . '/pasta_temporaria.php';

$raiz   = dirname(__DIR__);
$whmcs  = $pastaTeste . '/whmcs';
$copia  = $pastaTeste . '/copia';
$gravar = function (string $arquivo, string $conteudo): void {
    if (!is_dir(dirname($arquivo))) mkdir(dirname($arquivo), 0700, true);
    file_put_contents($arquivo, $conteudo);
};
foreach (['tests', 'modules/addons/nfse_nacional/lib'] as $pasta) {
    foreach (glob("$raiz/$pasta/*.php") as $f) {
        $gravar("$copia/$pasta/" . basename($f), file_get_contents($f));
    }
}
$pk = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkcs12_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'T'], $pk), null, $pk, 1), $pfx, $pk, 'segredo123');
$gravar("$whmcs/teste.pfx", $pfx);

// Como no WHMCS real, o init.php troca a variavel global $whmcs por um objeto e muda a exibicao de erros.
$gravar("$whmcs/init.php", '<?php
namespace WHMCS { class Application {} }
namespace WHMCS\Database {
    class Consulta {
        function __call($a, $b) { return $this; }
        function toArray() { return ["cnpj" => "11222333000181", "im" => "1", "ambiente" => "Producao", "aliquota_iss" => "2.00"]; }
    }
    class Capsule { static function table($t) { return new Consulta; } }
}
namespace { ini_set("display_errors", "1"); $whmcs = new WHMCS\Application(); }');
$gravar("$whmcs/modules/addons/nfse_nacional/lib/CertManager.php", '<?php class CertManager {
    function __construct($c) {}
    function isReady() { return true; }
    function getCertPath() { return ROTEIRO_PFX; }
    function getPassword() { return "segredo123"; }
}
define("ROTEIRO_PFX", dirname(__DIR__, 4) . "/teste.pfx");');
$gravar("$whmcs/configuration.php", '<?php $db_host = $db_name = $db_username = $db_password = "x";');
$gravar("$whmcs/vendor/autoload.php", '<?php namespace Illuminate\Database\Capsule;
class Manager {
    function addConnection($c) {} function setAsGlobal() {} function getConnection() { return $this; } function statement($s) {}
    static function table($t) { return new Consulta($t); }
}
class Consulta {
    function __construct(private $t) {}
    function __call($a, $b) { return $this; }
    function first() {
        return ["tblinvoices" => (object)["id" => 9, "userid" => 5, "total" => "100.00"], "tblclients" => (object)["id" => 5,
            "companyname" => "Fulano Sigiloso", "firstname" => "", "lastname" => "", "tax_id" => "11222333000181", "country" => "BR",
            "postcode" => "", "city" => "Belo Horizonte", "state" => "MG", "address1" => "Rua A", "address2" => "", "email" => "a@b.com",
            "currency" => 1]][$this->t] ?? null;
    }
    function value($c) { return "BRL"; }
    function get() { return new class extends \ArrayIterator { function toArray() { return []; } }; }
}');

$semRede = ['https_proxy' => 'http://127.0.0.1:9', 'HTTPS_PROXY' => 'http://127.0.0.1:9', 'no_proxy' => '', 'NO_PROXY' => ''] + getenv();
foreach (['envio nao foi confirmado', 'Retomando a DPS ja gravada'] as $vez => $trecho) {
    $p = proc_open([PHP_BINARY, "$copia/tests/emitir_teste_restrita.php", "--whmcs=$whmcs", '--fatura=9', '--com-ibscbs'],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $semRede);
    $tela   = stream_get_contents($pipes[1]);
    $codigo = proc_close($p);
    $gravados = '';
    foreach (glob("$copia/saida-homologacao/*") as $f) $gravados .= file_get_contents($f);
    if ($codigo !== 1 || !str_contains($tela, $trecho) || !str_contains($tela, 'RESULTADO NFS-e: NAO PASSOU')
        || !str_contains($gravados, '<tpAmb>2</tpAmb>') || preg_match('/Fulano|a@b\.com|segredo123/', $tela) || str_contains($gravados, 'segredo123')) {
        throw new Exception('roteiro, execucao ' . ($vez + 1) . ", saida $codigo: $tela");
    }
}
echo "OK: roteiro de homologacao completo, com WHMCS falso e sem rede, executado duas vezes\n";
