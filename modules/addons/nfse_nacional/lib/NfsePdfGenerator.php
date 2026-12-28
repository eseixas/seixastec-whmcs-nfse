<?php
if (!defined("WHMCS")) { die("This file cannot be accessed directly"); }

require_once __DIR__ . '/NfseDocumento.php';
require_once __DIR__ . '/NfseMunicipios.php';
require_once __DIR__ . '/NfseStorage.php';

/**
 * Gera o DANFSe v2.1 (NT 008 SE/CGNFS-e, v1.03.01) a partir do XML autorizado da NFS-e.
 *
 * Medidas em centimetros, como na tabela 2.4.5 da NT. O documento tem uma unica pagina A4 e
 * so mostra o que esta no XML; campo sem informacao recebe "-" (nota 14).
 */
class NfsePdfGenerator
{
    private const X0      = 0.30;                            // inicio do conteudo
    private const LARGURA = 20.40;
    private const COLUNAS = [0.30, 5.41, 10.51, 15.62, 20.70]; // 4 colunas; o ultimo valor e o fim da quarta
    private const LINHA   = 0.64;                            // altura de uma linha de campos
    private const AVISO   = 0.36;
    private const FIM     = 29.45;                           // limite inferior do conteudo
    private const TEXTO   = 0.285;                           // entrelinha do texto de 7 pt
    private const CINZA   = [242, 242, 242];                 // sombreamento de 5%

    /** Liberation Sans, livre e com as medidas da Arial, no lugar das fontes da Microsoft pedidas na NT 008, item 2.4. */
    private const FONTES  = ['B' => 'LiberationSans-Bold.ttf', '' => 'LiberationSans-Regular.ttf'];
    private const FONTES_TCPDF = ['B' => 'liberationsansb', '' => 'liberationsans']; // nomes que o TCPDF da a versao convertida

    private array $config;
    private ?\DOMXPath $xp = null;
    private ?\DOMNode $inf = null;
    private array $fontes = [];

    public function __construct(array $config)
    {
        $this->config = $config;
    }

    public function render($record, string $xml): string
    {
        $dados = $this->montar($record, $xml);
        $this->loadTcpdf();

        $pdf = new \TCPDF('P', 'cm', 'A4', true, 'UTF-8', false);
        $this->carregaFontes($pdf);
        $pdf->SetCreator('NFSE Nacional WHMCS');
        $pdf->SetAuthor($this->config['razao_social'] ?? 'NFSE Nacional');
        $pdf->SetTitle('DANFSe ' . $dados['numero']);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->setCellPaddings(0.05, 0, 0.05, 0);
        $pdf->setCellHeightRatio(1.15);
        $pdf->AddPage();
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetDrawColor(0, 0, 0);

        if ($dados['cancelada']) {
            $this->marcaCancelada($pdf);
        }
        $this->cabecalho($pdf, $dados);
        $this->identificacao($pdf, $dados);
        $this->blocos($pdf, $dados['blocos']);

        $pdf->SetLineWidth(1 / 72 * 2.54);
        $pdf->Rect(0.20, 0.20, 20.60, 29.30);

        return $pdf->Output('', 'S');
    }

    public function normalizeXml(string $xml): string
    {
        $xml = trim($xml);
        if ($xml === '') {
            throw new \Exception('XML da NFS-e nao disponivel.');
        }

        if (strlen($xml) > 2 && ord($xml[0]) === 0x1f && ord($xml[1]) === 0x8b) {
            $decoded = @gzdecode($xml);
            if ($decoded !== false) {
                $xml = trim($decoded);
            }
        }

        $json = json_decode($xml, true);
        if (is_array($json) && !empty($json['nfseXmlGZipB64'])) {
            $payload = base64_decode($json['nfseXmlGZipB64'], true);
            if ($payload === false) {
                throw new \Exception('XML da NFS-e em base64 invalido.');
            }
            $decoded = @gzdecode($payload);
            $xml = trim($decoded !== false ? $decoded : $payload);
        }

        return $xml;
    }

    // --- Conteudo ------------------------------------------------------------

