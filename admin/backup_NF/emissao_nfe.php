<?php
// Arquivo: /admin/emissao_nfe.php
// Rastreador de Erros Ativado (Evita tela em branco / Erro 500 silencioso)
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

// Trava de Negócio: Módulo restrito a assinantes Premium
if ((int)$sessao_plano_id !== 2) {
    header("Location: " . BASE_URL . "/admin/index.php?erro_acesso=nfe_premium");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

// ==========================================
// FUNÇÕES DE APOIO FISCAL (PADRÃO SEFAZ)
// ==========================================
function gerarChaveAcesso($uf, $anoMes, $cnpj, $modelo, $serie, $numero, $tipoEmissao, $codigoNumerico) {
    $chave = sprintf("%02d%s%s%02d%03d%09d%1d%08d", $uf, $anoMes, $cnpj, $modelo, $serie, $numero, $tipoEmissao, $codigoNumerico);
    $soma = 0;
    $peso = 2;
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

// ==========================================
// API REST INTERNA (Processamento Assíncrono)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ini_set('display_errors', 0); // Desativa avisos para não corromper o JSON
    header('Content-Type: application/json');
    
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    try {
        if ($acao === 'listar_pedidos') {
            $stmt = $conn->prepare("
                SELECT pv.id, pv.numero_pedido, c.nome_razao_social, pv.valor_total, pv.data_emissao 
                FROM pedidos_venda pv 
                INNER JOIN clientes c ON pv.cliente_id = c.id 
                WHERE pv.empresa_id = ? AND pv.status = 'aprovado' 
                ORDER BY pv.numero_pedido DESC
            ");
            $stmt->execute([$sessao_empresa_id]);
            echo json_encode(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            exit();
        }

        if ($acao === 'carregar_pedido') {
            $pedido_id = (int)$data['pedido_id'];
            $stmt_ped = $conn->prepare("
                SELECT pv.*, c.id as cliente_id, c.cpf_cnpj, c.nome_razao_social, c.rg_inscricao_estadual, 
                       c.cep, c.rua, c.numero, c.bairro, c.cidade, c.estado 
                FROM pedidos_venda pv 
                INNER JOIN clientes c ON pv.cliente_id = c.id 
                WHERE pv.id = ? AND pv.empresa_id = ?
            ");
            $stmt_ped->execute([$pedido_id, $sessao_empresa_id]);
            $pedido = $stmt_ped->fetch(PDO::FETCH_ASSOC);

            if (!$pedido) {
                echo json_encode(['status' => 'error', 'message' => 'Pedido não encontrado ou sem permissão.']);
                exit();
            }

            $stmt_itens = $conn->prepare("
                SELECT pvi.*, p.codigo_barras, p.descricao, p.unidade_medida, p.ncm, p.cfop_padrao, p.cst_csosn 
                FROM pedidos_venda_itens pvi 
                INNER JOIN produtos p ON pvi.produto_id = p.id 
                WHERE pvi.pedido_id = ?
            ");
            $stmt_itens->execute([$pedido_id]);
            
            echo json_encode(['status' => 'success', 'pedido' => $pedido, 'itens' => $stmt_itens->fetchAll(PDO::FETCH_ASSOC)]);
            exit();
        }

        if ($acao === 'salvar_nfe') {
            // Lazy Load
            if (!file_exists('../classes/SefazSigner.php') || !file_exists('../classes/SefazTransmitter.php')) {
                throw new Exception("Arquivos do Módulo SEFAZ não encontrados na pasta /classes/.");
            }
            require_once '../classes/SefazSigner.php';
            require_once '../classes/SefazTransmitter.php';

            $pedido_id = !empty($data['pedido_id']) ? (int)$data['pedido_id'] : null;
            $cliente_id = (int)$data['cliente_id'];
            $natureza_operacao = mb_strtoupper(trim($data['natureza_operacao']), 'UTF-8');
            $itens = $data['itens'] ?? [];

            $stmt_f = $conn->prepare("
                SELECT e.*, cf.certificado_pfx_path, cf.certificado_senha, cf.regime_tributario, cf.id_csc, cf.csc 
                FROM empresas e 
                INNER JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id 
                WHERE e.id = ?
            ");
            $stmt_f->execute([$sessao_empresa_id]);
            $fiscal = $stmt_f->fetch(PDO::FETCH_ASSOC);

            if (!$fiscal || empty($fiscal['certificado_pfx_path'])) {
                throw new Exception("Certificado Digital A1 não configurado no Módulo Fiscal.");
            }

            $conn->beginTransaction();

            $stmt_num = $conn->prepare("SELECT COALESCE(MAX(numero), 0) + 1 FROM notas_fiscais WHERE empresa_id = ? AND modelo = '55'");
            $stmt_num->execute([$sessao_empresa_id]);
            $nNF = $stmt_num->fetchColumn();

            $uf_ibge = getCodigoUF($fiscal['estado']);
            $cnpj_emissor = preg_replace('/[^0-9]/', '', $fiscal['cpf_cnpj']);
            $cNF = str_pad(rand(1, 99999999), 8, '0', STR_PAD_LEFT);
            $chave = gerarChaveAcesso($uf_ibge, date('ym'), $cnpj_emissor, '55', '001', $nNF, '1', $cNF);

            $dest_doc = preg_replace('/[^0-9]/', '', $data['dest_documento']);
            $tag_dest = (strlen($dest_doc) > 11) ? "<CNPJ>$dest_doc</CNPJ>" : "<CPF>$dest_doc</CPF>";
            $indIE = (!empty($data['dest_ie']) && strtoupper($data['dest_ie']) !== 'ISENTO') ? '1' : '9';

            $xml_det = '';
            foreach ($itens as $idx => $item) {
                $n = $idx + 1;
                $xml_det .= '
                <det nItem="'.$n.'">
                    <prod>
                        <cProd>'.$item['produto_id'].'</cProd>
                        <cEAN>'.($item['codigo_barras'] ?: 'SEM GTIN').'</cEAN>
                        <xProd>'.htmlspecialchars($item['descricao'], ENT_XML1).'</xProd>
                        <NCM>'.$item['ncm'].'</NCM>
                        <CFOP>'.$item['cfop_padrao'].'</CFOP>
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
                        <PIS><PISSN><CST>49</CST></PISSN></PIS>
                        <COFINS><COFINSSN><CST>49</CST></COFINSSN></COFINS>
                    </imposto>
                </det>';
            }

            $xml = '<?xml version="1.0" encoding="UTF-8"?>
            <NFe xmlns="http://www.portalfiscal.inf.br/nfe">
                <infNFe versao="4.00" Id="NFe'.$chave.'">
                    <ide>
                        <cUF>'.$uf_ibge.'</cUF><cNF>'.$cNF.'</cNF><natOp>'.$natureza_operacao.'</natOp>
                        <mod>55</mod><serie>1</serie><nNF>'.$nNF.'</nNF><dhEmi>'.date('Y-m-d\TH:i:sP').'</dhEmi>
                        <tpNF>1</tpNF><idDest>1</idDest><cMunFG>'.$uf_ibge.'00000</cMunFG><tpImp>1</tpImp>
                        <tpEmis>1</tpEmis><cDV>'.substr($chave, -1).'</cDV><tpAmb>2</tpAmb><finNFe>1</finNFe>
                        <indFinal>0</indFinal><indPres>1</indPres><procEmi>0</procEmi><verProc>CPXB_ERP_2.6</verProc>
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
                    <dest>
                        '.$tag_dest.'<xNome>'.htmlspecialchars($data['dest_nome'], ENT_XML1).'</xNome>
                        <indIEDest>'.$indIE.'</indIEDest>
                    </dest>
                    '.$xml_det.'
                    <total>
                        <ICMSTot>
                            <vBC>0.00</vBC><vICMS>0.00</vICMS><vICMSDeson>0.00</vICMSDeson><vFCP>0.00</vFCP>
                            <vBCST>0.00</vBCST><vST>0.00</vST><vFCPST>0.00</vFCPST><vFCPSTRet>0.00</vFCPSTRet>
                            <vProd>'.number_format($data['valor_total'], 2, '.', '').'</vProd>
                            <vFrete>0.00</vFrete><vSeg>0.00</vSeg><vDesc>0.00</vDesc><vII>0.00</vII>
                            <vIPI>0.00</vIPI><vIPIDevol>0.00</vIPIDevol><vPIS>0.00</vPIS><vCOFINS>0.00</vCOFINS>
                            <vOutro>0.00</vOutro><vNF>'.number_format($data['valor_total'], 2, '.', '').'</vNF>
                        </ICMSTot>
                    </total>
                    <transp><modFrete>9</modFrete></transp>
                    <pag><detPag><tPag>15</tPag><vPag>'.number_format($data['valor_total'], 2, '.', '').'</vPag></detPag></pag>
                </infNFe>
            </NFe>';

            $signer = new SefazSigner(__DIR__ . '/../' . $fiscal['certificado_pfx_path'], $fiscal['certificado_senha']);
            $xml_assinado = $signer->signXML($xml);

            $transmitter = new SefazTransmitter(__DIR__ . '/../' . $fiscal['certificado_pfx_path'], $fiscal['certificado_senha'], $uf_ibge, '2');
            $retorno = $transmitter->sendAutorizacao($xml_assinado);

            if ($retorno['sucesso']) {
                $xml_path = 'storage/xml/'.$chave.'.xml';
                file_put_contents(__DIR__.'/../'.$xml_path, $retorno['xml_retorno']);

                $sql = "INSERT INTO notas_fiscais (empresa_id, pedido_id, cliente_id, natureza_operacao, modelo, numero, chave_acesso, status, protocolo, xml_path, valor_total, data_emissao) VALUES (?, ?, ?, ?, '55', ?, ?, 'autorizada', ?, ?, ?, NOW())";
                $conn->prepare($sql)->execute([$sessao_empresa_id, $pedido_id, $cliente_id, $natureza_operacao, $nNF, $chave, $retorno['nProt'], $xml_path, $data['valor_total']]);
                
                if ($pedido_id) {
                    $conn->prepare("UPDATE pedidos_venda SET status = 'faturado' WHERE id = ?")->execute([$pedido_id]);
                }

                $conn->commit();
                echo json_encode(['status' => 'success', 'numero_nfe' => $nNF]);
            } else {
                throw new Exception("Rejeição SEFAZ: " . $retorno['xMotivo']);
            }
            exit();
        }
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Emissão de NFe | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        * { box-sizing: border-box; }

        /* ==========================================
           HEADER IDÊNTICO AO PADRÃO (Com StatusBar)
           ========================================== */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        /* ESTRUTURA DO GRID DA PÁGINA */
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; font-size: 1.6rem; }
        
        .espelho-container { 
            display: grid; 
            grid-template-columns: minmax(0, 1fr) 350px; 
            gap: 20px; 
            align-items: start; 
        }

        .espelho-container > div, .espelho-container > aside { min-width: 0; }
        
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; border-top: 4px solid var(--cpxb-blue, #1565c0); }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        
        .form-group { display: flex; flex-direction: column; min-width: 0; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group.span-4 { grid-column: span 4; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        
        .form-control { padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 1rem; width: 100%; transition: 0.3s; background: #fff; }
        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        .form-control:disabled { background: #f5f5f5; color: #888; border-color: #ddd; cursor: not-allowed; }
        
        .uppercase { text-transform: uppercase; }
        
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue, #1565c0); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; text-transform: uppercase; }
        
        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 12px 25px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; text-transform: uppercase; transition: 0.3s; width: 100%; text-align: center; }
        .btn-action:hover { background: var(--cpxb-black, #111); }
        .btn-action:disabled { background: #9e9e9e; cursor: not-allowed; }
        .btn-action-auto { width: auto; }
        
        .btn-edit { background: var(--success-color, #2e7d32); color: #fff; padding: 8px 15px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; font-weight: bold; transition: 0.3s; }
        .btn-edit:hover { background: #1b5e20; }

        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        .data-table { width: 100%; min-width: 600px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color); text-align: left; font-size: 0.9rem; }
        .data-table th { background: var(--cpxb-black); color: var(--cpxb-white); font-size: 0.85rem; text-transform: uppercase; }
        .item-row td { font-size: 0.85rem; }

        /* MODAL DE PEDIDOS */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.8); z-index: 10000; align-items: center; justify-content: center; }
        .modal-content { background: #fff; padding: 30px; border-radius: 8px; width: 800px; max-width: 95vw; max-height: 90vh; overflow-y: auto; border-top: 5px solid var(--cpxb-pink, #d81b60); box-shadow: 0 10px 30px rgba(0,0,0,0.5); }
        
        /* RESPONSIVIDADE ESTRITA */
        @media (max-width: 1024px) {
            .espelho-container { grid-template-columns: 1fr; }
            .form-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 768px) {
            .page-header { flex-direction: column; align-items: stretch; text-align: left; }
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2, .form-group.span-4 { grid-column: 1 / -1; }
            .btn-action-auto { width: 100%; margin-top: 10px; }
        }
    </style>
</head>
<body>
    
    <header class="top-bar">
        <div class="top-bar-custom">
            <button id="menu-toggle" class="menu-toggle">☰</button>
            <div class="brand-container">
                <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo-dash">
                <div class="brand-text">CPXB <span>ERP</span></div>
            </div>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>
        
        <main class="content">
            <div class="page-header">
                <div>
                    <h2>Emissão de Nota Fiscal (NFe 55)</h2>
                    <p style="color: var(--text-muted); margin-top:5px;">Transforme pedidos aprovados em documentos fiscais eletrônicos da SEFAZ.</p>
                </div>
                <button class="btn-action btn-action-auto" onclick="abrirModalImportar()">IMPORTAR PEDIDO</button>
            </div>

            <div class="espelho-container">
                <div class="form-panel" style="display: block;">
                    <div class="section-title" style="margin-top:0;">1. Dados do Destinatário</div>
                    <div class="form-grid">
                        <div class="form-group span-2">
                            <label>Razão Social / Nome</label>
                            <input type="text" id="dest_nome" class="form-control" disabled>
                        </div>
                        <div class="form-group">
                            <label>CPF / CNPJ</label>
                            <input type="text" id="dest_doc" class="form-control" disabled>
                        </div>
                        <div class="form-group">
                            <label>Inscrição Estadual</label>
                            <input type="text" id="dest_ie" class="form-control" disabled>
                        </div>
                        <div class="form-group span-4">
                            <label>Endereço de Entrega</label>
                            <input type="text" id="dest_end" class="form-control" disabled>
                        </div>
                    </div>

                    <div class="section-title">2. Itens da Nota</div>
                    <div class="table-responsive" style="box-shadow: none; border: 1px solid var(--border-color);">
                        <table class="data-table" id="tabelaItens">
                            <thead>
                                <tr>
                                    <th>Produto</th>
                                    <th>NCM</th>
                                    <th>CFOP</th>
                                    <th style="text-align:right;">Qtd</th>
                                    <th style="text-align:right;">Unitário</th>
                                    <th style="text-align:right;">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr><td colspan="6" style="text-align:center; padding:30px; color:#999;">Nenhum pedido importado. Clique no botão acima para carregar.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <aside>
                    <div class="form-panel" style="display: block; border-top-color: var(--cpxb-pink, #d81b60);">
                        <div class="section-title" style="margin-top:0;">Resumo Financeiro</div>
                        <div style="margin-bottom: 20px;">
                            <label style="font-size:0.8rem; font-weight:bold; color:#666;">NATUREZA DA OPERAÇÃO</label>
                            <input type="text" id="nat_op" class="form-control uppercase" value="VENDA DE MERCADORIA" oninput="forcarMaiuscula(this)">
                        </div>
                        <div style="display:flex; justify-content:space-between; margin-bottom:10px;">
                            <span>Subtotal:</span>
                            <strong id="res_subtotal">R$ 0,00</strong>
                        </div>
                        <div style="display:flex; justify-content:space-between; border-top:2px solid #eee; padding-top:10px;">
                            <span style="font-weight:bold; font-size:1.1rem;">TOTAL NFe:</span>
                            <strong id="res_total" style="font-size:1.3rem; color: var(--success-color, #2e7d32);">R$ 0,00</strong>
                        </div>
                        <button class="btn-action" id="btnTransmitir" style="margin-top:30px; padding:20px; font-size: 1.1rem;" onclick="transmitirNfe()" disabled>ASSINAR E TRANSMITIR</button>
                    </div>
                </aside>
            </div>
            
        </main>
    </div>

    <!-- Modal Pedidos -->
    <div id="modalPedidos" class="modal-overlay">
        <div class="modal-content">
            <h3 style="color: var(--cpxb-blue, #1565c0); margin-top: 0; margin-bottom: 20px; text-transform: uppercase;">Pedidos Aprovados na Fila</h3>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Nº Pedido</th><th>Cliente</th><th style="text-align: right;">Total R$</th><th style="text-align: center;">Ação</th></tr></thead>
                    <tbody id="listaPedidosBody"></tbody>
                </table>
            </div>
            <button class="btn-action" style="margin-top:20px; background:#999; width: 100%;" onclick="fecharModal()">CANCELAR E FECHAR</button>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        let pedidoCarregado = null;

        function forcarMaiuscula(input) {
            input.value = input.value.toUpperCase();
        }

        async function abrirModalImportar() {
            try {
                const res = await fetch('emissao_nfe.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({acao:'listar_pedidos'}) });
                const json = await res.json();
                
                const body = document.getElementById('listaPedidosBody');
                body.innerHTML = '';
                
                if (json.status === 'success' && json.data.length > 0) {
                    json.data.forEach(p => {
                        body.innerHTML += `<tr>
                            <td><strong>#${p.numero_pedido}</strong></td>
                            <td>${p.nome_razao_social}</td>
                            <td style="text-align: right; color: var(--success-color, #2e7d32); font-weight: bold;">R$ ${parseFloat(p.valor_total).toFixed(2)}</td>
                            <td style="text-align: center;"><button class="btn-edit" onclick="importar(${p.id})">Selecionar</button></td>
                        </tr>`;
                    });
                } else {
                    body.innerHTML = `<tr><td colspan="4" style="text-align:center; padding:20px; color:#999;">Nenhum pedido pendente de faturamento.</td></tr>`;
                }
                
                document.getElementById('modalPedidos').style.display = 'flex';
            } catch(e) {
                alert("Erro ao buscar pedidos. O servidor retornou uma resposta inválida. Detalhes no topo da tela se o display_errors estiver visível.");
            }
        }

        function fecharModal() { 
            document.getElementById('modalPedidos').style.display = 'none'; 
        }

        async function importar(id) {
            try {
                const res = await fetch('emissao_nfe.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({acao:'carregar_pedido', pedido_id:id}) });
                const json = await res.json();
                
                if (json.status === 'success') {
                    pedidoCarregado = json;
                    document.getElementById('dest_nome').value = json.pedido.nome_razao_social;
                    document.getElementById('dest_doc').value = json.pedido.cpf_cnpj;
                    document.getElementById('dest_ie').value = json.pedido.rg_inscricao_estadual || 'ISENTO';
                    document.getElementById('dest_end').value = `${json.pedido.rua}, ${json.pedido.numero} - ${json.pedido.bairro}, ${json.pedido.cidade}/${json.pedido.estado}`;
                    
                    const tbody = document.querySelector('#tabelaItens tbody');
                    tbody.innerHTML = '';
                    json.itens.forEach(i => {
                        tbody.innerHTML += `<tr class="item-row">
                            <td><strong>${i.descricao}</strong></td>
                            <td style="font-family: monospace;">${i.ncm}</td>
                            <td style="font-family: monospace;">${i.cfop_padrao}</td>
                            <td style="text-align:right;">${parseFloat(i.quantidade).toFixed(3)} ${i.unidade_medida}</td>
                            <td style="text-align:right;">R$ ${parseFloat(i.valor_unitario).toFixed(2)}</td>
                            <td style="text-align:right; font-weight: bold; color: var(--cpxb-blue, #1565c0);">R$ ${parseFloat(i.valor_total).toFixed(2)}</td>
                        </tr>`;
                    });

                    document.getElementById('res_subtotal').innerText = 'R$ ' + parseFloat(json.pedido.valor_total).toFixed(2);
                    document.getElementById('res_total').innerText = 'R$ ' + parseFloat(json.pedido.valor_total).toFixed(2);
                    document.getElementById('btnTransmitir').disabled = false;
                    fecharModal();
                } else {
                    alert(json.message || "Erro ao carregar o pedido.");
                }
            } catch(e) {
                alert("Falha de comunicação com o servidor ao carregar o pedido.");
            }
        }

        async function transmitirNfe() {
            const btn = document.getElementById('btnTransmitir');
            btn.disabled = true; 
            btn.innerText = 'COMUNICANDO SEFAZ...';
            
            const payload = {
                acao: 'salvar_nfe',
                pedido_id: pedidoCarregado.pedido.id,
                cliente_id: pedidoCarregado.pedido.cliente_id,
                natureza_operacao: document.getElementById('nat_op').value,
                dest_nome: pedidoCarregado.pedido.nome_razao_social,
                dest_documento: pedidoCarregado.pedido.cpf_cnpj,
                dest_ie: pedidoCarregado.pedido.rg_inscricao_estadual,
                valor_total: pedidoCarregado.pedido.valor_total,
                itens: pedidoCarregado.itens
            };

            try {
                const res = await fetch('emissao_nfe.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(payload) });
                const data = await res.json();
                
                if (data.status === 'success') {
                    alert('NFe Número #' + data.numero_nfe + ' AUTORIZADA PELA SEFAZ!');
                    window.location.reload();
                } else {
                    alert('REJEIÇÃO: ' + data.message);
                    btn.disabled = false; 
                    btn.innerText = 'ASSINAR E TRANSMITIR';
                }
            } catch(e) { 
                alert('Erro crítico na rede ou falha de timeout da SEFAZ. O erro detalhado foi bloqueado para exibir esse modal, verifique o console do navegador.'); 
                btn.disabled = false; 
                btn.innerText = 'TENTAR NOVAMENTE';
            }
        }
    </script>
</body>
</html>
