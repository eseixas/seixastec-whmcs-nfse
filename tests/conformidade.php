<?php

// Incluido por tests/run.php: exterior, municipio do tomador, CNPJ alfanumerico e DANFSe v2.1.
require_once dirname(__DIR__) . '/modules/addons/nfse_nacional/lib/NfseSigner.php';
require_once dirname(__DIR__) . '/modules/addons/nfse_nacional/lib/NfsePdfGenerator.php';
require_once dirname(__DIR__) . '/modules/addons/nfse_nacional/lib/NfseDiagnostico.php';

function erroDps(array $cfg, array $invoice, array $client): string
{
    try {
        (new NfseXmlBuilder($cfg))->buildDps($invoice, $client, 1);
        return '';
    } catch (NfseClienteInvalidoException $e) {
        return $e->getMessage();
    }
}

// --- Cliente no exterior ---
check(str_contains($xmlUs, '</cServ><comExt><mdPrestacao>1</mdPrestacao><vincPrest>0</vincPrest><tpMoeda>790</tpMoeda><vFatura>100.00</vFatura><mecAFComexP>01</mecAFComexP><mecAFComexT>01</mecAFComexT><movTempBens>1</movTempBens><mdic>0</mdic></comExt></serv>'), 'exterior envia comExt na ordem do XSD');
check(str_contains($xmlUs, '<tribISSQN>3</tribISSQN><cPaisResult>US</cPaisResult><tpRetISSQN>1</tpRetISSQN>'), 'exportacao informa o pais do resultado');
$retido = (new NfseXmlBuilder(array_merge($cfgExterior, ['tp_ret_issqn' => 'Retido pelo tomador'])))->buildDps($invoice, $us, 1);
check(str_contains($retido, '<tpRetISSQN>1</tpRetISSQN>'), 'exportacao nunca retem ISS');
check(str_contains($xmlUs, '<endExt><cPais>US</cPais><cEndPost>10001</cEndPost><xCidade>New York</xCidade><xEstProvReg>NY</xEstProvReg></endExt>'), 'endExt completo');
check(!str_contains($xmlBr, 'comExt') && str_contains($xmlBr, '<tribISSQN>1</tribISSQN><tpRetISSQN>'), 'cliente no Brasil nao muda');

$tributavel = (new NfseXmlBuilder(array_merge($cfgExterior, ['exp_trib_issqn' => '1 - Operacao tributavel'])))->buildDps($invoice, $us, 1);
check(str_contains($tributavel, '<tribISSQN>1</tribISSQN><tpRetISSQN>') && str_contains($tributavel, '<comExt>'), 'exterior tributavel mantem comExt e nao informa pais do resultado');

check($exterior->buildIbsCbsXml(true) === '<IBSCBS><valores><trib><CST>410</CST><cClassTrib>410004</cClassTrib></trib></valores></IBSCBS>', 'IBS/CBS do exterior usa a configuracao propria');
$semDh = fn(string $xml): string => preg_replace('#<dhEmi>.*?</dhEmi>#', '', $xml);
check($semDh((new NfseXmlBuilder($cfg + ['exp_clientes_resultado' => '1']))->buildDps($invoice, $us, 1)) === $semDh($xmlUs) && $builder->buildIbsCbsXml(true) === $exterior->buildIbsCbsXml(true),
    'opcoes de exterior nunca salvas seguem a regra de exportacao');
try {
    (new NfseXmlBuilder(array_merge($cfgExterior, ['exp_ibscbs_cst' => ''])))->buildIbsCbsXml(true);
    check(false, 'IBS/CBS do exterior apagado no painel e recusado');
} catch (Exception $e) {
    check(str_contains($e->getMessage(), 'exterior'), 'IBS/CBS do exterior apagado no painel e recusado');
}

foreach (['exp_trib_issqn' => 'Tributacao do ISSQN', 'exp_md_prestacao' => 'Modo de Prestacao', 'exp_mdic' => 'MDIC'] as $chave => $nome) {
    foreach (['Nao configurado', '', '9 - Outro', '3x', '1x', '0x', '3 - Outro texto'] as $valor) {
        check(str_contains(erroDps(array_merge($cfgExterior, [$chave => $valor]), $invoice, $us), $nome), "exterior recusado com $chave = '$valor'");
    }
}
// Pais estrangeiro nao prova exportacao: exige a confirmacao do cliente.
check(str_contains(erroDps($cfg, $invoice, $us), 'nao confirmada'), 'exportacao sem confirmacao do cliente e recusada');
foreach (['', '11', '7,21', '01'] as $lista) {
    check(erroDps(array_merge($cfgExterior, ['exp_clientes_resultado' => $lista]), $invoice, $us) !== '', "cliente 1 fora da lista '$lista' e recusado");
}
foreach (['1;7', '1,', '1 7', 'todos', "1\n2"] as $lista) {
    check(str_contains(erroDps(array_merge($cfgExterior, ['exp_clientes_resultado' => $lista]), $invoice, $us), 'separados por virgula'), 'lista de clientes invalida e recusada: ' . json_encode($lista));
}
check(str_contains(erroDps($cfgExterior, $invoice, array_diff_key($us, ['id' => 1])), 'nao confirmada'), 'cliente sem ID nao e confirmado');
check(str_contains(erroDps(array_merge($cfgExterior, ['exp_md_prestacao' => '2 - Consumo no Brasil']), $invoice, $us), 'nao combina'), 'exportacao com consumo no Brasil e recusada');
check(str_contains(erroDps(array_merge($cfgExterior, ['exp_trib_issqn' => '1', 'exp_clientes_resultado' => '']), $invoice, $us), 'nao confirmada'), 'cClassTrib de exportacao tambem exige confirmacao');