    /**
     * Conteudo do DANFSe, sem desenhar.
     *
     * Cada bloco tem 'aviso' (texto unico) ou 'linhas'. Uma linha e uma lista de celulas
     * [colunas, rotulo, valor, sombreada]; valor null indica o titulo do bloco. Uma linha tambem
     * pode ser ['texto' => ..., 'rotulo' => ...], com altura variavel.
     */
    public function montar($record, string $xml): array
    {
        $this->carregar($this->normalizeXml($xml));

        $id    = $this->inf instanceof \DOMElement ? $this->inf->getAttribute('Id') : '';
        $chave = preg_replace('/^NFS/', '', trim($id ?: (string)($record->codigo_verificacao ?? '')));
        if (!preg_match('/^[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]$/D', $chave)) {
            throw new \Exception('Chave de acesso ausente ou invalida para gerar o QR-Code do DANFSe.');
        }

        $d = 'DPS/infDPS/';
        $emissor = $this->municipio('', $this->t('xLocEmi'), $this->t('emit/enderNac/UF'));
        return [
            'cancelada' => (string)($record->status ?? '') === 'cancelada',
            'teste'     => $this->t($d . 'tpAmb') === '2',
            // A NT manda omitir o municipio nos servicos do grupo 99.
            'municipio' => strpos($this->t($d . 'serv/cServ/cTribNac'), '99') === 0 ? '' : 'Município: ' . $emissor,
            'ambGer'    => 'Ambiente Gerador: ' . $this->opcao('ambGer', ['1' => 'Prefeitura', '2' => 'Sistema Nacional da NFS-e']),
            'tpAmb'     => 'Tipo de Ambiente: ' . $this->opcao($d . 'tpAmb', ['1' => 'Produção', '2' => 'Homologação']),
            'chave'     => $chave,
            'qr_url'    => 'https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave=' . $chave,
            'numero'    => $this->t('nNFSe') ?: '-',
            'identificacao' => [
                [
                    [1, 'NÚMERO DA NFS-e', $this->t('nNFSe')],
                    [1, 'COMPETÊNCIA DA NFS-e', $this->data($d . 'dCompet', 'd/m/Y')],
                    [1, 'DATA E HORA DA EMISSÃO DA NFS-e', $this->data('dhProc', 'd/m/Y H:i:s')],
                ],
                [
                    [1, 'NÚMERO DA DPS', $this->t($d . 'nDPS')],
                    [1, 'SÉRIE DA DPS', $this->t($d . 'serie')],
                    [1, 'DATA E HORA DA EMISSÃO DA DPS', $this->data($d . 'dhEmi', 'd/m/Y H:i:s')],
                ],
                [
                    [1, 'EMITENTE DA NFS-e', $this->opcao($d . 'tpEmit', ['1' => 'Prestador', '2' => 'Tomador', '3' => 'Intermediário']), true],
                    [1, 'SITUAÇÃO DA NFS-e', $this->corta($this->opcao('cStat', ['100' => 'NFS-e Gerada', '102' => 'NFS-e de Decisão Judicial', '103' => 'NFS-e Avulsa', '107' => 'NFS-e MEI']), 37)],
                    [1, 'FINALIDADE', $this->opcao($d . 'finNFSe', ['0' => 'NFS-e regular'])],
                ],
            ],
            'blocos' => array_values(array_filter([
                $this->blocoPrestador(),
                $this->blocoPessoa('toma', 'TOMADOR / ADQUIRENTE', 'TOMADOR/ADQUIRENTE DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e'),
                $this->t($d . 'indDest') === '0' && $this->no($d . 'toma')
                    ? ['aviso' => 'O DESTINATÁRIO É O PRÓPRIO TOMADOR/ADQUIRENTE DA OPERAÇÃO']
                    : $this->blocoPessoa('dest', 'DESTINATÁRIO DA OPERAÇÃO', 'DESTINATÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e'),
                $this->blocoPessoa('interm', 'INTERMEDIÁRIO DA OPERAÇÃO', 'INTERMEDIÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e'),
                $this->blocoServico(),
                $this->blocoIssqn(),
                $this->blocoFederal(),
                $this->blocoIbsCbs(),
                $this->blocoSimples(),
                $this->blocoTotal(),
                $this->blocoInformacoes(),
            ])),
        ];
    }

    private function blocoPrestador(): array
    {
        $prest = 'DPS/infDPS/prest/';
        $linhas = $this->linhasPessoa($prest, 'PRESTADOR / FORNECEDOR', $this->t('DPS/infDPS/tpEmit') === '1' ? 'emit/' : '');
        $linhas[] = [
            [1, 'Simples Nacional na Data de Competência', $this->corta($this->opcao($prest . 'regTrib/opSimpNac', [
                '1' => 'Não Optante', '2' => 'Optante - Microempreendedor Individual (MEI)',
                '3' => 'Optante - Microempresa ou Empresa de Pequeno Porte (ME/EPP)',
            ]), 37)],
            [2, 'Regime de Apuração Tributária pelo SN', $this->corta($this->opcao($prest . 'regTrib/regApTribSN', [
                '1' => 'Regime de apuração dos tributos federais e municipal pelo SN',
                '2' => 'Regime de apuração dos tributos federais pelo SN e ISSQN por fora do SN conforme respectiva legislação municipal do tributo',
                '3' => 'Regime de apuração dos tributos federais e municipal por fora do SN conforme respectivas legislações federal e municipal de cada tributo',
            ]), 77)],
            // A NT ja preve este campo, mas o XSD 1.02 ainda nao o tem.
            [1, 'Reg. Apur. Tributária pelo SN para IBS/CBS', $this->t($prest . 'regTrib/regApIBSCBSSN')],
        ];
        return ['linhas' => $linhas];
    }

    private function blocoPessoa(string $grupo, string $titulo, string $aviso): array
    {
        $base = 'DPS/infDPS/' . $grupo . '/';
        return $this->no(rtrim($base, '/')) ? ['linhas' => $this->linhasPessoa($base, $titulo)] : ['aviso' => $aviso];
    }

