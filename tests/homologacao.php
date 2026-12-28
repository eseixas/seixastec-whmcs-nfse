<?php
// Usado por emitir_teste_restrita.php: emite, consulta e cancela UMA NFS-e em Producao Restrita.

/** Codigos da SEFIN (E0001, cStat 204). O texto das mensagens pode citar o cliente e fica so nos arquivos. */
function codigosSefin(string $erro): array
{
    preg_match_all('/(?:^|\| )([A-Z]{1,3}\d{2,5}|cStat \d+)(?=:)/', $erro, $m);
    return $m[1];
}

/** Detalhe do erro em arquivo, sem pilha de chamadas: ela poderia conter a senha do certificado. */
function registrarErro(string $saida, Throwable $e): void
{
    file_put_contents("$saida/erros.log", date('c ') . get_class($e) . ': ' . $e->getMessage()
        . ' em ' . basename($e->getFile()) . ':' . $e->getLine() . "\n", FILE_APPEND);
}

/**
 * $cfg ja vem com o ambiente de testes e com storage_path fora do WHMCS, onde ficam XML, PDF e respostas.
 * Mostra so etapa, codigos e orientacao: os dados do cliente ficam nos arquivos de $saida.
 *
 * A DPS e gravada antes do envio. Com uma DPS gravada, mesmo recusada, uma nova execucao so consulta
 * essa DPS e retoma dali: cada copia emite no maximo uma vez.
 */
function executarHomologacao(array $cfg, array $certs, NfseApiClient $api, int $invoiceId, bool $comIbsCbs, string $saida): bool
{
    $trava = fopen("$saida/.trava", 'c');
    if (!$trava || !flock($trava, LOCK_EX | LOCK_NB)) {
        echo "PAROU: outro teste esta em andamento nesta pasta. Nada foi enviado.\n";
        return false;
    }
    $etapa = 'Preparacao';
    try {
        return etapasHomologacao($cfg, $certs, $api, $invoiceId, $comIbsCbs, $saida, $etapa);
    } catch (Throwable $e) {
        registrarErro($saida, $e);
        echo "PAROU na etapa: $etapa. Detalhe em $saida/erros.log (pode conter dados do cliente).\n";
        return false;
    } finally {
        flock($trava, LOCK_UN);
    }
}

