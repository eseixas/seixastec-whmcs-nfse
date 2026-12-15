<?php
/**
 * Emite UMA NFS-e de teste em Producao Restrita com a configuracao e o certificado do addon.
 * Somente leitura no WHMCS: nao grava em mod_nfse_nacional nem altera a fatura.
 *
 * Requer o addon desta versao (1.8.0+) instalado no WHMCS. Uso no servidor:
 *   php emitir_teste_restrita.php --whmcs=/caminho/do/whmcs --fatura=123 [--com-ibscbs]
 *
 * --com-ibscbs  forca o grupo IBSCBS mesmo para optante do Simples em 2026 (simula a regra de 2027).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Somente via linha de comando.\n");
}

$opts = getopt('', ['fatura:', 'com-ibscbs', 'whmcs:']);
$invoiceId = (int)($opts['fatura'] ?? 0);
if ($invoiceId <= 0) {
    fwrite(STDERR, "Informe --fatura=ID (fatura de cliente com CPF/CNPJ cadastrado).\n");
    exit(1);
}

$whmcsRoot = $opts['whmcs'] ?? getcwd();
require_once rtrim($whmcsRoot, '/') . '/init.php';
require_once ROOTDIR . '/modules/addons/nfse_nacional/lib/NfseService.php';

use WHMCS\Database\Capsule;

$cfg = Capsule::table('tbladdonmodules')->where('module', 'nfse_nacional')->pluck('value', 'setting')->toArray();
$cfg['ambiente'] = 'Producao Restrita (Testes)'; // nunca envia para producao

$svc = new NfseService($cfg);
$call = function ($method, $arg) use ($svc) {
    $m = new ReflectionMethod($svc, $method);
    $m->setAccessible(true);
    return $m->invoke($svc, $arg);
};
$invoice = $call('getInvoice', $invoiceId);
if (!$invoice) {
    exit("Fatura #$invoiceId nao encontrada.\n");
}
$client = $call('getClient', (int)$invoice['userid']);
if ($erro = NfseXmlBuilder::validarDocumentoTomador($client)) {
    exit($erro . "\n");
}

$certMgr = new CertManager($cfg);
$builder = new NfseXmlBuilder($cfg);
$nDps    = 900000000 + (time() % 100000000); // faixa alta: nao colide com a numeracao real

$xml = $builder->buildDps($invoice, $client, $nDps);
if (isset($opts['com-ibscbs']) && strpos($xml, '<IBSCBS>') === false) {
    $xml = str_replace('</infDPS>', $builder->buildIbsCbsXml() . '</infDPS>', $xml);
}
preg_match('/Id="([^"]+)"/', $xml, $m);
$assinado = (new NfseSigner($certMgr->read()))->sign($xml, '#' . $m[1]);

$api  = new NfseApiClient($cfg['ambiente'], $certMgr->getCertPath(), $certMgr->getPassword());
$resp = $api->emitir($assinado, preg_replace('/\D/', '', $cfg['cnpj']));

$dir = NfseStorage::debugDir($cfg); // fora do webroot, criado com 0700
NfseStorage::protectDir($dir);
$out = $dir . '/nfse_teste_' . $nDps;
umask(0077);
if (file_put_contents($out . '_dps.xml', $assinado) === false
    || file_put_contents($out . '_resp.json', json_encode($resp, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
    fwrite(STDERR, "Aviso: nao foi possivel gravar os arquivos em $dir\n");
}

echo "DPS {$m[1]} (nDPS $nDps) enviada para Producao Restrita.\n";
echo "IBSCBS no XML: " . (strpos($assinado, '<IBSCBS>') !== false ? 'sim' : 'nao') . "\n";
echo "Resultado: " . (!empty($resp['success']) ? 'AUTORIZADA' : 'REJEITADA') . "\n";
echo json_encode($resp, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
echo "Arquivos: {$out}_dps.xml e {$out}_resp.json\n";