    /** @param string $emit prefixo do grupo do emitente, que completa o que a DPS nao traz do prestador */
    private function linhasPessoa(string $base, string $titulo, string $emit = ''): array
    {
        $campo = fn(string $nome): string => $this->t($base . $nome) ?: ($emit !== '' ? $this->t($emit . $nome) : '');

        $end = $base . 'end/';
        $nac = $end . 'endNac/';
        if ($emit !== '' && !$this->no($base . 'end')) {
            $end = $nac = $emit . 'enderNac/';
        }
        if ($this->no($end . 'endExt')) {
            $municipio = $this->t($end . 'endExt/xCidade');
            $postal    = $this->t($end . 'endExt/cEndPost');
        } else {
            $cMun      = $this->t($nac . 'cMun');
            $municipio = NfseMunicipios::descricao($cMun) ?: $cMun;
            $postal    = $this->junta([$cMun, preg_replace('/^(\d{2})(\d{3})(\d{3})$/', '$1.$2-$3', $this->t($nac . 'CEP'))]);
        }

        $documento = NfseDocumento::formatar($campo('CNPJ') ?: $campo('CPF')) ?: $campo('NIF');
        return [
            // O destinatario nao tem inscricao municipal no leiaute; o telefone continua na quarta coluna.
            substr($base, -6) === '/dest/'
                ? [[1, $titulo, null], [2, 'CNPJ / CPF / NIF', $documento], [1, 'Telefone', $campo('fone')]]
                : [[1, $titulo, null], [1, 'CNPJ / CPF / NIF', $documento], [1, 'Indicador Municipal (Inscrição)', $campo('IM')], [1, 'Telefone', $campo('fone')]],
            [
                [2, 'Nome / Nome Empresarial', $this->corta($campo('xNome'), 77)],
                [1, 'Município / Sigla UF', $this->corta($municipio, 37)],
                [1, 'Código IBGE / CEP', $postal],
            ],
            [
                [2, 'Endereço', $this->corta($this->junta([$this->t($end . 'xLgr'), $this->t($end . 'nro'), $this->t($end . 'xCpl'), $this->t($end . 'xBairro')], ', '), 77)],
                [2, 'E-mail', $campo('email')],
            ],
        ];
    }

    private function blocoServico(): array
    {
        $serv  = 'DPS/infDPS/serv/';
        $local = $this->t($serv . 'locPrest/cLocPrestacao');
        $linhas = [
            [
                [1, 'SERVIÇO PRESTADO', null],
                [1, 'Código de Tributação Nacional / Municipal', $this->junta([
                    preg_replace('/^(\d{2})(\d{2})(\d{2})$/', '$1.$2.$3', $this->t($serv . 'cServ/cTribNac')), $this->t($serv . 'cServ/cTribMun'),
                ])],
                [1, 'Código da NBS', preg_replace('/^(\d)(\d{4})(\d{2})(\d{2})$/', '$1.$2.$3.$4', $this->t($serv . 'cServ/cNBS'))],
                [1, 'Local da Prestação / Sigla UF / País', $this->municipio(
                    $local, $this->t('xLocPrestacao'), '', $this->t($serv . 'locPrest/cPaisPrestacao') ?: ($local !== '' ? 'BR' : '')
                )],
            ],
            ['rotulo' => '', 'texto' => $this->corta($this->t('xTribMun') ?: $this->t('xTribNac'), 167)],
        ];
        if ($this->t($serv . 'cServ/cAtvSN') !== '') { // previsto na NT; ainda fora do XSD 1.02
            $linhas[] = [[4, 'Código da Atividade do Simples Nacional', $this->t($serv . 'cServ/cAtvSN')]];
        }
        $linhas[] = ['rotulo' => 'Descrição do Serviço', 'texto' => $this->corta($this->t($serv . 'cServ/xDescServ'), 1297)];
        return ['linhas' => $linhas];
    }

    private function blocoIssqn(): array
    {
        $dps  = 'DPS/infDPS/';
        $trib = $dps . 'valores/trib/tribMun/';
        if ($this->t($trib . 'tribISSQN') === '4') {
            return ['aviso' => 'TRIBUTAÇÃO MUNICIPAL (ISSQN) - OPERAÇÃO NÃO SUJEITA AO ISSQN'];
        }
        $incid = $this->t('cLocIncid');
        return ['linhas' => array_values(array_filter([
            [
                [1, 'TRIBUTAÇÃO MUNICIPAL (ISSQN)', null],
                [1, 'Tipo de Tributação do ISSQN', $this->opcao($trib . 'tribISSQN', [
                    '1' => 'Operação Tributável', '2' => 'Imunidade', '3' => 'Exportação de Serviço',
                ])],
                [2, 'Município / Sigla UF / País da Incidência do ISSQN', $this->municipio(
                    $incid, $this->t('xLocIncid'), '', $this->t($trib . 'cPaisResult') ?: ($incid !== '' ? 'BR' : '')
                )],
            ],
            $this->linhaOpcional([
                [1, 'Regime Especial de Tributação do ISSQN', $this->opcao($dps . 'prest/regTrib/regEspTrib', [
                    '0' => 'Nenhum', '1' => 'Ato Cooperado (Cooperativa)', '2' => 'Estimativa', '3' => 'Microempresa Municipal',
                    '4' => 'Notário ou Registrador', '5' => 'Profissional Autônomo', '6' => 'Sociedade de Profissionais', '9' => 'Outros',
                ])],
                [1, 'Tipo de Imunidade do ISSQN', $this->corta($this->opcao($trib . 'tpImunidade', [
                    '1' => 'Patrimônio, renda ou serviços, uns dos outros', '2' => 'Templos de qualquer culto',
                    '3' => 'Patrimônio, renda ou serviços dos partidos políticos', '4' => 'Livros, jornais, periódicos e o papel destinado a sua impressão',
                    '5' => 'Fonogramas e videofonogramas musicais produzidos no Brasil',
                ]), 37)],
                [1, 'Suspensão da Exigibilidade do ISSQN', $this->corta($this->opcao($trib . 'exigSusp/tpSusp', [
                    '1' => 'Exigibilidade Suspensa por Decisão Judicial', '2' => 'Exigibilidade Suspensa por Processo Administrativo',
                ]), 37)],
                [1, 'Número Processo Suspensão', $this->t($trib . 'exigSusp/nProcesso')],
            ]),
            $this->linhaOpcional([
                [1, 'Benefício Municipal', $this->opcao('valores/tpBM', [
                    '1' => 'Isenção', '2' => 'Redução da BC em percentual', '3' => 'Redução da BC em valor', '4' => 'Alíquota Diferenciada',
                ])],
                [1, 'Cálculo do BM', $this->dinheiro($this->t('valores/vCalcBM') ?: $this->t($trib . 'BM/vRedBCBM'))],
                // vCalcAjusteBCISSQN ja e o total em reais; vAjusteBCISSQN e o valor informado na DPS.
                [1, 'Total de Ajustes (Deduções/Reduções)', $this->dinheiro($this->t('valores/vCalcAjusteBCISSQN') ?: $this->t($dps . 'valores/vAjusteBC/vAjusteBCISSQN'))],
                [1, 'Desconto Incondicionado', $this->dinheiro($this->t($dps . 'valores/vDescCondIncond/vDescIncond'))],
            ]),
            [
                [1, 'BC ISSQN', $this->dinheiro($this->t('valores/vBC'))],
                [1, 'Alíquota Aplicada', $this->percentual($this->t('valores/pAliqAplic'))],
                [1, 'Retenção do ISSQN', $this->opcao($trib . 'tpRetISSQN', ['1' => 'Não Retido', '2' => 'Retido pelo Tomador', '3' => 'Retido pelo Intermediário'])],
                [1, 'ISSQN Apurado', $this->dinheiro($this->t('valores/vISSQN'))],
            ],
        ]))];
    }