function etapasHomologacao(array $cfg, array $certs, NfseApiClient $api, int $invoiceId, bool $comIbsCbs, string $saida, string &$etapa): bool
{
    $builder = new NfseXmlBuilder($cfg);
    $signer  = new NfseSigner($certs);
    $gravar  = function (string $arquivo, string $conteudo): void {
        if (file_put_contents($arquivo, $conteudo) !== strlen($conteudo)) {
            throw new RuntimeException("Nao foi possivel gravar $arquivo");
        }
    };
    $resposta = fn(array $r): string => json_encode(
        ['http' => $r['http_code'] ?? null, 'erro' => $r['error'] ?? '', 'corpo' => (string)($r['raw'] ?? '')],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    $mostrar = function (string $nome, bool $ok, array $r = []): bool {
        $codigos = $ok ? [] : codigosSefin((string)($r['error'] ?? ''));
        echo str_pad($nome, 34) . ($ok ? 'OK' : 'FALHOU') . (isset($r['http_code']) ? ' (HTTP ' . (int)$r['http_code'] . ')' : '')
            . ($codigos ? ' ' . implode(', ', $codigos) : '') . "\n";
        return $ok;
    };

    $arquivoDps = "$saida/dps.xml"; // nome fixo: uma copia, uma DPS
    $retomada   = file_exists($arquivoDps);
    $emissao    = null;
    if ($retomada) {
        $assinado = (string)file_get_contents($arquivoDps);
        echo "Retomando a DPS ja gravada. Nenhuma outra sera emitida.\n";
    } else {
        $svc     = new NfseService($cfg);
        $privado = function (string $metodo, $arg) use ($svc) {
            $m = new ReflectionMethod($svc, $metodo);
            $m->setAccessible(true);
            return $m->invoke($svc, $arg);
        };
        $invoice = $privado('getInvoice', $invoiceId);
        $client  = $invoice ? $privado('getClient', (int)$invoice['userid']) : null;
        if (!$client || !NfseXmlBuilder::isClienteBrasileiro($client) || $client['moeda'] !== 'BRL') {
            echo "PAROU: use uma fatura em real de cliente no Brasil. Nada foi enviado.\n";
            return false;
        }
        $client['email'] = $client['phonenumber'] = ''; // o teste nao pode gerar contato com o cliente

        $nDps = 900000000 + (time() % 90000000); // faixa alta: nao colide com a numeracao real
        $xml = $builder->buildDps($invoice, $client, $nDps);
        if ($comIbsCbs && strpos($xml, '<IBSCBS>') === false) {
            $xml = str_replace('</infDPS>', $builder->buildIbsCbsXml() . '</infDPS>', $xml);
        }
        if (strpos($xml, '<tpAmb>2</tpAmb>') === false) {
            echo "PAROU: a DPS nao esta marcada como teste. Nada foi enviado.\n";
            return false;
        }
        preg_match('/<infDPS\s[^>]*Id="([^"]+)"/', $xml, $m);
        $assinado = $signer->sign($xml, '#' . $m[1]);
        // Modo x: falha se o arquivo ja existir. A partir daqui esta copia nao emite outra.
        $f = fopen($arquivoDps, 'x');
        if (!$f || fwrite($f, $assinado) !== strlen($assinado) || !fclose($f)) {
            throw new RuntimeException('Nao foi possivel gravar a DPS');
        }
    }
    if (!preg_match('/<infDPS\s[^>]*Id="([^"]+)"/', $assinado, $m)) {
        throw new RuntimeException('DPS gravada sem identificacao');
    }
    $idDps = $m[1];
    echo "DPS $idDps, IBS/CBS " . (strpos($assinado, '<IBSCBS>') !== false ? 'sim' : 'nao') . "\n";

    if (!$retomada) {
        $etapa   = 'Emissao';
        $emissao = $api->emitir($assinado, $cfg['cnpj']);
        $gravar($saida . '/emissao.json', $resposta($emissao));
        $mostrar('Emissao', $emissao['success'], $emissao);
    }
    $etapa    = 'Consulta pela DPS';
    $consulta = $api->consultarPorIdDps($idDps, $assinado);
    $gravar($saida . '/consulta.json', $resposta($consulta));
    $ok   = $mostrar('Consulta pela DPS', $consulta['success'], $consulta);
    $nota = !empty($emissao['success']) ? $emissao : ($consulta['success'] ? $consulta : null);
    if ($nota === null) {
        echo "ATENCAO: o envio nao foi confirmado e a situacao da nota segue incerta. Detalhe em $saida/emissao.json\n";
        echo "Rodar de novo so consulta esta DPS. Outra emissao exige copia nova, depois de conferir que esta nao virou nota.\n";
        return false;
    }
    $chave = substr($nota['chave_acesso'], 3);
    $gravar($saida . '/autorizada.xml', $nota['nfse_xml']);
    echo "Nota {$nota['numero_nfse']}, chave $chave\n";

    $etapa = 'Consulta pela chave';
    $r     = $api->consultarPorChave($chave);
    $ok    = $mostrar('Consulta pela chave', $r['success'], $r) && $ok;

    $etapa  = 'Cancelamento';
    $estado = $api->consultarCancelamento($chave); // true = cancelada, false = sem evento, null = sem resposta clara
    if ($estado === false) {
        $mostrar('Consulta antes de cancelar', true);
        $pedido = $signer->signCancelamento($builder->buildCancelamento($nota['numero_nfse'], $chave, $nota['n_dfse'] ?? ''));
        $gravar($saida . '/cancelamento.xml', $pedido);
        $r = $api->cancelar($pedido, $chave);
        $gravar($saida . '/cancelamento.json', $resposta($r));
        $mostrar('Cancelamento', $r['success'], $r);
        $estado = $api->consultarCancelamento($chave);
        $ok     = $mostrar('Consulta do cancelamento', $estado === true) && $ok;
        if ($estado !== true) {
            echo "ATENCAO: cancelamento nao confirmado. Rode de novo para conferir esta mesma nota.\n";
        }
    } elseif ($estado === true) {
        echo "A nota ja estava cancelada. Nenhum pedido foi enviado agora.\n";
        // So vale como teste do cancelamento se o pedido saiu deste roteiro, em execucao anterior.
        $ok = $mostrar('Cancelamento por este roteiro', is_file($saida . '/cancelamento.xml')) && $ok;
    } else {
        $ok = $mostrar('Consulta antes de cancelar', false);
        echo "ATENCAO: consulta sem resposta clara, nenhum cancelamento enviado. Rode de novo para retomar esta nota.\n";
    }

    $etapa = 'PDF';
    $pdf   = (new NfsePdfGenerator($cfg))->render((object)['status' => $estado === true ? 'cancelada' : 'emitida'], $nota['nfse_xml']);
    $gravar($saida . '/danfse.pdf', $pdf);
    return $mostrar('PDF com Liberation Sans', substr_count($pdf, '/FontFile2') === 2) && $ok;
}