// Toda opcao do painel precisa ser reconhecida pelo builder, e so ela.
$painel = file_get_contents(dirname(__DIR__) . '/modules/addons/nfse_nacional/nfse_nacional.php');
foreach ((new ReflectionClass('NfseXmlBuilder'))->getConstant('OPCOES_EXTERIOR') as $chave => [, $opcoes]) {
    $esperado = 'Nao configurado';
    foreach ($opcoes as $codigo => $texto) {
        $esperado .= ",$codigo - $texto";
    }
    check(preg_match("/'$chave' => \\[.*?'Options'\\s*=> '([^']*)'/s", $painel, $m) === 1 && $m[1] === $esperado, "opcoes do painel iguais as do builder: $chave");
}
$expTributado = array_merge($cfgExterior, ['optante_simples' => 'Nao Optante', 'exp_trib_issqn' => '1', 'exp_ibscbs_cst' => '000', 'exp_ibscbs_cclasstrib' => '000001', 'exp_clientes_resultado' => '']);
foreach (['100101', '100301', '100501'] as $cIndOp) {
    check(str_contains(erroDps($expTributado + ['exp_ibscbs_cindop' => $cIndOp], $invoice, $us), 'cIndOp'), "exterior tributado no domicilio do cliente e recusado: $cIndOp");
}
$xmlExpTrib = (new NfseXmlBuilder($expTributado + ['exp_ibscbs_cindop' => '030101']))->buildDps($invoice, $us, 1);
check(str_contains($xmlExpTrib, '<cIndOp>030101</cIndOp>') && str_contains($xmlExpTrib, '<gIBSCBS/>'), 'exterior tributado no local do prestador e aceito');
check(str_contains(erroDps(array_merge($expTributado, ['exp_ibscbs_cst' => '']), $invoice, $us), 'IBS/CBS'), 'IBS/CBS invalido usa a excecao de validacao');
foreach (['address1' => 'endereco', 'city' => 'cidade', 'state' => 'estado', 'postcode' => 'postal', 'country' => 'pais'] as $campo => $nome) {
    $ruim = $campo === 'country' ? 'USA' : ' ';
    check(str_contains(erroDps($cfgExterior, $invoice, array_merge($us, [$campo => $ruim])), $nome), "exterior recusado sem $campo valido");
}
$semNif = array_merge($us, ['tax_id' => '']);
check(str_contains(erroDps($cfgExterior, $invoice, $semNif), 'NIF'), 'exterior sem NIF e sem motivo e recusado');
$xmlSemNif = (new NfseXmlBuilder($cfgExterior + ['exp_sem_nif' => '2 - Nao exigencia do NIF']))->buildDps($invoice, $semNif, 1);
check(str_contains($xmlSemNif, '<cNaoNIF>2</cNaoNIF>'), 'motivo da falta de NIF vem da configuracao');

foreach (['USD' => 'USD', 'EUR' => 'EUR', '' => 'desconhecida'] as $moeda => $texto) {
    check(str_contains(erroDps($cfgExterior, $invoice, array_merge($us, ['moeda' => (string)$moeda])), $texto), "moeda '$moeda' nao vira real");
}
check(erroDps($cfgExterior, $invoice, $us) === '', 'moeda BRL e aceita');
check(str_contains(erroDps($cfg, $invoice, array_diff_key($br, ['moeda' => 1])), 'desconhecida'), 'moeda ausente nao vira real');