    private function blocoFederal(): array
    {
        $fed    = 'DPS/infDPS/valores/trib/tribFed/';
        $pc     = $fed . 'piscofins/';
        $retido = $this->t($pc . 'tpRetPisCofins') === '1';
        $linhas = [[
            [1, 'TRIBUTAÇÃO FEDERAL (EXCETO CBS)', null],
            [1, 'IRRF', $this->dinheiro($this->t($fed . 'vRetIRRF'))],
            [1, 'Contribuição Previdenciária - Retida', $this->dinheiro($this->t($fed . 'vRetCP'))],
            [1, 'Contribuições Sociais - Retidas', $this->dinheiro($retido
                ? $this->soma([$fed . 'vRetCSLL', $pc . 'vPis', $pc . 'vCofins']) : $this->t($fed . 'vRetCSLL'))],
        ]];
        if (substr($this->t('DPS/infDPS/dCompet'), 0, 4) <= '2026') { // nota 7
            $linhas[] = [
                [1, 'PIS - Débito Apuração Própria', $this->dinheiro($retido ? '0' : $this->t($pc . 'vPis'))],
                [1, 'COFINS - Débito Apuração Própria', $this->dinheiro($retido ? '0' : $this->t($pc . 'vCofins'))],
                [2, 'Descrição Contrib. Sociais - Retidas', $this->opcao($pc . 'tpRetPisCofins', [
                    '0' => 'PIS/COFINS/CSLL Não Retidos', '1' => 'PIS/COFINS Retidos', '2' => 'PIS/COFINS Não Retidos',
                    '3' => 'PIS/COFINS/CSLL Retidos', '4' => 'PIS/COFINS Retidos, CSLL Não Retido', '5' => 'PIS Retido, COFINS/CSLL Não Retido',
                    '6' => 'COFINS Retido, PIS/CSLL Não Retido', '7' => 'PIS Não Retido, COFINS/CSLL Retidos',
                    '8' => 'PIS/COFINS Não Retidos, CSLL Retido', '9' => 'COFINS Não Retido, PIS/CSLL Retidos',
                ])],
            ];
        }
        return ['linhas' => $linhas];
    }

    private function blocoIbsCbs(): array
    {
        $dps = 'DPS/infDPS/IBSCBS/';
        $val = 'IBSCBS/valores/';
        $tot = 'IBSCBS/totCIBS/';
        $incid = $this->t('IBSCBS/cLocalidadeIncid');
        $ajustes = $this->no('IBSCBS') ? $this->soma([
            'DPS/infDPS/valores/vDescCondIncond/vDescIncond', $val . 'vCalcAjusteBCIBSCBS', 'valores/vISSQN',
            'DPS/infDPS/valores/trib/tribFed/piscofins/vPis', 'DPS/infDPS/valores/trib/tribFed/piscofins/vCofins',
            'DPS/infDPS/valores/vAjusteBC/vAjusteBCIBSCBSComExt',
        ]) : '';
        return ['linhas' => [
            [
                [1, 'TRIBUTAÇÃO IBS / CBS', null],
                [1, 'CST / cClassTrib', $this->junta([$this->t($dps . 'valores/trib/CST'), $this->t($dps . 'valores/trib/cClassTrib')])],
                [2, 'Indicador de Operação / Código IBGE Incidência / Município Incidência / Sigla UF', $this->junta([
                    $this->t($dps . 'cIndOp'), $incid, $this->t('IBSCBS/xLocalidadeIncid'), NfseMunicipios::uf($incid),
                ])],
            ],
            [
                [1, 'Ajustes da Base de Cálculo', $this->dinheiro(ltrim($ajustes, '-'))], // sem sinal, conforme a NT
                [1, 'Base de Cálculo Após Ajustes', $this->dinheiro($this->t($val . 'vBC'))],
                [1, 'Red. Alíquota IBS / Red. Alíquota CBS', $this->percentuais([$val . 'uf/pRedAliqUF', $val . 'mun/pRedAliqMun', $val . 'fed/pRedAliqCBS'])],
                [1, 'Alíquota - IBS UF / IBS Mun', $this->percentuais([$val . 'uf/pIBSUF', $val . 'mun/pIBSMun'])],
            ],
            [
                [1, 'Alíq. Efetiva Municipal - IBS', $this->percentual($this->t($val . 'mun/pAliqEfetMun'))],
                [1, 'Valor Apurado Municipal - IBS', $this->dinheiro($this->t($tot . 'gIBS/gIBSMunTot/vIBSMun'))],
                [1, 'Alíq. Efetiva Estadual - IBS', $this->percentual($this->t($val . 'uf/pAliqEfetUF'))],
                [1, 'Valor Apurado Estadual - IBS', $this->dinheiro($this->t($tot . 'gIBS/gIBSUFTot/vIBSUF'))],
            ],
            [
                [1, 'Valor Total Apurado - IBS', $this->dinheiro($this->t($tot . 'gIBS/vIBSTot'))],
                [1, 'Alíquota - CBS', $this->percentual($this->t($val . 'fed/pCBS'))],
                [1, 'Alíquota Efetiva - CBS', $this->percentual($this->t($val . 'fed/pAliqEfetCBS'))],
                [1, 'Valor Total Apurado - CBS', $this->dinheiro($this->t($tot . 'gCBS/vCBS'))],
            ],
        ]];
    }

