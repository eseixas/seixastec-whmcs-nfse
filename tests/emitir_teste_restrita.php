<?php
/**
 * Emite, consulta e cancela UMA NFS-e de teste em Producao Restrita, sem valor fiscal, com ESTA copia do addon.
 * Usa a configuracao e o certificado do WHMCS, mas nao depende da versao instalada nem altera o WHMCS.
 *
 * Rode com o usuario da conta do WHMCS, nunca como root, em uma copia fora da pasta publica:
 *   php tests/emitir_teste_restrita.php --whmcs=/caminho/do/whmcs --fatura=123 [--com-ibscbs]
 *
 * --com-ibscbs  envia o grupo IBSCBS mesmo para optante do Simples em 2026 (simula a regra de 2027).
 *
 * Se parar no meio, rode de novo na MESMA copia: ele retoma a nota ja enviada. Cada copia emite no maximo uma vez.
 * Saida: 0 tudo passou, 1 a NFS-e nao passou, 2 so a cotacao do dolar nao passou.
 *
 * XML, PDF e respostas ficam em saida-homologacao/, nesta copia. Contem dados do cliente: nao publicar.
 *
 * Sao dois processos: o init.php do WHMCS ja carrega classes da versao instalada, com os mesmos nomes. O
 * primeiro so le o certificado e a configuracao e os passa pela entrada padrao ao segundo, que usa esta copia.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Somente via linha de comando.\n");
}
umask(0077);

$opts      = getopt('', ['fatura:', 'com-ibscbs', 'whmcs:', 'segundo-processo']);
$invoiceId = (int)($opts['fatura'] ?? 0);
// Nao usar o nome $whmcs: o init.php troca essa variavel global por um objeto.
$pastaWhmcs = realpath((string)($opts['whmcs'] ?? ''));
if ($invoiceId <= 0 || !$pastaWhmcs || !is_file("$pastaWhmcs/init.php")) {
    fwrite(STDERR, "Informe --whmcs=/caminho/do/whmcs e --fatura=ID.\n");
    exit(1);
}

$saida = dirname(__DIR__) . '/saida-homologacao';
if (str_starts_with(__DIR__ . '/', $pastaWhmcs . '/') || (!is_dir($saida) && !mkdir($saida, 0700))) {
    fwrite(STDERR, "Coloque esta copia fora da pasta do WHMCS, com permissao de escrita.\n");
    exit(1);
}
require_once __DIR__ . '/homologacao.php';

// Erros vao para saida-homologacao/erros.log: na tela poderiam mostrar dados do cliente ou a senha.
$semErroNaTela = ['display_errors' => '0', 'log_errors' => '1', 'error_log' => "$saida/erros.log", 'zend.exception_ignore_args' => '1'];
$parar = function (Throwable $e) use ($saida): void {
    registrarErro($saida, $e);
    fwrite(STDERR, "PAROU antes do fim. Detalhe em $saida/erros.log (pode conter dados do cliente).\n");
    exit(1);
};

if (!isset($opts['segundo-processo'])) {
    $aplicar = function () use ($semErroNaTela): void {
        foreach ($semErroNaTela as $nome => $valor) {
            ini_set($nome, $valor);
        }
    };
    $aplicar();
    try {
        require_once $pastaWhmcs . '/init.php';
        $aplicar(); // o init.php pode ter mudado
        require_once $pastaWhmcs . '/modules/addons/nfse_nacional/lib/CertManager.php';
        $cfg  = WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', 'nfse_nacional')->pluck('value', 'setting')->toArray();
        $cert = new CertManager($cfg);
        if (!$cert->isReady()) {
            throw new RuntimeException('Certificado indisponivel no WHMCS');
        }
        $dados = json_encode(['cfg' => $cfg, 'pfx' => realpath($cert->getCertPath()), 'senha' => $cert->getPassword()], JSON_THROW_ON_ERROR);
        $cmd   = [PHP_BINARY];
        foreach ($semErroNaTela as $nome => $valor) {
            array_push($cmd, '-d', "$nome=\"$valor\"");
        }
        array_push($cmd, __FILE__, '--segundo-processo', "--whmcs=$pastaWhmcs", "--fatura=$invoiceId");
        if (isset($opts['com-ibscbs'])) {
            $cmd[] = '--com-ibscbs';
        }
        $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        if (!is_resource($p)) {
            throw new RuntimeException('Nao foi possivel iniciar o segundo processo');
        }
        fwrite($pipes[0], $dados);
        fclose($pipes[0]);
        $codigo = proc_close($p);
    } catch (Throwable $e) {
        $parar($e);
    }
    exit($codigo);
}

try {
    $dados = json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    define('WHMCS', true);
    define('ROOTDIR', $pastaWhmcs);

    // Banco do WHMCS so para leitura, sem init.php.
    require_once $pastaWhmcs . '/vendor/autoload.php';
    (function () use ($pastaWhmcs) {
        require $pastaWhmcs . '/configuration.php';
        $db = new Illuminate\Database\Capsule\Manager();
        $db->addConnection([
            'driver' => 'mysql', 'host' => $db_host, 'port' => ($db_port ?? '') ?: 3306, 'database' => $db_name,
            'username' => $db_username, 'password' => $db_password,
            'charset' => ($mysql_charset ?? '') ?: 'utf8', 'collation' => null, 'prefix' => '',
        ]);
        $db->setAsGlobal();
        $db->getConnection()->statement('SET SESSION TRANSACTION READ ONLY');
    })();
    class_alias('Illuminate\Database\Capsule\Manager', 'WHMCS\Database\Capsule');

    $lib = dirname(__DIR__) . '/modules/addons/nfse_nacional/lib';
    require_once $lib . '/NfseService.php';
    require_once $lib . '/NfseDiagnostico.php';

    $cfg = array_merge($dados['cfg'], ['ambiente' => 'Producao Restrita (Testes)', 'storage_path' => $saida]); // nunca envia para producao
    if (!openssl_pkcs12_read((string)file_get_contents($dados['pfx']), $certs, $dados['senha'])) {
        throw new RuntimeException('Nao foi possivel ler o certificado');
    }
    $api  = new NfseApiClient($cfg['ambiente'], $dados['pfx'], $dados['senha']);
    $nfse = executarHomologacao($cfg, $certs, $api, $invoiceId, isset($opts['com-ibscbs']), $saida);

    $cotacao = false;
    try {
        $c = (new NfsePtax())->venda(NfseXmlBuilder::momentoEmissao());
        echo "Dolar no Banco Central: R$ {$c['taxa']} em {$c['data']}\n";
        $cotacao = true;
    } catch (NfsePtaxException $e) {
        registrarErro($saida, $e);
        echo "Dolar no Banco Central: sem acesso. Faturas em dolar seriam recusadas.\n";
    }
} catch (Throwable $e) {
    $parar($e);
}
echo 'RESULTADO NFS-e: ' . ($nfse ? 'PASSOU' : 'NAO PASSOU') . "\n";
echo 'RESULTADO cotacao do dolar: ' . ($cotacao ? 'PASSOU' : 'NAO PASSOU') . "\n";
exit($nfse ? ($cotacao ? 0 : 2) : 1);
