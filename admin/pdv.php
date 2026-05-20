<?php
// Arquivo: /admin/pdv.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing)
// ==============================================================================
try { $conn->exec("ALTER TABLE notas_venda ADD COLUMN cpf_cnpj_nota VARCHAR(20) NULL DEFAULT NULL"); } catch (Throwable $e) {}
try { $conn->exec("ALTER TABLE notas_venda ADD COLUMN forma_pagamento VARCHAR(50) DEFAULT 'dinheiro'"); } catch (Throwable $e) {}
try { $conn->exec("ALTER TABLE financeiro_contas ADD COLUMN forma_pagamento VARCHAR(50) DEFAULT 'dinheiro'"); } catch (Throwable $e) {}
try { $conn->exec("ALTER TABLE financeiro_contas ADD COLUMN origem VARCHAR(50) NULL DEFAULT NULL"); } catch (Throwable $e) {}
try { $conn->exec("ALTER TABLE financeiro_contas ADD COLUMN vinculo_id INT NULL DEFAULT NULL"); } catch (Throwable $e) {}
try { $conn->exec("ALTER TABLE empresas ADD COLUMN modo_inventario TINYINT(1) DEFAULT 0"); } catch (Throwable $e) {}

// TRAVA DE SEGURANÇA: EXIGE TURNO ABERTO
$stmt_caixa = $conn->prepare("SELECT id FROM caixas_turnos WHERE empresa_id = ? AND status = 'aberto' LIMIT 1");
$stmt_caixa->execute([$sessao_empresa_id]);
$turno_id = $stmt_caixa->fetchColumn();

if (!$turno_id) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json');
        exit(json_encode(['status' => 'error', 'message' => 'CAIXA FECHADO: Abra o turno antes de vender.']));
    }
    header("Location: caixa.php?erro=caixa_fechado");
    exit();
}

// ==============================================================
// Consulta Modo Inventário da Empresa
// ==============================================================
$stmt_modo = $conn->prepare("SELECT modo_inventario FROM empresas WHERE id = ?");
$stmt_modo->execute([$sessao_empresa_id]);
$modo_inventario = (int)$stmt_modo->fetchColumn();

