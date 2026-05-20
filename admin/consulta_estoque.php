<?php
// Arquivo: /admin/consulta_estoque.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing)
// Garante a existência de colunas legadas e da tabela de logs
// ==============================================================================
try {
    $conn->exec("ALTER TABLE produtos ADD COLUMN estoque_minimo DECIMAL(15,3) DEFAULT 0");
} catch (PDOException $e) { }

try {
    $conn->exec("ALTER TABLE produtos ADD COLUMN status VARCHAR(20) DEFAULT 'ativo'");
} catch (PDOException $e) { }

try {
    $conn->exec("CREATE TABLE IF NOT EXISTS estoque_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT NOT NULL,
        produto_id INT NOT NULL,
        usuario_id INT NOT NULL,
        quantidade_anterior DECIMAL(15,3) NOT NULL,
        quantidade_nova DECIMAL(15,3) NOT NULL,
        motivo VARCHAR(255) NOT NULL,
        data_hora DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (PDOException $e) { }

// 1. RBAC (Role-Based Access Control) Sênior com Proteção Strict Type
$nivel_usuario = isset($sessao_user_nivel) ? strtolower($sessao_user_nivel) : '';
$is_admin = in_array($nivel_usuario, ['admin', 'gerente']);

// ==========================================
// FUNÇÕES DE HIGIENIZAÇÃO NUMÉRICA (FLOAT)
// ==========================================
function sanitizarFloat($valor) {
    if (empty($valor)) return 0.00;
    if (strpos($valor, '.') !== false && strpos($valor, ',') === false) {
        return (float)$valor;
    }
    $valor = str_replace('.', '', $valor);
    $valor = str_replace(',', '.', $valor);
    return (float)$valor;
}

// ==========================================
// API REST INTERNA (AUTOCOMPLETE AJAX)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    $data = json_decode(file_get_contents('php://input'), true);
    
    if (($data['acao'] ?? '') === 'buscar_produto') {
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
        header('Content-Type: application/json');
        exit(json_encode(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]));
    }
}

// 2. Processamento do Ajuste de Inventário com Log de Auditoria (Padrão Form POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao']) && $_POST['acao'] === 'ajustar_estoque') {
    
    if (!$is_admin) {
        $msg_feedback = "<div class='alert-error'>ACESSO NEGADO: Apenas administradores podem redefinir saldos de estoque.</div>";
    } else {
        $id_produto   = (int)$_POST['produto_id'];
        $estoque_novo = (float)$_POST['novo_estoque'];
        $motivo       = mb_strtoupper(trim($_POST['motivo']), 'UTF-8');

        try {
            $conn->beginTransaction();

            // Busca saldo anterior para o Log
            $stmt_old = $conn->prepare("SELECT estoque_atual, descricao FROM produtos WHERE id = ? AND empresa_id = ?");
            $stmt_old->execute([$id_produto, $sessao_empresa_id]);
            $prod_data = $stmt_old->fetch(PDO::FETCH_ASSOC);

            if ($prod_data) {
                $estoque_anterior = $prod_data['estoque_atual'];

                // Atualiza o saldo real
                $stmt_upd = $conn->prepare("UPDATE produtos SET estoque_atual = ? WHERE id = ? AND empresa_id = ?");
                $stmt_upd->execute([$estoque_novo, $id_produto, $sessao_empresa_id]);

                // Gravação do Log de Movimentação
                $sql_log = "INSERT INTO estoque_logs (empresa_id, produto_id, usuario_id, quantidade_anterior, quantidade_nova, motivo, data_hora) 
                            VALUES (?, ?, ?, ?, ?, ?, NOW())";
                $conn->prepare($sql_log)->execute([
                    $sessao_empresa_id, 
                    $id_produto, 
                    $sessao_user_id, 
                    $estoque_anterior, 
                    $estoque_novo, 
                    "AJUSTE MANUAL: " . $motivo
                ]);

                $conn->commit();
                $msg_feedback = "<div class='alert-success'>Estoque de '{$prod_data['descricao']}' ajustado com sucesso.</div>";
            }
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            error_log("Erro Crítico Inventário: " . $e->getMessage());
            $msg_feedback = "<div class='alert-error'>Falha sistêmica ao processar ajuste. Verifique os logs.</div>";
        }
    }
}