// --- Fatura em dolar: PTAX de venda do dia anterior ---
class PtaxFalsa extends NfsePtax
{
    public string $url = '';
    public function __construct(private ?string $corpo) {}
    protected function baixar(string $url): ?string { $this->url = $url; return $this->corpo; }
}
$linhas = fn(array $l): string => json_encode(['value' => array_map(fn($d, $v) => ['cotacaoCompra' => 1.0, 'cotacaoVenda' => $v, 'dataHoraCotacao' => "$d 13:07:31.1"], array_keys($l), $l)]);
$bcb = $linhas(['2026-12-23' => 5.6568, '2026-12-24' => 5.6779, '2026-12-22' => 5.6635]); // valores publicados pelo Banco Central
$ptax = new PtaxFalsa($bcb);
check($ptax->venda(new DateTime('2026-12-28')) === ['taxa' => 5.6779, 'data' => '2026-12-24'], 'segunda apos feriado e fim de semana usa a ultima cotacao de venda');
check(str_contains($ptax->url, '%2712-13-2026%27') && str_contains($ptax->url, '%2712-27-2026%27'), 'consulta termina no dia anterior');
check((new PtaxFalsa($bcb))->venda(new DateTime('2026-12-24'))['data'] === '2026-12-23', 'cotacao do proprio dia nao e usada');
foreach (['2026-12-29 00:05' => ['2026-12-29 00:00', '2026-12-28'], '2026-12-29 00:15' => ['2026-12-29 00:05', '2026-12-28'],
    '2026-12-28 23:59' => ['2026-12-28 23:49', '2026-12-24'], '2027-01-01 00:03' => ['2027-01-01 00:00', '2026-12-31']] as $relogio => [$informado, $cotacao]) {
    $emissao = NfseXmlBuilder::momentoEmissao(strtotime("$relogio -03:00"));
    $taxa = (new PtaxFalsa($linhas(['2026-12-24' => 5.6, '2026-12-28' => 5.7, '2026-12-29' => 5.8, '2026-12-31' => 5.9])))->venda($emissao);
    check($emissao->format('Y-m-d H:i P') === "$informado -03:00" && $taxa['data'] === $cotacao, "as $relogio a nota informa $informado e usa a cotacao de $cotacao");
}
foreach (['sem resposta' => null, 'pagina de bloqueio' => '<html>', 'lista vazia' => '{"value":[]}', 'cotacao antiga' => $linhas(['2026-11-01' => 5.5]),
    'cotacao zerada' => $linhas(['2026-12-24' => 0]), 'cotacao infinita' => '{"value":[{"cotacaoVenda":1e999,"dataHoraCotacao":"2026-12-24 13:00:00"}]}', 'formato inesperado' => '{"value":["x"]}'] as $caso => $corpo) {
    try {
        (new PtaxFalsa($corpo))->venda(new DateTime('2026-12-28'));
        check(false, "PTAX recusada: $caso");
    } catch (NfsePtaxException $e) {
        check(true, "PTAX recusada: $caso");
    }
}
try {
    (new PtaxFalsa($linhas(['2026-02-30' => 5.5])))->venda(new DateTime('2026-03-03'));
    check(false, 'PTAX recusada: data inexistente');
} catch (NfsePtaxException $e) {
    check(true, 'PTAX recusada: data inexistente');
}
$usd = ['moeda' => 'USD'] + $us;
$fatUsd = ['total' => 567.79, 'cambio' => ['valor' => 100.0, 'taxa' => 5.6779, 'data' => '2026-12-24', 'emissao' => new DateTimeImmutable('2026-12-28 00:05:00-03:00')]] + $invoice;
$xmlUsd = $exterior->buildDps($fatUsd, $usd, 1);
check(str_contains($xmlUsd, '<tpMoeda>220</tpMoeda><vFatura>100.00</vFatura>') && str_contains($xmlUsd, '<vServ>567.79</vServ>'), 'nota leva reais no servico e dolar na fatura');
check(str_contains($xmlUsd, '<dhEmi>2026-12-28T00:05:00-03:00</dhEmi>') && str_contains($xmlUsd, '<dCompet>2026-12-28</dCompet>'), 'competencia e a mesma usada na cotacao');
check(str_contains($xmlUsd, 'Plano Cloud | Valor original: US$ 100,00. Convertido pela PTAX de venda de 24/12/2026: R$ 5,6779.</xDescServ>'), 'descricao informa a conversao');
$longa = ['items' => [['description' => str_repeat('á', 3000)]]] + $fatUsd;
check(mb_strlen($exterior->buildDiscriminacao($longa), 'UTF-8') === 2000 && str_ends_with($exterior->buildDiscriminacao($longa), '5,6779.'), 'conversao cabe na descricao longa');
$brUsd = (new NfseXmlBuilder($cfg))->buildDps($fatUsd, ['moeda' => 'USD'] + $br, 1);
check(!str_contains($brUsd, 'comExt') && str_contains($brUsd, '<vServ>567.79</vServ>'), 'cliente no Brasil com fatura em dolar e convertido, sem comercio exterior');
check($exterior->exportacaoDeServico($us) && !$exterior->exportacaoDeServico($br), 'ISS zerado apenas na exportacao');