    /** Os campos deste bloco estao na NT, mas ainda nao no XSD 1.02: ate la aparecem como "-". */
    private function blocoSimples(): ?array
    {
        if ($this->t('DPS/infDPS/prest/regTrib/opSimpNac') === '1') {
            return null;
        }
        $sn = 'IBSCBS/totCIBS/gTribSN/';
        return ['linhas' => array_values(array_filter([
            [
                [1, 'SIMPLES NACIONAL', null],
                [3, 'Receita Bruta no Simples Nacional', $this->dinheiro($this->t('IBSCBS/valores/vReceitaBrutaSN'))],
            ],
            $this->linhaOpcional([
                [1, 'Alíq. Total do IBS no Simples Nacional', $this->percentual($this->t($sn . 'pIBSSN'))],
                [1, 'Valor Apurado do IBS no Simples Nacional', $this->dinheiro($this->t($sn . 'vIBSSN'))],
                [1, 'Alíq. da CBS no Simples Nacional', $this->percentual($this->t($sn . 'pCBSSN'))],
                [1, 'Valor Apurado da CBS no Simples Nacional', $this->dinheiro($this->t($sn . 'vCBSSN'))],
            ]),
        ]))];
    }

    private function blocoTotal(): array
    {
        $val = 'DPS/infDPS/valores/';
        $tot = 'IBSCBS/totCIBS/';
        return ['linhas' => [
            [
                [1, 'VALOR TOTAL DA NFS-e', null],
                [1, 'Valor da Operação / Serviço', $this->dinheiro($this->t($val . 'vServPrest/vServ'))],
                [1, 'Desconto Incondicionado', $this->dinheiro($this->t($val . 'vDescCondIncond/vDescIncond'))],
                [1, 'Desconto Condicionado', $this->dinheiro($this->t($val . 'vDescCondIncond/vDescCond'))],
            ],
            [
                [1, 'Total das Retenções (ISSQN / Federais)', $this->dinheiro($this->t('valores/vTotalRet'))],
                [1, 'Valor Líquido da NFS-e', $this->dinheiro($this->t('valores/vLiq'))],
                [1, 'Total do IBS/CBS', $this->dinheiro($this->soma([$tot . 'gIBS/vIBSTot', $tot . 'gCBS/vCBS']))],
                [1, 'Valor Líquido da NFS-e + IBS/CBS', $this->dinheiro($this->t($tot . 'vTotNF') ?: $this->t('valores/vLiq')), true],
            ],
        ]];
    }

    private function blocoInformacoes(): array
    {
        $dps  = 'DPS/infDPS/';
        $comp = $dps . 'serv/infoCompl/';
        $obra = $dps . 'serv/obra/';
        $imov = $dps . 'IBSCBS/imovel/';
        $outras = [];
        foreach ([
            'NFS-e Subst.: '           => [$dps . 'subst/chSubstda'],
            'Doc. Ref.: '              => [$comp . 'docRef'],
            'Inf. Obra - Cód. Obra: '  => [$obra . 'cObra'],
            'Inf. Obra - CIB: '        => [$obra . 'cCIB'],
            'Inf. Obra - CEP: '        => [$obra . 'end/CEP'],
            'Inf. Obra - CEP Ext.: '   => [$obra . 'end/endExt/cEndPost'],
            'Inf. Imóvel - CIB: '      => [$imov . 'gUnidImob/cCIB'],
            'Inf. Imóvel - CEP: '      => [$imov . 'gUnidImob/end/CEP'],
            'Insc. Imob.: '            => [$obra . 'inscImobFisc', $imov . 'gUnidImob/inscImobFisc'],
            'Cod. Evt.: '              => [$dps . 'serv/atvEvento/idAtvEvt'],
            'Doc. Tec.: '              => [$comp . 'idDocTec'],
            'Núm. Ped.: '              => [$comp . 'xPed'],
            'Item Ped.: '              => [$comp . 'gItemPed/xItemPed'],
            'Inf. A. T. Mun.: '        => ['xOutInf'],
        ] as $rotulo => $caminhos) {
            $valor = $this->junta(array_map(fn($c) => $this->t($c, ', '), $caminhos), ', ');
            if ($valor !== '') {
                $outras[] = $rotulo . $valor;
            }
        }

        $tot = $dps . 'valores/trib/totTrib/';
        if ($this->t($tot . 'pTotTribSN') !== '') {
            $tributos = 'Alíquota no Simples Nacional: ' . $this->percentual($this->t($tot . 'pTotTribSN'));
        } else {
            $total = fn(string $esfera): string => $this->dinheiro($this->t($tot . 'vTotTrib/vTotTrib' . $esfera))
                ?: ($this->percentual($this->t($tot . 'pTotTrib/pTotTrib' . $esfera)) ?: '-');
            $tributos = 'Totais Aproximados dos Tributos cfe. Lei nº 12.741/2012: Federais: ' . $total('Fed')
                . '; Estaduais: ' . $total('Est') . '; Municipais: ' . $total('Mun');
        }

        return ['linhas' => [[[4, 'INFORMAÇÕES COMPLEMENTARES', null]]], 'informacoes' => [
            'contribuinte' => $this->t($comp . 'xInfComp'),
            'outras'       => implode(' | ', $outras),
            'tributos'     => $tributos,
        ]];
    }

