<?php
// Arquivo: /admin/emissao_nfe.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';
require_once __DIR__ . '/cpxb_gateway.php';

// Bloqueio de acesso: Libera para Essencial (3) e Premium (2)
if (!in_array((int)$sessao_plano_id, [2, 3])) {
    header("Location: " . BASE_URL . "/admin/index.php?erro_acesso=nfe_premium");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

// ==========================================
// API REST INTERNA (Processamento Assíncrono)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ini_set('display_errors', 0); 
    header('Content-Type: application/json');
    
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    try {
        if ($acao === 'listar_pedidos') {
            $stmt = $conn->prepare("
                SELECT pv.id, pv.numero_pedido, c.nome_razao_social, pv.valor_total, pv.data_emissao 
                FROM pedidos_venda pv 
                INNER JOIN clientes c ON pv.cliente_id = c.id 
                LEFT JOIN notas_fiscais nf
                    ON nf.pedido_id = pv.id
                   AND nf.empresa_id = pv.empresa_id
                   AND nf.modelo = '55'
                   AND nf.status IN ('digitacao', 'assinada', 'autorizada', 'emitida')
                WHERE pv.empresa_id = ? AND pv.status = 'aprovado' AND nf.id IS NULL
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
        
        if ($acao === 'verificar_status_local') {
            $numero = (int)($data['numero'] ?? 0);
            $stmt = $conn->prepare("SELECT status, motivo_sefaz FROM notas_fiscais WHERE empresa_id = ? AND numero = ? AND modelo = '55' ORDER BY id DESC LIMIT 1");
            $stmt->execute([$sessao_empresa_id, $numero]);
            $nfe = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($nfe) {
                echo json_encode(['status' => 'success', 'status_nfe' => $nfe['status'], 'motivo_sefaz' => $nfe['motivo_sefaz']]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Nota não encontrada no sistema.']);
            }
            exit();
        }

        if ($acao === 'consultar_fila_gateway' || $acao === 'remover_fila_gateway') {
            $queue_id = (int)($data['queue_id'] ?? 0);
            
            try {
                $auth = cpxbGatewayAuthenticate($conn, $sessao_empresa_id); 
                $token = $auth['token'] ?? '';
                $base_url = $auth['base_url'] ?? '';
                
                if (!$token) {
                    throw new Exception('Falha ao obter o token de autenticação do Gateway.');
                }
                
                if ($acao === 'consultar_fila_gateway') {
                    $url = $base_url . '/public/index.php?uri=consultar-fila&id=' . $queue_id;
                    $response = cpxbGatewayRequest('GET', $url, [], $token);
                } else {
                    $url = $base_url . '/public/index.php?uri=remover-fila&id=' . $queue_id;
                    $response = cpxbGatewayRequest('DELETE', $url, [], $token);
                    
                    $stmt_get_ped = $conn->prepare("SELECT pedido_id FROM notas_fiscais WHERE empresa_id = ? AND gateway_queue_id = ?");
                    $stmt_get_ped->execute([$sessao_empresa_id, $queue_id]);
                    $nota_rejeitada = $stmt_get_ped->fetch(PDO::FETCH_ASSOC);

                    if ($nota_rejeitada && !empty($nota_rejeitada['pedido_id'])) {
                        $conn->prepare("UPDATE pedidos_venda SET status = 'aprovado' WHERE id = ?")->execute([$nota_rejeitada['pedido_id']]);
                    }

                    $stmt = $conn->prepare("DELETE FROM notas_fiscais WHERE empresa_id = ? AND gateway_queue_id = ?");
                    $stmt->execute([$sessao_empresa_id, $queue_id]);
                }
                
                echo json_encode($response);
                
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit();
        }

        if ($acao === 'salvar_nfe') {
            $pedido_id = !empty($data['pedido_id']) ? (int)$data['pedido_id'] : null;
            $cliente_id = (int)($data['cliente_id'] ?? 0);
            $natureza_operacao = cpxbGatewayUpper((string)($data['natureza_operacao'] ?? ''));
            $itens = $data['itens'] ?? [];

            if ($pedido_id === null || $pedido_id <= 0) throw new Exception('Pedido nao informado.');
            if ($cliente_id <= 0) throw new Exception('Cliente do pedido nao informado.');
            if ($natureza_operacao === '') throw new Exception('Informe a natureza da operacao.');
            if (!is_array($itens) || count($itens) === 0) throw new Exception('Nao ha itens para enviar ao gateway.');

            $stmt_f_gateway = $conn->prepare("
                SELECT e.*, cf.regime_tributario, cf.aliquota_iss, cf.prox_numero_nfe
                FROM empresas e
                LEFT JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id
                WHERE e.id = ?
            ");
            $stmt_f_gateway->execute([$sessao_empresa_id]);
            $fiscal_gateway = $stmt_f_gateway->fetch(PDO::FETCH_ASSOC);

            if (!$fiscal_gateway) throw new Exception('Empresa emitente nao encontrada.');

            $stmt_cliente_gateway = $conn->prepare("SELECT * FROM clientes WHERE id = ? AND empresa_id = ? LIMIT 1");
            $stmt_cliente_gateway->execute([$cliente_id, $sessao_empresa_id]);
            $cliente_gateway = $stmt_cliente_gateway->fetch(PDO::FETCH_ASSOC);

            if (!$cliente_gateway) throw new Exception('Cliente do pedido nao encontrado.');

            $destinatario_gateway = cpxbGatewayBuildDestinatario($cliente_gateway);
            if ($destinatario_gateway['endereco']['municipio'] === '' || $destinatario_gateway['endereco']['uf'] === '') {
                throw new Exception('Cliente sem cidade/UF validas para emissao da NF-e.');
            }

            $payload_itens_gateway = [];
            foreach ($itens as $idx_gateway => $item_gateway) {
                $ncm_gateway = cpxbGatewayDigits((string)($item_gateway['ncm'] ?? ''));
                $cfop_gateway = cpxbGatewayDigits((string)($item_gateway['cfop_padrao'] ?? ''));

                if (strlen($ncm_gateway) !== 8) throw new Exception('Item ' . ($idx_gateway + 1) . ': NCM deve possuir 8 digitos.');
                if (strlen($cfop_gateway) !== 4) throw new Exception('Item ' . ($idx_gateway + 1) . ': CFOP deve possuir 4 digitos.');

                $payload_itens_gateway[] = [
                    'produto_id' => (int)($item_gateway['produto_id'] ?? 0),
                    'codigo_barras' => trim((string)($item_gateway['codigo_barras'] ?? '')),
                    'xProd' => cpxbGatewayUpper((string)($item_gateway['descricao'] ?? 'PRODUTO')),
                    'NCM' => $ncm_gateway,
                    'CFOP' => $cfop_gateway,
                    'uCom' => trim((string)($item_gateway['unidade_medida'] ?? 'UN')) ?: 'UN',
                    'qCom' => (float)($item_gateway['quantidade'] ?? 0),
                    'vUnCom' => (float)($item_gateway['valor_unitario'] ?? 0),
                ];
            }

            // ==========================================
            // CÁLCULO DO NÚMERO COM FALLBACK DE SEGURANÇA
            // ==========================================
            $numero_nfe_calculado = 0;
            
            try {
                // Tentativa 1: Consulta o Gateway para obter o próximo número real
                $cnpj_emitente = cpxbGatewayDigits((string)($fiscal_gateway['cpf_cnpj'] ?? ''));
                $gateway_numeros = cpxbGatewayConsultarProximosNumeros($conn, (int)$sessao_empresa_id, $cnpj_emitente);
                
                $proximo_nfe = (int)($gateway_numeros['data']['proximos_numeros']['nfe_55'] ?? 0);
                
                if ($proximo_nfe > 0) {
                    $numero_nfe_calculado = $proximo_nfe;
                } else {
                    throw new Exception("Gateway não retornou um número válido.");
                }
            } catch (\Throwable $t) {
                // Tentativa 2 (Fallback): Caso a API do Gateway não responda a tempo, 
                // usamos a lógica local original do ERP para não travar a emissão.
                $stmt_max = $conn->prepare("SELECT MAX(numero) FROM notas_fiscais WHERE empresa_id = ? AND modelo = '55'");
                $stmt_max->execute([$sessao_empresa_id]);
                $max_banco = (int)$stmt_max->fetchColumn();

                $prox_config = (int)($fiscal_gateway['prox_numero_nfe'] ?? 1);
                if ($prox_config <= 0) $prox_config = 1;

                $numero_nfe_calculado = max($prox_config, $max_banco + 1);
            }
            // ==========================================

            $gateway_result = cpxbGatewayEmitirVenda($conn, (int)$sessao_empresa_id, [
                'modelo' => 55,
                'numero' => $numero_nfe_calculado,
                'natureza_operacao' => $natureza_operacao,
                'emitente' => [
                    'cnpj' => cpxbGatewayDigits((string)($fiscal_gateway['cpf_cnpj'] ?? '')),
                ],
                'destinatario' => $destinatario_gateway,
                'itens' => $payload_itens_gateway,
                'forma_pagamento' => '15',
            ]);

            $gateway_data = $gateway_result['data'] ?? [];
            
            $nNF_gateway = (int)($gateway_data['nNF'] ?? $numero_nfe_calculado);
            $queue_id_gateway = (int)($gateway_data['queue_id'] ?? 0);
            $gateway_nfe_id = (int)($gateway_data['nfe_id'] ?? 0);
            $gateway_message = trim((string)($gateway_data['message'] ?? 'Solicitacao enviada ao CPXB Gateway.'));

            if ($nNF_gateway <= 0 || $queue_id_gateway <= 0) {
                throw new Exception('A API nao retornou numero da nota ou fila. Resposta: ' . ($gateway_data['message'] ?? 'Erro desconhecido'));
            }

            $motivo_gateway = 'Processamento iniciado. Fila #' . $queue_id_gateway;

            $conn->beginTransaction();
            
            cpxbGatewayInsertRow($conn, 'notas_fiscais', [
                'empresa_id' => (int)$sessao_empresa_id,
                'pedido_id' => $pedido_id,
                'cliente_id' => $cliente_id,
                'natureza_operacao' => $natureza_operacao,
                'modelo' => '55',
                'serie' => '1',
                'numero' => $nNF_gateway,
                'status' => 'assinada',
                'motivo_sefaz' => $motivo_gateway,
                'valor_produtos' => (float)($data['valor_total'] ?? 0),
                'valor_total' => (float)($data['valor_total'] ?? 0),
                'data_emissao' => date('Y-m-d H:i:s'),
                'gateway_queue_id' => $queue_id_gateway,
                'gateway_nfe_id' => $gateway_nfe_id > 0 ? $gateway_nfe_id : null,
                'gateway_status' => 'pendente',
                'gateway_message' => $gateway_message,
            ]);

            $stmt_upd_pedido = $conn->prepare("UPDATE pedidos_venda SET status = 'faturado' WHERE id = ? AND empresa_id = ?");
            $stmt_upd_pedido->execute([$pedido_id, $sessao_empresa_id]);

            $conn->commit();

            echo json_encode([
                'status' => 'success',
                'numero_nfe' => $nNF_gateway,
                'queue_id' => $queue_id_gateway,
                'message' => $gateway_message,
            ]);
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
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; font-size: 1.6rem; }
        .espelho-container { display: grid; grid-template-columns: minmax(0, 1fr) 350px; gap: 20px; align-items: start; }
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
        
        /* MODAIS */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.8); z-index: 10000; align-items: center; justify-content: center; }
        .modal-content { background: #fff; padding: 30px; border-radius: 8px; width: 800px; max-width: 95vw; max-height: 90vh; overflow-y: auto; border-top: 5px solid var(--cpxb-pink, #d81b60); box-shadow: 0 10px 30px rgba(0,0,0,0.5); }
        .modal-status-fila { width: 450px; text-align: center; border-top-color: var(--cpxb-blue, #1565c0); }
        .spinner { width: 45px; height: 45px; border: 5px solid #f3f3f3; border-top: 5px solid var(--cpxb-blue, #1565c0); border-radius: 50%; animation: spin 1s linear infinite; margin: 0 auto 15px; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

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

    <div id="modal-alerta" class="modal-overlay" style="z-index: 11000;">
        <div class="modal-content" id="alerta-box" style="width: 400px; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 15px;">
            <div id="alerta-icon" style="font-size: 3.5rem; line-height: 1;">ℹ️</div>
            <h3 id="alerta-title" style="font-size: 1.5rem; font-weight: 900; color: #263238; margin: 0; text-transform: uppercase;">Atenção</h3>
            <p id="alerta-msg" style="font-size: 1rem; color: #546e7a; margin-bottom: 10px;">Mensagem</p>
            <button class="btn-action" id="btn-alerta-ok" onclick="document.getElementById('modal-alerta').style.display='none'" style="width: 100%;">OK [ENTER]</button>
        </div>
    </div>
    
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

    <div id="modalStatusFila" class="modal-overlay">
        <div class="modal-content modal-status-fila">
            <div id="statusIcon">
                <div class="spinner"></div>
            </div>
            <div id="statusMessage" style="margin-bottom: 25px;">
                <h3 style="color:var(--cpxb-blue, #1565c0); margin-bottom: 5px;">Processando Emissão</h3>
                <p style="color: var(--text-muted);">Enviando documento e aguardando resposta do servidor da SEFAZ...</p>
            </div>
            <div id="statusAcoes" style="display: flex; flex-direction: column; gap: 10px;">
            </div>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        let pedidoCarregado = null;
        let filaInterval = null;
        let currentQueueId = null;

        function mostrarModalAlerta(titulo, mensagem, tipo = 'info') {
            const iconEl = document.getElementById('alerta-icon');
            const boxEl = document.getElementById('alerta-box');
            const btnEl = document.getElementById('btn-alerta-ok');

            if (tipo === 'success') {
                iconEl.innerHTML = '✅';
                boxEl.style.borderTop = '6px solid var(--success-color, #2e7d32)';
                btnEl.style.background = 'var(--success-color, #2e7d32)';
            } else if (tipo === 'error') {
                iconEl.innerHTML = '❌';
                boxEl.style.borderTop = '6px solid var(--cpxb-pink, #d81b60)';
                btnEl.style.background = 'var(--cpxb-pink, #d81b60)';
            } else {
                iconEl.innerHTML = '⚠️';
                boxEl.style.borderTop = '6px solid #f9a825';
                btnEl.style.background = '#f9a825';
            }

            document.getElementById('alerta-title').innerText = titulo;
            document.getElementById('alerta-msg').innerText = mensagem;
            document.getElementById('modal-alerta').style.display = 'flex';

            setTimeout(() => btnEl.focus(), 50);
        }

        document.addEventListener('keydown', function(e) {
            if (document.getElementById('modal-alerta').style.display === 'flex') {
                if (e.key === 'Enter' || e.key === 'Escape') {
                    e.preventDefault();
                    document.getElementById('modal-alerta').style.display = 'none';
                }
            }
        });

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
                mostrarModalAlerta("Erro de Conexão", "Erro ao buscar pedidos. O servidor não respondeu corretamente.", "error");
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
                    mostrarModalAlerta("Atenção", json.message || "Erro ao carregar o pedido.", "warning");
                }
            } catch(e) {
                mostrarModalAlerta("Erro de Rede", "Falha de comunicação com o servidor ao carregar o pedido.", "error");
            }
        }

        async function transmitirNfe() {
            const btn = document.getElementById('btnTransmitir');
            btn.disabled = true; 
            btn.innerText = 'ENVIANDO AO GATEWAY...';
            
            const payload = {
                acao: 'salvar_nfe',
                pedido_id: pedidoCarregado.pedido.id,
                cliente_id: pedidoCarregado.pedido.cliente_id,
                natureza_operacao: document.getElementById('nat_op').value,
                dest_documento: pedidoCarregado.pedido.cpf_cnpj,
                dest_ie: pedidoCarregado.pedido.rg_inscricao_estadual,
                dest_nome: pedidoCarregado.pedido.nome_razao_social,
                valor_total: pedidoCarregado.pedido.valor_total,
                itens: pedidoCarregado.itens
            };

            try {
                const res = await fetch('emissao_nfe.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(payload) });
                const data = await res.json();
                
                if (data.status === 'success') {
                    if (data.queue_id) {
                        iniciarPollingFila(data.queue_id, data.numero_nfe);
                    } else {
                        mostrarModalAlerta('Sucesso', 'NFe Número #' + data.numero_nfe + ' salva localmente sem fila.', 'success');
                        setTimeout(() => window.location.reload(), 2000);
                    }
                } else {
                    mostrarModalAlerta('Falha na Solicitação', data.message, 'error');
                    btn.disabled = false; 
                    btn.innerText = 'ASSINAR E TRANSMITIR';
                }
            } catch(e) { 
                mostrarModalAlerta('Erro de Rede', 'Falha de comunicacao com o CPXB Gateway. Verifique sua conexao e tente novamente.', 'error');
                btn.disabled = false; 
                btn.innerText = 'SOLICITAR NOVAMENTE';
            }
        }

        function iniciarPollingFila(queueId, numeroNfe) {
            currentQueueId = queueId;
            const modal = document.getElementById('modalStatusFila');
            const iconContainer = document.getElementById('statusIcon');
            const messageContainer = document.getElementById('statusMessage');
            const btnAcoes = document.getElementById('statusAcoes');

            modal.style.display = 'flex';
            iconContainer.innerHTML = '<div class="spinner"></div>';
            messageContainer.innerHTML = '<h3 style="color:var(--cpxb-blue, #1565c0)">Processando Emissão</h3><p style="color:var(--text-muted);">Enviando documento e aguardando resposta da SEFAZ...</p>';
            btnAcoes.innerHTML = '';

            filaInterval = setInterval(async () => {
                try {
                    const res = await fetch('emissao_nfe.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ acao: 'consultar_fila_gateway', queue_id: queueId })
                    });
                    
                    const result = await res.json();
                    
                    if (result.success && result.data) {
                        const fila = result.data;
                        
                        if (fila.status === 'erro' || fila.status === 'rejeitada' || (fila.status === 'pendente' && fila.ultimo_erro)) {
                            clearInterval(filaInterval);
                            exibirErroFila(fila.ultimo_erro || "Erro no processamento da nota.");
                        } 
                        else if (fila.status === 'concluido') {
                            clearInterval(filaInterval);
                            verificarStatusLocal(numeroNfe);
                        }
                    }
                } catch (e) {
                    console.error("Aviso: Falha na tentativa de consulta da fila.", e);
                }
            }, 3000);
        }

        async function verificarStatusLocal(numeroNfe) {
            try {
                const res = await fetch('emissao_nfe.php', { 
                    method: 'POST', 
                    headers: {'Content-Type': 'application/json'}, 
                    body: JSON.stringify({acao: 'verificar_status_local', numero: numeroNfe}) 
                });
                const data = await res.json();
                
                if (data.status === 'success') {
                    if (data.status_nfe === 'emitida' || data.status_nfe === 'autorizada') {
                        exibirSucessoFila();
                    } else if (data.status_nfe === 'rejeitada' || data.status_nfe === 'erro') {
                        exibirErroFila(data.motivo_sefaz || "Erro desconhecido ao processar NFe no ERP.");
                    } else {
                        setTimeout(() => verificarStatusLocal(numeroNfe), 2000);
                    }
                }
            } catch (e) {
                console.error("Erro ao verificar status local ERP", e);
            }
        }

        function exibirErroFila(erroMessage) {
            const iconContainer = document.getElementById('statusIcon');
            const messageContainer = document.getElementById('statusMessage');
            const btnAcoes = document.getElementById('statusAcoes');

            iconContainer.innerHTML = '<div style="font-size: 55px; line-height:1; margin-bottom:15px; color: var(--cpxb-pink, #d81b60);">⚠️</div>';
            messageContainer.innerHTML = `<h3 style="color:var(--cpxb-pink, #d81b60); margin-bottom:10px;">Rejeição Encontrada</h3><p style="color:#555; font-size:0.9rem;">${erroMessage}</p>`;
            
            btnAcoes.innerHTML = `
                <button class="btn-action" style="background:var(--cpxb-blue, #1565c0);" onclick="corrigirPendencias()">Corrigir Pendência e Tentar Novamente</button>
            `;
        }

        function exibirSucessoFila() {
            const iconContainer = document.getElementById('statusIcon');
            const messageContainer = document.getElementById('statusMessage');
            const btnAcoes = document.getElementById('statusAcoes');

            iconContainer.innerHTML = '<div style="font-size: 55px; line-height:1; margin-bottom:15px; color: var(--success-color, #2e7d32);">✅</div>';
            messageContainer.innerHTML = `<h3 style="color:var(--success-color, #2e7d32); margin-bottom:10px;">Nota Autorizada!</h3><p style="color:#555;">NF gerada e emitida com sucesso.</p>`;
            
            btnAcoes.innerHTML = `<button class="btn-action" style="background:var(--success-color, #2e7d32);" onclick="window.location.reload()">Concluir</button>`;
        }

        async function corrigirPendencias() {
            const btnAcao = document.querySelector('#statusAcoes button');
            if (btnAcao) {
                btnAcao.disabled = true;
                btnAcao.innerText = 'LIMPANDO REGISTROS...';
            }

            if (currentQueueId) {
                try {
                    await fetch('emissao_nfe.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ acao: 'remover_fila_gateway', queue_id: currentQueueId })
                    });
                } catch(e) { 
                    console.error("Falha ao limpar registros", e); 
                }
            }
            
            document.getElementById('modalStatusFila').style.display = 'none';
            document.getElementById('btnTransmitir').disabled = false;
            document.getElementById('btnTransmitir').innerText = 'ASSINAR E TRANSMITIR';
        }
    </script>
</body>
</html>