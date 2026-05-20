<?php
// Arquivo: /admin/pedidos.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();

// Controlador de Rota Interna (list | form)
$rota = $_GET['rota'] ?? 'list';
$is_admin = isset($sessao_user_nivel) && in_array(strtolower($sessao_user_nivel), ['admin', 'gerente']);

// ==============================================================
// Consulta Modo Inventário da Empresa com Fallback Seguro
// ==============================================================
$modo_inventario = 0; // Padrão: Bloqueado
try {
    $stmt_modo = $conn->prepare("SELECT modo_inventario FROM empresas WHERE id = ?");
    $stmt_modo->execute([$sessao_empresa_id]);
    $res_modo = $stmt_modo->fetchColumn();
    if ($res_modo !== false) {
        $modo_inventario = (int)$res_modo;
    }
} catch (Throwable $e) {}

// ==========================================
// API REST INTERNA (SALVAR / ATUALIZAR PEDIDO)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    if ($acao === 'salvar_pedido') {
        $pedido_id = !empty($data['pedido_id']) ? (int)$data['pedido_id'] : null;
        $cliente_id = (int)$data['cliente_id'];
        $veiculo_id = !empty($data['veiculo_id']) ? (int)$data['veiculo_id'] : null;
        $status = $data['status'];
        $tipo_frete = (int)$data['tipo_frete'];
        
        $valor_frete = (float)$data['valor_frete'];
        $valor_desconto = (float)$data['valor_desconto'];
        $peso_bruto = (float)$data['peso_bruto'];
        $peso_liquido = (float)$data['peso_liquido'];
        $volumes = (int)$data['volumes'];
        $observacoes = mb_strtoupper(trim($data['observacoes']), 'UTF-8');
        $itens = $data['itens'] ?? [];

        if (empty($cliente_id) || empty($itens)) {
            header('Content-Type: application/json');
            exit(json_encode(['status' => 'error', 'message' => 'Cliente e itens do pedido são obrigatórios.']));
        }

        try {
            $conn->beginTransaction();

            $valor_produtos = 0;
            foreach ($itens as $item) {
                $valor_produtos += ((float)$item['preco'] * (float)$item['quantidade']);
            }
            $valor_total = ($valor_produtos + $valor_frete) - $valor_desconto;

            $stmt_estoque = $conn->prepare("UPDATE produtos SET estoque_atual = estoque_atual + ? WHERE id = ? AND empresa_id = ?");

            // MODO EDIÇÃO (UPDATE)
            if ($pedido_id) {
                // 1. Verifica status antigo para Rollback de Estoque
                $stmt_old = $conn->prepare("SELECT status, numero_pedido FROM pedidos_venda WHERE id = ? AND empresa_id = ?");
                $stmt_old->execute([$pedido_id, $sessao_empresa_id]);
                $old_data = $stmt_old->fetch(PDO::FETCH_ASSOC);

                if (!$old_data) throw new Exception("Pedido não localizado.");

                // +++ TRAVA DE SEGURANÇA BACKEND (Evita Falso Positivo no Monitor Fiscal) +++
                if (in_array($old_data['status'], ['faturado', 'cancelado'])) {
                    throw new Exception("BLOQUEIO: O pedido #{$old_data['numero_pedido']} possui status '{$old_data['status']}' e não pode ser alterado.");
                }

                $numero_pedido = $old_data['numero_pedido'];

                // 2. Se o antigo estava aprovado, devolve tudo pro estoque antes de recalcular
                if ($old_data['status'] === 'aprovado') {
                    $stmt_old_items = $conn->prepare("SELECT produto_id, quantidade FROM pedidos_venda_itens WHERE pedido_id = ?");
                    $stmt_old_items->execute([$pedido_id]);
                    while ($old_item = $stmt_old_items->fetch(PDO::FETCH_ASSOC)) {
                        $stmt_estoque->execute([(float)$old_item['quantidade'], $old_item['produto_id'], $sessao_empresa_id]);
                    }
                }

                // 3. Apaga os itens antigos (Recriação Limpa)
                $conn->prepare("DELETE FROM pedidos_venda_itens WHERE pedido_id = ?")->execute([$pedido_id]);

                // 4. Atualiza o Cabeçalho do Pedido
                $sql_upd = "UPDATE pedidos_venda SET cliente_id=?, veiculo_id=?, status=?, valor_produtos=?, valor_frete=?, valor_desconto=?, valor_total=?, tipo_frete=?, peso_bruto=?, peso_liquido=?, volumes=?, observacoes=? WHERE id=? AND empresa_id=?";
                $conn->prepare($sql_upd)->execute([$cliente_id, $veiculo_id, $status, $valor_produtos, $valor_frete, $valor_desconto, $valor_total, $tipo_frete, $peso_bruto, $peso_liquido, $volumes, $observacoes, $pedido_id, $sessao_empresa_id]);

            } 
            // MODO CRIAÇÃO (INSERT)
            else {
                $stmt_num = $conn->prepare("SELECT COALESCE(MAX(numero_pedido), 0) + 1 FROM pedidos_venda WHERE empresa_id = ?");
                $stmt_num->execute([$sessao_empresa_id]);
                $numero_pedido = $stmt_num->fetchColumn();

                $sql_pedido = "INSERT INTO pedidos_venda (empresa_id, usuario_id, cliente_id, veiculo_id, numero_pedido, status, valor_produtos, valor_frete, valor_desconto, valor_total, tipo_frete, peso_bruto, peso_liquido, volumes, observacoes, data_emissao) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
                $stmt_pedido = $conn->prepare($sql_pedido);
                $stmt_pedido->execute([$sessao_empresa_id, $sessao_user_id, $cliente_id, $veiculo_id, $numero_pedido, $status, $valor_produtos, $valor_frete, $valor_desconto, $valor_total, $tipo_frete, $peso_bruto, $peso_liquido, $volumes, $observacoes]);
                $pedido_id = $conn->lastInsertId();
            }

            // =========================================================================
            // INSERÇÃO DOS NOVOS ITENS COM TRAVA ACID (PESSIMISTIC LOCK)
            // =========================================================================
            $sql_item = "INSERT INTO pedidos_venda_itens (pedido_id, produto_id, quantidade, valor_unitario, valor_total) VALUES (?, ?, ?, ?, ?)";
            $stmt_item = $conn->prepare($sql_item);
            
            // O 'FOR UPDATE' tranca a linha do produto exato. Nenhum outro processo pode ler ou alterar o saldo até ao nosso commit/rollback.
            $stmt_check_stock = $conn->prepare("SELECT descricao, estoque_atual FROM produtos WHERE id = ? AND empresa_id = ? FOR UPDATE");
            $stmt_estoque_baixa = $conn->prepare("UPDATE produtos SET estoque_atual = estoque_atual - ? WHERE id = ? AND empresa_id = ?");

            foreach ($itens as $item) {
                $qte = (float)$item['quantidade'];
                $preco = (float)$item['preco'];
                $subtotal = $qte * $preco;

                // 1. Insere o item na tabela
                $stmt_item->execute([$pedido_id, $item['id'], $qte, $preco, $subtotal]);
                
                // 2. Regra de Negócio: Só baixa o estoque (e aplica a trava) se o pedido for 'aprovado'
                if ($status === 'aprovado') {
                    
                    // Bloqueia a linha do produto no banco para este processo
                    $stmt_check_stock->execute([$item['id'], $sessao_empresa_id]);
                    $prod_db = $stmt_check_stock->fetch(PDO::FETCH_ASSOC);

                    if (!$prod_db) {
                        throw new Exception("Produto ID {$item['id']} não localizado na base de dados.");
                    }

                    // Validação de Integridade do Estoque (Sensível ao MODO_INVENTARIO)
                    if ($modo_inventario === 0 && (float)$prod_db['estoque_atual'] < $qte) {
                        throw new Exception("Estoque insuficiente para '{$prod_db['descricao']}'. Disponível: {$prod_db['estoque_atual']}, Solicitado: {$qte}. A operação foi abortada.");
                    }

                    // Efetua a baixa segura
                    $stmt_estoque_baixa->execute([$qte, $item['id'], $sessao_empresa_id]);
                }
            }

            $conn->commit();
            header('Content-Type: application/json');
            exit(json_encode(['status' => 'success', 'pedido_id' => $pedido_id, 'numero_pedido' => $numero_pedido]));

        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            error_log("Erro Crítico Pedido Atacado: " . $e->getMessage());
            header('Content-Type: application/json');
            exit(json_encode(['status' => 'error', 'message' => 'Erro interno ao salvar pedido. Detalhes: ' . $e->getMessage()]));
        }
    }
}