// ==========================================
// FILTROS DE BUSCA (GET)
// ==========================================
$filtro_codigo    = trim($_GET['busca_codigo'] ?? '');
$filtro_descricao = trim($_GET['busca_descricao'] ?? '');
$filtro_preco     = trim($_GET['busca_preco'] ?? '');

$sql_lista = "SELECT id, codigo_barras, descricao, unidade_medida, estoque_atual, COALESCE(estoque_minimo, 0) as estoque_minimo, preco_venda 
              FROM produtos 
              WHERE empresa_id = ? AND (status = 'ativo' OR status IS NULL)";
$params_lista = [$sessao_empresa_id];

if ($filtro_codigo !== '') {
    $sql_lista .= " AND codigo_barras LIKE ?";
    $params_lista[] = "%{$filtro_codigo}%";
}

if ($filtro_descricao !== '') {
    $sql_lista .= " AND descricao LIKE ?";
    $params_lista[] = "%{$filtro_descricao}%";
}

if ($filtro_preco !== '') {
    $preco_sanitizado = sanitizarFloat($filtro_preco);
    $sql_lista .= " AND preco_venda = ?";
    $params_lista[] = $preco_sanitizado;
}

$sql_lista .= " ORDER BY descricao ASC LIMIT 500";

$produtos = [];
try {
    $stmt_lista = $conn->prepare($sql_lista);
    $stmt_lista->execute($params_lista);
    $produtos = $stmt_lista->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $msg_feedback = "<div class='alert-error'>Erro ao ler o banco de dados. " . $e->getMessage() . "</div>";
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventário e Estoque | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/logo.png" type="image/png">
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <style>
        /* HEADER LIMPADO P/ COMPATIBILIDADE STATUSBAR GLOBAL */
        * { box-sizing: border-box; }
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; font-size: 1.6rem; }

        /* PAINEL DE FILTROS E BUSCA */
        .filter-panel { background: #fdfdfd; padding: 20px; border-radius: 8px; border: 1px solid #eceff1; margin-bottom: 20px; border-left: 5px solid var(--cpxb-blue); }
        .filter-grid { display: grid; grid-template-columns: 1fr 2fr 1fr auto auto; gap: 10px; align-items: end; }
        .filter-group { display: flex; flex-direction: column; position: relative; }
        .filter-group label { font-size: 0.85rem; font-weight: bold; color: #666; margin-bottom: 5px; }
        
        .form-control { padding: 10px 12px; border: 1px solid #ccc; border-radius: 4px; font-size: 1rem; width: 100%; outline: none; transition: 0.3s; background: #fff; }
        .form-control:focus { border-color: var(--cpxb-blue, #1565c0); box-shadow: 0 0 5px rgba(21, 101, 192, 0.2); }
        
        .btn-action { background: var(--cpxb-blue, #1565c0); color: #fff; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 0.9rem; text-transform: uppercase; transition: 0.3s; height: 40px; }
        .btn-action:hover { background: var(--cpxb-black, #111); }
        .btn-clear { background: #cfd8dc; color: #455a64; padding: 0 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; transition: 0.3s; height: 40px; font-size: 0.9rem; text-transform: uppercase; }
        .btn-clear:hover { background: #b0bec5; }

        /* SEARCH COM CAMERA E AUTOCOMPLETE */
        .autocomplete-container { position: relative; width: 100%; margin-bottom: 0; }
        .search-box-wrapper { display: flex; width: 100%; gap: 10px; }
        .search-box-wrapper input { flex: 1; }
        .btn-camera-search { background: #37474f; color: #fff; border: none; border-radius: 4px; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: 0.2s; font-size: 1.1rem; }
        .btn-camera-search:hover { background: var(--cpxb-blue); }

        .autocomplete-list {
            position: absolute; top: 100%; left: 0; width: 100%; background: #fff;
            border: 2px solid var(--cpxb-blue); border-top: none; border-radius: 0 0 8px 8px;
            max-height: 300px; overflow-y: auto; z-index: 10000; display: none; box-shadow: 0 10px 25px rgba(0,0,0,0.2);
        }
        .autocomplete-item { padding: 12px 15px; cursor: pointer; border-bottom: 1px solid #eceff1; font-size: 0.95rem; color: #37474f; display: flex; align-items: center; transition: 0.1s; }
        .autocomplete-item:last-child { border-bottom: none; }
        .autocomplete-item.active, .autocomplete-item:hover { background: #e3f2fd; color: #1565c0; }
        .item-code { font-family: monospace; font-weight: 900; color: var(--cpxb-blue); margin-right: 15px; min-width: 120px; }
        .item-desc { flex: 1; font-weight: bold; }
        .item-stock { font-weight: 900; color: var(--success-color, #2e7d32); }

        /* TABELA RESPONSIVA COM SCROLL E CABEÇALHO FIXO */
        .table-responsive { 
            width: 100%; 
            max-height: 400px; /* Limite de altura definido */
            overflow-y: auto;  /* Adiciona scroll vertical */
            overflow-x: auto; 
            background: #fff; 
            border: 1px solid var(--border-color, #eee); 
            border-radius: 6px; 
            box-shadow: 0 2px 8px rgba(0,0,0,0.05); 
            margin-bottom: 20px;
        }
        .data-table { width: 100%; border-collapse: collapse; min-width: 800px; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid #eee; text-align: left; }
        
        .data-table th { 
            position: sticky; 
            top: 0; 
            z-index: 10; 
            background: var(--cpxb-black); 
            color: var(--cpxb-white); 
            font-weight: 800; 
            text-transform: uppercase; 
            font-size: 0.8rem; 
            box-shadow: 0 2px 5px rgba(0,0,0,0.1); 
        }
        
        .data-table tr:hover td { background: #fdfdfd; }
        
        .badge { padding: 5px 10px; border-radius: 4px; font-size: 0.7rem; font-weight: 800; color: #fff; text-transform: uppercase; min-width: 70px; text-align: center; display: inline-block; }
        .badge-ok { background: var(--success-color); }
        .badge-warn { background: #f57c00; }
        .badge-danger { background: var(--danger-color); }
        .stock-value { font-family: 'Courier New', Courier, monospace; font-weight: 900; font-size: 1.1rem; }

        /* MODAL DE AJUSTE RESPONSIVO */
        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); display: none; justify-content: center; align-items: center; z-index: 2000; backdrop-filter: blur(5px); }
        .modal-card { background: #fff; padding: 30px; border-radius: 8px; width: 450px; max-width: 95%; max-height: 90vh; overflow-y: auto; border-top: 6px solid var(--cpxb-blue); box-shadow: 0 15px 50px rgba(0,0,0,0.5); }
        
        /* Modal de Alerta Customizado */
        #modal-alerta { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.85); z-index: 10010; align-items: center; justify-content: center; backdrop-filter: blur(5px); }
        .alerta-box { background: #fff; width: 400px; border-radius: 12px; padding: 30px; box-shadow: 0 15px 40px rgba(0,0,0,0.3); display: flex; flex-direction: column; align-items: center; text-align: center; gap: 15px; }
        .alerta-icon { font-size: 3.5rem; line-height: 1; margin-bottom: 10px; }
        .alerta-title { font-size: 1.5rem; font-weight: 900; color: #263238; margin: 0; text-transform: uppercase; }
        .alerta-msg { font-size: 1rem; color: #546e7a; margin-bottom: 10px; }
        .btn-alerta-ok { color: #fff; border: none; padding: 12px 30px; font-weight: 900; font-size: 1.1rem; border-radius: 6px; cursor: pointer; text-transform: uppercase; transition: 0.2s; width: 100%; }
        .btn-alerta-ok:hover { filter: brightness(1.1); }

        /* Modal do Leitor de Câmera */
        #camera-modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 10000; justify-content: center; align-items: center; flex-direction: column; }
        #reader { width: 100%; max-width: 500px; background: #000; border: 2px solid var(--cpxb-pink, #d81b60); border-radius: 8px; overflow: hidden; }
        .btn-close-camera { background: #ff5252; color: #fff; border: none; padding: 15px 30px; border-radius: 30px; font-weight: 900; margin-top: 20px; cursor: pointer; font-size: 1.1rem; text-transform: uppercase; }

        /* MEDIA QUERIES SÊNIOR */
        @media (max-width: 1024px) {
            .filter-grid { grid-template-columns: 1fr 1fr; }
            .filter-group[style] { grid-column: span 1 !important; }
        }

        @media (max-width: 768px) {
            .filter-grid { grid-template-columns: 1fr; }
            .filter-group[style] { grid-column: 1 / -1 !important; }
            .btn-action, .btn-clear { width: 100%; }
            .table-responsive { max-height: 60vh; }
        }

        @media (max-width: 480px) {
            .top-bar { padding: 10px; }
            .brand-text { font-size: 1.2rem; }
            .header-logo-dash { width: 30px; height: 30px; }
            .modal-card, .alerta-box { padding: 20px; width: 90%; }
            .page-header h2 { font-size: 1.5rem; }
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
            <div class="page-header">
                <div>
                    <h2>Gestão de Inventário (Real-Time)</h2>
                    <p style="color: var(--text-muted);">Auditoria de saldos físicos e controle de rupturas de gôndola.</p>
                </div>
            </div>

            <?php echo $msg_feedback; ?>

            <!-- PAINEL DE FILTROS E BUSCA INTELIGENTE -->
            <div class="filter-panel">
                <form action="consulta_estoque.php" method="GET" class="filter-grid" id="formBuscaEstoque">
                    <div class="filter-group">
                        <label>Código de Barras</label>
                        <div class="search-box-wrapper">
                            <input type="text" name="busca_codigo" id="inputBuscaCodigo" class="form-control" value="<?php echo htmlspecialchars($filtro_codigo); ?>" placeholder="Ex: 789...">
                            <button type="button" class="btn-camera-search" onclick="iniciarCamera()" title="Ler Código de Barras">📷</button>
                        </div>
                    </div>
                    
                    <div class="filter-group autocomplete-container" style="grid-column: span 2;">
                        <label>Descrição do Produto</label>
                        <input type="text" name="busca_descricao" id="inputBuscaPrincipal" class="form-control" style="text-transform: uppercase;" value="<?php echo htmlspecialchars($filtro_descricao); ?>" placeholder="Digite para buscar e ajustar rápido..." autocomplete="off">
                        <div id="autocomplete-list" class="autocomplete-list"></div>
                    </div>

                    <div class="filter-group">
                        <label>Preço Exato (R$)</label>
                        <input type="number" step="0.01" name="busca_preco" class="form-control" value="<?php echo htmlspecialchars($filtro_preco); ?>" placeholder="0.00">
                    </div>
                    
                    <div class="filter-group">
                        <button type="submit" class="btn-action">Filtrar</button>
                    </div>
                    <div class="filter-group">
                        <a href="consulta_estoque.php" class="btn-clear">Limpar</a>
                    </div>
                </form>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>EAN / Barras</th>
                            <th>Descrição</th>
                            <th style="text-align: right;">Preço Venda</th>
                            <th style="text-align: center;">Status</th>
                            <th style="text-align: center;">Saldo Atual</th>
                            <th style="width: 130px; text-align: center;">Auditoria</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($produtos) > 0): ?>
                            <?php foreach ($produtos as $p): 
                                $status_class = 'badge-ok'; $status_txt = 'NORMAL';
                                if ($p['estoque_atual'] <= 0) { $status_class = 'badge-danger'; $status_txt = 'ZERADO'; }
                                elseif ($p['estoque_atual'] <= $p['estoque_minimo']) { $status_class = 'badge-warn'; $status_txt = 'CRÍTICO'; }
                            ?>
                            <tr>
                                <td style="font-family: monospace; font-size: 0.9rem; color: #666;"><?php echo htmlspecialchars($p['codigo_barras'] ?: '---'); ?></td>
                                <td><strong><?php echo htmlspecialchars($p['descricao']); ?></strong></td>
                                <td style="text-align: right; font-weight: bold;">R$ <?php echo number_format($p['preco_venda'], 2, ',', '.'); ?></td>
                                <td style="text-align: center;"><span class="badge <?php echo $status_class; ?>"><?php echo $status_txt; ?></span></td>
                                <td style="text-align: center;" class="stock-value">
                                    <span style="color: <?php echo ($p['estoque_atual'] < 0) ? 'var(--danger-color)' : 'inherit'; ?>;">
                                        <?php echo number_format($p['estoque_atual'], 3, ',', '.'); ?>
                                    </span>
                                    <small style="color:#999; font-weight:normal;"><?php echo htmlspecialchars($p['unidade_medida']); ?></small>
                                </td>
                                <td style="text-align: center;">
                                    <?php if ($is_admin): ?>
                                        <button class="btn-action" style="padding: 6px 12px; font-size: 0.8rem; background: #2e7d32; height: auto;" onclick="abrirAjuste(<?php echo $p['id']; ?>, '<?php echo addslashes(htmlspecialchars($p['descricao'])); ?>', <?php echo $p['estoque_atual']; ?>)">AJUSTAR</button>
                                    <?php else: ?>
                                        <span title="Nível de acesso insuficiente" style="cursor:help;">🔒</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="6" style="text-align: center; padding: 50px; color: #999;">Nenhum produto encontrado na base de dados com esses filtros.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </main>
    </div>

    <div class="modal-overlay" id="modalAjuste">
        <div class="modal-card">
            <h3 style="margin-top:0; color: var(--cpxb-blue);">Ajuste de Saldo Físico</h3>
            <p id="txt_nome_prod" style="font-weight: bold; font-size: 0.9rem; margin-bottom: 20px; color: #444; border-bottom: 1px solid #eee; padding-bottom: 10px;"></p>
            
            <form method="POST">
                <input type="hidden" name="acao" value="ajustar_estoque">
                <input type="hidden" name="produto_id" id="input_ajuste_id">
                
                <div class="form-group" style="margin-bottom:15px;">
                    <label>Quantidade Contada (Saldo Real) *</label>
                    <input type="number" step="0.001" name="novo_estoque" id="input_ajuste_qtd" class="form-control" required style="font-size: 1.5rem; font-weight: bold; text-align: center; color: var(--cpxb-blue);">
                </div>

                <div class="form-group" style="margin-bottom:25px;">
                    <label>Motivo da Divergência *</label>
                    <select name="motivo" class="form-control" required style="height: 45px;">
                        <option value="INVENTARIO PERIODICO">INVENTÁRIO PERIÓDICO</option>
                        <option value="QUEBRA OU AVARIA">QUEBRA OU AVARIA</option>
                        <option value="ERRO DE LANCAMENTO">ERRO DE LANÇAMENTO</option>
                        <option value="FURTO OU EXTRAVIO">FURTO OU EXTRAVIO</option>
                        <option value="RETORNO DE MERCADORIA">RETORNO DE MERCADORIA</option>
                    </select>
                </div>

                <div style="display: flex; gap: 10px;">
                    <button type="button" class="btn-action" style="background:#999; flex:1;" onclick="fecharAjuste()">CANCELAR</button>
                    <button type="submit" class="btn-action" style="flex:2;">SALVAR ALTERAÇÃO</button>
                </div>
            </form>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        const isAdmin = <?php echo $is_admin ? 'true' : 'false'; ?>;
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

        // Fecha alertas com ESC e Enter
        document.addEventListener('keydown', function(e) {
            if (document.getElementById('modal-alerta').style.display === 'flex') {
                if (e.key === 'Enter' || e.key === 'Escape') {
                    e.preventDefault();
                    fecharModalAlerta();
                }
            } else if (document.getElementById('modalAjuste').style.display === 'flex') {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    fecharAjuste();
                }
            }
        });

        // ==========================================
        // MOTOR DE AUTOCOMPLETE (Pesquisa Inteligente)
        // ==========================================
        let debounceTimer;
        let produtosBusca = [];
        let indexSelecionado = -1;

        const inputBusca = document.getElementById('inputBuscaPrincipal');
        const autoList = document.getElementById('autocomplete-list');

        inputBusca.addEventListener('input', function(e) {
            clearTimeout(debounceTimer);
            const termo = this.value.trim();
            if (termo.length < 2) {
                fecharAutocomplete();
                return;
            }
            debounceTimer = setTimeout(() => buscarAutocomplete(termo), 300);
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
                if (autoList.style.display === 'block') {
                    e.preventDefault(); // Previne submit natural
                    if (indexSelecionado > -1 && items.length > 0) {
                        items[indexSelecionado].click();
                    } else if (produtosBusca.length === 1) {
                        abrirModalAjusteInteligente(produtosBusca[0]);
                    } else {
                        // Se não clicou na lista e tem vários, envia o formulário para filtrar a tabela
                        document.getElementById('formBuscaEstoque').submit();
                    }
                }
                // Se a lista não estiver aberta, o form submete normalmente (filtra a tabela)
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
                const res = await fetch('consulta_estoque.php', {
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
                        const estoque = parseFloat(p.estoque_atual).toLocaleString('pt-BR', {minimumFractionDigits:3});
                        const cor = p.estoque_atual <= 0 ? 'var(--danger-color)' : 'var(--success-color, #2e7d32)';
                        
                        div.innerHTML = `<span class="item-code">${codigo}</span> <span class="item-desc">${desc}</span> <span class="item-stock" style="color:${cor};">Saldo: ${estoque} ${p.unidade_medida}</span>`;
                        
                        div.onclick = function() {
                            abrirModalAjusteInteligente(p);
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

        document.addEventListener('click', function (e) {
            if (e.target !== inputBusca) fecharAutocomplete();
        });

        function abrirModalAjusteInteligente(p) {
            fecharAutocomplete();
            if (!isAdmin) {
                mostrarModalAlerta('Acesso Negado', 'Apenas administradores podem redefinir saldos de estoque.', 'error');
                return;
            }
            abrirAjuste(p.id, p.descricao, p.estoque_atual);
        }

        // ==========================================
        // LÓGICA DO MODAL DE AJUSTE (MANUAL)
        // ==========================================
        function abrirAjuste(id, nome, atual) {
            document.getElementById('input_ajuste_id').value = id;
            document.getElementById('txt_nome_prod').innerText = nome;
            const inputQtd = document.getElementById('input_ajuste_qtd');
            inputQtd.value = atual;
            document.getElementById('modalAjuste').style.display = 'flex';
            setTimeout(() => { inputQtd.focus(); inputQtd.select(); }, 100);
        }

        function fecharAjuste() {
            document.getElementById('modalAjuste').style.display = 'none';
        }

        // Fecha o modal ao clicar fora do card
        window.onclick = function(event) {
            const modal = document.getElementById('modalAjuste');
            if (event.target == modal) fecharAjuste();
        }

        // ==========================================
        // CÂMERA MOBILE (HTML5 QRCODE)
        // ==========================================
        function iniciarCamera() {
            document.getElementById('camera-modal').style.display = 'flex';
            if (!html5QrCode) html5QrCode = new Html5Qrcode("reader");
            
            html5QrCode.start(
                { facingMode: "environment" }, 
                { fps: 10, qrbox: 250 },
                (codigoLido) => {
                    pararCamera();
                    // Injeta o código no input e submete o formulário de busca para filtrar a tabela
                    document.getElementById('inputBuscaCodigo').value = codigoLido;
                    document.getElementById('formBuscaEstoque').submit();
                },
                (erro) => { /* ignora ruídos de leitura */ }
            ).catch(err => {
                mostrarModalAlerta("Erro de Câmera", "Permissão negada ou hardware não detectado. Tente usar HTTPS.", "error");
                pararCamera();
            });
        }

        function pararCamera() {
            if (html5QrCode && html5QrCode.isScanning) {
                html5QrCode.stop().then(() => {
                    html5QrCode.clear();
                }).catch(err => {});
            }
            document.getElementById('camera-modal').style.display = 'none';
        }
    </script>
</body>
</html>