// --- Municipio do tomador ---
foreach ([['Sete Lagoas', 'MG', '3167202'], ['VILA VELHA', 'es', '3205200'], ['São João del Rei', 'MG', '3162500'], ['Ji Parana', 'RO', '1100122'], ["Alta Floresta D'Oeste", 'RO', '1100015']] as [$cidade, $uf, $codigo]) {
    check(NfseMunicipios::codigo($cidade, $uf) === $codigo, "IBGE de $cidade/$uf");
}
foreach ([['Cidade Inexistente', 'MG'], ['Belo Horizonte', 'SP'], ['', '']] as [$cidade, $uf]) {
    $erro = erroDps($cfg, $invoice, array_merge($br, ['city' => $cidade, 'state' => $uf]));
    check(str_contains($erro, 'nao identificado') && str_contains($erro, 'Cliente LTDA'), "municipio '$cidade/$uf' recusado, sem usar o do prestador");
}
$cepCache = NfseStorage::cacheDir($cfg) . '/viacep_ibge.json';
@mkdir(dirname($cepCache), 0700, true);
file_put_contents($cepCache, json_encode([
    '30110000' => ['ibge' => '3167202', 'expires_at' => time() + 60],
    '99999999' => ['ibge' => null, 'inexistente' => true, 'expires_at' => time() + 60],
]));
$semCidade = array_merge($br, ['city' => 'X', 'postcode' => '30110-000']);
check(str_contains((new NfseXmlBuilder($cfg))->buildDps($invoice, $semCidade, 1), '<cMun>3167202</cMun><CEP>30110000</CEP>'), 'municipio vem do CEP quando ele e conhecido');
check(erroDps($cfg, $invoice, array_merge($semCidade, ['postcode' => '99999-999'])) !== '', 'CEP inexistente e cidade desconhecida recusam');
unlink($cepCache);