    // --- Leitura do XML ------------------------------------------------------

    private function carregar(string $xml): void
    {
        $anterior = libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $ok  = $dom->loadXML($xml, LIBXML_NONET);
        $erros = array_map(fn($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($anterior);
        if (!$ok) {
            throw new \Exception('XML da NFS-e invalido para gerar PDF: ' . implode('; ', $erros));
        }

        $this->xp  = new \DOMXPath($dom);
        $this->inf = $this->xp->query('//*[local-name()="infNFSe"]')->item(0);
        if (!$this->inf) {
            throw new \Exception('PDF indisponivel: o XML armazenado nao contem uma NFS-e autorizada.');
        }
    }

    /** Caminho exato a partir de infNFSe: ha grupos com o mesmo nome (valores, IBSCBS) na nota e na DPS. */
    private function nos(string $caminho): \DOMNodeList
    {
        $passos = array_map(fn($p) => '*[local-name()="' . $p . '"]', explode('/', $caminho));
        return $this->xp->query('./' . implode('/', $passos), $this->inf);
    }

    private function no(string $caminho): ?\DOMNode
    {
        return $this->nos($caminho)->item(0);
    }

    /** Texto do campo; com $separador, junta as repeticoes. */
    private function t(string $caminho, ?string $separador = null): string
    {
        $textos = [];
        foreach ($this->nos($caminho) as $no) {
            $textos[] = trim(preg_replace('/\s+/u', ' ', $no->textContent));
        }
        return $separador === null ? ($textos[0] ?? '') : implode($separador, $textos);
    }

    private function opcao(string $caminho, array $descricoes): string
    {
        $codigo = $this->t($caminho);
        return $descricoes[$codigo] ?? $codigo;
    }

    /** Data do XML sem converter o fuso: vale o horario declarado na nota. */
    private function data(string $caminho, string $formato): string
    {
        $valor = $this->t($caminho);
        try {
            return $valor === '' ? '' : (new \DateTimeImmutable($valor))->format($formato);
        } catch (\Exception $e) {
            return $valor;
        }
    }

    private function soma(array $caminhos): string
    {
        $valores = array_filter(array_map(fn($c) => $this->t($c), $caminhos), 'is_numeric');
        return $valores ? number_format(array_sum($valores), 2, '.', '') : '';
    }

    private function dinheiro(string $valor): string
    {
        return is_numeric($valor) ? 'R$ ' . number_format((float)$valor, 2, ',', '.') : '';
    }

    private function percentual(string $valor): string
    {
        return is_numeric($valor) ? number_format((float)$valor, 2, ',', '.') . '%' : '';
    }

    private function percentuais(array $caminhos): string
    {
        $valores = array_map(fn($c) => $this->percentual($this->t($c)), $caminhos);
        return array_filter($valores) ? implode(' / ', array_map(fn($v) => $v ?: '-', $valores)) : '';
    }

    private function municipio(string $codigo, string $nome, string $uf = '', string $pais = ''): string
    {
        return $this->junta([$nome, $uf ?: NfseMunicipios::uf($codigo), $pais]);
    }

    private function junta(array $partes, string $separador = ' / '): string
    {
        return implode($separador, array_filter($partes, fn($p) => $p !== ''));
    }

    private function corta(string $texto, int $max): string
    {
        return mb_strlen($texto, 'UTF-8') > $max ? rtrim(mb_substr($texto, 0, $max, 'UTF-8')) . '...' : $texto;
    }

    /** Nota 6: a linha some quando nenhum campo dela existe no XML. */
    private function linhaOpcional(array $linha): ?array
    {
        return array_filter(array_column($linha, 2), fn($v) => $v !== '') ? $linha : null;
    }

    // --- Desenho -------------------------------------------------------------

    private function cabecalho(\TCPDF $pdf, array $dados): void
    {
        $pdf->SetFillColor(...self::CINZA);
        $pdf->Rect(0.20, 0.20, 20.60, 1.26, 'F');

        $logo = dirname(__DIR__) . '/assets/danfse_nfse_logo.png';
        if (is_file($logo)) {
            $pdf->Image($logo, 0.49, 0.44, 4.00, 0.85, 'PNG', '', '', false, 300, '', false, false, 0, 'LM');
        }

        $this->escreve($pdf, 5.41, 0.34, 10.09, 0.36, 'DANFSe v2.1', 9, 'B', 'C');
        $this->escreve($pdf, 5.41, 0.70, 10.09, 0.36, 'Documento Auxiliar da NFS-e', 9, 'B', 'C');
        if ($dados['teste']) {
            $pdf->SetTextColor(255, 0, 0);
            $this->escreve($pdf, 5.41, 1.06, 10.09, 0.36, 'NFS-e SEM VALIDADE JURÍDICA', 9, 'B', 'C');
            $pdf->SetTextColor(0, 0, 0);
        }

        $this->escreve($pdf, 15.62, 0.38, 5.08, 0.40, $dados['municipio'], 8);
        $this->escreve($pdf, 15.62, 0.94, 5.08, 0.24, $dados['ambGer'], 6);
        $this->escreve($pdf, 15.62, 1.19, 5.08, 0.24, $dados['tpAmb'], 6);
        $this->divisoria($pdf, 1.46);
    }

    private function identificacao(\TCPDF $pdf, array $dados): void
    {
        $this->escreve($pdf, self::X0, 1.52, 15.20, 0.30, 'CHAVE DE ACESSO DA NFS-e', 7, 'B');
        $this->escreve($pdf, self::X0, 1.84, 15.20, 0.30, $dados['chave'], 7);
        foreach ($dados['identificacao'] as $i => $linha) {
            $this->linha($pdf, [2.27, 2.96, 3.65][$i], $linha, 0.67, 7);
        }

        $pdf->write2DBarcode($dados['qr_url'], 'QRCODE,M', 17.48, 1.67, 1.52, 1.52, [
            'border' => 0, 'padding' => 0, 'fgcolor' => [0, 0, 0], 'bgcolor' => false,
        ], 'N');
        foreach ([
            'A autenticidade desta NFS-e pode ser verificada pela',
            'leitura deste código QR ou pela consulta da chave de',
            'acesso no portal nacional da NFS-e',
        ] as $i => $texto) {
            $this->escreve($pdf, 15.80, 3.36 + $i * 0.24, 4.72, 0.24, $texto, 6, '', 'C');
        }
    }

    /** Distribui o espaco da pagina unica: descricao do servico inteira e o resto para as informacoes complementares. */
    private function blocos(\TCPDF $pdf, array $blocos): void
    {
        $y = 4.34;
        $topos = [];
        foreach ($blocos as $bloco) {
            $topos[] = $y;
            if (isset($bloco['aviso'])) {
                $this->escreve($pdf, self::X0, $y, self::LARGURA, self::AVISO, $bloco['aviso'], 7, 'B', 'C');
                $y += self::AVISO;
                continue;
            }
            foreach ($bloco['linhas'] as $linha) {
                if (isset($linha['texto'])) {
                    $y += $this->texto($pdf, $y, $linha['rotulo'], $linha['texto'] !== '' ? $linha['texto'] : '-');
                } else {
                    $altura = isset($bloco['informacoes']) ? self::AVISO : self::LINHA;
                    $this->linha($pdf, $y, $linha, $altura);
                    $y += $altura;
                }
            }
            if (isset($bloco['informacoes'])) {
                $this->texto($pdf, $y, '', $this->ajustaInformacoes($pdf, $bloco['informacoes'], self::FIM - $y));
            }
        }
        foreach ($topos as $topo) { // por ultimo, para o sombreado nao cobrir as linhas
            $this->divisoria($pdf, $topo);
        }
    }

    /**
     * Ordem da NT: Inf. Cont. | demais campos | totais dos tributos (linha fixa). Se nao couber,
     * abrevia primeiro o texto livre do contribuinte.
     */
    private function ajustaInformacoes(\TCPDF $pdf, array $info, float $altura): string
    {
        $linhas = max(1, (int)floor(($altura - 0.10) / self::TEXTO));
        $monta = function (int $contribuinte, int $outras) use ($info): string {
            $partes = $this->junta([
                $contribuinte > 0 && $info['contribuinte'] !== '' ? 'Inf. Cont.: ' . $this->corta($info['contribuinte'], $contribuinte) : '',
                $outras > 0 ? $this->corta($info['outras'], $outras) : '',
            ], ' | ');
            return ($partes !== '' ? $this->corta($partes, 1997) . "\n" : '') . $info['tributos'];
        };
        $this->fonte($pdf, '', 7);
        $cabe = fn(string $texto): bool => $pdf->getNumLines($texto, self::LARGURA) <= $linhas;

        $maxOutras = mb_strlen($info['outras'], 'UTF-8');
        // O texto do contribuinte cede lugar aos demais campos dentro do limite de 1997 caracteres.
        for ($n = min(mb_strlen($info['contribuinte'], 'UTF-8'), max(0, 1997 - $maxOutras - 20)); $n > 0; $n -= 50) {
            if ($cabe($monta($n, $maxOutras))) {
                return $monta($n, $maxOutras);
            }
        }
        for ($n = $maxOutras; $n > 0 && !$cabe($monta(0, $n)); $n -= 50);
        return $monta(0, max(0, $n));
    }

    private function texto(\TCPDF $pdf, float $y, string $rotulo, string $texto): float
    {
        $topo = 0.04;
        if ($rotulo !== '') {
            $this->escreve($pdf, self::X0, $y + $topo, self::LARGURA, 0.25, $rotulo, 6, 'B');
            $topo += 0.26;
        }
        $this->fonte($pdf, '', 7);
        $pdf->SetXY(self::X0, $y + $topo);
        $linhas = $pdf->MultiCell(self::LARGURA, self::TEXTO, $texto, 0, 'L', false, 1);
        return max(0.38, $topo + $linhas * self::TEXTO + 0.06);
    }

    private function linha(\TCPDF $pdf, float $y, array $celulas, float $altura, int $rotuloPt = 6): void
    {
        $coluna = 0;
        foreach ($celulas as $celula) {
            [$colunas, $rotulo, $valor] = $celula;
            $x = self::COLUNAS[$coluna];
            $largura = self::COLUNAS[min(4, $coluna + $colunas)] - $x - 0.02;
            $coluna += $colunas;
            if ($valor === null || !empty($celula[3])) {
                $pdf->SetFillColor(...self::CINZA);
                $esquerda = $x === self::X0 ? 0.20 : $x; // encosta na borda da pagina
                $direita  = $coluna === 4 ? 20.80 : $x + $largura;
                $pdf->Rect($esquerda, $y, $direita - $esquerda, $altura, 'F');
            }
            if ($valor === null) {
                $this->escreve($pdf, $x, $y, $largura, $altura, $rotulo, 7, 'B');
                continue;
            }
            $this->escreve($pdf, $x, $y + 0.05, $largura, 0.25, $rotulo, $rotuloPt, 'B');
            $this->escreve($pdf, $x, $y + 0.32, $largura, 0.27, $valor !== '' ? $valor : '-', 7);
        }
    }

    /** Uma linha de texto; comprime na horizontal se passar da largura. */
    private function escreve(\TCPDF $pdf, float $x, float $y, float $w, float $h, string $texto, int $pt, string $estilo = '', string $alinha = 'L'): void
    {
        $this->fonte($pdf, $estilo, $pt);
        $pdf->SetXY($x, $y);
        $pdf->Cell($w, $h, $texto, 0, 0, $alinha, false, '', 1, true, 'T', 'M');
    }

    /** Carrega as fontes como no DANFSe e devolve os arquivos que nao puderam ser usados. */
    public function fontesComFalha(): array
    {
        $this->loadTcpdf();
        $this->carregaFontes(new \TCPDF('P', 'cm', 'A4', true, 'UTF-8', false));
        return array_values(array_diff_key(self::FONTES, $this->fontes));
    }

    /**
     * Os TTF acompanham o addon. O TCPDF grava a versao convertida na pasta 'fontes' do armazenamento
     * protegido, na primeira vez. Se isso falhar, usa a Helvetica do TCPDF. Sem permissao de escrita, nem
     * tenta converter: os avisos do TCPDF sairiam antes do PDF.
     */
    private function carregaFontes(\TCPDF $pdf): void
    {
        $this->fontes = [];
        $dir = NfseStorage::fontesDir($this->config);
        if (!is_dir($dir) && @mkdir($dir, 0700, true)) {
            NfseStorage::protectDir($dir);
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (self::FONTES as $estilo => $arquivo) {
            $nome = self::FONTES_TCPDF[$estilo];
            if (!is_file("$dir/$nome.php") && !is_writable($dir)) {
                continue;
            }
            try {
                \TCPDF_FONTS::addTTFfont(dirname(__DIR__) . '/fontes/' . $arquivo, 'TrueTypeUnicode', '', 32, "$dir/");
                if (is_file("$dir/$nome.php") && $pdf->AddFont('danfse' . $nome, '', "$dir/$nome.php")) {
                    $this->fontes[$estilo] = 'danfse' . $nome;
                }
            } catch (\Throwable $e) {
                // segue com a Helvetica; o diagnostico mostra a falha
            }
        }
    }

    private function fonte(\TCPDF $pdf, string $estilo, int $pt): void
    {
        isset($this->fontes[$estilo]) ? $pdf->SetFont($this->fontes[$estilo], '', $pt) : $pdf->SetFont('helvetica', $estilo, $pt);
    }

    private function divisoria(\TCPDF $pdf, float $y): void
    {
        $pdf->SetLineWidth(0.5 / 72 * 2.54);
        $pdf->Line(0.20, $y, 20.80, $y);
    }

    private function marcaCancelada(\TCPDF $pdf): void
    {
        $this->fonte($pdf, 'B', 90);
        $pdf->SetTextColor(166, 166, 166); // preto a 35%
        $pdf->StartTransform();
        $pdf->Rotate(50, 10.5, 14.85);
        $pdf->SetXY(0, 13.25);
        $pdf->Cell(21, 3.2, 'CANCELADA', 0, 0, 'C', false, '', 0, true, 'T', 'M');
        $pdf->StopTransform();
        $pdf->SetTextColor(0, 0, 0);
    }

    private function loadTcpdf(): void
    {
        if (class_exists('TCPDF')) {
            return;
        }
        $paths = [];
        if (defined('ROOTDIR')) {
            $paths[] = ROOTDIR . '/vendor/tecnickcom/tcpdf/tcpdf.php';
            $paths[] = ROOTDIR . '/vendor/tcpdf/tcpdf.php';
            $paths[] = ROOTDIR . '/includes/tcpdf/tcpdf.php';
        }
        foreach ($paths as $path) {
            if (is_file($path)) {
                require_once $path;
                if (class_exists('TCPDF')) {
                    return;
                }
            }
        }
        throw new \Exception('TCPDF nao encontrado no WHMCS. Nao foi possivel gerar o DANFSe em PDF.');
    }
}
