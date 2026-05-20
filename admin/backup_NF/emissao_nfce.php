<?php
// Arquivo: /admin/emissao_nfce.php
// Rastreador de Erros Ativado (Evita tela em branco / Erro 500 silencioso)
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

// Trava de Negócio: Módulo restrito a assinantes Premium
if ((int)$sessao_plano_id !== 2) {
    header("Location: " . BASE_URL . "/admin/index.php?erro_acesso=nfce_premium");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

// ==========================================
// FUNÇÕES DE APOIO FISCAL (PADRÃO SEFAZ)
// ==========================================
function gerarChaveAcesso($uf, $anoMes, $cnpj, $modelo, $serie, $numero, $tipoEmissao, $codigoNumerico) {
    $chave = sprintf("%02d%s%s%02d%03d%09d%1d%08d", $uf, $anoMes, $cnpj, $modelo, $serie, $numero, $tipoEmissao, $codigoNumerico);
    $soma = 0; $peso = 2;
    for ($i = strlen($chave) - 1; $i >= 0; $i--) {
        $soma += $chave[$i] * $peso;
        $peso = ($peso == 9) ? 2 : $peso + 1;
    }
    $dv = 11 - ($soma % 11);
    $dv = ($dv >= 10) ? 0 : $dv;
    return $chave . $dv;
}

function getCodigoUF($uf) {
    $ufs = ['RO'=>11, 'AC'=>12, 'AM'=>13, 'RR'=>14, 'PA'=>15, 'AP'=>16, 'TO'=>17, 'MA'=>21, 'PI'=>22, 'CE'=>23, 'RN'=>24, 'PB'=>25, 'PE'=>26, 'AL'=>27, 'SE'=>28, 'BA'=>29, 'MG'=>31, 'ES'=>32, 'RJ'=>33, 'SP'=>35, 'PR'=>41, 'SC'=>42, 'RS'=>43, 'MS'=>50, 'MT'=>51, 'GO'=>52, 'DF'=>53];
    return $ufs[strtoupper($uf)] ?? 35;
}

function mapearPagamento($forma) {
    $mapa = ['dinheiro' => '01', 'cheque' => '02', 'credito' => '03', 'debito' => '04', 'pix' => '17'];
    return $mapa[strtolower((string)$forma)] ?? '99';
}

// ==========================================
// API REST INTERNA (AJAX)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ini_set('display_errors', 0); // Desativa avisos visuais do PHP para não corromper o JSON de resposta
    header('Content-Type: application/json');
    
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    // Uso de Throwable blinda Fatal Errors (Erro 500) e os envia limpos pro Front-end
    try {
        if ($acao === 'emitir_nfce') {
            $nota_venda_id = (int)$data['nota_venda_id'];

            // 1. Lazy Load Sênior: Só chama as bibliotecas pesadas na hora de emitir
            if (!file_exists('../classes/SefazSigner.php') || !file_exists('../classes/SefazTransmitter.php')) {
                throw new Exception("Bibliotecas da SEFAZ não localizadas no diretório /classes/.");
            }
            require_once '../classes/SefazSigner.php';
            require_once '../classes/SefazTransmitter.php';

            // 2. Coleta de Configurações Fiscais do Tenant
            $stmt_f = $conn->prepare("
                SELECT e.*, cf.certificado_pfx_path, cf.certificado_senha, cf.regime_tributario, cf.csc, cf.id_csc 
                FROM empresas e 
                INNER JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id 
                WHERE e.id = ?
            ");
            $stmt_f->execute([$sessao_empresa_id]);
            $fiscal = $stmt_f->fetch(PDO::FETCH_ASSOC);

            if (empty($fiscal['certificado_pfx_path'])) throw new Exception("Certificado Digital A1 não configurado no painel Fiscal.");
            if (empty($fiscal['csc']) || empty($fiscal['id_csc'])) throw new Exception("Token CSC e ID CSC obrigatórios para emitir NFCe. Preencha no painel Fiscal.");

            $conn->beginTransaction();

            // 3. Validação da Venda Original
            $stmt_v = $conn->prepare("SELECT * FROM notas_venda WHERE id = ? AND empresa_id = ?");
            $stmt_v->execute([$nota_venda_id, $sessao_empresa_id]);
            $venda = $stmt_v->fetch(PDO::FETCH_ASSOC);

            if (!$venda) throw new Exception("Venda de balcão não localizada ou você não tem permissão.");

            // 4. Resolução de Consumidor (Se não houver cliente, usa Consumidor Final)
            $dest_xml = "";
            $cliente_id_venda = !empty($venda['cliente_id']) ? $venda['cliente_id'] : null;

            if ($cliente_id_venda) {
                $stmt_cli = $conn->prepare("SELECT cpf_cnpj, nome_razao_social FROM clientes WHERE id = ?");
                $stmt_cli->execute([$cliente_id_venda]);
                $cli = $stmt_cli->fetch(PDO::FETCH_ASSOC);
                
                if ($cli && !empty($cli['cpf_cnpj'])) {
                    $doc_limpo = preg_replace('/\D/', '', $cli['cpf_cnpj']);
                    $tag_doc = (strlen($doc_limpo) > 11) ? "CNPJ" : "CPF";
                    $dest_xml = "<dest><$tag_doc>$doc_limpo</$tag_doc><xNome>".htmlspecialchars($cli['nome_razao_social'], ENT_XML1)."</xNome><indIEDest>9</indIEDest></dest>";
                }
            }

            // 5. Numeração e Chave de Acesso
            $stmt_num = $conn->prepare("SELECT COALESCE(MAX(numero), 0) + 1 FROM notas_fiscais WHERE empresa_id = ? AND modelo = '65'");
            $stmt_num->execute([$sessao_empresa_id]);
            $nNF = $stmt_num->fetchColumn();

            $uf_ibge = getCodigoUF($fiscal['estado']);
            $cnpj_emissor = preg_replace('/\D/', '', $fiscal['cpf_cnpj']);
            $cNF = str_pad(rand(1, 99999999), 8, '0', STR_PAD_LEFT);
            $chave = gerarChaveAcesso($uf_ibge, date('ym'), $cnpj_emissor, '65', '001', $nNF, '1', $cNF);

            // 6. Itens e Tributação
            $stmt_i = $conn->prepare("
                SELECT nvi.*, p.codigo_barras, p.descricao, p.unidade_medida, p.ncm, p.cst_csosn 
                FROM notas_venda_itens nvi 
                INNER JOIN produtos p ON nvi.produto_id = p.id 
                WHERE nvi.nota_venda_id = ?
            ");
            $stmt_i->execute([$nota_venda_id]);
            $itens = $stmt_i->fetchAll(PDO::FETCH_ASSOC);

            if (count($itens) === 0) throw new Exception("Não há produtos vinculados a esta venda.");

            $xml_det = '';
            foreach ($itens as $idx => $item) {
                $n = $idx + 1;
                $xml_det .= '
                <det nItem="'.$n.'">
                    <prod>
                        <cProd>'.$item['produto_id'].'</cProd>
                        <cEAN>'.($item['codigo_barras'] ?: 'SEM GTIN').'</cEAN>
                        <xProd>'.htmlspecialchars($item['descricao'], ENT_XML1).'</xProd>
                        <NCM>'.$item['ncm'].'</NCM><CFOP>5102</CFOP>
                        <uCom>'.$item['unidade_medida'].'</uCom>
                        <qCom>'.number_format($item['quantidade'], 4, '.', '').'</qCom>
                        <vUnCom>'.number_format($item['valor_unitario'], 4, '.', '').'</vUnCom>
                        <vProd>'.number_format($item['valor_total'], 2, '.', '').'</vProd>
                        <cEANTrib>'.($item['codigo_barras'] ?: 'SEM GTIN').'</cEANTrib>
                        <uTrib>'.$item['unidade_medida'].'</uTrib>
                        <qTrib>'.number_format($item['quantidade'], 4, '.', '').'</qTrib>
                        <vUnTrib>'.number_format($item['valor_unitario'], 4, '.', '').'</vUnTrib>
                        <indTot>1</indTot>
                    </prod>
                    <imposto>
                        <ICMS>
                            <ICMSSN102><orig>0</orig><CSOSN>'.$item['cst_csosn'].'</CSOSN></ICMSSN102>
                        </ICMS>
                    </imposto>
                </det>';
            }

            // 7. Montagem XML Esqueleto
            $tPag = mapearPagamento($venda['forma_pagamento']);
            $xml = '<?xml version="1.0" encoding="UTF-8"?>
            <NFe xmlns="http://www.portalfiscal.inf.br/nfe">
                <infNFe versao="4.00" Id="NFe'.$chave.'">
                    <ide>
                        <cUF>'.$uf_ibge.'</cUF><cNF>'.$cNF.'</cNF><natOp>VENDA AO CONSUMIDOR</natOp>
                        <mod>65</mod><serie>1</serie><nNF>'.$nNF.'</nNF><dhEmi>'.date('Y-m-d\TH:i:sP').'</dhEmi>
                        <tpNF>1</tpNF><idDest>1</idDest><cMunFG>'.$uf_ibge.'00000</cMunFG><tpImp>4</tpImp>
                        <tpEmis>1</tpEmis><cDV>'.substr($chave, -1).'</cDV><tpAmb>2</tpAmb><finNFe>1</finNFe>
                        <indFinal>1</indFinal><indPres>1</indPres><procEmi>0</procEmi><verProc>CPXB_ERP_2.6</verProc>
                    </ide>
                    <emit>
                        <CNPJ>'.$cnpj_emissor.'</CNPJ><xNome>'.htmlspecialchars($fiscal['nome_razao_social'], ENT_XML1).'</xNome>
                        <enderEmit>
                            <xLgr>'.htmlspecialchars($fiscal['rua'], ENT_XML1).'</xLgr><nro>'.$fiscal['numero'].'</nro>
                            <xBairro>'.htmlspecialchars($fiscal['bairro'], ENT_XML1).'</xBairro><cMun>'.$uf_ibge.'00000</cMun>
                            <xMun>'.htmlspecialchars($fiscal['cidade'], ENT_XML1).'</xMun><UF>'.$fiscal['estado'].'</UF>
                            <CEP>'.preg_replace('/\D/', '', $fiscal['cep']).'</CEP><cPais>1058</cPais><xPais>BRASIL</xPais>
                        </enderEmit>
                        <IE>ISENTO</IE><CRT>'.$fiscal['regime_tributario'].'</CRT>
                    </emit>
                    '.$dest_xml.'
                    '.$xml_det.'
                    <total>
                        <ICMSTot>
                            <vBC>0.00</vBC><vICMS>0.00</vICMS><vICMSDeson>0.00</vICMSDeson><vFCP>0.00</vFCP>
                            <vBCST>0.00</vBCST><vST>0.00</vST><vFCPST>0.00</vFCPST><vFCPSTRet>0.00</vFCPSTRet>
                            <vProd>'.number_format($venda['valor_total'], 2, '.', '').'</vProd>
                            <vFrete>0.00</vFrete><vSeg>0.00</vSeg><vDesc>0.00</vDesc><vII>0.00</vII>
                            <vIPI>0.00</vIPI><vIPIDevol>0.00</vIPIDevol><vPIS>0.00</vPIS><vCOFINS>0.00</vCOFINS>
                            <vOutro>0.00</vOutro><vNF>'.number_format($venda['valor_total'], 2, '.', '').'</vNF>
                        </ICMSTot>
                    </total>
                    <transp><modFrete>9</modFrete></transp>
                    <pag><detPag><tPag>'.$tPag.'</tPag><vPag>'.number_format($venda['valor_total'], 2, '.', '').'</vPag></detPag></pag>
                </infNFe>
            </NFe>';

            // 8. Assinatura e QR Code (Regra específica NFCe)
            $signer = new SefazSigner(__DIR__ . '/../' . $fiscal['certificado_pfx_path'], $fiscal['certificado_senha']);
            $xml_assinado = $signer->signXML($xml);

            // Geração de Hash QR Code
            $id_csc = str_pad((string)$fiscal['id_csc'], 6, '0', STR_PAD_LEFT);
            $cHash = sha1($chave . "|2|2|" . $id_csc . $fiscal['csc']); // Ambiente 2 (Homologação) na string de base
            $qrCode_url = "https://homologacao.sefaz.".strtolower($fiscal['estado']).".gov.br/ConsultaNFCe/qrcode.aspx?p=".$chave."|2|2|".$id_csc."|".strtoupper($cHash);

            $infNFeSupl = "<infNFeSupl><qrCode><![CDATA[$qrCode_url]]></qrCode><urlChave>https://www.sefaz.{$fiscal['estado']}.gov.br/nfce/consulta</urlChave></infNFeSupl></NFe>";
            $xml_final = str_replace('</NFe>', $infNFeSupl, $xml_assinado);

            // 9. Transmissão
            $transmitter = new SefazTransmitter(__DIR__ . '/../' . $fiscal['certificado_pfx_path'], $fiscal['certificado_senha'], $uf_ibge, '2'); // Homologação
            $retorno = $transmitter->sendAutorizacao($xml_final);

            if ($retorno['sucesso']) {
                $xml_path = 'storage/xml/'.$chave.'.xml';
                file_put_contents(__DIR__.'/../'.$xml_path, $retorno['xml_retorno']);

                // Proteção contra variável indefinida no cliente_id inserido ($cliente_id_venda)
                $sql = "INSERT INTO notas_fiscais (empresa_id, nota_venda_id, cliente_id, natureza_operacao, modelo, numero, chave_acesso, status, protocolo, xml_path, valor_total, data_emissao) VALUES (?, ?, ?, 'VENDA AO CONSUMIDOR', '65', ?, ?, 'autorizada', ?, ?, ?, NOW())";
                $conn->prepare($sql)->execute([$sessao_empresa_id, $nota_venda_id, $cliente_id_venda, $nNF, $chave, $retorno['nProt'], $xml_path, $venda['valor_total']]);
                
                $conn->prepare("UPDATE notas_venda SET status = 'autorizada' WHERE id = ?")->execute([$nota_venda_id]);

                $conn->commit();
                echo json_encode(['status' => 'success', 'numero_nfce' => $nNF, 'sefaz_motivo' => $retorno['xMotivo']]);
            } else {
                throw new Exception("Rejeição Sefaz: " . $retorno['xMotivo']);
            }
            exit();

        }
    } catch (Throwable $e) { // Captura Fatal Errors, Parse Errors e Exceptions
        if ($conn->inTransaction()) $conn->rollBack();
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit();
    }
}

// ==========================================
// QUERIES DE LISTAGEM (Página GET)
// ==========================================
try {
    $vendas_pendentes = $conn->prepare("
        SELECT nv.*, u.nome as operador 
        FROM notas_venda nv 
        INNER JOIN usuarios u ON nv.usuario_id = u.id 
        WHERE nv.empresa_id = ? AND nv.status = 'finalizada_balcao' 
        ORDER BY nv.id DESC
    ");
    $vendas_pendentes->execute([$sessao_empresa_id]);
    $lista_pendentes = $vendas_pendentes->fetchAll(PDO::FETCH_ASSOC);

    $ultimas_nfce = $conn->prepare("
        SELECT * FROM notas_fiscais 
        WHERE empresa_id = ? AND modelo = '65' 
        ORDER BY id DESC LIMIT 20
    ");
    $ultimas_nfce->execute([$sessao_empresa_id]);
    $lista_nfce = $ultimas_nfce->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // Evita crash visual se o banco estiver instável
    $lista_pendentes = [];
    $lista_nfce = [];
    $erro_banco = "Erro ao carregar dados: " . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestão NFCe | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        * { box-sizing: border-box; }

        /* TRAVA DE SCROLL HORIZONTAL ABSOLUTA */
        html, body {
            max-width: 100vw;
            overflow-x: hidden;
        }

        /* HEADER NATIVO S/ OVERRIDES GLOBAIS */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; margin: 0; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        /* ENCAPSULAMENTO DE LARGURA 95% ISOLADO */
        .content-wrapper { 
            width: 95%; 
            max-width: 1600px;
            margin: 0 auto; 
            padding-top: 15px; 
            padding-bottom: 40px; 
        }

        .page-header { margin-bottom: 20px; border-bottom: 2px solid var(--border-color, #eee); padding-bottom: 10px; }
        .page-header h2 { color: var(--cpxb-blue, #1565c0); margin: 0; font-size: 1.6rem; }
        .page-header p { color: #666; margin: 5px 0 0 0; font-size: 0.95rem; }

        /* PAINÉIS DE CONTEÚDO E GRID ISOLADO */
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 25px; border-top: 4px solid var(--cpxb-blue, #1565c0); width: 100%; }
        .section-title { font-size: 1.1rem; color: var(--cpxb-blue, #1565c0); border-bottom: 1px solid #eee; padding-bottom: 5px; margin-bottom: 15px; font-weight: bold; text-transform: uppercase; }
        
        /* BOTÕES */
        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 0.85rem; text-transform: uppercase; transition: 0.3s; }
        .btn-action:hover { background: var(--cpxb-black, #111); }
        .btn-action:disabled { background: #9e9e9e; cursor: not-allowed; }
        .btn-action-auto { width: auto; }
        
        .btn-edit { display: inline-block; background: var(--cpxb-pink, #d81b60); color: #fff; padding: 8px 15px; border-radius: 4px; text-decoration: none; font-size: 0.8rem; font-weight: bold; transition: 0.3s; }
        .btn-edit:hover { background: #111; color: #fff; }
        
        /* STATUS E BADGES */
        .badge { padding: 5px 10px; border-radius: 4px; font-size: 0.75rem; font-weight: bold; color: #fff; }

        /* TABELA RESPONSIVA: Trava Scroll apenas interno */
        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border: 1px solid var(--border-color, #eee); border-radius: 6px; }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color, #eee); text-align: left; font-size: 0.9rem; }
        .data-table th { background: var(--bg-light, #f4f6f8); color: #333; font-weight: bold; text-transform: uppercase; font-size: 0.8rem; }
        .data-table tr:hover { background: #fdfdfd; }

        /* RESPONSIVIDADE */
        @media (max-width: 768px) {
            .content-wrapper { width: 95%; padding-top: 10px; }
            .form-panel { padding: 15px; }
            .btn-action-auto { width: 100%; }
        }
        @media (max-width: 480px) {
            .top-bar { padding: 10px; }
            .brand-text { font-size: 1.2rem; }
            .header-logo-dash { width: 30px; height: 30px; }
        }
    </style>
</head>
<body>
    
    <header class="top-bar">
        <div class="top-bar-custom">
            <button id="menu-toggle" class="menu-toggle">☰</button>
            <div class="brand-container">
                <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo-dash" onerror="this.style.display='none'">
                <div class="brand-text">CPXB <span>ERP</span></div>
            </div>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>
        
        <main class="content">
            
            <!-- ISOLAMENTO CENTRAL DO CONTEÚDO (95%) -->
            <div class="content-wrapper">
                
                <div class="page-header">
                    <h2>Transmissão de NFC-e (Cupom Fiscal)</h2>
                    <p>Converta vendas de balcão em documentos fiscais autorizados na SEFAZ.</p>
                </div>
                
                <?php if (isset($erro_banco)): ?>
                    <div style="background: #ffebee; color: #c62828; padding: 15px; border-radius: 6px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #c62828;">
                        <?php echo htmlspecialchars($erro_banco); ?>
                    </div>
                <?php endif; ?>

                <!-- PAINEL 1: PENDENTES -->
                <div class="form-panel" style="display: block;">
                    <div class="section-title" style="margin-top:0;">Vendas Pendentes de Emissão</div>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="width: 120px;">Pedido #</th>
                                    <th>Data / Hora</th>
                                    <th>Operador de Caixa</th>
                                    <th style="text-align: right;">Total R$</th>
                                    <th style="text-align: center; width: 180px;">Ação SEFAZ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($lista_pendentes) > 0): ?>
                                    <?php foreach ($lista_pendentes as $v): ?>
                                    <tr>
                                        <td><strong>#<?php echo str_pad($v['numero_nota'], 5, '0', STR_PAD_LEFT); ?></strong></td>
                                        <td style="color: #555;"><?php echo date('d/m/Y H:i', strtotime($v['data_emissao'])); ?></td>
                                        <td style="color: var(--cpxb-blue, #1565c0); font-weight: bold;"><?php echo htmlspecialchars($v['operador']); ?></td>
                                        <td style="font-weight:bold; color:var(--success-color, #2e7d32); text-align: right;">R$ <?php echo number_format($v['valor_total'], 2, ',', '.'); ?></td>
                                        <td style="text-align:center;">
                                            <button class="btn-action btn-action-auto" style="width: 100%;" onclick="emitirNfce(<?php echo $v['id']; ?>, this)">EMITIR NFC-E</button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="5" style="text-align:center; padding: 40px 10px; color:#999; font-weight: bold;">Nenhuma venda de balcão pendente para faturamento.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- PAINEL 2: HISTÓRICO DE AUTORIZADAS -->
                <div class="form-panel" style="display: block; border-top-color: var(--cpxb-pink, #d81b60);">
                    <div class="section-title" style="margin-top:0;">Últimas NFC-e Autorizadas e Impressão</div>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="width: 100px;">Nº NFCe</th>
                                    <th>Chave de Acesso Sefaz</th>
                                    <th style="text-align: center;">Status</th>
                                    <th style="text-align: center; width: 150px;">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($lista_nfce) > 0): ?>
                                    <?php foreach ($lista_nfce as $nf): ?>
                                    <tr>
                                        <td><strong>#<?php echo str_pad($nf['numero'], 5, '0', STR_PAD_LEFT); ?></strong></td>
                                        <td style="font-family:monospace; font-size:0.85rem; color: #555;"><?php echo htmlspecialchars($nf['chave_acesso']); ?></td>
                                        <td style="text-align: center;">
                                            <span class="badge" style="background:var(--success-color, #2e7d32);"><?php echo strtoupper($nf['status']); ?></span>
                                        </td>
                                        <td style="text-align:center;">
                                            <a href="imprimir.php?tipo=NFCe&id=<?php echo $nf['id']; ?>" target="_blank" class="btn-edit">IMPRIMIR (DANFE)</a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="4" style="text-align:center; padding: 40px 10px; color:#999; font-weight: bold;">Nenhuma NFCe emitida ainda nesta unidade.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div> <!-- FIM DO WRAPPER 95% -->

        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        async function emitirNfce(vendaId, btn) {
            const rotuloOriginal = btn.innerText;
            btn.disabled = true; 
            btn.innerText = "ASSINANDO NA SEFAZ...";
            btn.style.background = "#e65100"; // Laranja status de processamento
            
            try {
                const res = await fetch('emissao_nfce.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({acao: 'emitir_nfce', nota_venda_id: vendaId})
                });
                
                const data = await res.json();
                
                if (data.status === 'success') {
                    alert("✅ NFC-e #" + data.numero_nfce + " autorizada com sucesso!");
                    window.location.reload();
                } else {
                    alert("❌ Rejeição ou Falha: " + data.message);
                    btn.disabled = false; 
                    btn.innerText = rotuloOriginal;
                    btn.style.background = "";
                }
            } catch(e) {
                alert("❌ Falha crítica de conexão. O servidor não respondeu ou houve timeout da SEFAZ.");
                btn.disabled = false; 
                btn.innerText = "TENTAR NOVAMENTE";
                btn.style.background = "";
            }
        }
    </script>
</body>
</html>