// --- CNPJ alfanumerico (exemplo publicado pela Receita: 12.ABC.345/01DE-35) ---
check(NfseDocumento::cnpjValido('12ABC34501DE35') && NfseDocumento::cnpjValido('11222333000181'), 'digito verificador alfanumerico e numerico');
check(!NfseDocumento::cnpjValido('12ABC34501DE36') && !NfseDocumento::cnpjValido('12ABC34501DEAB'), 'digito verificador errado e recusado');
foreach ([
    ['12.abc.345/01de-35', 'cnpj:12ABC34501DE35'], ['CNPJ: 11.222.333/0001-81', 'cnpj:11222333000181'], ['CPF 123.456.789-01', 'cpf:12345678901'],
    ['12.ABC.345/01DE-36', 'invalido:'], ['11.222.333/0001-82', 'invalido:'], ['Documento: 11.222.333/0001-81', 'cnpj:11222333000181'],
    ['CNPJ: 12.ABC.345/01DE-35', 'cnpj:12ABC34501DE35'], ['Documento 123.456.789-01', 'cpf:12345678901'], ['12ABC3450189012', 'invalido:'],
    // Letras do CNPJ nunca sao descartadas como rotulo.
    ['ABC12345678923', 'cnpj:ABC12345678923'], ['ABC 12345678923', 'cnpj:ABC12345678923'], ['Documento: ABC 12345678923', 'cnpj:ABC12345678923'],
    ['CNPJ: ABC 12345678924', 'invalido:'], ['ABC 12345678924', 'invalido:'], ['Documento: ABC 12345678924', 'invalido:'], ['ABC: 12345678924', 'invalido:'],
    ['CP.F12.345/0001-31', 'cnpj:CPF12345000131'], ['CPF12345000131', 'cnpj:CPF12345000131'], ['CNPJ: CPF12345000131', 'cnpj:CPF12345000131'],
    ['CNPJ: CPF12345000199', 'invalido:'], ['CPF12345000199', 'invalido:'], ['CPF: 123.450.001-31', 'cpf:12345000131'],
    ['CNPJ: 123.456.789-01', 'invalido:'], ['CPF/CNPJ: 123.456.789-01', 'cpf:12345678901'], ['CPF ou CNPJ: 11.222.333/0001-81', 'cnpj:11222333000181'],
    ['Documento: CNPJ nº 11.222.333/0001-81', 'cnpj:11222333000181'], ['NAOINFORMADO12', 'invalido:'], ['', 'invalido:'],
] as [$entrada, $esperado]) {
    check(implode(':', NfseDocumento::identificar($entrada)) === $esperado, "documento '$entrada'");
}
check(NfseDocumento::formatar('12ABC34501DE35') === '12.ABC.345/01DE-35', 'mascara do CNPJ alfanumerico');
$alfa = new NfseXmlBuilder(array_merge($cfg, ['cnpj' => '12.abc.345/01de-35']));
$xmlAlfa = $alfa->buildDps($invoice, array_merge($br, ['tax_id' => '12.ABC.345/01DE-35']), 1);
check(str_contains($xmlAlfa, 'Id="DPS3106200212ABC34501DE3500002000000000000001"') && substr_count($xmlAlfa, '<CNPJ>12ABC34501DE35</CNPJ>') === 2, 'DPS com CNPJ alfanumerico no Id, prestador e tomador');
// Qualquer CNPJ valido e reconhecido em todas as formas aceitas; com um digito trocado, nenhuma vira outro documento.
mt_srand(1);
$falhas = [];
for ($i = 0; $i < 3000; $i++) {
    $raiz = ['', 'CPF', 'CNPJ', 'DOCUMENTO', 'OU', 'N', 'ABC'][$i % 7];
    while (strlen($raiz) < 12) {
        $raiz .= '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'[mt_rand(0, $i % 2 ? 9 : 35)];
    }
    for ($dv = 0; $dv < 100 && !NfseDocumento::cnpjValido($raiz . sprintf('%02d', $dv)); $dv++);
    if ($dv === 100) {
        $falhas[] = "nenhum DV aceito para $raiz";
        continue;
    }
    foreach ([[$dv, 'cnpj:' . $raiz . sprintf('%02d', $dv)], [($dv + 1) % 100, 'invalido:']] as [$digitos, $esperado]) {
        $numero = $raiz . sprintf('%02d', $digitos);
        foreach ([$numero, NfseDocumento::formatar($numero)] as $escrito) {
            foreach (['', 'CNPJ: ', 'CNPJ ', 'cnpj:', 'CNPJ nº ', 'Documento: ', 'Documento ', 'CPF/CNPJ: ', 'CNPJ/CPF ', 'CPF ou CNPJ: ', 'Documento: CNPJ: '] as $rotulo) {
                if (implode(':', NfseDocumento::identificar($rotulo . $escrito)) !== $esperado) {
                    $falhas[] = $rotulo . $escrito;
                }
            }
        }
    }
}
check($falhas === [], 'CNPJ gerado reconhecido em todas as formas ' . implode(' | ', array_slice($falhas, 0, 5)));
foreach (['CPF12345000131', 'CNPJ: CPF12345000131', 'CP.F12.345/0001-31'] as $doc) {
    check(str_contains($builder->buildDps($invoice, array_merge($br, ['tax_id' => $doc]), 1), '<toma><CNPJ>CPF12345000131</CNPJ>'), "DPS mantem CNPJ: $doc");
}
check(erroDps($cfg, $invoice, array_merge($br, ['tax_id' => 'CNPJ: CPF12345000199'])) !== '', 'CNPJ iniciado por CPF com DV errado e recusado');
$xmlLetras = $builder->buildDps($invoice, array_merge($br, ['tax_id' => 'Documento: ABC 12345678923']), 1);
check(str_contains($xmlLetras, '<toma><CNPJ>ABC12345678923</CNPJ>') && !str_contains($xmlLetras, '<CPF>'), 'CNPJ iniciado por letras nao vira CPF na DPS');
check(str_contains(erroDps($cfg, $invoice, array_merge($br, ['tax_id' => 'CNPJ: ABC 12345678924'])), 'CPF/CNPJ'), 'CNPJ com DV errado e recusado antes da assinatura');
foreach (['12ABC34501DE36', '11222333000182', ''] as $cnpjRuim) {
    $cfgRuim = array_merge($cfg, ['cnpj' => $cnpjRuim]);
    check(str_contains(erroDps($cfgRuim, $invoice, $br), 'CNPJ do Prestador'), "emissao recusa prestador '$cnpjRuim'");
    try {
        (new NfseXmlBuilder($cfgRuim))->buildCancelamento('9', $chaveTeste);
        check(false, "cancelamento recusa autor '$cnpjRuim'");
    } catch (NfseClienteInvalidoException $e) {
        check(true, "cancelamento recusa autor '$cnpjRuim'");
    }
}
$chaveAlfa = '310620022' . '12ABC34501DE35' . str_repeat('1', 22) . 'AB1C7';
check(str_contains($alfa->buildCancelamento('9', $chaveAlfa), '<CNPJAutor>12ABC34501DE35</CNPJAutor>'), 'cancelamento com CNPJ alfanumerico');
check($reflection->getMethod('normalizeChaveUrl')->invoke($controller, 'NFS' . $chaveAlfa) === $chaveAlfa, 'consulta preserva letras da chave');

// --- DANFSe v2.1 ---

/** NFS-e ficticia: a DPS real do builder dentro do envelope autorizado. */
function nfseFicticia(string $dps, string $chave, string $valores, string $ibscbs = '', string $extra = ''): string
{
    return '<?xml version="1.0" encoding="UTF-8"?><NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.02"><infNFSe Id="NFS' . $chave . '">'
        . '<xLocEmi>Belo Horizonte</xLocEmi><xLocPrestacao>Belo Horizonte</xLocPrestacao><nNFSe>77</nNFSe>' . $extra
        . '<xTribNac>Hospedagem de páginas eletrônicas</xTribNac><verAplic>1</verAplic><ambGer>2</ambGer><tpEmis>1</tpEmis><cStat>100</cStat>'
        . '<dhProc>2027-01-02T23:30:00-03:00</dhProc><nDFSe>9</nDFSe>'
        . '<emit><CNPJ>12ABC34501DE35</CNPJ><IM>1234</IM><xNome>Prestador Fictício LTDA</xNome><enderNac><xLgr>Rua Teste</xLgr><nro>1</nro><xBairro>Centro</xBairro><cMun>3106200</cMun><UF>MG</UF><CEP>30110000</CEP></enderNac><email>contato@example.com</email></emit>'
        . '<valores>' . $valores . '</valores>' . $ibscbs . preg_replace('/^<\?xml[^>]*\?>/', '', $dps) . '</infNFSe></NFSe>';
}

