<?php
// Arquivo: /admin/emissao_nfce.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';
require_once __DIR__ . '/cpxb_gateway.php';

// Bloqueio de acesso: Libera para Essencial (3) e Premium (2)
if (!in_array((int)$sessao_plano_id, [2, 3])) {
    header("Location: " . BASE_URL . "/admin/index.php?erro_acesso=nfce_premium");
    exit();
}

$db = new Database();
$conn = $db->getConnection();

// ==========================================
// API REST INTERNA (AJAX)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ini_set('display_errors', 0); 
    header('Content-Type: application/json');
    
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    try {
        if ($acao === 'limpar_falha_local') {
            $queue_id = (int)($data['queue_id'] ?? 0);
            if ($queue_id > 0) {
                $stmt = $conn->prepare("DELETE FROM notas_fiscais WHERE empresa_id = ? AND gateway_queue_id = ?");
                $stmt->execute([$sessao_empresa_id, $queue_id]);
            }
            echo json_encode(['status' => 'success']);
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
                    
                    $stmt = $conn->prepare("DELETE FROM notas_fiscais WHERE empresa_id = ? AND gateway_queue_id = ?");
                    $stmt->execute([$sessao_empresa_id, $queue_id]);
                }
                
                echo json_encode($response);
                
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit();
        }

        if ($acao === 'emitir_nfce') {
            $nota_venda_id = (int)($data['nota_venda_id'] ?? 0);

            if ($nota_venda_id <= 0) {
                throw new Exception('Venda de balcao nao informada.');
            }

            $stmt_f_gateway = $conn->prepare("
                SELECT e.*, cf.regime_tributario, cf.aliquota_iss, cf.prox_numero_nfce
                FROM empresas e
                LEFT JOIN configuracoes_fiscais cf ON e.id = cf.empresa_id
                WHERE e.id = ?
            ");
            $stmt_f_gateway->execute([$sessao_empresa_id]);
            $fiscal_gateway = $stmt_f_gateway->fetch(PDO::FETCH_ASSOC);

            if (!$fiscal_gateway) {
                throw new Exception('Empresa emitente nao encontrada.');
            }

            $stmt_v_gateway = $conn->prepare("SELECT * FROM notas_venda WHERE id = ? AND empresa_id = ?");
            $stmt_v_gateway->execute([$nota_venda_id, $sessao_empresa_id]);
            $venda_gateway = $stmt_v_gateway->fetch(PDO::FETCH_ASSOC);

            if (!$venda_gateway) {
                throw new Exception('Venda de balcao nao localizada ou sem permissao.');
            }

            $stmt_i_gateway = $conn->prepare("
                SELECT nvi.*, p.codigo_barras, p.descricao, p.unidade_medida, p.ncm, p.cfop_padrao
                FROM notas_venda_itens nvi
                INNER JOIN produtos p ON nvi.produto_id = p.id
                WHERE nvi.nota_venda_id = ?
            ");
            $stmt_i_gateway->execute([$nota_venda_id]);
            $itens_gateway = $stmt_i_gateway->fetchAll(PDO::FETCH_ASSOC);

            if (count($itens_gateway) === 0) {
                throw new Exception('Nao ha produtos vinculados a esta venda.');
            }

            $cliente_gateway = null;
            $cliente_id_gateway = !empty($venda_gateway['cliente_id']) ? (int)$venda_gateway['cliente_id'] : null;
            if ($cliente_id_gateway) {
                $stmt_cli_gateway = $conn->prepare("SELECT * FROM clientes WHERE id = ? AND empresa_id = ? LIMIT 1");
                $stmt_cli_gateway->execute([$cliente_id_gateway, $sessao_empresa_id]);
                $cliente_gateway = $stmt_cli_gateway->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            if ($cliente_gateway) {
                $destinatario_gateway = cpxbGatewayBuildDestinatario($cliente_gateway);
            } else {
                $destinatario_gateway = cpxbGatewayBuildDestinatario([], [
                    'documento' => (string)($venda_gateway['cpf_cnpj_nota'] ?? ''),
                    'nome' => 'CONSUMIDOR FINAL',
                    'cidade' => (string)($fiscal_gateway['cidade'] ?? ''),
                    'estado' => (string)($fiscal_gateway['estado'] ?? 'ES'),
                    'cep' => (string)($fiscal_gateway['cep'] ?? ''),
                    'rua' => (string)($fiscal_gateway['rua'] ?? ''),
                    'numero' => (string)($fiscal_gateway['numero'] ?? 'S/N'),
                    'complemento' => (string)($fiscal_gateway['complemento'] ?? ''),
                    'bairro' => (string)($fiscal_gateway['bairro'] ?? ''),
                ]);
            }

            $payload_itens_gateway = [];
            foreach ($itens_gateway as $idx_gateway => $item_gateway) {
                $ncm_gateway = cpxbGatewayDigits((string)($item_gateway['ncm'] ?? ''));
                $cfop_gateway = cpxbGatewayDigits((string)($item_gateway['cfop_padrao'] ?? '5102'));

                if (strlen($ncm_gateway) !== 8) {
                    throw new Exception('Item ' . ($idx_gateway + 1) . ': NCM deve possuir 8 digitos.');
                }
                if (strlen($cfop_gateway) !== 4) {
                    $cfop_gateway = '5102';
                }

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

            $stmt_max = $conn->prepare("SELECT MAX(numero) FROM notas_fiscais WHERE empresa_id = ? AND modelo = '65'");
            $stmt_max->execute([$sessao_empresa_id]);
            $max_banco = (int)$stmt_max->fetchColumn();

            $prox_config = (int)($fiscal_gateway['prox_numero_nfce'] ?? 1);
            if ($prox_config <= 0) $prox_config = 1;

            $numero_nfce_calculado = max($prox_config, $max_banco + 1);

            // === AJUSTE FORMA DE PAGAMENTO ===
            $formaPagamentoStr = (string)($venda_gateway['forma_pagamento'] ?? 'dinheiro');
            $tPag = cpxbGatewayMapFormaPagamento($formaPagamentoStr);
            
            // Payload de pagamento estruturado para o MiniNfe
            $pagamentoArr = [
                'tPag' => $tPag,
                'vPag' => number_format((float)($venda_gateway['valor_total'] ?? 0), 2, '.', '')
            ];

            // Adiciona campos exigidos pela SEFAZ para Cartão e Pix (Indica que NÃO tem integração TEF com o PDV)
            if (in_array($tPag, ['03', '04', '17'])) {
                $pagamentoArr['tpIntegra'] = 2; 
                // Se for cartão, adicionamos explicitamente o nó card
                if(in_array($tPag, ['03', '04'])){
                    $pagamentoArr['card'] = ['tpIntegra' => 2];
                }
            }

            $gateway_result = cpxbGatewayEmitirVenda($conn, (int)$sessao_empresa_id, [
                'modelo' => 65,
                'numero' => $numero_nfce_calculado, 
                'natureza_operacao' => 'VENDA AO CONSUMIDOR',
                'emitente' => [
                    'cnpj' => cpxbGatewayDigits((string)($fiscal_gateway['cpf_cnpj'] ?? '')),
                ],
                'destinatario' => $destinatario_gateway,
                'itens' => $payload_itens_gateway,
                'pagamento' => $pagamentoArr // <--- Usando array em vez da string simples
            ]);

            $gateway_data = $gateway_result['data'];
            
            $nNF_gateway = (int)($gateway_data['nNF'] ?? $numero_nfce_calculado);
            $queue_id_gateway = (int)($gateway_data['queue_id'] ?? 0);
            $gateway_nfe_id = (int)($gateway_data['nfe_id'] ?? 0);
            $gateway_message = trim((string)($gateway_data['message'] ?? 'Solicitacao enviada ao CPXB Gateway.'));

            if ($nNF_gateway <= 0 || $queue_id_gateway <= 0) {
                throw new Exception('O CPXB Gateway nao retornou numero da NFC-e ou fila.');
            }

            $motivo_gateway = 'Solicitacao enviada ao CPXB Gateway. Fila #' . $queue_id_gateway . '.';
            if ($gateway_message !== '') {
                $motivo_gateway .= ' ' . $gateway_message;
            }

            $conn->beginTransaction();
            cpxbGatewayInsertRow($conn, 'notas_fiscais', [
                'empresa_id' => (int)$sessao_empresa_id,
                'nota_venda_id' => $nota_venda_id,
                'cliente_id' => $cliente_id_gateway,
                'natureza_operacao' => 'VENDA AO CONSUMIDOR',
                'modelo' => '65',
                'serie' => '1',
                'numero' => $nNF_gateway,
                'status' => 'assinada',
                'motivo_sefaz' => $motivo_gateway,
                'valor_produtos' => (float)($venda_gateway['valor_total'] ?? 0),
                'valor_total' => (float)($venda_gateway['valor_total'] ?? 0),
                'data_emissao' => date('Y-m-d H:i:s'),
                'gateway_queue_id' => $queue_id_gateway,
                'gateway_nfe_id' => $gateway_nfe_id > 0 ? $gateway_nfe_id : null,
                'gateway_status' => 'pendente',
                'gateway_message' => $gateway_message,
            ]);
            $conn->commit();

            echo json_encode([
                'status' => 'success',
                'numero_nfce' => $nNF_gateway,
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

// ==========================================
// QUERIES DE LISTAGEM (Página GET)
// ==========================================
try {
    $vendas_pendentes = $conn->prepare("
        SELECT nv.*, u.nome as operador 
        FROM notas_venda nv 
        INNER JOIN usuarios u ON nv.usuario_id = u.id 
        LEFT JOIN notas_fiscais nf
            ON nf.nota_venda_id = nv.id
           AND nf.empresa_id = nv.empresa_id
           AND nf.modelo = '65'
           AND nf.status IN ('digitacao', 'assinada', 'autorizada', 'emitida')
        WHERE nv.empresa_id = ? AND nv.status = 'finalizada_balcao' AND nf.id IS NULL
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

        html, body { max-width: 100vw; overflow-x: hidden; }

        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; margin: 0; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        .content-wrapper { width: 95%; max-width: 1600px; margin: 0 auto; padding-top: 15px; padding-bottom: 40px; }

        .page-header { margin-bottom: 20px; border-bottom: 2px solid var(--border-color, #eee); padding-bottom: 10px; }
        .page-header h2 { color: var(--cpxb-blue, #1565c0); margin: 0; font-size: 1.6rem; }
        .page-header p { color: #666; margin: 5px 0 0 0; font-size: 0.95rem; }

        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 25px; border-top: 4px solid var(--cpxb-blue, #1565c0); width: 100%; }
        .section-title { font-size: 1.1rem; color: var(--cpxb-blue, #1565c0); border-bottom: 1px solid #eee; padding-bottom: 5px; margin-bottom: 15px; font-weight: bold; text-transform: uppercase; }
        
        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 0.85rem; text-transform: uppercase; transition: 0.3s; }
        .btn-action:hover { background: var(--cpxb-black, #111); }
        .btn-action:disabled { background: #9e9e9e; cursor: not-allowed; }
        .btn-action-auto { width: auto; }
        
        .btn-edit { display: inline-block; color: #fff; padding: 8px 15px; border-radius: 4px; text-decoration: none; font-size: 0.8rem; font-weight: bold; transition: 0.3s; margin-right: 5px; }
        .btn-pdf { background: #1565c0; }
        .btn-pdf:hover { background: #0d47a1; }
        .btn-xml { background: #d81b60; }
        .btn-xml:hover { background: #ad1457; }
        .btn-disabled { background: #e0e0e0 !important; color: #9e9e9e !important; cursor: not-allowed; }
        
        .badge { padding: 5px 10px; border-radius: 4px; font-size: 0.75rem; font-weight: bold; color: #fff; }

        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border: 1px solid var(--border-color, #eee); border-radius: 6px; }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color, #eee); text-align: left; font-size: 0.9rem; }
        .data-table th { background: var(--bg-light, #f4f6f8); color: #333; font-weight: bold; text-transform: uppercase; font-size: 0.8rem; }
        .data-table tr:hover { background: #fdfdfd; }

        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.8); z-index: 10000; align-items: center; justify-content: center; }
        .modal-content { background: #fff; padding: 30px; border-radius: 8px; width: 800px; max-width: 95vw; max-height: 90vh; overflow-y: auto; border-top: 5px solid var(--cpxb-pink, #d81b60); box-shadow: 0 10px 30px rgba(0,0,0,0.5); }
        .modal-status-fila { width: 450px; text-align: center; border-top-color: var(--cpxb-blue, #1565c0); }
        
        .spinner { width: 45px; height: 45px; border: 5px solid #f3f3f3; border-top: 5px solid var(--cpxb-blue, #1565c0); border-radius: 50%; animation: spin 1s linear infinite; margin: 0 auto 15px; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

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
            
            <div class="content-wrapper">
                
                <div class="page-header">
                    <h2>Transmissão de NFC-e (Cupom Fiscal)</h2>
                    <p>Converta vendas de balcão em documentos fiscais autorizados na SEFAZ.</p>
                </div>
                
                <?php if (isset($erro_banco)): ?>
                    <div style="background: #ffebee; color: #c62828; padding: 15px; border-radius: 6px; margin-bottom: 20px; font-weight: bold; border-left: 5px solid #c62828;">
                        <?php echo htmlspecialchars($erro_banco ?? ''); ?>
                    </div>
                <?php endif; ?>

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
                                        
                                        <td style="color: var(--cpxb-blue, #1565c0); font-weight: bold;"><?php echo htmlspecialchars($v['operador'] ?? ''); ?></td>
                                        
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

                <div class="form-panel" style="display: block; border-top-color: var(--cpxb-pink, #d81b60);">
                    <div class="section-title" style="margin-top:0;">Últimas NFC-e Autorizadas e Impressão</div>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="width: 100px;">Nº NFCe</th>
                                    <th>Chave de Acesso Sefaz</th>
                                    <th style="text-align: center;">Status</th>
                                    <th style="text-align: center; width: 140px;">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($lista_nfce) > 0): ?>
                                    <?php foreach ($lista_nfce as $nf): 
                                        $bg_status = '#f57c00'; // Laranja
                                        if (in_array($nf['status'], ['autorizada', 'emitida'])) {
                                            $bg_status = '#2e7d32'; // Verde
                                        } elseif (in_array($nf['status'], ['rejeitada', 'erro'])) {
                                            $bg_status = '#d81b60'; // Rosa
                                        } elseif ($nf['status'] === 'cancelada') {
                                            $bg_status = '#455a64'; // Cinza Escuro
                                        }
                                    ?>
                                    <tr>
                                        <td><strong>#<?php echo str_pad($nf['numero'], 5, '0', STR_PAD_LEFT); ?></strong></td>
                                        
                                        <td style="font-family:monospace; font-size:0.85rem; color: #555;"><?php echo htmlspecialchars($nf['chave_acesso'] ?? ''); ?></td>
                                        
                                        <td style="text-align: center;">
                                            <span class="badge" style="background:<?php echo $bg_status; ?>;"><?php echo strtoupper($nf['status']); ?></span>
                                        </td>
                                        <td style="text-align:center; padding: 12px 5px;">
                                            
                                            <?php if (!empty($nf['danfe_path'])): ?>
                                                <a href="download_nota.php?tipo=pdf&id=<?php echo $nf['id']; ?>" target="_blank" class="btn-edit btn-pdf">PDF</a>
                                            <?php else: ?>
                                                <span class="btn-edit btn-disabled">PDF</span>
                                            <?php endif; ?>

                                            <?php if (!empty($nf['xml_path'])): ?>
                                                <a href="download_nota.php?tipo=xml&id=<?php echo $nf['id']; ?>" class="btn-edit btn-xml">XML</a>
                                            <?php else: ?>
                                                <span class="btn-edit btn-disabled">XML</span>
                                            <?php endif; ?>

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

            </div> </main>
    </div>

    <div id="modalStatusFila" class="modal-overlay">
        <div class="modal-content modal-status-fila">
            <div id="statusIcon">
                <div class="spinner"></div>
            </div>
            <div id="statusMessage" style="margin-bottom: 25px;">
                <h3 style="color:var(--cpxb-blue, #1565c0); margin-bottom: 5px;">Processando Emissão</h3>
                <p style="color: var(--text-muted);">Enviando documento e aguardando resposta da SEFAZ...</p>
            </div>
            <div id="statusAcoes" style="display: flex; flex-direction: column; gap: 10px;">
                </div>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        let filaInterval = null;
        let currentQueueId = null;
        let currentBtn = null;
        let currentRotulo = "";

        async function emitirNfce(vendaId, btn) {
            currentBtn = btn;
            currentRotulo = btn.innerText;

            btn.disabled = true; 
            btn.innerText = "ENVIANDO...";
            btn.style.background = "#e65100";
            
            try {
                const res = await fetch('emissao_nfce.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({acao: 'emitir_nfce', nota_venda_id: vendaId})
                });
                
                const data = await res.json();
                
                if (data.status === 'success') {
                    if (data.queue_id) {
                        iniciarPollingFila(data.queue_id, data.numero_nfce);
                    } else {
                        alert("NFC-e #" + data.numero_nfce + " emitida localmente sem fila.");
                        window.location.reload();
                    }
                } else {
                    alert("Falha na solicitacao: " + data.message);
                    btn.disabled = false; 
                    btn.innerText = currentRotulo;
                    btn.style.background = "";
                }
            } catch(e) {
                alert("Falha de comunicacao com o CPXB Gateway. Verifique sua conexao e tente novamente.");
                btn.disabled = false; 
                btn.innerText = "SOLICITAR NOVAMENTE";
                btn.style.background = "";
            }
        }

        function iniciarPollingFila(queueId, numeroNfce) {
            currentQueueId = queueId;
            const modal = document.getElementById('modalStatusFila');
            const iconContainer = document.getElementById('statusIcon');
            const messageContainer = document.getElementById('statusMessage');
            const btnAcoes = document.getElementById('statusAcoes');

            modal.style.display = 'flex';
            iconContainer.innerHTML = '<div class="spinner"></div>';
            messageContainer.innerHTML = '<h3 style="color:var(--cpxb-blue, #1565c0)">Processando Emissão</h3><p style="color:var(--text-muted);">Aguardando processamento e resposta da SEFAZ...</p>';
            btnAcoes.innerHTML = '';

            filaInterval = setInterval(async () => {
                try {
                    const res = await fetch('emissao_nfce.php', {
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
                            exibirSucessoFila();
                        }
                    }
                } catch (e) {
                    console.error("Aviso: Falha na tentativa de consulta da fila.", e);
                }
            }, 3000);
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
            messageContainer.innerHTML = `<h3 style="color:var(--success-color, #2e7d32); margin-bottom:10px;">NFC-e Autorizada!</h3><p style="color:#555;">Cupom fiscal gerado e emitido com sucesso.</p>`;
            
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
                    await fetch('emissao_nfce.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ acao: 'remover_fila_gateway', queue_id: currentQueueId })
                    });
                } catch(e) { 
                    console.error("Falha ao limpar registros", e); 
                }
            }
            
            document.getElementById('modalStatusFila').style.display = 'none';
            
            if (currentBtn) {
                currentBtn.disabled = false;
                currentBtn.innerText = currentRotulo;
                currentBtn.style.background = "";
            }
            
            window.location.reload();
        }
    </script>
</body>
</html>