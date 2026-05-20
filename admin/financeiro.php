<?php
// Arquivo: /admin/financeiro.php
require_once '../config/config.php';
require_once '../config/session.php';
require_once '../config/database.php';

$db = new Database();
$conn = $db->getConnection();
$msg_feedback = '';

// ==============================================================================
// ROTINA DE AUTO-REPARO (Self-Healing)
// ==============================================================================
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS financeiro_contas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT NOT NULL,
        tipo VARCHAR(20) NOT NULL,
        descricao VARCHAR(255) NOT NULL,
        valor DECIMAL(15,2) NOT NULL,
        data_vencimento DATE NOT NULL,
        data_pagamento DATE DEFAULT NULL,
        status VARCHAR(20) DEFAULT 'pendente',
        categoria VARCHAR(100) DEFAULT 'GERAL',
        forma_pagamento VARCHAR(50) DEFAULT NULL,
        origem VARCHAR(50) DEFAULT 'manual',
        vinculo_id INT DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (PDOException $e) {
    // Ignora silenciosamente erros de privilégio se a tabela já existir
}

// ==========================================
// PROCESSAMENTO DE OPERAÇÕES (BACKEND)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    try {
        $conn->beginTransaction();

        // 1. Cadastro Manual de Conta (Pagar ou Receber)
        if ($_POST['acao'] === 'salvar_conta') {
            $tipo      = $_POST['tipo'] ?? 'pagar'; 
            $desc      = mb_strtoupper(trim($_POST['descricao'] ?? ''), 'UTF-8');
            $valor     = (float)str_replace(['.', ','], ['', '.'], $_POST['valor'] ?? '0');
            $venc      = $_POST['data_vencimento'] ?? date('Y-m-d');
            $categoria = mb_strtoupper(trim($_POST['categoria'] ?? 'GERAL'), 'UTF-8');

            $sql = "INSERT INTO financeiro_contas 
                    (empresa_id, tipo, descricao, valor, data_vencimento, categoria, status, origem) 
                    VALUES (?, ?, ?, ?, ?, ?, 'pendente', 'manual')";
            $conn->prepare($sql)->execute([$sessao_empresa_id, $tipo, $desc, $valor, $venc, $categoria]);
            
            $msg_feedback = "<div class='alert-success'>Lançamento de " . strtoupper($tipo) . " registrado com sucesso.</div>";
        }

        // 2. Liquidação de Título (Baixa)
        if ($_POST['acao'] === 'baixar_conta') {
            $id = (int)($_POST['conta_id'] ?? 0);
            $data_pgto = !empty($_POST['data_pagamento']) ? $_POST['data_pagamento'] : date('Y-m-d');
            $forma = $_POST['forma_pagamento'] ?? 'dinheiro';

            $stmt = $conn->prepare("UPDATE financeiro_contas SET status = 'pago', data_pagamento = ?, forma_pagamento = ? WHERE id = ? AND empresa_id = ?");
            $stmt->execute([$data_pgto, $forma, $id, $sessao_empresa_id]);
            
            $msg_feedback = "<div class='alert-success'>Título liquidado com sucesso no Fluxo de Caixa.</div>";
        }

        // 3. Estorno / Cancelamento
        if ($_POST['acao'] === 'cancelar_conta') {
            $id = (int)($_POST['conta_id'] ?? 0);
            $conn->prepare("UPDATE financeiro_contas SET status = 'cancelado' WHERE id = ? AND empresa_id = ?")->execute([$id, $sessao_empresa_id]);
            $msg_feedback = "<div class='alert-error'>Lançamento financeiro cancelado.</div>";
        }

        $conn->commit();
    } catch (Exception $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        error_log("Erro Financeiro: " . $e->getMessage());
        $msg_feedback = "<div class='alert-error'>Falha na operação. Contate o suporte técnico.</div>";
    }
}

// ==========================================
// FILTROS E CONSOLIDAÇÃO DE DADOS
// ==========================================
$mes_ref = $_GET['mes'] ?? date('m');
$ano_ref = $_GET['ano'] ?? date('Y');
$filtro_tipo = $_GET['tipo'] ?? 'todos';

$sql = "SELECT * FROM financeiro_contas 
        WHERE empresa_id = ? 
        AND MONTH(data_vencimento) = ? 
        AND YEAR(data_vencimento) = ?";