/** "TITULO DO BLOCO|Rotulo" => valor. */
function camposDanfse(array $dados): array
{
    $campos = [];
    foreach ($dados['identificacao'] as $linha) {
        foreach ($linha as $c) {
            $campos[$c[1]] = $c[2];
        }
    }
    foreach ($dados['blocos'] as $bloco) {
        $titulo = '';
        foreach ($bloco['linhas'] ?? [] as $linha) {
            if (isset($linha['texto'])) {
                $campos[$titulo . '|' . $linha['rotulo']] = $linha['texto'];
                continue;
            }
            foreach ($linha as $c) {
                if ($c[2] === null) {
                    $titulo = $c[1];
                } else {
                    $campos[$titulo . '|' . $c[1]] = $c[2];
                }
            }
        }
        if (isset($bloco['aviso'])) {
            $campos[$bloco['aviso']] = true;
        }
        foreach ($bloco['informacoes'] ?? [] as $k => $v) {
            $campos['info|' . $k] = $v;
        }
    }
    return $campos;
}

$danfse = new NfsePdfGenerator($cfg);
$ibs = '<IBSCBS><cLocalidadeIncid>3106200</cLocalidadeIncid><xLocalidadeIncid>Belo Horizonte</xLocalidadeIncid><valores><vBC>98.00</vBC><uf><pIBSUF>0.10</pIBSUF><pAliqEfetUF>0.10</pAliqEfetUF></uf><mun><pIBSMun>0.00</pIBSMun><pAliqEfetMun>0.00</pAliqEfetMun></mun><fed><pCBS>0.90</pCBS><pAliqEfetCBS>0.90</pAliqEfetCBS></fed></valores><totCIBS><vTotNF>101.00</vTotNF><gIBS><vIBSTot>0.10</vIBSTot><gIBSUFTot><vIBSUF>0.10</vIBSUF></gIBSUFTot><gIBSMunTot><vIBSMun>0.00</vIBSMun></gIBSMunTot></gIBS><gCBS><vCBS>0.90</vCBS></gCBS></totCIBS></IBSCBS>';
$valoresNfse = '<vBC>100.00</vBC><pAliqAplic>2.00</pAliqAplic><vISSQN>2.00</vISSQN><vTotalRet>0.00</vTotalRet><vLiq>100.00</vLiq>';
$incidencia = '<cLocIncid>3106200</cLocIncid><xLocIncid>Belo Horizonte</xLocIncid>';
$dpsBr = preg_replace('#<dCompet>.*?</dCompet>#', '<dCompet>2027-01-02</dCompet>', $naoOpt->buildDps($invoice, $br, 1));
$nfseBr = nfseFicticia($dpsBr, $chaveAlfa, $valoresNfse, $ibs, $incidencia);
$dados = $danfse->montar(row(['status' => 'emitida']), $nfseBr);
$c = camposDanfse($dados);
foreach ([
    'NÚMERO DA NFS-e' => '77', 'COMPETÊNCIA DA NFS-e' => '02/01/2027', 'DATA E HORA DA EMISSÃO DA NFS-e' => '02/01/2027 23:30:00',
    'EMITENTE DA NFS-e' => 'Prestador', 'SITUAÇÃO DA NFS-e' => 'NFS-e Gerada',
    'PRESTADOR / FORNECEDOR|CNPJ / CPF / NIF' => '12.345.678/0001-95',
    'PRESTADOR / FORNECEDOR|Nome / Nome Empresarial' => 'Prestador Fictício LTDA',
    'PRESTADOR / FORNECEDOR|Município / Sigla UF' => 'Belo Horizonte / MG',
    'PRESTADOR / FORNECEDOR|Código IBGE / CEP' => '3106200 / 30.110-000',
    'TOMADOR / ADQUIRENTE|CNPJ / CPF / NIF' => '123.456.789-01',
    'TOMADOR / ADQUIRENTE|Município / Sigla UF' => 'Belo Horizonte / MG',
    'SERVIÇO PRESTADO|Código de Tributação Nacional / Municipal' => '01.08.01 / 001',
    'SERVIÇO PRESTADO|Código da NBS' => '1.1502.30.00',
    'SERVIÇO PRESTADO|Local da Prestação / Sigla UF / País' => 'Belo Horizonte / MG / BR',
    'TRIBUTAÇÃO MUNICIPAL (ISSQN)|Tipo de Tributação do ISSQN' => 'Operação Tributável',
    'TRIBUTAÇÃO MUNICIPAL (ISSQN)|Alíquota Aplicada' => '2,00%',
    'TRIBUTAÇÃO MUNICIPAL (ISSQN)|Retenção do ISSQN' => 'Não Retido',
    'TRIBUTAÇÃO MUNICIPAL (ISSQN)|BC ISSQN' => 'R$ 100,00',
    'TRIBUTAÇÃO IBS / CBS|CST / cClassTrib' => '000 / 000001',
    'TRIBUTAÇÃO IBS / CBS|Base de Cálculo Após Ajustes' => 'R$ 98,00',
    'TRIBUTAÇÃO IBS / CBS|Ajustes da Base de Cálculo' => 'R$ 2,00',
    'TRIBUTAÇÃO IBS / CBS|Alíquota - IBS UF / IBS Mun' => '0,10% / 0,00%',
    'TRIBUTAÇÃO IBS / CBS|Valor Total Apurado - CBS' => 'R$ 0,90',
    'VALOR TOTAL DA NFS-e|Valor da Operação / Serviço' => 'R$ 100,00',
    'VALOR TOTAL DA NFS-e|Total do IBS/CBS' => 'R$ 1,00',
    'VALOR TOTAL DA NFS-e|Valor Líquido da NFS-e + IBS/CBS' => 'R$ 101,00',
    'info|tributos' => 'Totais Aproximados dos Tributos cfe. Lei nº 12.741/2012: Federais: 0,00%; Estaduais: 0,00%; Municipais: 2,00%',
] as $campo => $valor) {
    check(($c[$campo] ?? null) === $valor, "DANFSe $campo = $valor");
}
check(isset($c['O DESTINATÁRIO É O PRÓPRIO TOMADOR/ADQUIRENTE DA OPERAÇÃO'], $c['INTERMEDIÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e']), 'DANFSe traz os avisos de destinatario e intermediario');
check(!isset($c['SIMPLES NACIONAL|Receita Bruta no Simples Nacional']) && !isset($c['TRIBUTAÇÃO FEDERAL (EXCETO CBS)|PIS - Débito Apuração Própria']), 'nao optante sem bloco do Simples; PIS/COFINS so ate 2026');
check($dados['teste'] && !$dados['cancelada'] && $dados['chave'] === $chaveAlfa, 'DANFSe reconhece homologacao, situacao e chave com letras');

