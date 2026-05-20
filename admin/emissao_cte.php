<?php
// Arquivo: /admin/emissao_cte.php
// Rastreador de Erros Ativado
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

// Trava de Negócio: Módulo restrito a assinantes Premium
if (!in_array((int)$sessao_plano_id, [2, 3])) {
    header("Location: index.php");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

// ==========================================
// FUNÇÕES DE APOIO FISCAL (PADRÃO SEFAZ)
// ==========================================
function getCodigoUF($uf) {
    $ufs = ['RO'=>11, 'AC'=>12, 'AM'=>13, 'RR'=>14, 'PA'=>15, 'AP'=>16, 'TO'=>17, 'MA'=>21, 'PI'=>22, 'CE'=>23, 'RN'=>24, 'PB'=>25, 'PE'=>26, 'AL'=>27, 'SE'=>28, 'BA'=>29, 'MG'=>31, 'ES'=>32, 'RJ'=>33, 'SP'=>35, 'PR'=>41, 'SC'=>42, 'RS'=>43, 'MS'=>50, 'MT'=>51, 'GO'=>52, 'DF'=>53];
    return $ufs[strtoupper($uf)] ?? 35;
}

function gerarChaveCTe($uf, $anoMes, $cnpj, $modelo, $serie, $numero, $tipoEmissao, $codigoNumerico) {
    $chave = sprintf("%02d%s%s%02d%03d%09d%1d%08d", $uf, $anoMes, $cnpj, $modelo, $serie, $numero, $tipoEmissao, $codigoNumerico);
    $soma = 0; $peso = 2;
    for ($i = strlen($chave) - 1; $i >= 0; $i--) {
        $soma += (int)$chave[$i] * $peso;
        $peso = ($peso == 9) ? 2 : $peso + 1;
    }
    $dv = 11 - ($soma % 11);
    $dv = ($dv >= 10) ? 0 : $dv;
    return $chave . $dv;
}

// ==========================================
// API REST INTERNA (AJAX / POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ini_set('display_errors', 0); // Desativa saída HTML para não quebrar o JSON
    header('Content-Type: application/json');
    
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    try {
        if ($acao === 'listar_pedidos_transporte') {
            $stmt = $conn->prepare("SELECT pv.id, pv.numero_pedido, c.nome_razao_social as destinatario, pv.valor_frete, pv.peso_bruto, pv.data_emissao FROM pedidos_venda pv INNER JOIN clientes c ON pv.cliente_id = c.id WHERE pv.empresa_id = ? AND pv.status IN ('aprovado', 'faturado') ORDER BY pv.numero_pedido DESC");
            $stmt->execute([$sessao_empresa_id]);
            echo json_encode(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            exit();
        }

        if ($acao === 'carregar_pedido') {
            $pedido_id = (int)$data['pedido_id'];
            $stmt_ped = $conn->prepare("SELECT pv.id, pv.cliente_id, pv.veiculo_id, pv.valor_frete, pv.peso_bruto, pv.observacoes FROM pedidos_venda pv WHERE pv.id = ? AND pv.empresa_id = ?");
            $stmt_ped->execute([$pedido_id, $sessao_empresa_id]);
            $pedido = $stmt_ped->fetch(PDO::FETCH_ASSOC);
            if (!$pedido) throw new Exception("Pedido não localizado.");
            
            echo json_encode(['status' => 'success', 'pedido' => $pedido]);
            exit();
        }

        if ($acao === 'salvar_cte') {
            // Lazy Load obrigatório das classes da SEFAZ
            if (!file_exists('../classes/SefazSigner.php') || !file_exists('../classes/SefazTransmitter.php')) {
                throw new Exception("Módulos de Assinatura/Transmissão Sefaz não localizados.");
            }
            require_once '../classes/SefazSigner.php';
            require_once '../classes/SefazTransmitter.php';

            $pedido_id = !empty($data['pedido_id']) ? (int)$data['pedido_id'] : null;
            $remetente_id = (int)($data['remetente_id'] ?? 0);
            $destinatario_id = (int)($data['destinatario_id'] ?? 0);
            $veiculo_id = (int)($data['veiculo_id'] ?? 0);
            $cfop = trim($data['cfop'] ?? '');
            $natureza_operacao = mb_strtoupper(trim($data['natureza_operacao'] ?? ''), 'UTF-8');
            $valor_frete = (float)($data['valor_frete'] ?? 0);
            $valor_total = (float)($data['valor_total'] ?? 0);
            $peso_bruto = (float)($data['peso_bruto'] ?? 0);
            $chaves_nfe = $data['chaves_nfe'] ?? [];

            if (empty($remetente_id) || empty($destinatario_id) || empty($veiculo_id) || empty($cfop)) {
                throw new Exception("Campos obrigatórios ausentes.");
            }

            if (count($chaves_nfe) === 0) {
                throw new Exception("É necessário informar ao menos uma chave de NF-e.");
            }

            $conn->beginTransaction();

            $stmt_f = $conn->prepare("SELECT e.*, cf.certificado_pfx_path, cf.certificado_senha, cf.regime_tributario FROM empresas e INNER JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id WHERE e.id = ?");
            $stmt_f->execute([$sessao_empresa_id]);
            $fiscal = $stmt_f->fetch(PDO::FETCH_ASSOC);

            if (!$fiscal || empty($fiscal['certificado_pfx_path'])) throw new Exception("Certificado A1 não configurado no Módulo Fiscal.");

            $stmt_cli = $conn->prepare("SELECT * FROM clientes WHERE id = ? AND empresa_id = ?");
            $stmt_cli->execute([$remetente_id, $sessao_empresa_id]);
            $rem = $stmt_cli->fetch(PDO::FETCH_ASSOC);
            
            $stmt_cli->execute([$destinatario_id, $sessao_empresa_id]);
            $dest = $stmt_cli->fetch(PDO::FETCH_ASSOC);

            if (!$rem || !$dest) throw new Exception("Remetente ou Destinatário não localizado.");

            $stmt_num = $conn->prepare("SELECT COALESCE(MAX(numero_cte), 0) + 1 FROM cte WHERE empresa_id = ?");
            $stmt_num->execute([$sessao_empresa_id]);
            $nCT = $stmt_num->fetchColumn();

            $uf_cod = getCodigoUF($fiscal['estado']);
            $cnpj_emissor = preg_replace('/\D/', '', $fiscal['cpf_cnpj']);
            $cCT = str_pad((string)rand(1, 99999999), 8, '0', STR_PAD_LEFT);
            $chave = gerarChaveCTe($uf_cod, date('ym'), $cnpj_emissor, '57', '001', $nCT, '1', $cCT);

            $xml_nfe = "";
            foreach ($chaves_nfe as $ch) {
                $xml_nfe .= "<infNFe><chave>".preg_replace('/\D/', '', $ch)."</chave></infNFe>";
            }

            $tag_rem = (strlen(preg_replace('/\D/', '', $rem['cpf_cnpj'])) > 11) ? "CNPJ" : "CPF";
            $tag_dest = (strlen(preg_replace('/\D/', '', $dest['cpf_cnpj'])) > 11) ? "CNPJ" : "CPF";

            $xml = '<?xml version="1.0" encoding="UTF-8"?>
            <CTe xmlns="http://www.portalfiscal.inf.br/cte">
                <infCte versao="4.00" Id="CTe'.$chave.'">
                    <ide>
                        <cUF>'.$uf_cod.'</cUF><cCT>'.$cCT.'</cCT><CFOP>'.$cfop.'</CFOP>
                        <natOp>'.htmlspecialchars($natureza_operacao, ENT_XML1).'</natOp>
                        <mod>57</mod><serie>1</serie><nCT>'.$nCT.'</nCT><dhEmi>'.date('Y-m-d\TH:i:sP').'</dhEmi>
                        <tpImp>1</tpImp><tpEmis>1</tpEmis><cDV>'.substr($chave, -1).'</cDV><tpAmb>2</tpAmb>
                        <tpCTe>0</tpCTe><procEmi>0</procEmi><verProc>CPXB_ERP_2.6</verProc>
                        <cMunEnv>'.$uf_cod.'00000</cMunEnv><xMunEnv>'.htmlspecialchars($fiscal['cidade'], ENT_XML1).'</xMunEnv><UFEnv>'.$fiscal['estado'].'</UFEnv>
                        <modal>01</modal><tpServ>0</tpServ>
                        <cMunIni>'.$uf_cod.'00000</cMunIni><xMunIni>'.htmlspecialchars($fiscal['cidade'], ENT_XML1).'</xMunIni><UFIni>'.$fiscal['estado'].'</UFIni>
                        <cMunFim>'.getCodigoUF($dest['estado']).'00000</cMunFim><xMunFim>'.htmlspecialchars($dest['cidade'], ENT_XML1).'</xMunFim><UFFim>'.$dest['estado'].'</UFFim>
                        <retira>1</retira><indIEToma>9</indIEToma>
                    </ide>
                    <emit>
                        <CNPJ>'.$cnpj_emissor.'</CNPJ><IE>ISENTO</IE><xNome>'.htmlspecialchars($fiscal['nome_razao_social'], ENT_XML1).'</xNome>
                        <enderEmit>
                            <xLgr>'.htmlspecialchars($fiscal['rua'], ENT_XML1).'</xLgr><nro>'.$fiscal['numero'].'</nro>
                            <xBairro>'.htmlspecialchars($fiscal['bairro'], ENT_XML1).'</xBairro><cMun>'.$uf_cod.'00000</cMun>
                            <xMun>'.htmlspecialchars($fiscal['cidade'], ENT_XML1).'</xMun><CEP>'.preg_replace('/\D/', '', $fiscal['cep']).'</CEP>
                            <UF>'.$fiscal['estado'].'</UF>
                        </enderEmit>
                        <CRT>'.$fiscal['regime_tributario'].'</CRT>
                    </emit>
                    <rem>
                        <'.$tag_rem.'>'.preg_replace('/\D/', '', $rem['cpf_cnpj']).'</'.$tag_rem.'>
                        <IE>'.($rem['rg_inscricao_estadual'] ?: 'ISENTO').'</IE>
                        <xNome>'.htmlspecialchars($rem['nome_razao_social'], ENT_XML1).'</xNome>
                        <enderReme>
                            <xLgr>'.htmlspecialchars($rem['rua'], ENT_XML1).'</xLgr><nro>'.$rem['numero'].'</nro>
                            <xBairro>'.htmlspecialchars($rem['bairro'], ENT_XML1).'</xBairro><cMun>'.$uf_cod.'00000</cMun>
                            <xMun>'.htmlspecialchars($rem['cidade'], ENT_XML1).'</xMun><CEP>'.preg_replace('/\D/', '', $rem['cep']).'</CEP>
                            <UF>'.$rem['estado'].'</UF>
                        </enderReme>
                    </rem>
                    <dest>
                        <'.$tag_dest.'>'.preg_replace('/\D/', '', $dest['cpf_cnpj']).'</'.$tag_dest.'>
                        <IE>'.($dest['rg_inscricao_estadual'] ?: 'ISENTO').'</IE>
                        <xNome>'.htmlspecialchars($dest['nome_razao_social'], ENT_XML1).'</xNome>
                        <enderDest>
                            <xLgr>'.htmlspecialchars($dest['rua'], ENT_XML1).'</xLgr><nro>'.$dest['numero'].'</nro>
                            <xBairro>'.htmlspecialchars($dest['bairro'], ENT_XML1).'</xBairro><cMun>'.getCodigoUF($dest['estado']).'00000</cMun>
                            <xMun>'.htmlspecialchars($dest['cidade'], ENT_XML1).'</xMun><CEP>'.preg_replace('/\D/', '', $dest['cep']).'</CEP>
                            <UF>'.$dest['estado'].'</UF>
                        </enderDest>
                    </dest>
                    <vPrest>
                        <vTPrest>'.number_format($valor_total, 2, '.', '').'</vTPrest>
                        <vRec>'.number_format($valor_total, 2, '.', '').'</vRec>
                        <Comp><xNome>FRETE</xNome><vComp>'.number_format($valor_frete, 2, '.', '').'</vComp></Comp>
                    </vPrest>
                    <imp><ICMS><ICMSSN><CST>90</CST><indSN>1</indSN></ICMSSN></ICMS></imp>
                    <infCTeNorm>
                        <infCarga><vCarga>0.00</vCarga><proPred>CARGA GERAL</proPred><infQ><cUnid>01</cUnid><tpMed>PESO BRUTO</tpMed><qCarga>'.number_format($peso_bruto, 4, '.', '').'</qCarga></infQ></infCarga>
                        <infDoc>'.$xml_nfe.'</infDoc>
                        <infModal versaoModal="4.00"><rodo><RNTRC>00000000</RNTRC></rodo></infModal>
                    </infCTeNorm>
                </infCte>
            </CTe>';

            $signer = new SefazSigner(__DIR__ . '/../' . $fiscal['certificado_pfx_path'], $fiscal['certificado_senha']);
            $xml_assinado = $signer->signXML($xml, 'infCte');

            $transmitter = new SefazTransmitter(__DIR__ . '/../' . $fiscal['certificado_pfx_path'], $fiscal['certificado_senha'], $uf_cod, '2');
            $retorno = $transmitter->sendAutorizacao($xml_assinado, 'CTe');

            if ($retorno['sucesso']) {
                $xml_path = 'storage/xml/'.$chave.'.xml';
                file_put_contents(__DIR__.'/../'.$xml_path, $retorno['xml_retorno']);

                $sql = "INSERT INTO cte (empresa_id, pedido_id, remetente_id, destinatario_id, veiculo_id, numero_cte, cfop, natureza_operacao, status, valor_total, chave_acesso, protocolo, xml_path, data_emissao) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'autorizada', ?, ?, ?, ?, NOW())";
                $conn->prepare($sql)->execute([$sessao_empresa_id, $pedido_id, $remetente_id, $destinatario_id, $veiculo_id, $nCT, $cfop, $natureza_operacao, $valor_total, $chave, $retorno['nProt'], $xml_path]);
                
                $conn->commit();
                echo json_encode(['status' => 'success', 'numero' => $nCT, 'sefaz_motivo' => $retorno['xMotivo']]);
            } else {
                throw new Exception("Rejeição Sefaz: " . $retorno['xMotivo']);
            }
            exit();
        }
    } catch (Throwable $e) { 
        if ($conn->inTransaction()) $conn->rollBack();
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit();
    }
}

// ==========================================
// PREPARAÇÃO DE DADOS PARA A VIEW (GET)
// ==========================================
$lista_clientes = [];
$lista_veiculos = [];

try {
    $clientes_res = $conn->prepare("SELECT id, cpf_cnpj, nome_razao_social FROM clientes WHERE empresa_id = ? ORDER BY nome_razao_social ASC");
    $clientes_res->execute([$sessao_empresa_id]);
    $lista_clientes = $clientes_res->fetchAll(PDO::FETCH_ASSOC);

    $veiculos_res = $conn->prepare("SELECT id, placa, tipo_veiculo FROM veiculos WHERE empresa_id = ? AND status = 'ativo' ORDER BY placa ASC");
    $veiculos_res->execute([$sessao_empresa_id]);
    $lista_veiculos = $veiculos_res->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $erro_banco = "Erro ao carregar banco de dados: " . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Emissão CT-e | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        * { box-sizing: border-box; }

        /* TRAVA DE SCROLL HORIZONTAL ISOLADA */
        html, body {
            max-width: 100vw;
            overflow-x: hidden;
        }

        /* ==========================================
           HEADER NATIVO S/ OVERRIDES GLOBAIS
           ========================================== */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; margin: 0; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        /* ESTRUTURA GERAL FLEX */
        .main-container {
            display: flex;
            min-height: calc(100vh - 60px); 
            width: 100%;
            max-width: 100vw;
        }
        
        .content { 
            flex: 1;
            padding: 20px 0 !important; 
            background: var(--bg-light, #f4f6f8); 
            width: 100%;
            max-width: 100%;
            overflow-x: hidden; 
        }

        /* ENCAPSULAMENTO DE LARGURA 95% ISOLADO */
        .content-wrapper { 
            width: 95%; 
            max-width: 1600px;
            margin: 0 auto; 
            padding-top: 15px; 
            padding-bottom: 50px; 
        }

        .page-header { margin-bottom: 20px; border-bottom: 2px solid var(--border-color, #eee); padding-bottom: 10px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue, #1565c0); margin: 0; font-size: 1.6rem; }
        .page-header p { color: #666; margin: 5px 0 0 0; font-size: 0.95rem; }

        /* ARQUITETURA DO GRID CT-e */
        .grid-cte { 
            display: grid; 
            grid-template-columns: minmax(0, 1fr) 400px; 
            gap: 20px; 
            align-items: start; 
            width: 100%;
        }

        .grid-cte > div, .grid-cte > aside { min-width: 0; max-width: 100%; }

        /* PAINÉIS E FORMULÁRIOS */
        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); border-top: 4px solid var(--cpxb-blue, #1565c0); width: 100%; }
        .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
        
        .form-group { display: flex; flex-direction: column; min-width: 0; margin-bottom: 15px; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.85rem; color: #333; }
        
        .form-control { padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 1rem; width: 100%; max-width: 100%; transition: 0.3s; background: #fff; }
        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        .form-control[type="number"] { font-family: monospace; font-size: 1.1rem; }
        
        .section-title { font-size: 1.1rem; color: var(--cpxb-blue, #1565c0); border-bottom: 1px solid #eee; padding-bottom: 5px; margin-bottom: 15px; font-weight: bold; text-transform: uppercase; }
        
        /* CARD LATERAL (RESUMO) */
        .summary-card { background: #fff; border-radius: 8px; border-top: 5px solid var(--cpxb-pink, #d81b60); padding: 25px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }

        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 15px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 1rem; text-transform: uppercase; transition: 0.3s; width: 100%; text-align: center; }
        .btn-action:hover { background: var(--cpxb-black, #111); }
        .btn-action:disabled { background: #9e9e9e; cursor: not-allowed; }
        .btn-action-auto { width: auto; padding: 10px 20px; }

        /* TABELA RESPONSIVA */
        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border: 1px solid var(--border-color, #eee); border-radius: 6px; }
        .data-table { width: 100%; min-width: 600px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color, #eee); text-align: left; font-size: 0.9rem; }
        .data-table th { background: var(--bg-light, #f4f6f8); color: #333; font-weight: bold; text-transform: uppercase; font-size: 0.8rem; }
        .data-table tr:hover { background: #fdfdfd; }

        /* MODAL */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.8); z-index: 10000; align-items: center; justify-content: center; }
        .modal-content { background: #fff; padding: 30px; border-radius: 8px; width: 800px; max-width: 95vw; max-height: 90vh; overflow-y: auto; border-top: 5px solid var(--cpxb-pink, #d81b60); box-shadow: 0 10px 30px rgba(0,0,0,0.5); }

        /* RESPONSIVIDADE */
        @media (max-width: 1024px) { 
            .grid-cte { grid-template-columns: 1fr; } 
        }
        @media (max-width: 768px) {
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2 { grid-column: 1 / -1; }
            .form-panel, .summary-card { padding: 15px; }
            .btn-action-auto { width: 100%; margin-top: 10px; }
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
            
            <div class="content-wrapper">

                <div class="page-header">
                    <div>
                        <h2>Emissão de CT-e (Modelo 57)</h2>
                        <p>Gere conhecimentos de transporte eletrônicos vinculados a notas fiscais via ICP-Brasil.</p>
                    </div>
                    <button class="btn-action btn-action-auto" style="background:var(--cpxb-pink, #d81b60);" onclick="abrirModalImportar()">IMPORTAR PEDIDO</button>
                </div>

                <?php if (isset($erro_banco)): ?>
                    <div style="background: #ffebee; color: #c62828; padding: 15px; border-radius: 6px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #c62828;">
                        <?php echo htmlspecialchars($erro_banco); ?>
                    </div>
                <?php endif; ?>

                <div class="grid-cte">
                    
                    <div class="form-panel" style="display: block; margin-bottom: 0;">
                        <input type="hidden" id="pedido_id_ref" value="">
                        
                        <div class="section-title" style="margin-top:0;">1. Atores do Transporte</div>
                        <div class="form-grid">
                            <div class="form-group">
                                <label>Remetente (Quem envia) *</label>
                                <select id="remetente_id" class="form-control">
                                    <option value="">Selecione o Remetente...</option>
                                    <?php foreach($lista_clientes as $c): ?>
                                        <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['cpf_cnpj'] . " - " . $c['nome_razao_social']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Destinatário (Quem recebe) *</label>
                                <select id="destinatario_id" class="form-control">
                                    <option value="">Selecione o Destinatário...</option>
                                    <?php foreach($lista_clientes as $c): ?>
                                        <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['cpf_cnpj'] . " - " . $c['nome_razao_social']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="section-title" style="margin-top: 25px;">2. Documentos Vinculados (NF-e)</div>
                        <div style="display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap;">
                            <input type="text" id="chave_nfe" class="form-control" placeholder="Cole a Chave de Acesso NFe (44 dígitos)" maxlength="44" style="flex: 1; min-width: 250px; font-family: monospace;">
                            <button class="btn-action btn-action-auto" onclick="adicionarChave()">VINCULAR NFE</button>
                        </div>
                        
                        <div class="table-responsive">
                            <table class="data-table" id="tabelaChaves">
                                <thead>
                                    <tr>
                                        <th>Chave de Acesso Vinculada</th>
                                        <th style="width:100px; text-align: center;">Ação</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr><td colspan="2" style="text-align:center; padding:20px; color:#999;">Nenhuma NF-e vinculada até o momento.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <aside>
                        <div class="summary-card">
                            <div class="section-title" style="margin-top:0;">Resumo do Frete</div>
                            
                            <div class="form-group">
                                <label>CFOP DA PRESTAÇÃO *</label>
                                <input type="text" id="cfop" class="form-control" placeholder="Ex: 5351" maxlength="4">
                            </div>
                            
                            <div class="form-group">
                                <label>VEÍCULO TRANSPORTADOR *</label>
                                <select id="veiculo_id" class="form-control">
                                    <option value="">Selecione o veículo...</option>
                                    <?php foreach($lista_veiculos as $v): ?>
                                        <option value="<?php echo $v['id']; ?>"><?php echo htmlspecialchars($v['placa'] . " (" . $v['tipo_veiculo'] . ")"); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="form-group">
                                <label>VALOR DO FRETE (R$)</label>
                                <input type="number" id="v_frete" class="form-control" step="0.01" value="0.00" oninput="calcularTotal()">
                            </div>
                            
                            <div class="form-group">
                                <label>PEDÁGIO / OUTROS (R$)</label>
                                <input type="number" id="v_pedagio" class="form-control" step="0.01" value="0.00" oninput="calcularTotal()">
                            </div>
                            
                            <div style="display: flex; justify-content: space-between; align-items: center; font-size: 1.2rem; background: var(--bg-light, #f4f6f8); padding: 15px; border-radius: 6px; border: 1px solid #ccc; margin-top: 25px;">
                                <strong style="color: #333; font-size: 0.95rem;">TOTAL DA PRESTAÇÃO:</strong>
                                <strong id="display_total" style="color:var(--success-color, #2e7d32);">R$ 0,00</strong>
                            </div>

                            <button class="btn-action" id="btnEmitir" style="margin-top: 25px;" onclick="emitirCte()">
                                ASSINAR E TRANSMITIR CT-E
                            </button>
                            <p style="font-size: 0.75rem; color: #999; text-align: center; margin-top: 15px; line-height: 1.4;">
                                Comunicação SEFAZ via Web Service<br>Assinatura Padrão ICP-Brasil
                            </p>
                        </div>
                    </aside>

                </div>
            </div> </main>
    </div>

    <div id="modalImportar" class="modal-overlay">
        <div class="modal-content">
            <h3 style="color: var(--cpxb-blue, #1565c0); margin-top: 0; margin-bottom: 20px; text-transform: uppercase;">Pedidos Pendentes de Transporte</h3>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Nº Pedido</th>
                            <th>Destinatário</th>
                            <th style="text-align: right;">Frete R$</th>
                            <th style="text-align: center;">Ação</th>
                        </tr>
                    </thead>
                    <tbody id="listaPedidosBody"></tbody>
                </table>
            </div>
            <button class="btn-action" style="margin-top:20px; background:#999; width: 100%;" onclick="document.getElementById('modalImportar').style.display='none'">CANCELAR E FECHAR</button>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        let chavesNfe = [];

        function adicionarChave() {
            const input = document.getElementById('chave_nfe');
            const chave = input.value.replace(/\D/g, '');
            
            if (chave.length !== 44) {
                return alert("⚠️ Chave inválida. A chave de acesso da NF-e deve conter exatamente 44 dígitos numéricos.");
            }
            if (chavesNfe.includes(chave)) {
                return alert("⚠️ Esta chave de NF-e já foi vinculada à lista deste CT-e.");
            }
            
            chavesNfe.push(chave);
            input.value = '';
            renderChaves();
        }

        function removerChave(idx) {
            chavesNfe.splice(idx, 1);
            renderChaves();
        }

        function renderChaves() {
            const tbody = document.querySelector('#tabelaChaves tbody');
            tbody.innerHTML = '';
            
            if (chavesNfe.length === 0) {
                tbody.innerHTML = '<tr><td colspan="2" style="text-align:center; padding:20px; color:#999;">Nenhuma NF-e vinculada até o momento.</td></tr>';
                return;
            }
            
            chavesNfe.forEach((c, i) => {
                tbody.innerHTML += `
                    <tr>
                        <td style="font-family:monospace; color: #444; font-size: 0.95rem;">${c}</td>
                        <td style="text-align:center;">
                            <button type="button" onclick="removerChave(${i})" style="color:#c62828; border:none; background:none; cursor:pointer; font-weight:900; font-size:1.1rem;" title="Remover chave">✖</button>
                        </td>
                    </tr>`;
            });
        }

        function calcularTotal() {
            const f = parseFloat(document.getElementById('v_frete').value) || 0;
            const p = parseFloat(document.getElementById('v_pedagio').value) || 0;
            const total = f + p;
            document.getElementById('display_total').innerText = total.toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
        }

        async function abrirModalImportar() {
            try {
                const res = await fetch('emissao_cte.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({acao: 'listar_pedidos_transporte'})
                });
                
                const json = await res.json();
                const body = document.getElementById('listaPedidosBody');
                body.innerHTML = '';
                
                if (json.status === 'success' && json.data.length > 0) {
                    json.data.forEach(p => {
                        body.innerHTML += `
                            <tr>
                                <td><strong>#${p.numero_pedido}</strong></td>
                                <td>${p.destinatario}</td>
                                <td style="text-align: right; color: var(--success-color, #2e7d32); font-weight: bold;">R$ ${parseFloat(p.valor_frete).toFixed(2)}</td>
                                <td style="text-align: center;">
                                    <button class="btn-action" style="padding: 6px 12px; font-size: 0.8rem;" onclick="importar(${p.id})">Selecionar</button>
                                </td>
                            </tr>`;
                    });
                } else {
                    body.innerHTML = `<tr><td colspan="4" style="text-align:center; padding:20px; color:#999;">Nenhum pedido de transporte pendente para faturamento.</td></tr>`;
                }
                
                document.getElementById('modalImportar').style.display = 'flex';
            } catch(e) {
                alert("❌ Erro ao buscar os pedidos. O servidor retornou uma falha de conexão.");
            }
        }

        async function importar(id) {
            try {
                const res = await fetch('emissao_cte.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({acao: 'carregar_pedido', pedido_id: id})
                });
                
                const json = await res.json();
                
                if (json.status === 'success') {
                    document.getElementById('pedido_id_ref').value = json.pedido.id;
                    document.getElementById('destinatario_id').value = json.pedido.cliente_id;
                    document.getElementById('veiculo_id').value = json.pedido.veiculo_id || '';
                    document.getElementById('v_frete').value = json.pedido.valor_frete;
                    calcularTotal();
                    document.getElementById('modalImportar').style.display = 'none';
                }
            } catch(e) {
                alert("❌ Falha de rede ao tentar importar os dados do pedido selecionado.");
            }
        }

        async function emitirCte() {
            if (!chavesNfe.length) return alert("⚠️ É obrigatório vincular ao menos uma chave de NF-e referente à carga transportada.");
            if (!document.getElementById('remetente_id').value || !document.getElementById('destinatario_id').value || !document.getElementById('cfop').value || !document.getElementById('veiculo_id').value) {
                return alert("⚠️ Preencha todos os campos obrigatórios (Remetente, Destinatário, CFOP e Veículo).");
            }

            const btn = document.getElementById('btnEmitir');
            const rotuloOriginal = btn.innerText;
            btn.disabled = true; 
            btn.innerText = "GERANDO E ASSINANDO CT-E...";
            btn.style.background = "#e65100"; // Laranja processando

            const payload = {
                acao: 'salvar_cte',
                pedido_id: document.getElementById('pedido_id_ref').value,
                remetente_id: document.getElementById('remetente_id').value,
                destinatario_id: document.getElementById('destinatario_id').value,
                veiculo_id: document.getElementById('veiculo_id').value,
                cfop: document.getElementById('cfop').value,
                natureza_operacao: "PRESTACAO DE SERVICO DE TRANSPORTE",
                valor_frete: document.getElementById('v_frete').value,
                valor_pedagio: document.getElementById('v_pedagio').value,
                valor_total: (parseFloat(document.getElementById('v_frete').value) + parseFloat(document.getElementById('v_pedagio').value)),
                peso_bruto: 0,
                chaves_nfe: chavesNfe
            };

            try {
                const res = await fetch('emissao_cte.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify(payload)
                });
                
                const data = await res.json();
                
                if (data.status === 'success') {
                    alert("✅ CT-e Número #" + data.numero + " Autorizado com Sucesso pela SEFAZ!");
                    window.location.reload();
                } else {
                    alert("❌ Rejeição SEFAZ: " + data.message);
                    btn.disabled = false; 
                    btn.innerText = rotuloOriginal;
                    btn.style.background = "";
                }
            } catch(e) {
                alert("❌ Falha crítica na comunicação com o Web Service da SEFAZ ou erro interno.");
                btn.disabled = false; 
                btn.innerText = "TENTAR NOVAMENTE";
                btn.style.background = "";
            }
        }
    </script>
</body>
</html>