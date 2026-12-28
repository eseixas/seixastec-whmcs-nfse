<?php
// Respostas simuladas da SEFIN para as validacoes de sucesso do NfseApiClient.
require_once dirname(__DIR__) . '/modules/addons/nfse_nacional/lib/NfseApiClient.php';

class FakeSefinClient extends NfseApiClient
{
    public array $respostas = [];
    public array $chamadas = [];
    protected function callDirect($method, $endpoint, $body, $contentType, $isGzip = false)
    {
        $this->chamadas[] = $method . ' ' . $endpoint;
        [$http, $corpo] = array_shift($this->respostas);
        return $this->parseResponse($corpo, $http);
    }
}

$chave  = '310620025' . '55679398000126' . str_repeat('1', 22) . 'AB1C7';
$idDps  = 'DPS310620025567939800012600900000000000000501';
$nfse   = '<NFSe><infNFSe Id="NFS' . $chave . '"><nNFSe>765</nNFSe><nDFSe>99</nDFSe>'
        . '<DPS><infDPS Id="' . $idDps . '"/></DPS></infNFSe></NFSe>';
$gz     = fn(string $x) => base64_encode(gzencode($x));
$okNfse = json_encode(['chaveAcesso' => $chave, 'nfseXmlGZipB64' => $gz($nfse)]);
$api    = fn(array $r) => tap(new FakeSefinClient('Producao', '', ''), $r);
$dpsEnv = '<DPS><infDPS Id="' . $idDps . '"/></DPS>';
function tap(FakeSefinClient $c, array $r): FakeSefinClient { $c->respostas = $r; return $c; }

// Falso sucesso na emissao
foreach (['corpo vazio' => '', 'HTML' => '<html/>', 'base64 invalido' => '{"nfseXmlGZipB64":"!!!"}',
          'so chave' => '{"chaveAcesso":"123"}', 'JSON escalar' => '"erro"',
          'NFS-e truncada' => json_encode(['nfseXmlGZipB64' => $gz('<NFSe><infNFSe Id="NFS' . $chave . '">')]),
          'NFS-e sem numero' => json_encode(['nfseXmlGZipB64' => $gz('<NFSe><infNFSe Id="NFS' . $chave . '"></infNFSe></NFSe>')]), 'XML sem infNFSe' => json_encode(['nfseXmlGZipB64' => $gz('<x/>')])] as $caso => $corpo) {
    $r = $api([[200, $corpo]])->emitir($dpsEnv, '1');
    check($r['success'] === false, "emissao com HTTP 200 e $caso nao conta como emitida");
}
$r = $api([[201, $okNfse]])->emitir($dpsEnv, '1');
check($r['success'] && $r['chave_acesso'] === 'NFS' . $chave && $r['numero_nfse'] === '765' && $r['n_dfse'] === '99',
    'emissao valida devolve chave, numero e nDFSe');
$r = $api([[201, $okNfse]])->emitir('<DPS><infDPS Id="DPS0000"/></DPS>', '1');
check($r['success'] === false, 'emissao recusa NFS-e de outra DPS');

// Recuperacao pela DPS: GET /dps/{id} -> chave -> GET /nfse/{chave}
$c = $api([[200, json_encode(['idDps' => $idDps, 'chaveAcesso' => $chave])], [200, $okNfse]]);
$r = $c->consultarPorIdDps($idDps);
check($c->chamadas === ['GET https://sefin.nfse.gov.br/v2/dps/' . substr($idDps, 3), 'GET https://sefin.nfse.gov.br/v2/nfse/' . $chave],
    'consulta da DPS usa /dps/{id sem o prefixo DPS} e depois /nfse/{chave}');
check($r['success'] && $r['numero_nfse'] === '765', 'consulta da DPS recupera a NFS-e');
$r = $api([[200, json_encode(['chaveAcesso' => $chave])], [200, $okNfse]])->consultarPorIdDps('DPS9999');
check($r['success'] === false && empty($r['chave_acesso']) && empty($r['nfse_xml']), 'consulta da DPS recusa NFS-e de outra DPS sem devolver a chave');
$r = $api([[200, '<html/>']])->consultarPorIdDps($idDps);
check($r['success'] === false, 'consulta da DPS recusa resposta sem chave');

// Cancelamento
$ns = 'xmlns="http://www.sped.fazenda.gov.br/nfse"';
$evt = fn(string $ch, string $tipo) => '<evento ' . $ns . ' versao="1.02"><infEvento Id="EVT"><nSeqEvento>1</nSeqEvento>'
    . '<pedRegEvento versao="1.02"><infPedReg Id="PRE"><chNFSe>' . $ch . '</chNFSe><' . $tipo . '><xDesc>x</xDesc></' . $tipo . '>'
    . '</infPedReg></pedRegEvento></infEvento></evento>';