$nfseUs = nfseFicticia($xmlUs, $chaveAlfa, '<vLiq>100.00</vLiq>');
$dadosUs = $danfse->montar(row(['status' => 'cancelada']), $nfseUs);
$c = camposDanfse($dadosUs);
foreach ([
    'TRIBUTAÇÃO MUNICIPAL (ISSQN)|Tipo de Tributação do ISSQN' => 'Exportação de Serviço',
    'TOMADOR / ADQUIRENTE|CNPJ / CPF / NIF' => '123456789',
    'TOMADOR / ADQUIRENTE|Município / Sigla UF' => 'New York',
    'TOMADOR / ADQUIRENTE|Código IBGE / CEP' => '10001',
    'VALOR TOTAL DA NFS-e|Valor Líquido da NFS-e + IBS/CBS' => 'R$ 100,00',
    'info|tributos' => 'Alíquota no Simples Nacional: 6,00%',
] as $campo => $valor) {
    check(($c[$campo] ?? null) === $valor, "DANFSe exportacao $campo = $valor");
}
check($dadosUs['cancelada'] && isset($c['SIMPLES NACIONAL|Receita Bruta no Simples Nacional']), 'nota cancelada e bloco do Simples para optante');
try {
    $danfse->montar(row([]), '<DPS/>');
    check(false, 'DANFSe recusa XML sem NFS-e autorizada');
} catch (Exception $e) {
    check(str_contains($e->getMessage(), 'autorizada'), 'DANFSe recusa XML sem NFS-e autorizada');
}