// ==========================================
// PRÉ-CARREGAMENTO DE DADOS (DOM)
// ==========================================
if ($rota === 'list') {
    $stmt_lista = $conn->prepare("
        SELECT pv.id, pv.numero_pedido, pv.data_emissao, pv.valor_total, pv.status, c.nome_razao_social 
        FROM pedidos_venda pv 
        LEFT JOIN clientes c ON pv.cliente_id = c.id 
        WHERE pv.empresa_id = ? 
        ORDER BY pv.numero_pedido DESC LIMIT 300
    ");
    $stmt_lista->execute([$sessao_empresa_id]);
    $lista_pedidos = $stmt_lista->fetchAll(PDO::FETCH_ASSOC);
} else {
    $clientes = $conn->prepare("SELECT id, cpf_cnpj, nome_razao_social FROM clientes WHERE empresa_id = ? ORDER BY nome_razao_social ASC");
    $clientes->execute([$sessao_empresa_id]);
    $clientes_json = json_encode($clientes->fetchAll(PDO::FETCH_ASSOC));

    $veiculos = $conn->prepare("SELECT id, placa, tipo_veiculo FROM veiculos WHERE empresa_id = ? AND status = 'ativo' ORDER BY placa ASC");
    $veiculos->execute([$sessao_empresa_id]);

    $produtos = $conn->prepare("SELECT id, codigo_barras, descricao, preco_venda, estoque_atual, unidade_medida FROM produtos WHERE empresa_id = ? AND (status = 'ativo' OR status IS NULL) ORDER BY descricao ASC");
    $produtos->execute([$sessao_empresa_id]);
    $produtos_json = json_encode($produtos->fetchAll(PDO::FETCH_ASSOC));

    $pedido_edit_json = 'null';
    $itens_edit_json = '[]';
    
    if (isset($_GET['id'])) {
        $id_edicao = (int)$_GET['id'];
        $stmt_ped = $conn->prepare("SELECT * FROM pedidos_venda WHERE id = ? AND empresa_id = ?");
        $stmt_ped->execute([$id_edicao, $sessao_empresa_id]);
        $ped = $stmt_ped->fetch(PDO::FETCH_ASSOC);
        
        if ($ped) {
            $pedido_edit_json = json_encode($ped);
            $stmt_it = $conn->prepare("
                SELECT pvi.*, p.codigo_barras, p.descricao, p.unidade_medida 
                FROM pedidos_venda_itens pvi 
                INNER JOIN produtos p ON pvi.produto_id = p.id 
                WHERE pvi.pedido_id = ?
            ");
            $stmt_it->execute([$id_edicao]);
            $itens_edit_json = json_encode($stmt_it->fetchAll(PDO::FETCH_ASSOC));
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pedido Atacado (B2B) | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <?php if ($rota === 'form'): ?>
        <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <?php endif; ?>
    <style>
        * { box-sizing: border-box; }
        
        .top-bar { padding: 10px 20px; background: #000000; border-bottom: 1px solid var(--border-color); }
        .top-bar-custom { display: flex; align-items: center; justify-content: space-between; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }
        .user-info { font-weight: bold; color: #555; font-size: 0.9rem; }

        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; font-size: 1.6rem; }
        
        .btn-action { background: var(--cpxb-blue); color: #fff; padding: 10px 20px; border: none; border-radius: 4px; font-weight: bold; text-transform: uppercase; cursor: pointer; transition: 0.3s; text-decoration: none; display: inline-block; }
        .btn-action:hover { background: var(--cpxb-black); }
        
        .badge { padding: 5px 10px; border-radius: 4px; font-size: 0.75rem; font-weight: 900; color: #fff; text-transform: uppercase; }
        .badge-orcamento { background: #78909c; }
        .badge-aprovado { background: #2e7d32; }
        .badge-faturado { background: var(--cpxb-blue); }
        .badge-cancelado { background: #c62828; }

        .btn-edit-grid { background: var(--cpxb-pink); color: #fff; padding: 6px 12px; border-radius: 4px; text-decoration: none; font-size: 0.8rem; font-weight: bold; }
        .btn-edit-grid:hover { background: var(--cpxb-black); }

        .form-panel { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 30px; border-top: 5px solid var(--cpxb-blue); }
        .form-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        .form-group { display: flex; flex-direction: column; position: relative; }
        .form-group.span-2 { grid-column: span 2; }
        .form-group.span-4 { grid-column: span 4; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        .form-control { padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 1rem; width: 100%; transition: 0.3s; background: #fff; }
        .form-control:focus { border-color: var(--cpxb-blue); outline: none; box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        .section-title { grid-column: 1 / -1; font-size: 1.1rem; color: var(--cpxb-blue); margin-top: 15px; border-bottom: 1px solid #eee; padding-bottom: 5px; font-weight: bold; }

        .autocomplete-container { position: relative; width: 100%; }
        .autocomplete-list {
            position: absolute; top: 100%; left: 0; width: 100%; background: #fff;
            border: 2px solid var(--cpxb-blue); border-top: none; border-radius: 0 0 8px 8px;
            max-height: 250px; overflow-y: auto; z-index: 10000; display: none; box-shadow: 0 10px 25px rgba(0,0,0,0.2);
        }
        .autocomplete-item { padding: 12px 15px; cursor: pointer; border-bottom: 1px solid #eceff1; font-size: 1rem; color: #37474f; display: flex; align-items: center; transition: 0.1s; }
        .autocomplete-item:last-child { border-bottom: none; }
        .autocomplete-item.active, .autocomplete-item:hover { background: #e3f2fd; color: #1565c0; }
        
        .item-code { font-weight: 900; color: var(--cpxb-blue); margin-right: 15px; min-width: 120px; }
        .item-desc { flex: 1; font-weight: bold; }
        .item-price { font-weight: 900; color: #37474f; }

        .grid-detail { 
            display: grid; 
            grid-template-columns: 3fr 1fr 1fr 1fr auto; 
            gap: 15px; 
            align-items: end; 
            background: #fff; 
            padding: 20px; 
            border-radius: 8px; 
            margin-bottom: 20px; 
            border: 1px solid var(--border-color); 
            box-shadow: 0 2px 5px rgba(0,0,0,0.02);
            position: relative;
        }
        
        .busca-wrapper { display: flex; gap: 10px; width: 100%; }
        .btn-camera-small { background: #37474f; color: #fff; border: none; border-radius: 4px; width: 42px; height: 42px; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: 0.2s; font-size: 1.2rem; }
        .btn-camera-small:hover { background: var(--cpxb-blue); }

        #camera-modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 10000; justify-content: center; align-items: center; flex-direction: column; }
        #reader { width: 100%; max-width: 500px; background: #000; border: 2px solid var(--cpxb-pink, #d81b60); border-radius: 8px; overflow: hidden; }
        .btn-close-camera { background: #ff5252; color: #fff; border: none; padding: 15px 30px; border-radius: 30px; font-weight: 900; margin-top: 20px; cursor: pointer; font-size: 1.1rem; text-transform: uppercase; }

        #modal-alerta { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.85); z-index: 10010; align-items: center; justify-content: center; backdrop-filter: blur(5px); }
        .alerta-box { background: #fff; width: 400px; border-radius: 12px; padding: 30px; box-shadow: 0 15px 40px rgba(0,0,0,0.3); display: flex; flex-direction: column; align-items: center; text-align: center; gap: 15px; }
        .alerta-icon { font-size: 3.5rem; line-height: 1; margin-bottom: 10px; }
        .alerta-title { font-size: 1.5rem; font-weight: 900; color: #263238; margin: 0; text-transform: uppercase; }
        .alerta-msg { font-size: 1rem; color: #546e7a; margin-bottom: 10px; }
        .btn-alerta-ok { color: #fff; border: none; padding: 12px 30px; font-weight: 900; font-size: 1.1rem; border-radius: 6px; cursor: pointer; text-transform: uppercase; transition: 0.2s; width: 100%; }
        .btn-alerta-ok:hover { filter: brightness(1.1); }

        .table-responsive { width: 100%; overflow-x: auto; background: #fff; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); margin-bottom: 20px; }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color); text-align: left; }
        .data-table th { background: var(--cpxb-black); color: var(--cpxb-white); font-size: 0.9rem; text-transform: uppercase; }

        .totais-panel { 
            background: #e3f2fd; 
            padding: 25px; 
            border-radius: 8px; 
            border: 1px solid #bbdefb; 
            display: grid; 
            grid-template-columns: repeat(4, 1fr); 
            gap: 20px; 
            align-items: center; 
        }
        
        .total-box { display: flex; flex-direction: column; }
        .total-box label { color: #1565c0; font-weight: bold; font-size: 0.85rem; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 5px; }
        .total-box span { font-size: 1.6rem; font-weight: bold; color: var(--cpxb-black); }
        .total-box.highlight span { color: #2e7d32; font-size: 2.2rem; }
        
        .btn-add { background: var(--cpxb-pink); color: #fff; padding: 12px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; height: 43px; display: flex; align-items: center; justify-content: center; transition: 0.3s; width: 100%; white-space: nowrap;}
        .btn-add:hover { background: var(--cpxb-black); }
        
        .btn-remove { background: #ffebee; color: #c62828; border: none; padding: 8px 12px; border-radius: 4px; cursor: pointer; font-weight: bold; transition: 0.3s; }
        .btn-remove:hover { background: #c62828; color: #fff; }

        .btn-gravar-final { background: var(--cpxb-blue); color: #fff; padding: 18px 40px; border: none; border-radius: 6px; font-size: 1.2rem; font-weight: 900; text-transform: uppercase; cursor: pointer; transition: 0.3s; box-shadow: 0 4px 15px rgba(21, 101, 192, 0.3); display: inline-flex; align-items: center; gap: 10px; }
        .btn-gravar-final:hover { background: var(--cpxb-black); transform: translateY(-2px); }
        .btn-gravar-final:disabled { background: #ccc; color: #666; cursor: not-allowed; box-shadow: none; transform: none; }

        @media (max-width: 992px) {
            .grid-detail { grid-template-columns: 2fr 1fr 1fr; }
            .grid-detail .form-group:last-child { grid-column: span 3; }
        }

        @media (max-width: 768px) {
            .form-grid { grid-template-columns: 1fr; }
            .form-group.span-2, .form-group.span-4 { grid-column: 1 / -1; }
            .grid-detail { grid-template-columns: 1fr; }
            .grid-detail .form-group:last-child { grid-column: span 1; }
            .totais-panel { grid-template-columns: 1fr 1fr; }
            .total-box.highlight { grid-column: span 2; text-align: center; border-top: 2px dashed #bbdefb; padding-top: 15px; margin-top: 5px; }
            .btn-gravar-final { width: 100%; justify-content: center; }
        }
    </style>
</head>
<body>

    <div id="modal-alerta">
        <div class="alerta-box" id="alerta-box">
            <div id="alerta-icon" class="alerta-icon">ℹ️</div>
            <h3 id="alerta-title" class="alerta-title">Atenção</h3>
            <p id="alerta-msg" class="alerta-msg">Mensagem aqui</p>
            <button class="btn-alerta-ok" id="btn-alerta-ok" onclick="fecharModalAlerta()">OK [ENTER]</button>
        </div>
    </div>

    <header class="top-bar">
        <div class="top-bar-custom">
            <div style="display: flex; align-items: center; gap: 15px;">
                <button id="menu-toggle" class="menu-toggle">☰</button>
                <div class="brand-container">
                    <img src="<?php echo BASE_URL; ?>/assets/logo.png" alt="CPXB" class="header-logo-dash">
                    <div class="brand-text">CPXB <span>ERP</span></div>
                </div>
            </div>
            <div class="user-info">
                <span><?php echo htmlspecialchars($sessao_user_nome); ?> | <?php echo htmlspecialchars($sessao_empresa_nome); ?></span>
            </div>
        </div>
    </header>

    <div class="main-container">
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">

            <?php if ($rota === 'list'): ?>
                <div class="page-header">
                    <div>
                        <h2>Gestão de Pedidos (Atacado)</h2>
                        <p style="color: var(--text-muted); margin-top: 5px;">Acompanhamento e edição de vendas B2B.</p>
                    </div>
                    <a href="pedidos.php?rota=form" class="btn-action">+ NOVO PEDIDO</a>
                </div>

                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th width="10%">Nº Pedido</th>
                                <th width="15%">Emissão</th>
                                <th>Cliente</th>
                                <th width="15%">Status</th>
                                <th width="15%" style="text-align: right;">Total (R$)</th>
                                <th width="10%" style="text-align: center;">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if(count($lista_pedidos) > 0): ?>
                                <?php foreach($lista_pedidos as $p): ?>
                                    <tr>
                                        <td><strong>#<?php echo $p['numero_pedido']; ?></strong></td>
                                        <td><?php echo date('d/m/Y H:i', strtotime($p['data_emissao'])); ?></td>
                                        <td><?php echo htmlspecialchars($p['nome_razao_social'] ?: 'Cliente Excluído'); ?></td>
                                        <td>
                                            <span class="badge badge-<?php echo strtolower($p['status']); ?>">
                                                <?php echo htmlspecialchars($p['status']); ?>
                                            </span>
                                        </td>
                                        <td style="text-align: right; font-weight: bold; color: var(--success-color);">
                                            R$ <?php echo number_format($p['valor_total'], 2, ',', '.'); ?>
                                        </td>
                                        <td style="text-align: center;">
                                            <?php if ($is_admin): ?>
                                                <a href="pedidos.php?rota=form&id=<?php echo $p['id']; ?>" class="btn-edit-grid">VER/EDITAR</a>
                                            <?php else: ?>
                                                <span title="Acesso negado">🔒</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="6" style="text-align: center; padding: 30px; color: #999;">Nenhum pedido registrado no sistema.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <?php else: ?>
                <div id="camera-modal">
                    <div id="reader"></div>
                    <button class="btn-close-camera" onclick="pararCamera()">Cancelar / Fechar Câmera</button>
                </div>

                <div class="page-header">
                    <div>
                        <h2><?php echo isset($_GET['id']) ? 'Edição de Pedido' : 'Lançamento de Pedido'; ?></h2>
                        <p style="color: var(--text-muted); margin-top: 5px;">Módulo logístico preparado para conversão em NFe, CTe e MDFe.</p>
                    </div>
                    <a href="pedidos.php?rota=list" class="btn-action" style="background: #546e7a;">← VOLTAR PARA LISTA</a>
                </div>

                <input type="hidden" id="pedido_id_interno" value="<?php echo isset($_GET['id']) ? (int)$_GET['id'] : ''; ?>">

                <div class="form-panel" id="headerPedido" style="display: block;">
                    <div class="form-grid">
                        <div class="section-title" style="margin-top: 0;">1. Dados do Cliente e Status</div>
                        
                        <div class="form-group span-2 autocomplete-container">
                            <label>Cliente (Destinatário) *</label>
                            <input type="text" id="cliente_busca" class="form-control" placeholder="Clique para ver ou digite Nome / CPF..." autocomplete="off">
                            <input type="hidden" id="cliente_id">
                            <div id="cliente_resultados" class="autocomplete-list"></div>
                        </div>

                        <div class="form-group">
                            <label>Status Operacional *</label>
                            <select id="status" class="form-control" required>
                                <option value="orcamento">Orçamento (Reserva)</option>
                                <option value="aprovado">Aprovado (Baixa Estoque)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Tipo de Frete (NFe) *</label>
                            <select id="tipo_frete" class="form-control">
                                <option value="0">0 - Remetente (CIF)</option>
                                <option value="1">1 - Destinatário (FOB)</option>
                            </select>
                        </div>

                        <div class="section-title">2. Logística (Base para CTe/MDFe)</div>
                        
                        <div class="form-group span-2">
                            <label>Veículo de Transporte (Placa)</label>
                            <select id="veiculo_id" class="form-control">
                                <option value="">Sem veículo alocado (Retirada ou Terceiro)</option>
                                <?php while($v = $veiculos->fetch()) { echo "<option value='{$v['id']}'>{$v['placa']} ({$v['tipo_veiculo']})</option>"; } ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Qtd. Volumes</label>
                            <input type="number" id="volumes" class="form-control" value="0">
                        </div>
                        <div class="form-group">
                            <label>Peso Bruto (KG)</label>
                            <input type="number" step="0.001" id="peso_bruto" class="form-control" value="0.000">
                        </div>
                        <div class="form-group">
                            <label>Peso Líquido (KG)</label>
                            <input type="number" step="0.001" id="peso_liquido" class="form-control" value="0.000">
                        </div>
                        <div class="form-group">
                            <label>Valor do Frete (R$)</label>
                            <input type="number" step="0.01" id="valor_frete" class="form-control" value="0.00" oninput="calcularTotais()">
                        </div>
                        <div class="form-group">
                            <label>Desconto Global (R$)</label>
                            <input type="number" step="0.01" id="valor_desconto" class="form-control" value="0.00" oninput="calcularTotais()">
                        </div>
                        <div class="form-group span-4">
                            <label>Observações / Informações Complementares (Sefaz)</label>
                            <input type="text" id="observacoes" class="form-control uppercase" maxlength="255" oninput="window.forcarMaiuscula && window.forcarMaiuscula(this)">
                        </div>
                    </div>
                </div>

                <div class="section-title" style="margin-top: 30px; margin-bottom: 15px;">3. Inserção de Itens no Pedido</div>
                
                <div class="grid-detail">
                    <div class="form-group autocomplete-container">
                        <label>Código de Barras ou Descrição</label>
                        <div class="busca-wrapper">
                            <input type="text" id="prod_busca" class="form-control" placeholder="Digite para buscar..." autocomplete="off">
                            <button class="btn-camera-small" onclick="iniciarCamera()" title="Ler Código de Barras">📷</button>
                        </div>
                        <input type="hidden" id="prod_id_selecionado">
                        <div id="prod_resultados" class="autocomplete-list"></div>
                    </div>

                    <div class="form-group">
                        <label>Estoque Atual</label>
                        <input type="text" id="prod_estoque" class="form-control" disabled style="background:#f5f5f5; font-weight: bold; text-align: center;">
                    </div>
                    <div class="form-group">
                        <label>Quantidade</label>
                        <input type="number" step="0.001" id="prod_qtd" class="form-control" value="1">
                    </div>
                    <div class="form-group">
                        <label>Valor Unt (R$)</label>
                        <input type="number" step="0.01" id="prod_preco" class="form-control">
                    </div>
                    <div class="form-group">
                        <button class="btn-add" id="btn_incluir_item" onclick="adicionarItem()">+ INCLUIR ITEM</button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="data-table" id="tabelaItens">
                        <thead>
                            <tr>
                                <th>Código</th>
                                <th>Descrição do Produto</th>
                                <th style="text-align:center;">UN</th>
                                <th style="text-align:right;">Quantidade</th>
                                <th style="text-align:right;">Vl. Unitário</th>
                                <th style="text-align:right;">Subtotal</th>
                                <th style="width:60px; text-align:center;" class="col-acao-item">Ação</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr><td colspan="7" style="text-align: center; color: #999; padding: 20px;">Nenhum item no pedido.</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="totais-panel">
                    <div class="total-box">
                        <label>Total Produtos</label>
                        <span id="lbl_produtos">R$ 0,00</span>
                    </div>
                    <div class="total-box">
                        <label>Frete (+)</label>
                        <span id="lbl_frete">R$ 0,00</span>
                    </div>
                    <div class="total-box">
                        <label>Descontos (-)</label>
                        <span id="lbl_desconto" style="color: #c62828;">R$ 0,00</span>
                    </div>
                    <div class="total-box highlight">
                        <label>TOTAL DO PEDIDO</label>
                        <span id="lbl_total">R$ 0,00</span>
                    </div>
                </div>

                <div style="margin-top: 30px; text-align: right;">
                    <button class="btn-gravar-final" id="btnSalvarPedido" onclick="salvarPedido()">✔ Gravar Pedido</button>
                </div>
            <?php endif; ?>

        </main>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    
    <?php if ($rota === 'form'): ?>
    <script>
        const MODO_INVENTARIO = <?php echo $modo_inventario; ?>;
        
        const clientesDB = <?php echo $clientes_json; ?>;
        const produtosDB = <?php echo $produtos_json; ?>;
        let carrinho = [];
        let html5QrCode = null;
        
        // ==========================================
        // SISTEMA DE ALERTAS CUSTOMIZADOS
        // ==========================================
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

        function fecharModalAlerta() {
            document.getElementById('modal-alerta').style.display = 'none';
        }

        document.addEventListener('keydown', function(e) {
            if (document.getElementById('modal-alerta').style.display === 'flex') {
                if (e.key === 'Enter' || e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    fecharModalAlerta();
                }
            }
        });

        // ==========================================
        // AUTO-PREENCHIMENTO MODO EDIÇÃO E TRAVA
        // ==========================================
        const pedidoEdit = <?php echo $pedido_edit_json; ?>;
        const itensEdit = <?php echo $itens_edit_json; ?>;

        if (pedidoEdit) {
            document.getElementById('cliente_id').value = pedidoEdit.cliente_id;
            const cFound = clientesDB.find(x => x.id == pedidoEdit.cliente_id);
            if (cFound) {
                document.getElementById('cliente_busca').value = `${cFound.cpf_cnpj || 'S/D'} - ${cFound.nome_razao_social}`;
            }

            const selectStatus = document.getElementById('status');
            
            if (pedidoEdit.status === 'faturado' && !selectStatus.querySelector('option[value="faturado"]')) {
                selectStatus.add(new Option('Faturado (NF-e Emitida)', 'faturado'));
            }
            if (pedidoEdit.status === 'cancelado' && !selectStatus.querySelector('option[value="cancelado"]')) {
                selectStatus.add(new Option('Cancelado (Estornado)', 'cancelado'));
            }
            
            selectStatus.value = pedidoEdit.status;

            document.getElementById('tipo_frete').value = pedidoEdit.tipo_frete;
            document.getElementById('veiculo_id').value = pedidoEdit.veiculo_id || '';
            document.getElementById('volumes').value = pedidoEdit.volumes;
            document.getElementById('peso_bruto').value = pedidoEdit.peso_bruto;
            document.getElementById('peso_liquido').value = pedidoEdit.peso_liquido;
            document.getElementById('valor_frete').value = pedidoEdit.valor_frete;
            document.getElementById('valor_desconto').value = pedidoEdit.valor_desconto;
            document.getElementById('observacoes').value = pedidoEdit.observacoes;

            if (itensEdit.length > 0) {
                carrinho = itensEdit.map(i => ({
                    id: i.produto_id,
                    codigo: i.codigo_barras,
                    descricao: i.descricao,
                    unidade: i.unidade_medida,
                    quantidade: parseFloat(i.quantidade),
                    preco: parseFloat(i.valor_unitario)
                }));
                renderizarGrid();
            }
            
            // BLOQUEIO VISUAL FRONTEND
            if (pedidoEdit.status === 'faturado' || pedidoEdit.status === 'cancelado') {
                const btnSalvar = document.getElementById('btnSalvarPedido');
                btnSalvar.disabled = true;
                btnSalvar.innerText = `PEDIDO ${pedidoEdit.status.toUpperCase()} (BLOQUEADO)`;
                
                document.getElementById('btn_incluir_item').style.display = 'none';
                document.getElementById('prod_busca').disabled = true;
                document.getElementById('prod_qtd').disabled = true;
                document.getElementById('prod_preco').disabled = true;
                
                document.querySelectorAll('.col-acao-item').forEach(el => el.style.display = 'none');
                document.querySelectorAll('.form-control').forEach(el => el.disabled = true);
            }
        }

        // ==========================================
        // AUTOCOMPLETE CLIENTE
        // ==========================================
        const inputCliente = document.getElementById('cliente_busca');
        const listCliente = document.getElementById('cliente_resultados');
        let indexClienteSel = -1;

        function renderClienteList(filtrados) {
            listCliente.innerHTML = '';
            if (filtrados.length === 0) {
                listCliente.style.display = 'none';
                return;
            }
            filtrados.forEach((c, idx) => {
                const div = document.createElement('div');
                div.className = 'autocomplete-item';
                div.innerHTML = `<span class="item-code" style="min-width:140px">${c.cpf_cnpj || 'S/D'}</span> <span class="item-desc">${c.nome_razao_social}</span>`;
                div.onclick = () => selecionarCliente(c);
                listCliente.appendChild(div);
            });
            listCliente.style.display = 'block';
        }

        function selecionarCliente(c) {
            document.getElementById('cliente_id').value = c.id;
            inputCliente.value = `${c.cpf_cnpj || 'S/D'} - ${c.nome_razao_social}`;
            listCliente.style.display = 'none';
        }

        inputCliente.addEventListener('focus', function() {
            if(!document.getElementById('cliente_id').value && !this.disabled) {
                renderClienteList(clientesDB.slice(0, 50));
            }
        });

        inputCliente.addEventListener('input', function() {
            if(this.disabled) return;
            document.getElementById('cliente_id').value = ''; 
            const t = this.value.toLowerCase().trim();
            indexClienteSel = -1;
            
            if (t.length === 0) {
                renderClienteList(clientesDB.slice(0, 50));
                return;
            }

            const f = clientesDB.filter(c => 
                c.nome_razao_social.toLowerCase().includes(t) || 
                (c.cpf_cnpj && c.cpf_cnpj.includes(t))
            ).slice(0, 20);
            renderClienteList(f);
        });

        inputCliente.addEventListener('keydown', function(e) {
            const items = listCliente.getElementsByClassName('autocomplete-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if(listCliente.style.display === 'block') {
                    indexClienteSel++;
                    if (indexClienteSel >= items.length) indexClienteSel = 0;
                    destacarItem(items, indexClienteSel);
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if(listCliente.style.display === 'block') {
                    indexClienteSel--;
                    if (indexClienteSel < 0) indexClienteSel = items.length - 1;
                    destacarItem(items, indexClienteSel);
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if(listCliente.style.display === 'block' && indexClienteSel > -1) {
                    items[indexClienteSel].click();
                }
            } else if (e.key === 'Escape') {
                listCliente.style.display = 'none';
            }
        });

        // ==========================================
        // AUTOCOMPLETE PRODUTO (PDV Style)
        // ==========================================
        const inputProd = document.getElementById('prod_busca');
        const listProd = document.getElementById('prod_resultados');
        let indexProdSel = -1;

        inputProd.addEventListener('input', function() {
            if(this.disabled) return;
            const termo = this.value.toLowerCase().trim();
            listProd.innerHTML = '';
            indexProdSel = -1;

            if (termo.length < 2) {
                listProd.style.display = 'none';
                return;
            }

            const filtrados = produtosDB.filter(p => 
                p.descricao.toLowerCase().includes(termo) || 
                (p.codigo_barras && p.codigo_barras.includes(termo))
            ).slice(0, 15);

            if (filtrados.length > 0) {
                if (filtrados.length === 1 && filtrados[0].codigo_barras === this.value.trim()) {
                    selecionarProduto(filtrados[0]);
                    return;
                }

                filtrados.forEach((p, index) => {
                    const div = document.createElement('div');
                    div.className = 'autocomplete-item';
                    const cod = p.codigo_barras || 'S/C';
                    const pr = parseFloat(p.preco_venda).toLocaleString('pt-BR', {minimumFractionDigits:2});
                    div.innerHTML = `<span class="item-code">${cod}</span> <span class="item-desc">${p.descricao.toUpperCase()}</span> <span class="item-price">R$ ${pr}</span>`;
                    div.onclick = () => selecionarProduto(p);
                    listProd.appendChild(div);
                });
                listProd.style.display = 'block';
            } else {
                listProd.style.display = 'none';
            }
        });

        inputProd.addEventListener('keydown', function(e) {
            const items = listProd.getElementsByClassName('autocomplete-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if(listProd.style.display === 'block') {
                    indexProdSel++;
                    if (indexProdSel >= items.length) indexProdSel = 0;
                    destacarItem(items, indexProdSel);
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if(listProd.style.display === 'block') {
                    indexProdSel--;
                    if (indexProdSel < 0) indexProdSel = items.length - 1;
                    destacarItem(items, indexProdSel);
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (listProd.style.display === 'block' && indexProdSel > -1) {
                    items[indexProdSel].click();
                } else if (listProd.style.display === 'block' && items.length === 1) {
                    items[0].click();
                } else if (this.value.trim() !== '') {
                    const exato = produtosDB.find(p => p.codigo_barras === this.value.trim());
                    if (exato) selecionarProduto(exato);
                    else mostrarModalAlerta('Atenção', 'Produto não localizado.', 'warning');
                }
            } else if (e.key === 'Escape') {
                listProd.style.display = 'none';
            }
        });

        function destacarItem(items, index) {
            Array.from(items).forEach(item => item.classList.remove('active'));
            if (items[index]) {
                items[index].classList.add('active');
                items[index].scrollIntoView({ block: 'nearest' });
            }
        }

        function selecionarProduto(p) {
            document.getElementById('prod_id_selecionado').value = p.id;
            document.getElementById('prod_busca').value = p.descricao;
            document.getElementById('prod_preco').value = parseFloat(p.preco_venda).toFixed(2);
            document.getElementById('prod_estoque').value = parseFloat(p.estoque_atual).toFixed(3) + ' ' + p.unidade_medida;
            listProd.style.display = 'none';
            
            document.getElementById('prod_qtd').focus();
            document.getElementById('prod_qtd').select();
        }

        document.addEventListener('click', function(e) {
            if (e.target !== inputCliente && !listCliente.contains(e.target)) listCliente.style.display = 'none';
            if (e.target !== inputProd && !listProd.contains(e.target)) listProd.style.display = 'none';
        });

        document.getElementById('prod_qtd').addEventListener('keypress', function(e) { if(e.key === 'Enter') adicionarItem(); });
        document.getElementById('prod_preco').addEventListener('keypress', function(e) { if(e.key === 'Enter') adicionarItem(); });

        // ==========================================
        // CÂMERA MOBILE (HTML5 QRCODE)
        // ==========================================
        function iniciarCamera() {
            if (document.getElementById('prod_busca').disabled) return;
            document.getElementById('camera-modal').style.display = 'flex';
            html5QrCode = new Html5Qrcode("reader");
            html5QrCode.start(
                { facingMode: "environment" }, 
                { fps: 10, qrbox: 250 },
                (codigoLido) => {
                    pararCamera();
                    inputProd.value = codigoLido;
                    inputProd.dispatchEvent(new Event('input'));
                },
                (erro) => {}
            ).catch(err => {
                mostrarModalAlerta("Erro de Câmera", "Permissão negada ou hardware não detectado.", "error");
                pararCamera();
            });
        }

        function pararCamera() {
            if (html5QrCode) {
                html5QrCode.stop().then(() => html5QrCode.clear()).catch(err => {});
            }
            document.getElementById('camera-modal').style.display = 'none';
            inputProd.focus();
        }

        // ==========================================
        // LÓGICA DO CARRINHO E TOTAIS (COM TRAVA DE ESTOQUE E STATUS)
        // ==========================================
        function adicionarItem() {
            if (document.getElementById('btnSalvarPedido').disabled) return;

            const id = document.getElementById('prod_id_selecionado').value;
            const qtd = parseFloat(document.getElementById('prod_qtd').value);
            const preco = parseFloat(document.getElementById('prod_preco').value);
            const statusSelecionado = document.getElementById('status').value;

            if (!id || isNaN(qtd) || qtd <= 0 || isNaN(preco)) {
                mostrarModalAlerta('Atenção', 'Busque e selecione um produto válido, informe a quantidade e o preço.', 'warning');
                return;
            }

            const p = produtosDB.find(x => x.id == id);
            const index = carrinho.findIndex(item => item.id == id);
            
            // TRAVA DE ESTOQUE FRONTEND: Só bloqueia se for "aprovado" E a empresa não permitir saldo negativo
            if (statusSelecionado === 'aprovado' && MODO_INVENTARIO === 0) {
                const qtdJaNoCarrinho = index > -1 ? carrinho[index].quantidade : 0;
                const qtdTotalDesejada = qtdJaNoCarrinho + qtd;
                const estoqueDisponivel = parseFloat(p.estoque_atual);

                if (qtdTotalDesejada > estoqueDisponivel) {
                    mostrarModalAlerta(
                        'Estoque Insuficiente', 
                        `O produto "${p.descricao}" possui apenas ${estoqueDisponivel} ${p.unidade_medida} no estoque.\n\nPara prosseguir, mude o status para "Orçamento" ou atualize o estoque.`, 
                        'error'
                    );
                    document.getElementById('prod_qtd').focus();
                    document.getElementById('prod_qtd').select();
                    return;
                }
            }
            
            if (index > -1) {
                carrinho[index].quantidade += qtd;
                carrinho[index].preco = preco; 
            } else {
                carrinho.push({
                    id: p.id,
                    codigo: p.codigo_barras,
                    descricao: p.descricao,
                    unidade: p.unidade_medida,
                    quantidade: qtd,
                    preco: preco
                });
            }

            document.getElementById('prod_id_selecionado').value = '';
            document.getElementById('prod_busca').value = '';
            document.getElementById('prod_preco').value = '';
            document.getElementById('prod_estoque').value = '';
            document.getElementById('prod_qtd').value = '1';
            
            renderizarGrid();
            inputProd.focus();
        }

        // Se o usuário mudar de "Orçamento" para "Aprovado" depois de já ter itens no carrinho, faz uma revalidação
        document.getElementById('status').addEventListener('change', function() {
            if (this.value === 'aprovado' && MODO_INVENTARIO === 0) {
                for (let i = 0; i < carrinho.length; i++) {
                    const prodNoDB = produtosDB.find(x => x.id == carrinho[i].id);
                    if (prodNoDB && carrinho[i].quantidade > parseFloat(prodNoDB.estoque_atual)) {
                        mostrarModalAlerta(
                            'Atenção!', 
                            `O produto "${carrinho[i].descricao}" no carrinho excede o estoque disponível (${prodNoDB.estoque_atual}).\nO pedido voltará para o status "Orçamento".`, 
                            'error'
                        );
                        this.value = 'orcamento';
                        return;
                    }
                }
            }
        });

        function removerItem(index) {
            carrinho.splice(index, 1);
            renderizarGrid();
        }

        function renderizarGrid() {
            const isBlocked = document.getElementById('btnSalvarPedido').disabled;
            const tbody = document.querySelector('#tabelaItens tbody');
            tbody.innerHTML = '';
            
            if (carrinho.length === 0) {
                const colSpan = isBlocked ? "6" : "7";
                tbody.innerHTML = `<tr><td colspan="${colSpan}" style="text-align: center; color: #999; padding: 20px;">Nenhum item no pedido.</td></tr>`;
                calcularTotais();
                return;
            }

            carrinho.forEach((item, index) => {
                const sub = item.quantidade * item.preco;
                const tr = document.createElement('tr');
                
                let btnAcaoHTML = isBlocked ? '' : `<td style="text-align:center;" class="col-acao-item"><button class="btn-remove" onclick="removerItem(${index})" title="Remover Item">X</button></td>`;
                
                tr.innerHTML = `
                    <td style="font-family: monospace; font-size: 0.9rem;">${item.codigo || '-'}</td>
                    <td><strong>${item.descricao}</strong></td>
                    <td style="text-align:center;">${item.unidade}</td>
                    <td style="text-align:right; font-weight:bold;">${item.quantidade.toFixed(3)}</td>
                    <td style="text-align:right;">R$ ${item.preco.toFixed(2).replace('.', ',')}</td>
                    <td style="text-align:right; color:#2e7d32; font-weight:bold;">R$ ${sub.toFixed(2).replace('.', ',')}</td>
                    ${btnAcaoHTML}
                `;
                tbody.appendChild(tr);
            });
            calcularTotais();
        }

        function calcularTotais() {
            let totalProdutos = 0;
            carrinho.forEach(item => totalProdutos += (item.quantidade * item.preco));

            const frete = parseFloat(document.getElementById('valor_frete').value) || 0;
            const desc = parseFloat(document.getElementById('valor_desconto').value) || 0;
            
            const totalGeral = (totalProdutos + frete) - desc;

            document.getElementById('lbl_produtos').innerText = `R$ ${totalProdutos.toFixed(2).replace('.', ',')}`;
            document.getElementById('lbl_frete').innerText = `R$ ${frete.toFixed(2).replace('.', ',')}`;
            document.getElementById('lbl_desconto').innerText = `R$ ${desc.toFixed(2).replace('.', ',')}`;
            document.getElementById('lbl_total').innerText = `R$ ${totalGeral.toFixed(2).replace('.', ',')}`;
        }

        // ==========================================
        // SALVAR PEDIDO
        // ==========================================
        function salvarPedido() {
            if (document.getElementById('btnSalvarPedido').disabled) return;

            const cliente_id = document.getElementById('cliente_id').value;
            const statusSelecionado = document.getElementById('status').value;

            if (!cliente_id) { 
                mostrarModalAlerta('Faltam Dados', 'Selecione um cliente válido da lista para o pedido.', 'warning'); 
                inputCliente.focus(); 
                return; 
            }
            if (carrinho.length === 0) { 
                mostrarModalAlerta('Atenção', 'O pedido precisa ter pelo menos um item.', 'warning'); 
                inputProd.focus(); 
                return; 
            }

            // Validação final de segurança no clique do botão "Salvar"
            if (statusSelecionado === 'aprovado' && MODO_INVENTARIO === 0) {
                for (let i = 0; i < carrinho.length; i++) {
                    const prodNoDB = produtosDB.find(x => x.id == carrinho[i].id);
                    if (prodNoDB && carrinho[i].quantidade > parseFloat(prodNoDB.estoque_atual)) {
                        mostrarModalAlerta(
                            'Estoque Insuficiente', 
                            `O produto "${carrinho[i].descricao}" excede o estoque disponível (${prodNoDB.estoque_atual}).\nMude para Orçamento.`, 
                            'error'
                        );
                        return;
                    }
                }
            }

            const btn = document.getElementById('btnSalvarPedido');
            btn.disabled = true;
            btn.innerHTML = 'Processando...';

            const payload = {
                acao: 'salvar_pedido',
                pedido_id: document.getElementById('pedido_id_interno').value,
                cliente_id: cliente_id,
                veiculo_id: document.getElementById('veiculo_id').value,
                status: statusSelecionado,
                tipo_frete: document.getElementById('tipo_frete').value,
                valor_frete: document.getElementById('valor_frete').value || 0,
                valor_desconto: document.getElementById('valor_desconto').value || 0,
                peso_bruto: document.getElementById('peso_bruto').value || 0,
                peso_liquido: document.getElementById('peso_liquido').value || 0,
                volumes: document.getElementById('volumes').value || 0,
                observacoes: document.getElementById('observacoes').value,
                itens: carrinho
            };

            fetch('pedidos.php?rota=form', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    alert(`Pedido Nº ${data.numero_pedido} processado com sucesso!`);
                    window.location.href = 'pedidos.php?rota=list'; 
                } else {
                    mostrarModalAlerta('Erro', data.message || 'Erro desconhecido ao salvar.', 'error');
                    btn.disabled = false;
                    btn.innerHTML = '✔ Gravar Pedido';
                }
            })
            .catch(err => {
                mostrarModalAlerta('Erro de Rede', 'Falha de comunicação com o servidor ERP.', 'error');
                btn.disabled = false;
                btn.innerHTML = '✔ Gravar Pedido';
            });
        }
    </script>
    <?php endif; ?>
</body>
</html>