// API INTERNA
if ($_SERVER['REQUEST_METHOD'] === 'POST' && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    $data = json_decode(file_get_contents('php://input'), true);
    $acao = $data['acao'] ?? '';

    if ($acao === 'buscar_produto') {
        $termo = trim($data['termo']);
        $stmt = $conn->prepare("
            SELECT id, codigo_barras, descricao, preco_venda, estoque_atual, unidade_medida 
            FROM produtos 
            WHERE empresa_id = ? 
              AND (codigo_barras LIKE ? OR descricao LIKE ?) 
              AND (status = 'ativo' OR status IS NULL) 
            ORDER BY descricao ASC 
            LIMIT 15
        ");
        $stmt->execute([$sessao_empresa_id, "%{$termo}%", "%{$termo}%"]);
        exit(json_encode(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]));
    }

    if ($acao === 'finalizar_venda') {
        $itens = $data['itens'] ?? [];
        $forma_pagamento = $data['forma_pagamento'] ?? 'dinheiro';
        
        $cpf_cnpj = !empty($data['cpf_na_nota']) ? preg_replace('/\D/', '', $data['cpf_na_nota']) : null;
        if (empty($cpf_cnpj)) {
            $cpf_cnpj = null;
        }

        if (empty($itens)) exit(json_encode(['status' => 'error', 'message' => 'Carrinho vazio.']));

        try {
            $conn->beginTransaction();

            $valor_total = 0;
            foreach ($itens as $i) { 
                $valor_total += ((float)$i['preco'] * (float)$i['quantidade']); 
            }

            $stmt_num = $conn->prepare("SELECT COALESCE(MAX(numero_nota), 0) + 1 FROM notas_venda WHERE empresa_id = ?");
            $stmt_num->execute([$sessao_empresa_id]);
            $numero_venda = $stmt_num->fetchColumn();

            // 1. Registro da Venda (Suporta NULL no CPF)
            $sql_v = "INSERT INTO notas_venda (empresa_id, usuario_id, numero_nota, status, valor_total, forma_pagamento, cpf_cnpj_nota, data_emissao) VALUES (?, ?, ?, 'finalizada_balcao', ?, ?, ?, NOW())";
            $stmt_v = $conn->prepare($sql_v);
            $stmt_v->execute([$sessao_empresa_id, $sessao_user_id, $numero_venda, $valor_total, $forma_pagamento, $cpf_cnpj]);
            $venda_id = $conn->lastInsertId();

            // =========================================================================
            // 2. ITENS E BAIXA DE ESTOQUE COM TRAVA ACID (PESSIMISTIC LOCK)
            // =========================================================================
            $stmt_item = $conn->prepare("INSERT INTO notas_venda_itens (nota_venda_id, produto_id, quantidade, valor_unitario, valor_total) VALUES (?, ?, ?, ?, ?)");
            
            $stmt_check_stock = $conn->prepare("SELECT descricao, estoque_atual FROM produtos WHERE id = ? AND empresa_id = ? FOR UPDATE");
            $stmt_estoque_baixa = $conn->prepare("UPDATE produtos SET estoque_atual = estoque_atual - ? WHERE id = ? AND empresa_id = ?");

            foreach ($itens as $item) {
                if (empty($item['id'])) throw new Exception("Produto no carrinho sem identificação.");

                $qte = (float)$item['quantidade'];
                $sub = $qte * (float)$item['preco'];
                
                $stmt_item->execute([$venda_id, $item['id'], $qte, $item['preco'], $sub]);
                
                $stmt_check_stock->execute([$item['id'], $sessao_empresa_id]);
                $prod_db = $stmt_check_stock->fetch(PDO::FETCH_ASSOC);

                if (!$prod_db) {
                    throw new Exception("Produto ID {$item['id']} não localizado na base de dados.");
                }

                // TRAVA DE ESTOQUE BACKEND SÊNIOR (Ignorada se MODO INVENTARIO = 1)
                if ($modo_inventario === 0 && (float)$prod_db['estoque_atual'] < $qte) {
                    throw new Exception("Estoque insuficiente para '{$prod_db['descricao']}'. Disponível: {$prod_db['estoque_atual']}, Solicitado: {$qte}.");
                }

                $stmt_estoque_baixa->execute([$qte, $item['id'], $sessao_empresa_id]);
            }

            // 3. GATILHO FINANCEIRO AUTOMÁTICO (BI)
            $status_fin = ($forma_pagamento === 'dinheiro' || $forma_pagamento === 'pix' || $forma_pagamento === 'debito') ? 'pago' : 'pendente';
            $data_pgto  = ($status_fin === 'pago') ? date('Y-m-d') : null;

            $sql_fin = "INSERT INTO financeiro_contas (empresa_id, tipo, descricao, valor, data_vencimento, data_pagamento, status, forma_pagamento, origem, vinculo_id) 
                        VALUES (?, 'receber', ?, ?, CURDATE(), ?, ?, ?, 'venda_pdv', ?)";
            $conn->prepare($sql_fin)->execute([
                $sessao_empresa_id, "VENDA PDV #$numero_venda", $valor_total, $data_pgto, $status_fin, $forma_pagamento, $venda_id
            ]);

            $conn->commit();
            exit(json_encode(['status' => 'success', 'venda_id' => $venda_id, 'numero' => $numero_venda]));

        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            exit(json_encode(['status' => 'error', 'message' => 'Erro DB: ' . $e->getMessage()]));
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>PDV | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <style>
        /* Base Estrutural Desktop */
        body { background: #cfd8dc; height: 100vh; display: flex; flex-direction: column; overflow: hidden; margin: 0; padding-bottom: 25px; box-sizing: border-box; }
        
        .top-bar { padding: 15px 20px; background: #fff; border-bottom: 2px solid #eceff1; display: flex; justify-content: space-between; align-items: center; }
        
        /* Grid principal da tela */
        .pdv-container { display: grid; grid-template-columns: 1fr 400px; flex: 1; overflow: hidden; align-items: stretch; }
        
        .pdv-content { padding: 20px; display: flex; flex-direction: column; overflow: hidden; height: 100%; justify-content: flex-start; }
        
        /* Controles de Busca e Câmera */
        .search-container { display: flex; flex-direction: column; gap: 10px; position: relative; }
        .search-box { width: 100%; padding: 20px; font-size: 1.8rem; border: 4px solid var(--cpxb-blue, #1565c0); border-radius: 8px; font-weight: 900; box-sizing: border-box; outline: none; transition: 0.3s; }
        .search-box:focus { border-color: var(--success-color, #2e7d32); box-shadow: 0 0 15px rgba(46, 125, 50, 0.3); }
        
        /* AUTOCOMPLETE CUSTOMIZADO */
        .autocomplete-list {
            position: absolute;
            top: 100%;
            left: 0;
            width: 100%;
            background: #fff;
            border: 4px solid var(--success-color, #2e7d32);
            border-top: none;
            border-radius: 0 0 8px 8px;
            max-height: 350px;
            overflow-y: auto;
            z-index: 10000;
            display: none;
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
        }
        .autocomplete-item {
            padding: 15px 20px;
            cursor: pointer;
            border-bottom: 1px solid #eceff1;
            font-size: 1.2rem;
            color: #37474f;
            display: flex;
            align-items: center;
            transition: 0.1s;
        }
        .autocomplete-item:last-child { border-bottom: none; }
        .autocomplete-item.active, .autocomplete-item:hover {
            background: #e8f5e9;
            color: #1b5e20;
        }
        .item-code { font-weight: 900; color: var(--success-color, #2e7d32); margin-right: 15px; min-width: 130px; }
        .item-desc { flex: 1; font-weight: bold; }
        .item-price { font-weight: 900; color: #37474f; }

        .btn-camera { background: #37474f; color: #fff; border: none; padding: 12px 20px; border-radius: 6px; font-size: 1rem; font-weight: bold; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 10px; transition: 0.2s; width: fit-content; text-transform: uppercase; }
        .btn-camera:hover { background: #455a64; box-shadow: 0 4px 8px rgba(0,0,0,0.2); }
        
        /* Modal do Leitor de Câmera */
        #camera-modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 10000; justify-content: center; align-items: center; flex-direction: column; }
        #reader { width: 100%; max-width: 500px; background: #000; border: 2px solid var(--cpxb-pink, #d81b60); border-radius: 8px; overflow: hidden; }
        .btn-close-camera { background: #ff5252; color: #fff; border: none; padding: 15px 30px; border-radius: 30px; font-weight: 900; margin-top: 20px; cursor: pointer; font-size: 1.1rem; text-transform: uppercase; }
        
        /* Modal Intersticial de Produto & Remoção */
        #modal-item-config, #modal-remover-item { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.85); z-index: 10005; align-items: center; justify-content: center; backdrop-filter: blur(5px); }
        .item-config-box { background: #fff; width: 450px; border-radius: 12px; padding: 30px; box-shadow: 0 15px 40px rgba(0,0,0,0.3); border-top: 6px solid var(--success-color, #2e7d32); display: flex; flex-direction: column; gap: 20px; }
        .item-config-title { font-size: 1.4rem; font-weight: 900; color: #263238; margin: 0; text-align: center; text-transform: uppercase; line-height: 1.2; }
        .item-config-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .item-config-group { display: flex; flex-direction: column; gap: 5px; }
        .item-config-group label { font-weight: 900; color: #546e7a; font-size: 0.85rem; text-transform: uppercase; }
        .item-config-input { width: 100%; padding: 15px; font-size: 1.8rem; font-weight: 900; text-align: center; border: 2px solid #cfd8dc; border-radius: 8px; outline: none; transition: 0.2s; box-sizing: border-box; color: var(--success-color, #2e7d32); }
        .item-config-input:focus { border-color: var(--success-color, #2e7d32); box-shadow: 0 0 10px rgba(46, 125, 50, 0.2); }
        .item-config-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 10px; }
        .btn-confirm-item { background: var(--success-color, #2e7d32); color: #fff; border: none; padding: 15px; font-weight: 900; font-size: 1.1rem; border-radius: 6px; cursor: pointer; text-transform: uppercase; transition: 0.2s; }
        .btn-confirm-item:hover { background: #1b5e20; }
        .btn-cancel-item { background: #cfd8dc; color: #455a64; border: none; padding: 15px; font-weight: 900; font-size: 1.1rem; border-radius: 6px; cursor: pointer; text-transform: uppercase; transition: 0.2s; }
        .btn-cancel-item:hover { background: #b0bec5; }

        /* MODAL DE ALERTA */
        #modal-alerta { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.85); z-index: 10010; align-items: center; justify-content: center; backdrop-filter: blur(5px); }
        .alerta-box { background: #fff; width: 400px; border-radius: 12px; padding: 30px; box-shadow: 0 15px 40px rgba(0,0,0,0.3); display: flex; flex-direction: column; align-items: center; text-align: center; gap: 15px; }
        .alerta-icon { font-size: 3.5rem; line-height: 1; margin-bottom: 10px; }
        .alerta-title { font-size: 1.5rem; font-weight: 900; color: #263238; margin: 0; text-transform: uppercase; }
        .alerta-msg { font-size: 1rem; color: #546e7a; margin-bottom: 10px; }
        .btn-alerta-ok { color: #fff; border: none; padding: 12px 30px; font-weight: 900; font-size: 1.1rem; border-radius: 6px; cursor: pointer; text-transform: uppercase; transition: 0.2s; width: 100%; }
        .btn-alerta-ok:hover { filter: brightness(1.1); }

        /* Carrinho de Compras */
        .cart-card { flex: 1; background: #fff; margin-top: 15px; border-radius: 8px; overflow-y: auto; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }
        .data-table { width: 100%; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid #eceff1; text-align: left; }
        .data-table th { background: #f0f4f8; color: #546e7a; font-weight: bold; position: sticky; top: 0; z-index: 10; }
        .btn-remove { background: #ff5252; color: #fff; border: none; padding: 5px 10px; border-radius: 4px; font-weight: bold; cursor: pointer; }
        
        /* Sidebar (Checkout) */
        .pdv-sidebar { 
            background: #263238; 
            color: #fff; 
            padding: 20px; 
            display: flex; 
            flex-direction: column; 
            overflow-y: auto;
        }
        @media (min-width: 901px) {
            .pdv-sidebar { height: 100%; align-self: stretch; border-radius: 0; box-shadow: -5px 0 15px rgba(0,0,0,0.2); }
        }
        
        .total-label { font-size: 1.2rem; color: #90a4ae; text-transform: uppercase; font-weight: bold; }
        .total-value { font-size: 3.5rem; font-weight: 900; color: #66bb6a; font-family: monospace; margin: 10px 0 10px 0; display: block; word-break: break-word; }
        
        .form-control-pdv { width: 100%; padding: 15px; background: #37474f; color: #fff; border: 1px solid #546e7a; border-radius: 6px; box-sizing: border-box; font-size: 1.1rem; margin-bottom: 20px; outline: none; }
        .form-control-pdv:focus { border-color: #66bb6a; }
        
        /* Botões de Pagamento */
        .payment-btns { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 10px; }
        .btn-pay { background: #37474f; border: 2px solid #546e7a; color: #fff; padding: 15px 5px; border-radius: 6px; cursor: pointer; font-weight: bold; font-size: 0.95rem; transition: 0.2s; display: flex; flex-direction: column; align-items: center; justify-content: center; }
        .btn-pay span { font-size: 0.75rem; color: #90a4ae; margin-top: 5px; } /* Estilo para o atalho */
        .btn-pay:hover { background: #455a64; }
        .btn-pay.active { background: var(--success-color, #2e7d32); border-color: #fff; box-shadow: 0 4px 10px rgba(46,125,50,0.4); }
        .btn-pay.active span { color: #e8f5e9; }
        
        /* Botão Finalizar */
        .btn-finalize { background: var(--cpxb-pink, #d81b60); color: #fff; padding: 15px; border: none; border-radius: 8px; font-size: 1.8rem; font-weight: 900; cursor: pointer; transition: 0.3s; width: 100%; text-transform: uppercase; box-shadow: 0 8px 20px rgba(216,27,96,0.3); margin-top: auto;}
        .btn-finalize:hover { transform: translateY(-3px); filter: brightness(1.1); box-shadow: 0 12px 25px rgba(216,27,96,0.5); }
        .btn-finalize:disabled { background: #555; cursor: not-allowed; transform: none; box-shadow: none; }
        
        /* Link Saída */
        .exit-link { color: #90a4ae; text-align: center; margin-top: 20px; text-decoration: none; display: block; font-weight: bold; font-size: 1.1rem; transition: 0.2s; }
        .exit-link:hover { color: #fff; }

        /* STATUSBAR INFERIOR COMPACTA */
        .status-bar-global { position: fixed; bottom: 0; left: 0; width: 100%; height: 25px; background: #1c252a; color: #b0bec5; display: flex; justify-content: flex-end; align-items: center; padding: 0 20px; z-index: 9998; box-shadow: 0 -2px 5px rgba(0,0,0,0.5); box-sizing: border-box; }
        .status-bar-global-content { max-width: 90%; white-space: nowrap; font-size: 12px; }
        .status-bar-global strong { color: #ffffff; margin-left: 5px; }
        .status-bar-global .status-indicator { color: #66bb6a; font-weight: bold; margin-left: 10px; }

        /* RESPONSIVO */
        @media (max-width: 900px) {
            body { height: auto; min-height: 100vh; overflow-y: auto; padding-bottom: 35px; }
            .pdv-container { display: flex; flex-direction: column; flex: none; height: auto; align-items: stretch; }
            .pdv-content { padding: 15px; }
            .cart-card { min-height: 40vh; max-height: 50vh; margin-bottom: 20px; }
            .pdv-sidebar { padding: 25px 20px; border-top: 5px solid var(--cpxb-pink, #d81b60); height: auto; border-radius: 0; box-shadow: none; }
            .item-config-box, .alerta-box { width: 90%; padding: 20px; }
        }
        @media (max-width: 480px) {
            .top-bar { flex-direction: column; gap: 10px; text-align: center; padding: 10px; }
            .pdv-content { padding: 10px; }
            .search-box { font-size: 1.2rem; padding: 15px; border-width: 2px; }
            .btn-camera { width: 100%; font-size: 0.9rem; padding: 15px; }
            .cart-card { overflow-x: auto; max-height: 40vh; }
            .data-table th, .data-table td { padding: 10px 8px; font-size: 0.85rem; white-space: nowrap; }
            .pdv-sidebar { padding: 20px 15px; }
            .total-value { font-size: 2.8rem; margin: 5px 0 20px 0; }
            .form-control-pdv { padding: 12px; font-size: 1rem; }
            .btn-pay { padding: 10px; font-size: 0.8rem; }
            .btn-finalize { padding: 18px; font-size: 1.4rem; }
            .status-bar-global { justify-content: center; padding: 0 10px; } 
            .item-config-grid { grid-template-columns: 1fr; }
            .item-config-actions { grid-template-columns: 1fr; }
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

    <div id="camera-modal">
        <div id="reader"></div>
        <button class="btn-close-camera" onclick="pararCamera()">Cancelar / Fechar Câmera</button>
    </div>

    <div id="modal-item-config">
        <div class="item-config-box">
            <h3 class="item-config-title" id="modalItemDesc">Nome do Produto</h3>
            <div class="item-config-grid">
                <div class="item-config-group">
                    <label for="modalItemQtd">Qtd / Peso</label>
                    <input type="number" id="modalItemQtd" class="item-config-input" value="1" min="0.001" step="any">
                </div>
                <div class="item-config-group">
                    <label for="modalItemPreco">Preço Un. (R$)</label>
                    <input type="number" id="modalItemPreco" class="item-config-input" step="0.01">
                </div>
            </div>
            <div class="item-config-actions">
                <button class="btn-cancel-item" onclick="fecharModalItem()">Cancelar [ESC]</button>
                <button class="btn-confirm-item" onclick="confirmarItem()">Confirmar [ENTER]</button>
            </div>
        </div>
    </div>

    <div id="modal-remover-item">
        <div class="item-config-box" style="border-top-color: var(--cpxb-pink, #d81b60); width: 380px;">
            <h3 class="item-config-title" style="color: var(--cpxb-pink, #d81b60);">Remover Item</h3>
            <div class="item-config-group">
                <label style="text-align: center; font-size: 1rem; color: #37474f;">Qual o número (#) do item?</label>
                <input type="number" id="modalRemoveIndex" class="item-config-input" style="color: var(--cpxb-pink, #d81b60);" min="1">
            </div>
            <div class="item-config-actions" style="grid-template-columns: 1fr;">
                <button class="btn-confirm-item" style="background: var(--cpxb-pink, #d81b60);" onclick="confirmarRemocao()">REMOVER [ENTER]</button>
                <button class="btn-cancel-item" onclick="fecharModalRemover()">Cancelar [ESC]</button>
            </div>
        </div>
    </div>

    <header class="top-bar">
        <div class="landing-brand" style="font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0);">CPXB <span style="color: var(--cpxb-pink, #d81b60);">FRENTE DE CAIXA</span></div>
        <div style="font-weight: 900; color: #2e7d32; background: #e8f5e9; padding: 8px 15px; border-radius: 20px; font-size: 0.9rem; border: 1px solid #c8e6c9;">
            ● TURNO #<?php echo htmlspecialchars($turno_id); ?> ATIVO
        </div>
    </header>

    <div class="pdv-container">
        <main class="pdv-content">
            <div class="search-container">
                <input type="text" id="inputBusca" class="search-box" placeholder="BIPE O CÓDIGO OU BUSQUE [F3]" autofocus autocomplete="off">
                <div id="autocomplete-list" class="autocomplete-list"></div>
                <button class="btn-camera" onclick="iniciarCamera()">
                    📷 Câmera do Dispositivo [F4]
                </button>
            </div>
            <div class="cart-card">
                <table class="data-table" id="tabelaItens">
                    <thead>
                        <tr>
                            <th width="5%">#</th>
                            <th>Descrição do Produto</th>
                            <th style="text-align:center;" width="10%">Qtd</th>
                            <th width="15%">Unitário</th>
                            <th width="15%">Subtotal</th>
                            <th width="10%" style="text-align: center;">Ação <span style="color:var(--cpxb-pink, #d81b60); font-size: 0.7rem;">[F5]</span></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </main>
        <aside class="pdv-sidebar">
            <div class="summary">
                <span class="total-label">Total do Cupom</span>
                <span class="total-value" id="totalCupom">R$ 0,00</span>
            </div>
            
            <div style="flex:1">
                <label style="font-weight: bold; font-size: 0.9rem; margin-bottom: 5px; display: flex; justify-content: space-between; color: #b0bec5;">
                    <span>CPF/CNPJ na Nota (Opcional)</span>
                    <span style="color: #cfd8dc;">[F10]</span>
                </label>
                <input type="text" id="cpfNota" class="form-control-pdv" placeholder="Somente números" oninput="if(window.mascaraCpfCnpj) window.mascaraCpfCnpj(this)">
                
                <label style="font-weight: bold; font-size: 0.9rem; margin-bottom: 5px; display: block; color: #b0bec5;">Forma de Pagamento</label>
                <div class="payment-btns">
                    <button class="btn-pay active" id="btnPgtoDinheiro" onclick="setPgto('dinheiro', this)">DINHEIRO <span>[F6]</span></button>
                    <button class="btn-pay" id="btnPgtoPix" onclick="setPgto('pix', this)">PIX <span>[F7]</span></button>
                    <button class="btn-pay" id="btnPgtoDebito" onclick="setPgto('debito', this)">DÉBITO <span>[F8]</span></button>
                    <button class="btn-pay" id="btnPgtoCredito" onclick="setPgto('credito', this)">CRÉDITO <span>[F9]</span></button>
                </div>
            </div>

            <button class="btn-finalize" id="btnFinalizeMain" onclick="finalizarVenda()">FINALIZAR [F2]</button>
            <a href="index.php" class="exit-link">Voltar ao Dashboard</a>
        </aside>
    </div>

    <footer class="status-bar-global" id="statusBarGlobalContainer">
        <div class="status-bar-global-content" id="statusBarGlobalText">
            Operador Caixa: <strong><?php echo htmlspecialchars($sessao_user_nome ?? 'Usuário'); ?></strong>
            <span class="status-indicator">● Online</span>
        </div>
    </footer>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        const MODO_INVENTARIO = <?php echo $modo_inventario; ?>;

        let carrinho = [];
        let pgto = 'dinheiro';
        let html5QrCode = null;
        let produtoPendente = null;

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
            document.getElementById('inputBusca').focus();
        }

        let debounceTimer;
        let produtosBusca = [];
        let indexSelecionado = -1;

        const inputBusca = document.getElementById('inputBusca');
        const autoList = document.getElementById('autocomplete-list');

        inputBusca.addEventListener('input', function(e) {
            clearTimeout(debounceTimer);
            const termo = this.value.trim();
            if (termo.length < 1) {
                fecharAutocomplete();
                return;
            }
            debounceTimer = setTimeout(() => buscarAutocomplete(termo), 250);
        });

        inputBusca.addEventListener('keydown', function(e) {
            const items = autoList.getElementsByClassName('autocomplete-item');
            
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if(autoList.style.display === 'block') {
                    indexSelecionado++;
                    if (indexSelecionado >= items.length) indexSelecionado = 0;
                    destacarItem(items);
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if(autoList.style.display === 'block') {
                    indexSelecionado--;
                    if (indexSelecionado < 0) indexSelecionado = items.length - 1;
                    destacarItem(items);
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                const termo = this.value.trim();
                
                if (autoList.style.display === 'block') {
                    if (indexSelecionado > -1 && items.length > 0) {
                        items[indexSelecionado].click();
                        return;
                    } 
                    else if (produtosBusca.length === 1) {
                        abrirModalItem(produtosBusca[0]);
                        fecharAutocomplete();
                        return;
                    }
                }
                
                if(termo !== '') buscarExato(termo);
            } else if (e.key === 'Escape') {
                fecharAutocomplete();
            }
        });

        function destacarItem(items) {
            for (let i = 0; i < items.length; i++) {
                items[i].classList.remove('active');
            }
            if (indexSelecionado > -1 && indexSelecionado < items.length) {
                items[indexSelecionado].classList.add('active');
                items[indexSelecionado].scrollIntoView({ block: 'nearest' });
            }
        }

        function fecharAutocomplete() {
            autoList.style.display = 'none';
            indexSelecionado = -1;
            produtosBusca = [];
        }

        async function buscarAutocomplete(termo) {
            try {
                const res = await fetch('pdv.php', {
                    method:'POST', 
                    headers:{'Content-Type':'application/json'}, 
                    body:JSON.stringify({acao:'buscar_produto', termo:termo})
                });
                const j = await res.json();
                
                autoList.innerHTML = '';
                
                if(j.status === 'success' && j.data.length > 0) {
                    produtosBusca = j.data;
                    produtosBusca.forEach((p, idx) => {
                        const div = document.createElement('div');
                        div.className = 'autocomplete-item';
                        
                        const codigo = p.codigo_barras ? p.codigo_barras : 'S/C';
                        const desc = p.descricao.toUpperCase();
                        const preco = parseFloat(p.preco_venda).toLocaleString('pt-BR', {minimumFractionDigits:2});
                        
                        div.innerHTML = `<span class="item-code">${codigo}</span> <span class="item-desc">${desc}</span> <span class="item-price">R$ ${preco}</span>`;
                        
                        div.onclick = function() {
                            abrirModalItem(p);
                            fecharAutocomplete();
                        };
                        autoList.appendChild(div);
                    });
                    autoList.style.display = 'block';
                } else {
                    fecharAutocomplete();
                }
            } catch (error) {
                console.error(error);
            }
        }

        async function buscarExato(t) {
            try {
                const res = await fetch('pdv.php', {
                    method:'POST', 
                    headers:{'Content-Type':'application/json'}, 
                    body:JSON.stringify({acao:'buscar_produto', termo:t})
                });
                const j = await res.json();
                
                if(j.status === 'success' && j.data.length === 1) {
                    abrirModalItem(j.data[0]);
                    fecharAutocomplete();
                } else if (j.data.length > 1) {
                    buscarAutocomplete(t);
                } else {
                    mostrarModalAlerta('Não Encontrado', 'Produto não localizado no estoque ou inativo.', 'warning');
                    inputBusca.value = '';
                }
            } catch (error) {
                mostrarModalAlerta('Erro de Rede', 'Falha de conexão com o servidor.', 'error');
            }
        }

        document.addEventListener('click', function (e) {
            if (e.target.id !== 'inputBusca') fecharAutocomplete();
        });


        // ==========================================
        // LÓGICA DO MODAL DE ITEM
        // ==========================================
        function abrirModalItem(p) {
            produtoPendente = p;
            document.getElementById('modalItemDesc').innerText = p.descricao;
            document.getElementById('modalItemQtd').value = "1";
            document.getElementById('modalItemPreco').value = parseFloat(p.preco_venda).toFixed(2);
            
            document.getElementById('modal-item-config').style.display = 'flex';
            
            setTimeout(() => {
                const inputQtd = document.getElementById('modalItemQtd');
                inputQtd.focus();
                inputQtd.select();
            }, 50);
        }

        function fecharModalItem() {
            document.getElementById('modal-item-config').style.display = 'none';
            produtoPendente = null;
            document.getElementById('inputBusca').focus();
        }

        function confirmarItem() {
            if(!produtoPendente) return;
            
            const q = parseFloat(document.getElementById('modalItemQtd').value.replace(',', '.'));
            const p = parseFloat(document.getElementById('modalItemPreco').value.replace(',', '.'));
            
            if(isNaN(q) || q <= 0) { mostrarModalAlerta('Atenção', 'Quantidade inválida.', 'warning'); return; }
            if(isNaN(p) || p < 0) { mostrarModalAlerta('Atenção', 'Preço inválido.', 'warning'); return; }

            const index = carrinho.findIndex(x => x.id === produtoPendente.id && x.preco === p);
            
            const qtdJaNoCarrinho = index > -1 ? carrinho[index].quantidade : 0;
            const qtdTotalDesejada = qtdJaNoCarrinho + q;
            const estoqueDisponivel = parseFloat(produtoPendente.estoque_atual);

            if (MODO_INVENTARIO === 0 && qtdTotalDesejada > estoqueDisponivel) {
                mostrarModalAlerta(
                    'Estoque Insuficiente', 
                    `O produto "${produtoPendente.descricao}" possui apenas ${estoqueDisponivel} ${produtoPendente.unidade_medida} no estoque.\nVocê está tentando vender ${qtdTotalDesejada} ${produtoPendente.unidade_medida}.`, 
                    'error'
                );
                document.getElementById('modalItemQtd').focus();
                document.getElementById('modalItemQtd').select();
                return;
            }

            if(index > -1) {
                carrinho[index].quantidade += q;
            } else {
                carrinho.push({
                    id: produtoPendente.id, 
                    descricao: produtoPendente.descricao, 
                    preco: p, 
                    quantidade: q
                });
            }
            
            render();
            fecharModalItem();
            inputBusca.value = ''; 
        }

        document.getElementById('modalItemQtd').addEventListener('keydown', e => {
            if(e.key === 'Enter') {
                e.preventDefault();
                const inputPreco = document.getElementById('modalItemPreco');
                inputPreco.focus();
                inputPreco.select();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                fecharModalItem();
            }
        });

        document.getElementById('modalItemPreco').addEventListener('keydown', e => {
            if(e.key === 'Enter') {
                e.preventDefault();
                confirmarItem();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                fecharModalItem();
            }
        });

        // ==========================================
        // LÓGICA DE REMOÇÃO DE ITEM (F5)
        // ==========================================
        function abrirModalRemover() {
            if(carrinho.length === 0) {
                mostrarModalAlerta('Atenção', 'O carrinho já está vazio.', 'warning');
                return;
            }
            document.getElementById('modal-remover-item').style.display = 'flex';
            setTimeout(() => {
                const inputIdx = document.getElementById('modalRemoveIndex');
                inputIdx.value = carrinho.length; // Sugere sempre o último item adicionado
                inputIdx.focus();
                inputIdx.select();
            }, 50);
        }

        function fecharModalRemover() {
            document.getElementById('modal-remover-item').style.display = 'none';
            document.getElementById('inputBusca').focus();
        }

        function confirmarRemocao() {
            const num = parseInt(document.getElementById('modalRemoveIndex').value);
            if(isNaN(num) || num < 1 || num > carrinho.length) {
                mostrarModalAlerta('Erro', `Digite um número de 1 a ${carrinho.length}.`, 'error');
                return;
            }
            
            // Subtraímos 1 porque o array começa no 0 e a tabela mostra a partir do 1
            carrinho.splice(num - 1, 1);
            render();
            fecharModalRemover();
        }

        document.getElementById('modalRemoveIndex').addEventListener('keydown', e => {
            if(e.key === 'Enter') {
                e.preventDefault();
                confirmarRemocao();
            } else if(e.key === 'Escape') {
                e.preventDefault();
                fecharModalRemover();
            }
        });

        // ==========================================
        // ESCUTA GLOBAL DE TECLADO (ATALHOS)
        // ==========================================
        document.addEventListener('keydown', function(e) {
            // Se o modal de ALERTA estiver aberto, bloqueia atalhos e prioriza enter/esc
            const modalAlerta = document.getElementById('modal-alerta');
            if (modalAlerta && modalAlerta.style.display === 'flex') {
                if (e.key === 'Enter' || e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    fecharModalAlerta();
                }
                return; 
            }

            // Se o modal de ADICIONAR PRODUTO estiver aberto
            const modalItem = document.getElementById('modal-item-config');
            if (modalItem && modalItem.style.display === 'flex') {
                if(e.key.startsWith('F')) e.preventDefault();
                return;
            }

            // Se o modal de REMOVER ITEM estiver aberto
            const modalRemover = document.getElementById('modal-remover-item');
            if (modalRemover && modalRemover.style.display === 'flex') {
                if(e.key.startsWith('F')) e.preventDefault();
                return;
            }

            // ATALHOS PRINCIPAIS
            switch(e.key) {
                case 'F2':
                    e.preventDefault();
                    finalizarVenda();
                    break;
                case 'F3':
                    e.preventDefault();
                    document.getElementById('inputBusca').focus();
                    break;
                case 'F4':
                    e.preventDefault();
                    iniciarCamera();
                    break;
                case 'F5':
                    e.preventDefault();
                    abrirModalRemover();
                    break;
                case 'F6':
                    e.preventDefault();
                    setPgto('dinheiro', document.getElementById('btnPgtoDinheiro'));
                    break;
                case 'F7':
                    e.preventDefault();
                    setPgto('pix', document.getElementById('btnPgtoPix'));
                    break;
                case 'F8':
                    e.preventDefault();
                    setPgto('debito', document.getElementById('btnPgtoDebito'));
                    break;
                case 'F9':
                    e.preventDefault();
                    setPgto('credito', document.getElementById('btnPgtoCredito'));
                    break;
                case 'F10':
                    e.preventDefault();
                    document.getElementById('cpfNota').focus();
                    break;
            }
        });

        // ==========================================
        // MOTOR DE CÂMERA E LEITURA DE CÓDIGO
        // ==========================================
        function iniciarCamera() {
            document.getElementById('camera-modal').style.display = 'flex';
            if (!html5QrCode) html5QrCode = new Html5Qrcode("reader");
            
            const config = { fps: 10, qrbox: { width: 250, height: 150 } };
            html5QrCode.start({ facingMode: "environment" }, config, 
                (decodedText, decodedResult) => {
                    pararCamera();
                    document.getElementById('inputBusca').value = decodedText;
                    buscarExato(decodedText);
                },
                (errorMessage) => {}
            ).catch(err => {
                mostrarModalAlerta("Erro de Câmera", "Erro ao acessar a câmera. Verifique as permissões do navegador e se o site está usando HTTPS.", "error");
                pararCamera();
            });
        }

        function pararCamera() {
            if (html5QrCode && html5QrCode.isScanning) {
                html5QrCode.stop().then(() => {
                    document.getElementById('camera-modal').style.display = 'none';
                    document.getElementById('inputBusca').focus();
                }).catch(err => {
                    document.getElementById('camera-modal').style.display = 'none';
                });
            } else {
                document.getElementById('camera-modal').style.display = 'none';
            }
        }

        function fitStatusBarGlobalText() {
            const container = document.getElementById('statusBarGlobalContainer');
            const textEl = document.getElementById('statusBarGlobalText');
            if (!container || !textEl) return;
            textEl.style.fontSize = '12px'; 
            const maxWidth = container.clientWidth * 0.90;
            let fontSize = 12;
            while (textEl.scrollWidth > maxWidth && fontSize > 6) {
                fontSize -= 0.5;
                textEl.style.fontSize = fontSize + 'px';
            }
        }
        window.addEventListener('resize', fitStatusBarGlobalText);
        window.addEventListener('load', fitStatusBarGlobalText);

        // ==========================================
        // LÓGICA CORE DO PDV
        // ==========================================
        function render() {
            const b = document.querySelector('#tabelaItens tbody');
            b.innerHTML = ''; 
            let t = 0;
            
            carrinho.forEach((i, idx) => {
                const sub = i.preco * i.quantidade; 
                t += sub;
                b.innerHTML += `
                    <tr>
                        <td style="color: #90a4ae; font-weight: bold;">${idx+1}</td>
                        <td style="font-weight: bold; color: #37474f;">${i.descricao}</td>
                        <td style="text-align:center; font-weight: 900;">${i.quantidade}</td>
                        <td>R$ ${i.preco.toLocaleString('pt-BR', {minimumFractionDigits:2, maximumFractionDigits:2})}</td>
                        <td style="font-weight: bold; color: var(--success-color, #2e7d32);">R$ ${sub.toLocaleString('pt-BR', {minimumFractionDigits:2, maximumFractionDigits:2})}</td>
                        <td style="text-align: center;"><button tabindex="-1" class="btn-remove" onclick="removerItem(${idx})">X</button></td>
                    </tr>`;
            });
            document.getElementById('totalCupom').innerText = 'R$ ' + t.toLocaleString('pt-BR', {minimumFractionDigits:2, maximumFractionDigits:2});
        }

        window.removerItem = function(idx) {
            carrinho.splice(idx, 1);
            render();
            document.getElementById('inputBusca').focus();
        };

        function setPgto(p, btn) { 
            pgto = p; 
            document.querySelectorAll('.btn-pay').forEach(x => x.classList.remove('active'));
            btn.classList.add('active');
            document.getElementById('inputBusca').focus();
        }

        async function finalizarVenda() {
            if(!carrinho.length) {
                mostrarModalAlerta('Atenção', 'O carrinho está vazio. Bipe um produto antes de finalizar.', 'warning');
                return;
            }
            
            const btnFinalize = document.getElementById('btnFinalizeMain');
            btnFinalize.disabled = true;
            btnFinalize.innerText = 'PROCESSANDO...';

            try {
                const res = await fetch('pdv.php', {
                    method:'POST', 
                    headers:{'Content-Type':'application/json'}, 
                    body:JSON.stringify({
                        acao:'finalizar_venda', 
                        itens:carrinho, 
                        forma_pagamento:pgto, 
                        cpf_na_nota:document.getElementById('cpfNota').value
                    })
                });
                const j = await res.json();
                
                if(j.status === 'success') { 
                    mostrarModalAlerta('Sucesso!', 'Venda #'+j.numero+' Finalizada com Sucesso!', 'success');
                    carrinho = []; 
                    document.getElementById('cpfNota').value = '';
                    setPgto('dinheiro', document.getElementById('btnPgtoDinheiro')); 
                    render(); 
                } else {
                    mostrarModalAlerta('Falha ao Gravar', 'Erro: ' + j.message, 'error');
                }
            } catch (error) {
                mostrarModalAlerta('Erro Fatal', 'Falha de comunicação com o servidor.', 'error');
            } finally {
                btnFinalize.disabled = false;
                btnFinalize.innerText = 'FINALIZAR [F2]';
                document.getElementById('inputBusca').focus();
            }
        }
    </script>
</body>
</html>