$params = [$sessao_empresa_id, $mes_ref, $ano_ref];

if ($filtro_tipo !== 'todos') {
    $sql .= " AND tipo = ?";
    $params[] = $filtro_tipo;
}

$sql .= " ORDER BY status DESC, data_vencimento ASC";
$stmt = $conn->prepare($sql);
$stmt->execute($params);
$contas = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Cálculo dos Indicadores do Dashboard
$resumo = ['a_receber' => 0, 'a_pagar' => 0, 'realizado_in' => 0, 'realizado_out' => 0];
foreach ($contas as $c) {
    if ($c['status'] === 'pendente') {
        if ($c['tipo'] === 'receber') $resumo['a_receber'] += $c['valor'];
        else $resumo['a_pagar'] += $c['valor'];
    } elseif ($c['status'] === 'pago') {
        if ($c['tipo'] === 'receber') $resumo['realizado_in'] += $c['valor'];
        else $resumo['realizado_out'] += $c['valor'];
    }
}
$saldo_projetado = ($resumo['realizado_in'] + $resumo['a_receber']) - ($resumo['realizado_out'] + $resumo['a_pagar']);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Financeiro | CPXB ERP</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">
    <link rel="icon" href="<?php echo BASE_URL; ?>/assets/favicon.png" type="image/png">
    <style>
        /* HEADER PADRÃO GLOBAL */
        .top-bar { padding: 10px 20px; }
        .top-bar-custom { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: 15px; }
        .brand-container { display: flex; align-items: center; gap: 10px; }
        .header-logo-dash { width: 38px; height: 38px; object-fit: cover; border-radius: 50%; border: 2px solid var(--cpxb-blue, #1565c0); background: #fff; }
        .brand-text { font-size: 1.4rem; font-weight: 900; color: var(--cpxb-blue, #1565c0); letter-spacing: -0.5px; }
        .brand-text span { color: var(--cpxb-pink, #d81b60); }

        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid var(--border-color); padding-bottom: 10px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: var(--cpxb-blue); margin: 0; font-size: 1.6rem; }
        
        .btn-action { background: var(--cpxb-blue); color: #fff; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; width: 100%; text-align: center; transition: 0.3s; }
        .btn-action:hover { background: var(--cpxb-black); }
        .btn-action-auto { width: auto; }

        /* DASHBOARD FINANCEIRO */
        .fin-dashboard { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; margin-bottom: 30px; }
        .fin-card { background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.05); border-top: 4px solid #ccc; }
        .fin-card label { display: block; font-size: 0.75rem; font-weight: 800; color: #888; text-transform: uppercase; margin-bottom: 8px; }
        .fin-card span { font-size: 1.5rem; font-weight: 900; font-family: monospace; word-break: break-word; }
        
        .card-in { border-top-color: var(--success-color); }
        .card-out { border-top-color: var(--danger-color); }
        .card-bal { border-top-color: var(--cpxb-blue); }

        /* TABELA E STATUS (COM SCROLL DE 400PX) */
        .table-responsive { 
            width: 100%; 
            max-height: 400px;
            overflow-y: auto; 
            overflow-x: auto; 
            -webkit-overflow-scrolling: touch; 
            background: #fff; 
            border-radius: 8px; 
            box-shadow: 0 4px 10px rgba(0,0,0,0.05); 
        }
        .data-table { width: 100%; min-width: 800px; border-collapse: collapse; }
        .data-table th, .data-table td { padding: 12px 15px; border-bottom: 1px solid var(--border-color); text-align: left; }
        
        .data-table th { 
            position: sticky; 
            top: 0; 
            z-index: 10; 
            background: var(--cpxb-black); 
            color: var(--cpxb-white); 
            font-size: 0.9rem; 
            text-transform: uppercase; 
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
        }
        
        .row-pago { opacity: 0.6; background: #f8f9fa; }
        .row-atrasado { color: #d32f2f; background: #fff5f5; }
        .badge-status { padding: 4px 8px; border-radius: 4px; font-size: 0.7rem; font-weight: bold; text-transform: uppercase; }
        .bg-pendente { background: #fff3e0; color: #e65100; }
        .bg-pago { background: #e8f5e9; color: #2e7d32; }
        .bg-cancelado { background: #eeeeee; color: #757575; text-decoration: line-through; }

        .btn-edit { background: #2e7d32; color: #fff; padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem; margin-right: 5px; font-weight: bold; }

        /* MODAIS RESPONSIVOS */
        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); display: none; justify-content: center; align-items: center; z-index: 3000; }
        .modal-box { 
            background: #fff; padding: 30px; border-radius: 8px; width: 500px; max-width: 90%; 
            max-height: 90vh; overflow-y: auto; /* Previne corte em telas pequenas/paisagem */
            box-shadow: 0 10px 40px rgba(0,0,0,0.5);
        }

        .form-panel { background: #fff; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .form-grid { display: grid; }
        .form-group { display: flex; flex-direction: column; margin-bottom: 15px; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 0.9rem; color: #333; }
        .form-control { padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 1rem; width: 100%; transition: 0.3s; }
        .form-control:focus { border-color: var(--cpxb-blue); outline: none; }
        
        .alert-success { background: #e8f5e9; color: #2e7d32; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; padding: 15px; border-radius: 4px; margin-bottom: 15px; font-weight: bold; border-left: 5px solid #c62828; }

        /* MEDIA QUERIES SÊNIOR */
        @media (max-width: 992px) { 
            .fin-dashboard { grid-template-columns: 1fr 1fr; } 
        }
        
        @media (max-width: 768px) { 
            .fin-dashboard { grid-template-columns: 1fr; }
            .page-header { flex-direction: column; align-items: stretch; }
            .btn-action-auto { width: 100%; }
            .filter-form { flex-direction: column; align-items: stretch !important; }
            .filter-form select, .filter-form input, .filter-form button { width: 100% !important; margin-bottom: 10px; }
            .modal-box .form-grid { grid-template-columns: 1fr !important; } /* Colapsa grid interna do modal */
        }

        @media (max-width: 480px) {
            .top-bar { padding: 10px; }
            .brand-text { font-size: 1.2rem; }
            .header-logo-dash { width: 30px; height: 30px; }
            .page-header h2 { font-size: 1.4rem; }
            .modal-box { padding: 20px; }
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
        <!-- Sidebar injeta a StatusBar Inferior Globalmente -->
        <?php include '../includes/sidebar.php'; ?>

        <main class="content">
            <div class="page-header">
                <div>
                    <h2>Fluxo de Caixa e Gestão de Títulos</h2>
                    <p style="color: var(--text-muted);">Acompanhamento de previsões de entrada e saída.</p>
                </div>
                <button class="btn-action btn-action-auto" onclick="abrirModal('modalNovo')">+ NOVO LANÇAMENTO</button>
            </div>

            <?php echo $msg_feedback; ?>

            <!-- DASHBOARD DE INDICADORES -->
            <div class="fin-dashboard">
                <div class="fin-card card-in">
                    <label>A Receber (Mês)</label>
                    <span style="color: var(--success-color);">R$ <?php echo number_format($resumo['a_receber'], 2, ',', '.'); ?></span>
                </div>
                <div class="fin-card card-out">
                    <label>A Pagar (Mês)</label>
                    <span style="color: var(--danger-color);">R$ <?php echo number_format($resumo['a_pagar'], 2, ',', '.'); ?></span>
                </div>
                <div class="fin-card">
                    <label>Realizado (Entradas)</label>
                    <span style="color: #2e7d32;">R$ <?php echo number_format($resumo['realizado_in'], 2, ',', '.'); ?></span>
                </div>
                <div class="fin-card card-bal">
                    <label>Projeção Final</label>
                    <span style="color: var(--cpxb-blue);">R$ <?php echo number_format($saldo_projetado, 2, ',', '.'); ?></span>
                </div>
            </div>

            <!-- FILTRO DE PERÍODO -->
            <div class="form-panel" style="display: block; padding: 15px; margin-bottom: 20px;">
                <form method="GET" class="filter-form" style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <select name="tipo" class="form-control" style="width: 150px; margin:0;">
                        <option value="todos">Todos os Tipos</option>
                        <option value="receber" <?php echo $filtro_tipo == 'receber' ? 'selected' : ''; ?>>Receber</option>
                        <option value="pagar" <?php echo $filtro_tipo == 'pagar' ? 'selected' : ''; ?>>Pagar</option>
                    </select>
                    <select name="mes" class="form-control" style="width: 130px; margin:0;">
                        <?php for($m=1; $m<=12; $m++): ?>
                            <option value="<?php echo str_pad($m, 2, '0', STR_PAD_LEFT); ?>" <?php echo $mes_ref == $m ? 'selected' : ''; ?>>Mês <?php echo $m; ?></option>
                        <?php endfor; ?>
                    </select>
                    <input type="number" name="ano" class="form-control" style="width: 100px; margin:0;" value="<?php echo htmlspecialchars($ano_ref); ?>">
                    <button type="submit" class="btn-action btn-action-auto">Filtrar</button>
                </form>
            </div>

            <!-- TABELA DE MOVIMENTAÇÕES -->
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th style="width: 100px;">Vencimento</th>
                            <th>Descrição / Categoria</th>
                            <th style="text-align: right;">Valor (R$)</th>
                            <th style="text-align: center;">Origem</th>
                            <th style="text-align: center;">Status</th>
                            <th style="width: 160px; text-align: center;">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($contas as $c): 
                            $is_atrasado = ($c['status'] === 'pendente' && $c['data_vencimento'] < date('Y-m-d'));
                        ?>
                        <tr class="<?php echo ($c['status'] === 'pago') ? 'row-pago' : ($c['status'] === 'cancelado' ? 'bg-cancelado' : ($is_atrasado ? 'row-atrasado' : '')); ?>">
                            <td><strong><?php echo date('d/m/Y', strtotime($c['data_vencimento'])); ?></strong></td>
                            <td>
                                <span style="font-weight: bold; color: <?php echo $c['tipo']=='receber' ? 'var(--success-color)' : 'var(--danger-color)'; ?>;">
                                    [<?php echo strtoupper($c['tipo']); ?>]
                                </span> 
                                <?php echo htmlspecialchars($c['descricao']); ?>
                                <br><small style="color: #999;"><?php echo htmlspecialchars($c['categoria']); ?></small>
                            </td>
                            <td style="text-align: right; font-weight: 900;">R$ <?php echo number_format($c['valor'], 2, ',', '.'); ?></td>
                            <td style="text-align: center;"><small><?php echo strtoupper(htmlspecialchars($c['origem'])); ?></small></td>
                            <td style="text-align: center;">
                                <span class="badge-status bg-<?php echo htmlspecialchars($c['status']); ?>"><?php echo htmlspecialchars($c['status']); ?></span>
                                <?php if($is_atrasado && $c['status'] !== 'cancelado') echo '<br><small style="color:red; font-weight:bold;">ATRASADO</small>'; ?>
                            </td>
                            <td style="text-align: center;">
                                <?php if ($c['status'] === 'pendente'): ?>
                                    <button class="btn-edit" onclick="prepararBaixa(<?php echo $c['id']; ?>, '<?php echo addslashes(htmlspecialchars($c['descricao'])); ?>', <?php echo $c['valor']; ?>)">BAIXAR</button>
                                    <button class="btn-edit" style="background: #d32f2f;" onclick="cancelarTitulo(<?php echo $c['id']; ?>)">X</button>
                                <?php elseif ($c['status'] === 'pago'): ?>
                                    <small style="color: var(--success-color); font-weight: bold;">LIQUIDADO EM <?php echo date('d/m/Y', strtotime($c['data_pagamento'])); ?></small>
                                <?php else: ?>
                                    <small style="color: #999; font-weight: bold;">CANCELADO</small>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($contas)): ?>
                            <tr><td colspan="6" style="text-align: center; padding: 50px; color: #999;">Nenhum lançamento financeiro para este período.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </main>
    </div>

    <!-- MODAL: NOVO LANÇAMENTO -->
    <div id="modalNovo" class="modal-overlay">
        <div class="modal-box">
            <h3 style="margin-bottom: 20px; color: var(--cpxb-blue); border-bottom: 1px solid #eee; padding-bottom: 10px;">Novo Lançamento Manual</h3>
            <form method="POST">
                <input type="hidden" name="acao" value="salvar_conta">
                <div class="form-group">
                    <label>Tipo de Operação</label>
                    <select name="tipo" class="form-control" required>
                        <option value="receber">RECEITA (Conta a Receber)</option>
                        <option value="pagar">DESPESA (Conta a Pagar)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Descrição</label>
                    <input type="text" name="descricao" class="form-control uppercase" required placeholder="Ex: Pagamento de Energia" oninput="forcarMaiuscula(this)">
                </div>
                <div class="form-grid" style="grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div class="form-group">
                        <label>Valor (R$)</label>
                        <input type="text" name="valor" class="form-control money" required placeholder="0,00">
                    </div>
                    <div class="form-group">
                        <label>Vencimento</label>
                        <input type="date" name="data_vencimento" class="form-control" required value="<?php echo date('Y-m-d'); ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label>Categoria</label>
                    <input type="text" name="categoria" class="form-control uppercase" placeholder="Ex: Operacional, Pessoal, Impostos" oninput="forcarMaiuscula(this)">
                </div>
                <div style="display: flex; gap: 10px; margin-top: 10px;">
                    <button type="button" class="btn-action" style="background:#999; flex: 1;" onclick="fecharModal('modalNovo')">CANCELAR</button>
                    <button type="submit" class="btn-action" style="flex: 2;">SALVAR LANÇAMENTO</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL: BAIXA (LIQUIDAÇÃO) -->
    <div id="modalBaixa" class="modal-overlay">
        <div class="modal-box" style="border-top: 5px solid var(--success-color);">
            <h3 id="txt_baixa_titulo" style="margin-top: 0; margin-bottom: 20px; color: var(--success-color); border-bottom: 1px solid #eee; padding-bottom: 10px;">Confirmar Liquidação</h3>
            <form method="POST">
                <input type="hidden" name="acao" value="baixar_conta">
                <input type="hidden" name="conta_id" id="baixa_id">
                <div class="form-group">
                    <label>Data do Pagamento/Recebimento</label>
                    <input type="date" name="data_pagamento" class="form-control" required value="<?php echo date('Y-m-d'); ?>">
                </div>
                <div class="form-group">
                    <label>Meio de Movimentação</label>
                    <select name="forma_pagamento" class="form-control">
                        <option value="dinheiro">Dinheiro (Caixa Interno)</option>
                        <option value="pix">PIX</option>
                        <option value="cartao">Cartão de Crédito/Débito</option>
                        <option value="transferencia">Transferência Bancária</option>
                    </select>
                </div>
                <div style="display: flex; gap: 10px; margin-top: 10px;">
                    <button type="button" class="btn-action" style="background:#999; flex: 1;" onclick="fecharModal('modalBaixa')">VOLTAR</button>
                    <button type="submit" class="btn-action" style="background: var(--success-color); flex: 2;">CONFIRMAR LIQUIDAÇÃO</button>
                </div>
            </form>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/app.js"></script>
    <script>
        function abrirModal(id) { document.getElementById(id).style.display = 'flex'; }
        function fecharModal(id) { document.getElementById(id).style.display = 'none'; }
        
        // UX: Fechar modais ao clicar no overlay escuro
        window.onclick = function(event) {
            if (event.target.classList.contains('modal-overlay')) {
                event.target.style.display = 'none';
            }
        }
        
        function prepararBaixa(id, desc, valor) {
            document.getElementById('baixa_id').value = id;
            document.getElementById('txt_baixa_titulo').innerText = "Liquidar: " + desc;
            abrirModal('modalBaixa');
        }

        function cancelarTitulo(id) {
            if (confirm("ATENÇÃO: Deseja realmente cancelar este lançamento financeiro de forma irreversível?")) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.innerHTML = `<input type="hidden" name="acao" value="cancelar_conta"><input type="hidden" name="conta_id" value="${id}">`;
                document.body.appendChild(form);
                form.submit();
            }
        }

        // Higienização de Caixa
        function forcarMaiuscula(input) {
            if (document.activeElement === input && typeof input.selectionStart === 'number') {
                let start = input.selectionStart;
                let end = input.selectionEnd;
                input.value = input.value.toUpperCase();
                input.setSelectionRange(start, end);
            } else {
                input.value = input.value.toUpperCase();
            }
        }

        // Máscara Monetária Sênior
        document.querySelectorAll('.money').forEach(input => {
            input.addEventListener('input', e => {
                let v = e.target.value.replace(/\D/g, '');
                v = (v / 100).toFixed(2).replace(".", ",");
                v = v.replace(/(\d)(?=(\d{3})+(?!\d))/g, "$1.");
                e.target.value = v;
            });
            input.addEventListener('focus', e => e.target.select());
        });
    </script>
</body>
</html>