// Opcional: NFSE_TCPDF=/caminho/tcpdf.php desenha o PDF; NFSE_PDF_DIR guarda os exemplos.
if ($tcpdf = getenv('NFSE_TCPDF')) {
    require_once $tcpdf;
    $cheia = preg_replace(['#<xDescServ>.*?</xDescServ>#', '#</cServ>#', '#<indDest>0</indDest>#'], [
        '<xDescServ>' . str_repeat('Descrição longa do serviço com acentuação. ', 60) . '</xDescServ>',
        '</cServ><infoCompl><docRef>DOC-1</docRef><xInfComp>' . str_repeat('Informação do contribuinte. ', 70) . '</xInfComp></infoCompl>',
        '<indDest>1</indDest><dest><CPF>12345678901</CPF><xNome>Destinatário</xNome></dest><interm><CPF>12345678901</CPF><xNome>Intermediário</xNome></interm>',
    ], $xmlBr);
    $diagnostico = function () use ($cfg): string {
        $m = new ReflectionMethod('NfseDiagnostico', 'fontes');
        $m->setAccessible(true);
        return $m->invoke(new NfseDiagnostico($cfg));
    };
    // Um arquivo no lugar da pasta impede gravar as fontes convertidas.
    $dirFontes = NfseStorage::fontesDir($cfg);
    @mkdir(dirname($dirFontes), 0700, true);
    touch($dirFontes);
    check(!str_contains($danfse->render(row([]), $nfseBr), '/FontFile2'), 'sem pasta de fontes o DANFSe sai em Helvetica');
    check($diagnostico() === 'ATENCAO: usa Helvetica no lugar de LiberationSans-Bold.ttf, LiberationSans-Regular.ttf', 'diagnostico mostra a troca pela Helvetica');
    unlink($dirFontes);
    // Pasta real sem escrita: Helvetica, sem nenhum aviso impresso antes do PDF.
    mkdir($dirFontes, 0500);
    ob_start();
    $semEscrita = $danfse->render(row([]), $nfseBr);
    $aviso = $diagnostico();
    $impresso = ob_get_clean();
    check($impresso === '' && !str_contains($semEscrita, '/FontFile2') && str_contains($aviso, 'Helvetica'), 'pasta de fontes sem escrita usa Helvetica sem imprimir avisos');
    chmod($dirFontes, 0700);
    foreach ([
        'padrao'    => ['emitida', $nfseBr],
        'cancelada' => ['cancelada', $nfseUs],
        'cheia'     => ['emitida', nfseFicticia($cheia, $chaveAlfa, $valoresNfse, $ibs, $incidencia)],
    ] as $nome => [$status, $xmlNfse]) {
        $pdf = $danfse->render(row(['status' => $status]), $xmlNfse);
        check(str_starts_with($pdf, '%PDF') && preg_match_all('#/Type /Page\b(?!s)#', $pdf) === 1, "DANFSe $nome em uma unica pagina");
        check(preg_match_all('#/FontFile2#', $pdf) === 2 && str_contains($pdf, 'LiberationSans-Bold') && preg_match('#LiberationSans\b(?!-)#', $pdf) === 1, "DANFSe $nome incorpora a Liberation Sans normal e negrito");
        if ($dir = getenv('NFSE_PDF_DIR')) {
            file_put_contents("$dir/danfse_$nome.pdf", $pdf);
        }
    }
    check($diagnostico() === 'Liberation Sans', 'diagnostico confirma a Liberation Sans');
    chmod($dirFontes, 0500);
    check($diagnostico() === 'Liberation Sans', 'fontes ja convertidas continuam em uso sem permissao de escrita');
    chmod($dirFontes, 0700);
} else {
    echo "SKIP desenho do DANFSe: informe NFSE_TCPDF\n";
}

// Opcional: NFSE_XSD_DIR=/pasta/dos/XSD/1.02 valida a DPS assinada no esquema oficial.
if ($xsd = getenv('NFSE_XSD_DIR')) {
    $chavePriv = openssl_pkey_new(['private_key_bits' => 2048]);
    $certTeste = openssl_csr_sign(openssl_csr_new(['CN' => 'teste'], $chavePriv), null, $chavePriv, 1);
    openssl_x509_export($certTeste, $certPem);
    openssl_pkey_export($chavePriv, $chavePem);
    $signer = new NfseSigner(['cert' => $certPem, 'pkey' => $chavePem]);
    $expNaoOpt = new NfseXmlBuilder(array_merge($cfgExterior, ['optante_simples' => 'Nao Optante']));
    libxml_use_internal_errors(true);
    foreach ([
        'Brasil' => $xmlBr, 'nao optante com IBS/CBS' => $xmlNao, 'CNPJ alfanumerico' => $xmlAlfa, 'exportacao' => $xmlUs,
        'exportacao com IBS/CBS' => $expNaoOpt->buildDps($invoice, $us, 1), 'exterior tributavel' => $tributavel, 'exterior sem NIF' => $xmlSemNif,
        'exterior com IBS/CBS tributado' => $xmlExpTrib, 'exportacao em dolar' => $xmlUsd, 'Brasil em dolar' => $brUsd,
    ] as $nome => $xmlDps) {
        preg_match('/Id="([^"]+)"/', $xmlDps, $m);
        $dom = new DOMDocument();
        $dom->loadXML($signer->sign($xmlDps, '#' . $m[1]));
        $valido = $dom->schemaValidate("$xsd/DPS_v1.02.xsd");
        check($valido, "XSD 1.02: $nome" . ($valido ? '' : ' ' . trim((libxml_get_errors()[0] ?? null)->message ?? '')));
        libxml_clear_errors();
    }
    libxml_use_internal_errors(false);
} else {
    echo "SKIP validacao XSD: informe NFSE_XSD_DIR\n";
}
