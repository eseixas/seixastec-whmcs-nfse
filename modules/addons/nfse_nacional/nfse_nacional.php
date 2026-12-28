<?php
/**
 * NFSE Nacional - Addon WHMCS
 * Emissao de Nota Fiscal de Servico Eletronica
 * Padrao: NFSe Nacional SPED v1.02 | API REST SefinNacional
 *
 * @version 1.9.0
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

// --- Metadados ----------------------------------------------------------------

function nfse_nacional_config()
{
    return [
        'name'        => 'NFSE Nacional',
        'description' => 'Emissao de NFS-e via API REST NFSe Nacional (SefinNacional SPED v1.02)',
        'version'     => '1.9.0',
        'author'      => '',
        'language'    => 'portuguese-br',
        'fields'      => [
            // -- Prestador --------------------------------------------------
            'cnpj' => [
                'FriendlyName' => 'CNPJ do Prestador',
                'Type'         => 'text',
                'Size'         => '20',
                'Description'  => 'Com ou sem pontuacao. Aceita o CNPJ alfanumerico. Ex: 00000000000000',
            ],
            'im' => [
                'FriendlyName' => 'Inscricao Municipal',
                'Type'         => 'text',
                'Size'         => '20',
                'Description'  => 'Inscricao Municipal cadastrada na Prefeitura',
            ],
            'razao_social' => [
                'FriendlyName' => 'Razao Social',
                'Type'         => 'text',
                'Size'         => '60',
            ],
            // -- Tributacaoo -------------------------------------------------
            'regime_tributario' => [
                'FriendlyName' => 'Regime Tributario',
                'Type'         => 'dropdown',
                'Options'      => 'Simples Nacional,Simples Nacional - Excesso,Normal',
                'Default'      => 'Simples Nacional',
            ],
            'aliquota_iss' => [
                'FriendlyName' => 'Aliquota ISS (%)',
                'Type'         => 'text',
                'Size'         => '8',
                'Default'      => '2.00',
                'Description'  => 'Aliquota do ISS para o seu servico (ex: 2.00)',
            ],
            'optante_simples' => [
                'FriendlyName' => 'Optante pelo Simples Nacional',
                'Type'         => 'dropdown',
                'Options'      => 'Optante (ME/EPP),Optante (MEI),Nao Optante',
                'Default'      => 'Optante (ME/EPP)',
                'Description'  => 'Status no Simples Nacional',
            ],
            'incentivador_cultural' => [
                'FriendlyName' => 'Incentivador Cultural',
                'Type'         => 'dropdown',
                'Options'      => 'Sim,Nao',
                'Default'      => 'Nao',
            ],
            // -- Servico ----------------------------------------------------
            'item_lista_servico' => [
                'FriendlyName' => 'Item da Lista de Servico (LC 116)',
                'Type'         => 'text',
                'Size'         => '10',
                'Default'      => '01.03',
                'Description'  => 'Ex: 01.03 = hospedagem; 01.06 = consultoria em TI; 01.07 = suporte tecnico (LC 116)',
            ],
            'codigo_tributacao_municipio' => [
                'FriendlyName' => 'Codigo Tributacao Municipio (cTribMun)',
                'Type'         => 'text',
                'Size'         => '20',
                'Default'      => '002',
                'Description'  => 'BH, codigo nacional 010302: dados 001, paginas 002, aplicativos e sistemas 003. Confirme a correlacao municipal. Nao copie o sufixo do CTISS.',
            ],
            'codigo_tributacao_nacional' => [
                'FriendlyName' => 'Codigo Tributacao Nacional',
                'Type'         => 'text',
                'Size'         => '20',
                'Default'      => '010302',
                'Description'  => 'Codigo de tributacao nacional (cTribNac). Fallback global quando nao configurado por produto.',
            ],
            'codigo_nbs' => [
                'FriendlyName' => 'Codigo NBS',
                'Type'         => 'text',
                'Size'         => '20',
                'Default'      => '115061000',
                'Description'  => 'Nomenclatura Brasileira de Servicos (cNBS). Fallback global quando nao configurado por produto.',
            ],
            'ibscbs_cst' => [
                'FriendlyName' => 'IBS/CBS - CST',
                'Type'         => 'text',
                'Size'         => '5',
                'Default'      => '000',
                'Description'  => 'Situacao tributaria IBS/CBS (3 digitos). 000 = tributacao integral. Enviado para nao optantes e, a partir de 2027, para o Simples Nacional.',
            ],
            'ibscbs_cclasstrib' => [
                'FriendlyName' => 'IBS/CBS - cClassTrib',
                'Type'         => 'text',
                'Size'         => '8',
                'Default'      => '000001',
                'Description'  => 'Classificacao tributaria IBS/CBS (6 digitos, deve comecar pelo CST). 000001 = tributado integralmente.',
            ],
            'ibscbs_cindop' => [
                'FriendlyName' => 'IBS/CBS - cIndOp',
                'Type'         => 'text',
                'Size'         => '8',
                'Default'      => '100301',
                'Description'  => 'Indicador da operacao (Anexo VII/VIII). 100301 = demais servicos, local do adquirente (itens 01.xx).',
            ],
            // -- Cliente no exterior: padrao = exportacao do item 01.08, usado pelo cliente fora do Brasil ---
            'exp_trib_issqn' => [
                'FriendlyName' => 'Exterior - Tributacao do ISSQN',
                'Type'         => 'dropdown',
                'Options'      => 'Nao configurado,1 - Operacao tributavel,3 - Exportacao de servico',
                'Default'      => '3 - Exportacao de servico',
                'Description'  => 'Vale para todo cliente com pais diferente do Brasil. 3 = o cliente usa o servico fora do Brasil, sem ISS. Se o resultado ocorre no Brasil, ha ISS: use 1.',
            ],
            'exp_clientes_resultado' => [
                'FriendlyName' => 'Exterior - Clientes com resultado fora do Brasil',
                'Type'         => 'text',
                'Size'         => '60',
                'Default'      => '',
                'Description'  => 'IDs dos clientes do WHMCS, separados por virgula, que voce confirmou que usam o servico fora do Brasil. Sem o ID aqui, a nota de exportacao e recusada.',
            ],
            'exp_md_prestacao' => [
                'FriendlyName' => 'Exterior - Modo de Prestacao',
                'Type'         => 'dropdown',
                'Options'      => 'Nao configurado,1 - Transfronteirico,2 - Consumo no Brasil,3 - Movimento temporario de pessoas fisicas,4 - Consumo no exterior',
                'Default'      => '1 - Transfronteirico',
                'Description'  => 'Campo mdPrestacao. 1 = servico feito no Brasil e entregue pela internet a cliente no exterior.',
            ],
            'exp_mdic' => [
                'FriendlyName' => 'Exterior - Compartilhar com o MDIC',
                'Type'         => 'dropdown',
                'Options'      => 'Nao configurado,0 - Nao enviar,1 - Enviar',
                'Default'      => '0 - Nao enviar',
                'Description'  => 'Indica se a nota deve ser disponibilizada ao MDIC (ministerio do comercio exterior).',
            ],
            'exp_sem_nif' => [
                'FriendlyName' => 'Exterior - Cliente sem NIF',
                'Type'         => 'dropdown',
                'Options'      => 'Nao configurado,1 - Dispensado do NIF,2 - Nao exigencia do NIF',
                'Default'      => 'Nao configurado',
                'Description'  => 'Prefira cadastrar o numero fiscal no Tax ID do cliente. Este motivo vale para todos os clientes sem numero. Sem motivo, a emissao e recusada.',
            ],
            'exp_ibscbs_cst' => [
                'FriendlyName' => 'Exterior - IBS/CBS CST',
                'Type'         => 'text',
                'Size'         => '5',
                'Default'      => '410',
                'Description'  => 'CST para cliente no exterior (3 digitos). 410 = imunidade e nao incidencia.',
            ],
            'exp_ibscbs_cclasstrib' => [
                'FriendlyName' => 'Exterior - IBS/CBS cClassTrib',
                'Type'         => 'text',
                'Size'         => '8',
                'Default'      => '410004',
                'Description'  => 'Classificacao para cliente no exterior (6 digitos, deve comecar pelo CST). 410004 = exportacao de bens e servicos.',
            ],
            'exp_ibscbs_cindop' => [
                'FriendlyName' => 'Exterior - IBS/CBS cIndOp',
                'Type'         => 'text',
                'Size'         => '8',
                'Default'      => '',
                'Description'  => 'Indicador da operacao para cliente no exterior (6 digitos). Deixe vazio se o CST nao for tributado (400, 410 ou 820).',
            ],
            'perc_trib_sn' => [
                'FriendlyName' => 'Percentual Total de Tributos SN (%)',
                'Type'         => 'text',
                'Size'         => '8',
                'Default'      => '6.00',
                'Description'  => 'pTotTribSN: percentual total de tributos do Simples Nacional (ex: 6.00)',
            ],
            'tp_ret_issqn' => [
                'FriendlyName' => 'Tipo Retencao ISSQN',
                'Type'         => 'dropdown',
                'Options'      => 'Nao retido,Retido pelo tomador,Retido pelo intermediario',
                'Default'      => 'Nao retido',
                'Description'  => 'tpRetISSQN: indica se o ISS e retido na fonte.',
            ],
            'discriminacao_padrao' => [
                'FriendlyName' => 'Discriminacao Padrao do Servico',
                'Type'         => 'text',
                'Size'         => '120',
                'Default'      => 'Servicos de tecnologia e hospedagem',
                'Description'  => 'Complementado automaticamente com detalhes da fatura',
            ],
            'codigo_municipio_prestacao' => [
                'FriendlyName' => 'Codigo Municipio de Prestacao (IBGE)',
                'Type'         => 'text',
                'Size'         => '10',
                'Default'      => '3106200',
                'Description'  => 'BH = 3106200',
            ],
            // -- Ambiente ---------------------------------------------------
            'ambiente' => [
                'FriendlyName' => 'Ambiente',
                'Type'         => 'dropdown',
                'Options'      => 'Producao Restrita (Testes),Producao',
                'Default'      => 'Producao Restrita (Testes)',
                'Description'  => 'Use Homologacao ate validar o funcionamento',
            ],
            // -- Emissao ----------------------------------------------------
            'emissao_automatica' => [
                'FriendlyName' => 'Modo de Emissao',
                'Type'         => 'dropdown',
                'Options'      => 'Manual,Ao emitir a fatura,Ao pagar a fatura',
                'Default'      => 'Ao pagar a fatura',
                'Description'  => 'Manual: emita pelo dashboard. Ao criar: emite ao gerar a fatura. Ao pagar: emite quando a fatura for paga.',
            ],

            // -- Debug -----------------------------------------------------
            'debug_ativo' => [
                'FriendlyName' => 'Debug',
                'Type'         => 'yesno',
                'Description'  => 'Salva arquivos debug_*.xml e debug_*.txt em armazenamento protegido quando configurado. Desative em producao apos homologar.',
            ],
            'storage_path' => [
                'FriendlyName' => 'Caminho de Armazenamento Protegido',
                'Type'         => 'text',
                'Size'         => '120',
                'Default'      => '{ROOTDIR}/../nfse_nacional_data',
                'Description'  => 'Obrigatorio fora do webroot. Aceita {ROOTDIR}. Padrao: {ROOTDIR}/../nfse_nacional_data. Caminho dentro do WHMCS e recusado.',
            ],
            // -- Numeracao DPS ----------------------------------------------
            'ndps_offset' => [
                'FriendlyName' => 'Numero DPS Inicial',
                'Type'         => 'text',
                'Size'         => '10',
                'Default'      => '1',
                'Description'  => 'Use para evitar conflito com outro sistema emissor. Ex: se o outro sistema ja emitiu ate DPS 500, coloque 501 aqui. O proximo DPS deste addon sera o maior entre este valor e o ultimo ja emitido.',
            ],
            'serie' => [
                'FriendlyName' => 'Serie da NFS-e',
                'Type'         => 'text',
                'Size'         => '5',
                'Default'      => '2',
                'Description'  => 'Numero da serie da DPS. Padrao: 2. Verifique com sua prefeitura a serie correta.',
            ],
        ],
    ];
}

// --- Ativacaoo -----------------------------------------------------------------

function nfse_nacional_ensure_schema()
{
    if (!Capsule::schema()->hasTable('mod_nfse_nacional')) {
        Capsule::schema()->create('mod_nfse_nacional', function ($t) {
            $t->increments('id');
            $t->integer('invoice_id')->unsigned()->unique();
            $t->integer('client_id')->unsigned();
            $t->string('numero_nfse', 30)->nullable();
            $t->string('n_dfse', 20)->nullable();
            $t->unsignedInteger('n_dps')->nullable();
            $t->string('codigo_verificacao', 60)->nullable();
            $t->decimal('valor', 10, 2)->default(0);
            $t->decimal('valor_iss', 10, 2)->default(0);
            $t->enum('status', ['pendente', 'emitida', 'cancelada', 'erro'])->default('pendente');
            $t->text('xml_enviado')->nullable();
            $t->text('xml_retorno')->nullable();
            $t->text('mensagem_erro')->nullable();
            $t->timestamp('emitida_em')->nullable();
            $t->timestamps();
        });
    } else {
        $cols = Capsule::schema()->getColumnListing('mod_nfse_nacional');

        $missing = function (string $column) use ($cols): bool {
            return !in_array($column, $cols, true);
        };

        if ($missing('valor_iss')) {
            Capsule::schema()->table('mod_nfse_nacional', function ($t) {
                $t->decimal('valor_iss', 10, 2)->default(0)->after('valor');
            });
        }
        if ($missing('codigo_verificacao')) {
            Capsule::schema()->table('mod_nfse_nacional', function ($t) {
                $t->string('codigo_verificacao', 60)->nullable()->after('numero_nfse');
            });
        }
        if ($missing('mensagem_erro')) {
            Capsule::schema()->table('mod_nfse_nacional', function ($t) {
                $t->text('mensagem_erro')->nullable()->after('xml_retorno');
            });
        }
        if ($missing('n_dfse')) {
            Capsule::schema()->table('mod_nfse_nacional', function ($t) {
                $t->string('n_dfse', 20)->nullable()->after('numero_nfse');
            });
        }
        if ($missing('n_dps')) {
            Capsule::schema()->table('mod_nfse_nacional', function ($t) {
                $t->unsignedInteger('n_dps')->nullable()->after('n_dfse');
            });
        }
    }

    if (!Capsule::schema()->hasTable('mod_nfse_nacional_produtos')) {
        Capsule::schema()->create('mod_nfse_nacional_produtos', function ($t) {
            $t->increments('id');
            $t->integer('product_id')->unsigned()->unique();
            $t->string('item_lista_servico', 10)->nullable();
            $t->string('codigo_tributacao_municipio', 20)->nullable();
            $t->string('codigo_tributacao_nacional', 20)->nullable();
            $t->string('codigo_nbs', 20)->nullable();
            $t->timestamps();
        });
    }

    if (!Capsule::schema()->hasTable('mod_nfse_nacional_log')) {
        Capsule::schema()->create('mod_nfse_nacional_log', function ($t) {
            $t->increments('id');
            $t->integer('invoice_id')->unsigned()->nullable();
            $t->enum('tipo', ['info', 'success', 'error', 'warning'])->default('info');
            $t->string('acao', 100);
            $t->text('mensagem');
            $t->text('dados')->nullable();
            $t->timestamps();
        });
    }

    if (!Capsule::schema()->hasTable('mod_nfse_nacional_clientes')) {
        Capsule::schema()->create('mod_nfse_nacional_clientes', function ($t) {
            $t->integer('client_id')->unsigned()->primary();
            $t->string('emissao_modo', 20)->default('default');
            $t->timestamp('updated_at')->nullable();
        });
    }

    require_once __DIR__ . '/lib/NfseStorage.php';
    try {
        $cfg = Capsule::table('tbladdonmodules')
            ->where('module', 'nfse_nacional')
            ->pluck('value', 'setting')
            ->toArray();
    } catch (\Throwable $e) {
        $cfg = [];
    }
    NfseStorage::protectDir(NfseStorage::certDir($cfg));
    NfseStorage::protectDir(NfseStorage::debugDir($cfg));
    NfseStorage::protectDir(NfseStorage::cacheDir($cfg));
    NfseStorage::protectDir(NfseStorage::fontesDir($cfg));

    $legacyCertDir = __DIR__ . '/certs';
    if (is_dir($legacyCertDir)) {
        file_put_contents($legacyCertDir . '/.htaccess', "Require all denied\nDeny from all\n");
        file_put_contents($legacyCertDir . '/index.php', "<?php // silence");
    }
}

function nfse_nacional_backfill_ndps()
{
    try {
        $semNdps = Capsule::table('mod_nfse_nacional')
            ->whereNull('n_dps')
            ->whereNotNull('xml_enviado')
            ->get(['id', 'xml_enviado']);

        foreach ($semNdps as $row) {
            if (preg_match('/<nDPS>(\d+)<\/nDPS>/', $row->xml_enviado, $mx)) {
                Capsule::table('mod_nfse_nacional')
                    ->where('id', $row->id)
                    ->update(['n_dps' => (int)$mx[1]]);
            }
        }
    } catch (\Exception $ignored) {
        // A migracao de compatibilidade nao deve bloquear a interface.
    }
}

function nfse_nacional_activate()
{
    try {
        nfse_nacional_ensure_schema();

        return ['status' => 'success', 'description' => 'Addon NFSE Nacional v1.9.0 instalado com sucesso!'];
    } catch (\Exception $e) {
        return ['status' => 'error', 'description' => 'Erro: ' . $e->getMessage()];
    }
}

function nfse_nacional_deactivate()
{
    return ['status' => 'success', 'description' => 'Desativado. Historico e certificados preservados.'];
}

// --- Interface ----------------------------------------------------------------

function nfse_nacional_output($vars)
{
    try {
        nfse_nacional_ensure_schema();
        nfse_nacional_backfill_ndps();
    } catch (\Exception $ignored) {
        // O controller exibira erros de banco quando uma acao depender do schema.
    }

    require_once __DIR__ . '/lib/NfseController.php';
    $action = isset($_GET['action']) ? preg_replace('/[^a-z_]/', '', $_GET['action']) : 'dashboard';
    $ctrl   = new NfseController($vars);

    switch ($action) {
        case 'emitir':       $ctrl->emitir();       break;
        case 'cancelar':     $ctrl->cancelar();     break;
        case 'upload_cert':  $ctrl->uploadCert();   break;
        case 'exportar':     $ctrl->exportar();     break;
        case 'diagnostico':  $ctrl->diagnostico();  break;
        case 'log':          $ctrl->log();          break;
        case 'ver_nfse':     $ctrl->verNfse();      break;
        case 'download_xml': $ctrl->downloadXml();  break;
        case 'download_pdf': $ctrl->downloadPdf();  break;
        case 'produtos':     $ctrl->produtos();     break;
        case 'clientes':     $ctrl->clientes();     break;
        default:             $ctrl->dashboard();    break;
    }
}

function nfse_nacional_sidebar($vars)
{
    $l = $vars['modulelink'];
    return '<div class="widget"><div class="widget-header"><h3><i class="fa fa-file-text"></i> NFSE Nacional</h3></div>
        <div class="widget-content"><ul class="list-group">
            <li class="list-group-item"><a href="' . $l . '"><i class="fa fa-dashboard"></i> Dashboard</a></li>
            <li class="list-group-item"><a href="' . $l . '&action=exportar"><i class="fa fa-download"></i> Exportar</a></li>
            <li class="list-group-item"><a href="' . $l . '&action=upload_cert"><i class="fa fa-certificate"></i> Certificado Digital</a></li>
            <li class="list-group-item"><a href="' . $l . '&action=diagnostico"><i class="fa fa-stethoscope"></i> Diagnostico</a></li>
            <li class="list-group-item"><a href="' . $l . '&action=clientes"><i class="fa fa-users"></i> Clientes</a></li>
            <li class="list-group-item"><a href="' . $l . '&action=log"><i class="fa fa-list"></i> Log de Emissoes</a></li>
        </ul></div></div>';
}