$evento = $evt($chave, 'e101101');
$r = $api([[201, json_encode(['eventoXmlGZipB64' => $gz($evento)])]])->cancelar('<pedRegEvento/>', 'NFS' . $chave);
check($r['success'] && $r['evento_xml'] === $evento, 'cancelamento so conta com o evento devolvido');
foreach (['corpo vazio' => '', 'HTML' => '<html/>', 'evento de outra nota' => json_encode(['eventoXmlGZipB64' => $gz($evt(str_repeat('9', 50), 'e101101'))]),
          'outro tipo de evento' => json_encode(['eventoXmlGZipB64' => $gz($evt($chave, 'e105102'))]),
          'evento truncado' => json_encode(['eventoXmlGZipB64' => $gz(substr($evento, 0, -20))]),
          'JSON escalar' => 'true'] as $caso => $corpo) {
    $r = $api([[200, $corpo]])->cancelar('<pedRegEvento/>', 'NFS' . $chave);
    check($r['success'] === false, "cancelamento com HTTP 200 e $caso nao conta como cancelado");
}
$r = $api([[400, json_encode(['erro' => ['Codigo' => 'E0840', 'Descricao' => 'Prazo expirado']])]])->cancelar('<pedRegEvento/>', 'NFS' . $chave);
check($r['success'] === false && $r['error'] === 'E0840: Prazo expirado', 'erro singular da SEFIN vira mensagem legivel');

// Identidade do documento devolvido
$outra = str_repeat('2', 50);
$r = $api([[200, $okNfse]])->consultarPorChave($outra);
check($r['success'] === false && empty($r['nfse_xml']), 'consulta por chave recusa nota de outra chave');
$c = $api([[200, $okNfse]]);
$r = $c->consultarPorChave('NFS' . $chave);
check($r['success'] && $c->chamadas === ['GET https://sefin.nfse.gov.br/v2/nfse/' . $chave],
    'consulta por chave tira o prefixo NFS antes de montar a URL');
$r = $api([[200, gzencode($nfse)]])->consultarPorChave($chave);
check($r['success'] && $r['numero_nfse'] === '765', 'consulta por chave aceita XML direto (gzip)');
$r = $api([[200, $nfse]])->consultarPorChave($chave);
check($r['success'] && $r['numero_nfse'] === '765', 'consulta por chave aceita XML direto');
$doisPed = '<evento><infEvento><pedRegEvento><infPedReg><chNFSe>' . $chave . '</chNFSe><e105102/></infPedReg>'
         . '<infPedReg><chNFSe>' . $outra . '</chNFSe><e101101/></infPedReg></pedRegEvento></infEvento></evento>';
$r = $api([[201, json_encode(['eventoXmlGZipB64' => $gz($doisPed)])]])->cancelar('<pedRegEvento/>', 'NFS' . $chave);
check($r['success'] === false, 'cancelamento exige chave e e101101 no mesmo infPedReg');
$falsa = '<NFSe><infNFSe Id="NFS' . $chave . '"><nNFSe>765</nNFSe><!-- Id="' . $idDps . '" -->'
       . '<DPS><infDPS Id="DPS0000"/></DPS></infNFSe></NFSe>';
$r = $api([[200, json_encode(['chaveAcesso' => $chave])], [200, json_encode(['nfseXmlGZipB64' => $gz($falsa)])]])->consultarPorIdDps($idDps);
check($r['success'] === false, 'consulta da DPS compara o infDPS/@Id, nao texto solto');
foreach (['corpo vazio' => '', 'gzip quebrado' => "\x1f\x8b\x00"] as $caso => $corpo) {
    $r = $api([[200, $corpo]])->consultarPorChave($chave);
    check($r['success'] === false, "consulta por chave com $caso falha sem erro fatal");
}
$duas = '<NFSe><infNFSe Id="NFS' . $chave . '"><nNFSe>765</nNFSe><DPS><infDPS Id="DPS0000"/></DPS></infNFSe>'
      . '<infNFSe Id="NFS' . $outra . '"><DPS><infDPS Id="' . $idDps . '"/></DPS></infNFSe></NFSe>';
$r = $api([[201, json_encode(['nfseXmlGZipB64' => $gz($duas)])]])->emitir($dpsEnv, '1');
check($r['success'] === false, 'emissao recusa resposta com duas infNFSe');

// Recuperacao confere valor e tomador; XML direto com HTTP de erro nao conta
$dpsCompleta = fn(string $v, string $cnpj) => '<DPS><infDPS Id="' . $idDps . '"><toma><CNPJ>' . $cnpj . '</CNPJ></toma>'
    . '<valores><vServPrest><vServ>' . $v . '</vServ></vServPrest></valores></infDPS></DPS>';
$nfseCompleta = '<NFSe><infNFSe Id="NFS' . $chave . '"><nNFSe>765</nNFSe>' . $dpsCompleta('100.00', '11222333000181') . '</infNFSe></NFSe>';
$okComp = json_encode(['nfseXmlGZipB64' => $gz($nfseCompleta)]);
$r = $api([[200, json_encode(['chaveAcesso' => $chave])], [200, $okComp]])->consultarPorIdDps($idDps, $dpsCompleta('100.00', '11222333000181'));
check($r['success'], 'recuperacao aceita DPS com mesmo valor e tomador');
$r = $api([[200, json_encode(['chaveAcesso' => $chave])], [200, $okComp]])->consultarPorIdDps($idDps, $dpsCompleta('250.00', '11222333000181'));
check($r['success'] === false, 'recuperacao recusa DPS com outro valor');
$r = $api([[200, json_encode(['chaveAcesso' => $chave])], [200, $okComp]])->consultarPorIdDps($idDps, $dpsCompleta('100.00', '99888777000166'));
check($r['success'] === false, 'recuperacao recusa DPS com outro tomador');
$r = $api([[500, $nfse]])->consultarPorChave($chave);
check($r['success'] === false, 'XML direto com HTTP 500 nao conta como consulta');

$listaEvento = fn($xml) => json_encode(['eventos'=>[['arquivoXml'=>base64_encode($gz($xml))]]]);
foreach ([
    [200, $listaEvento($evento), true],
    [200, $listaEvento($evt($outra, 'e101101')), null],
    [200, $listaEvento($evt($chave, 'e105102')), null],
    [200, $listaEvento($doisPed), null],
    [404, '<html/>', null],
    [404, '{"erro":{"Codigo":"ausente"}}', false],
    [404, '{"message":"Not Found"}', null],
    [404, '{}', null],
    [500, $listaEvento($evento), null],
] as [$http,$body,$esperado]) {
    check($api([[$http,$body]])->consultarCancelamento($chave) === $esperado, 'consulta evento HTTP '.$http);
}

// Sem evento de cancelamento: campos da resposta real (Producao Restrita, 28/12/2026), com valores de exemplo
$semEvento = fn(array $troca = []) => json_encode($troca + ['tipoAmbiente' => 1, 'versaoAplicativo' => '1.0', 'dataHoraProcessamento' => '2026-12-28T00:20:00.1234567-03:00']);
foreach ([
    'producao com ambiente 1'      => ['Producao', 404, $semEvento(), false],
    'homologacao com ambiente 2'   => ['Producao Restrita (Testes)', 404, $semEvento(['tipoAmbiente' => 2]), false],
    'producao com ambiente 2'      => ['Producao', 404, $semEvento(['tipoAmbiente' => 2]), null],
    'homologacao com ambiente 1'   => ['Producao Restrita (Testes)', 404, $semEvento(), null],
    'ambiente 0 e data falsa'      => ['Producao', 404, $semEvento(['tipoAmbiente' => 0, 'dataHoraProcessamento' => false]), null],
    'ambiente verdadeiro'          => ['Producao', 404, $semEvento(['tipoAmbiente' => true]), null],
    'data vazia e mensagem'        => ['Producao', 404, $semEvento(['dataHoraProcessamento' => '', 'message' => 'Not Found']), null],
    'mensagem a mais'              => ['Producao', 404, $semEvento(['message' => 'Not Found']), null],
    'lista de eventos'             => ['Producao', 404, $semEvento(['eventos' => []]), null],
    'data impossivel'              => ['Producao', 404, $semEvento(['dataHoraProcessamento' => '2026-02-31T00:20:00-03:00']), null],
    'hora impossivel'              => ['Producao', 404, $semEvento(['dataHoraProcessamento' => '2026-12-28T24:00:00-03:00']), null],
    'fuso +99:99'                  => ['Producao', 404, $semEvento(['dataHoraProcessamento' => '2026-12-28T00:20:00+99:99']), null],
    'fuso -03:60'                  => ['Producao', 404, $semEvento(['dataHoraProcessamento' => '2026-12-28T00:20:00-03:60']), null],
    'fuso +14:01'                  => ['Producao', 404, $semEvento(['dataHoraProcessamento' => '2026-12-28T00:20:00+14:01']), null],
    'data em UTC'                  => ['Producao', 404, $semEvento(['dataHoraProcessamento' => '2026-12-28T03:20:00Z']), false],
    'sem versao'                   => ['Producao', 404, '{"tipoAmbiente":1,"dataHoraProcessamento":"2026-12-28T00:20:00-03:00"}', null],
    'versao nula'                  => ['Producao', 404, $semEvento(['versaoAplicativo' => null]), null],
    'versao em branco'             => ['Producao', 404, $semEvento(['versaoAplicativo' => ' ']), null],
    'versao numerica'              => ['Producao', 404, $semEvento(['versaoAplicativo' => 1]), null],
    'sem ambiente'                 => ['Producao', 404, '{"versaoAplicativo":"1.0","dataHoraProcessamento":"2026-12-28T00:20:00-03:00"}', null],
    'sem data'                     => ['Producao', 404, '{"tipoAmbiente":1,"versaoAplicativo":"1.0"}', null],
    'HTTP 200'                     => ['Producao', 200, $semEvento(), null],
    'HTTP 500'                     => ['Producao', 500, $semEvento(), null],
] as $caso => [$ambiente, $http, $corpo, $esperado]) {
    $c = tap(new FakeSefinClient($ambiente, '', ''), [[$http, $corpo]]);
    check($c->consultarCancelamento($chave) === $esperado, "consulta sem evento: $caso");
}
